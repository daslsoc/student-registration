<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\Enrolment;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Support\SchoolYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

class EnrolmentBackfillTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The school's current year when the backfill is run for real.
        SchoolYear::set(2026);
    }

    private function paidFamily(array $childAttributes = []): ParentModel
    {
        return ParentModel::factory()->create(['registration_status' => ParentModel::STATUS_COMPLETED]);
    }

    /** A payment whose created_at is the given moment (the backfill reads created_at). */
    private function paymentOn(ParentModel $parent, string $when): void
    {
        $payment = Payment::create([
            'parent_id' => $parent->id,
            'amount_paid' => 100,
            'paid_date' => $when,
            'method' => 'online',
        ]);
        Payment::query()->whereKey($payment->id)->update(['created_at' => $when]);
    }

    private function rowsFor(Child $child): Collection
    {
        return Enrolment::query()->where('child_id', $child->id)->orderBy('school_year')->get()
            ->keyBy('school_year');
    }

    public function test_a_paid_family_gets_an_actual_current_year_row_with_the_latest_payment_time(): void
    {
        $parent = $this->paidFamily();
        $child = Child::factory()->create([
            'parent_id' => $parent->id,
            'year_of_first_registration' => 2026,
            'day_school_year' => 'Grade 4',
            'allocated_dhamma_class' => 'Class C',
            'allocated_sinhala_class' => 'Class C',
        ]);
        $this->paymentOn($parent, '2026-02-01 09:00:00');
        $this->paymentOn($parent, '2026-03-01 09:00:00');

        $this->artisan('enrolments:backfill')->assertSuccessful();

        $row = $this->rowsFor($child)[2026];
        $this->assertFalse($row->estimated);
        $this->assertSame('Grade 4', $row->day_school_year);
        $this->assertSame('Class C', $row->allocated_dhamma_class);
        $this->assertSame('2026-03-01 09:00:00', $row->paid_at->format('Y-m-d H:i:s'));
    }

    public function test_an_unpaid_family_gets_no_current_year_row(): void
    {
        $parent = ParentModel::factory()->create(['registration_status' => ParentModel::STATUS_PENDING]);
        $child = Child::factory()->create(['parent_id' => $parent->id, 'year_of_first_registration' => 2026]);

        $this->artisan('enrolments:backfill')->assertSuccessful();

        $this->assertSame(0, Enrolment::query()->where('child_id', $child->id)->count());
    }

    public function test_a_payment_in_an_earlier_year_becomes_an_actual_row_for_that_year(): void
    {
        $parent = $this->paidFamily();
        $child = Child::factory()->create(['parent_id' => $parent->id, 'year_of_first_registration' => 2024]);
        $this->paymentOn($parent, '2025-02-10 10:00:00');

        $this->artisan('enrolments:backfill')->assertSuccessful();

        $rows = $this->rowsFor($child);
        $this->assertFalse($rows[2025]->estimated);
        $this->assertSame('2025-02-10 10:00:00', $rows[2025]->paid_at->format('Y-m-d H:i:s'));
        $this->assertNull($rows[2025]->allocated_dhamma_class);
    }

    public function test_a_payment_before_first_registration_is_ignored(): void
    {
        $parent = $this->paidFamily();
        $child = Child::factory()->create(['parent_id' => $parent->id, 'year_of_first_registration' => 2025]);
        $this->paymentOn($parent, '2023-06-01 10:00:00');

        $this->artisan('enrolments:backfill')->assertSuccessful();

        $this->assertArrayNotHasKey(2023, $this->rowsFor($child)->all());
    }

    public function test_years_without_a_payment_are_estimated_from_first_registration_to_last_year(): void
    {
        $parent = ParentModel::factory()->create(['registration_status' => ParentModel::STATUS_PENDING]);
        $child = Child::factory()->create(['parent_id' => $parent->id, 'year_of_first_registration' => 2023]);

        $this->artisan('enrolments:backfill')->assertSuccessful();

        $rows = $this->rowsFor($child);
        $this->assertSame([2023, 2024, 2025], $rows->keys()->all());
        foreach ($rows as $row) {
            $this->assertTrue($row->estimated);
            $this->assertNull($row->allocated_dhamma_class);
            $this->assertNull($row->paid_at);
        }
    }

    public function test_a_child_without_a_first_registration_year_gets_no_estimated_rows(): void
    {
        $parent = ParentModel::factory()->create(['registration_status' => ParentModel::STATUS_PENDING]);
        $child = Child::factory()->create(['parent_id' => $parent->id, 'year_of_first_registration' => null]);

        $this->artisan('enrolments:backfill')->assertSuccessful();

        $this->assertSame(0, Enrolment::query()->where('child_id', $child->id)->count());
    }

    public function test_a_soft_deleted_child_is_included(): void
    {
        $parent = $this->paidFamily();
        $child = Child::factory()->create(['parent_id' => $parent->id, 'year_of_first_registration' => 2026]);
        $child->delete();

        $this->artisan('enrolments:backfill')->assertSuccessful();

        $this->assertSame(2026, Enrolment::query()->where('child_id', $child->id)->value('school_year'));
    }

    public function test_an_existing_actual_row_is_never_overwritten(): void
    {
        $parent = $this->paidFamily();
        $child = Child::factory()->create([
            'parent_id' => $parent->id,
            'year_of_first_registration' => 2026,
            'allocated_dhamma_class' => 'Class D',
        ]);
        Enrolment::query()->create([
            'child_id' => $child->id,
            'school_year' => 2026,
            'allocated_dhamma_class' => 'Class A',
            'estimated' => false,
        ]);

        $this->artisan('enrolments:backfill')->assertSuccessful();

        $this->assertSame('Class A', Enrolment::query()->where('child_id', $child->id)->value('allocated_dhamma_class'));
        $this->assertSame(1, Enrolment::query()->where('child_id', $child->id)->count());
    }

    public function test_an_estimated_row_is_upgraded_when_a_real_payment_exists_for_that_year(): void
    {
        $parent = $this->paidFamily();
        $child = Child::factory()->create(['parent_id' => $parent->id, 'year_of_first_registration' => 2024]);
        Enrolment::query()->create(['child_id' => $child->id, 'school_year' => 2025, 'estimated' => true]);
        $this->paymentOn($parent, '2025-03-01 10:00:00');

        $this->artisan('enrolments:backfill')->assertSuccessful();

        $row = Enrolment::query()->where('child_id', $child->id)->where('school_year', 2025)->first();
        $this->assertFalse($row->estimated);
        $this->assertNotNull($row->paid_at);
    }

    public function test_running_it_twice_writes_nothing_the_second_time(): void
    {
        $parent = $this->paidFamily();
        Child::factory()->create(['parent_id' => $parent->id, 'year_of_first_registration' => 2023]);
        $this->paymentOn($parent, '2025-03-01 10:00:00');

        $this->artisan('enrolments:backfill')->assertSuccessful();
        $first = Enrolment::query()->count();
        $snapshot = Enrolment::query()->orderBy('id')->get(['child_id', 'school_year', 'estimated'])->toArray();

        $this->artisan('enrolments:backfill')->assertSuccessful();

        $this->assertSame($first, Enrolment::query()->count());
        $this->assertSame($snapshot, Enrolment::query()->orderBy('id')->get(['child_id', 'school_year', 'estimated'])->toArray());
    }

    public function test_dry_run_prints_the_summary_and_writes_nothing(): void
    {
        $parent = $this->paidFamily();
        Child::factory()->create(['parent_id' => $parent->id, 'year_of_first_registration' => 2024]);
        $this->paymentOn($parent, '2025-03-01 10:00:00');

        $this->artisan('enrolments:backfill', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run: nothing was written.')
            ->expectsOutputToContain('Children processed: 1')
            ->assertSuccessful();

        $this->assertSame(0, Enrolment::query()->count());
    }

    public function test_the_summary_counts_match_what_was_written(): void
    {
        $parent = $this->paidFamily();
        Child::factory()->create(['parent_id' => $parent->id, 'year_of_first_registration' => 2025]);

        $this->artisan('enrolments:backfill')
            ->expectsOutputToContain('Children processed: 1')
            ->assertSuccessful();

        // 2025 is estimated (no payment that year); 2026 is the current year and paid.
        $this->assertSame(1, Enrolment::query()->where('estimated', true)->count());
        $this->assertSame(1, Enrolment::query()->where('estimated', false)->count());
    }
}
