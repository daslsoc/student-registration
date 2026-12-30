<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Support\ChildAge;
use App\Support\SchoolYear;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Children are kept by their age on 30 April of the school year, not by date
 * of birth (decision 2026-11-30, docs/2027-enrolment-proposal.md).
 */
class ChildAgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_age_on_30_april_counts_a_birthday_on_the_day_itself(): void
    {
        $this->assertSame(4, ChildAge::onApril30(Carbon::parse('2023-04-30'), 2027));
        $this->assertSame(3, ChildAge::onApril30(Carbon::parse('2023-05-01'), 2027));
        $this->assertSame(4, ChildAge::onApril30(Carbon::parse('2023-01-15'), 2027));
        $this->assertSame(11, ChildAge::onApril30(Carbon::parse('2016-02-29'), 2027)); // leap-day birthday
    }

    public function test_a_stored_age_rolls_forward_to_later_years(): void
    {
        $child = Child::factory()->create(['age_at_april' => 7, 'age_reference_year' => 2027]);

        $this->assertSame(7, $child->ageAtApril(2027));
        $this->assertSame(9, $child->ageAtApril(2029));
        $this->assertNull(Child::factory()->make(['age_at_april' => null])->ageAtApril(2027));
    }

    public function test_a_child_under_the_minimum_age_on_30_april_is_rejected(): void
    {
        config(['custom.school.minimum_child_age' => 4, 'services.stripe.secret' => 'sk_test_fake']);
        ApiRequestor::setHttpClient(new FakeStripeHttpClient);

        $form = fn (int $age) => [
            'parent1_first_name' => 'Pat', 'parent1_last_name' => 'Parent',
            'parent1_email' => "p{$age}@example.com", 'parent1_phone' => '0400000000',
            'emergency_contact_name' => 'Em', 'emergency_contact_phone' => '0400000001',
            'relationship_to_family' => 'Aunt', 'guidelines_accepted' => true,
            'children' => [[
                'first_name' => 'Kid', 'last_name' => 'Parent', 'gender' => 'Male',
                'age_at_april' => $age, 'residency_status' => 'Citizen',
                'day_school_name' => 'XYZ', 'day_school_year' => 'Kindergarten',
            ]],
        ];

        $this->post('/registration', $form(3))->assertSessionHasErrors('children.0.age_at_april');

        $this->post('/registration', $form(4))->assertSessionDoesntHaveErrors();
        $child = Child::query()->where('first_name', 'Kid')->firstOrFail();
        $this->assertSame(4, $child->age_at_april);
        $this->assertSame(SchoolYear::current(), $child->age_reference_year);
    }

    public function test_the_registration_form_asks_for_age_not_date_of_birth(): void
    {
        $this->get('/registration')
            ->assertOk()
            ->assertSee('Age on 30 April '.SchoolYear::current())
            ->assertDontSee('Date of Birth');
    }

    public function test_the_migration_converts_dates_of_birth_then_drops_them(): void
    {
        $migration = require database_path('migrations/2026_12_18_000002_replace_children_date_of_birth_with_age_at_april.php');
        SchoolYear::set(2027);

        $child = Child::factory()->create(['age_at_april' => null, 'age_reference_year' => null]);
        $updatedAt = $child->updated_at;

        $migration->down(); // date_of_birth back (empty), age columns gone
        DB::table('children')->where('id', $child->id)->update(['date_of_birth' => '2019-05-01']);

        $migration->up();

        $this->assertFalse(Schema::hasColumn('children', 'date_of_birth'));
        $row = DB::table('children')->where('id', $child->id)->first();
        $this->assertSame(7, (int) $row->age_at_april); // turns 8 on 1 May 2027
        $this->assertSame(2027, (int) $row->age_reference_year);
        $this->assertEquals($updatedAt, Carbon::parse($row->updated_at), 'feeds must not see every child as changed');
    }

    public function test_the_migration_leaves_placeholder_dates_of_birth_blank_and_can_be_rerun(): void
    {
        $migration = require database_path('migrations/2026_12_18_000002_replace_children_date_of_birth_with_age_at_april.php');
        SchoolYear::set(2027);

        $placeholder = Child::factory()->create(['age_at_april' => null]);
        $future = Child::factory()->create(['age_at_april' => null]);

        $migration->down();
        // A zero date can only get in with strict mode off, as on old servers.
        DB::statement("SET SESSION sql_mode = ''");
        DB::table('children')->where('id', $placeholder->id)->update(['date_of_birth' => '0000-00-00']);
        DB::table('children')->where('id', $future->id)->update(['date_of_birth' => '2030-01-01']);

        // A run that failed half-way left the age columns behind (MySQL DDL isn't transactional).
        Schema::table('children', function ($table) {
            $table->unsignedTinyInteger('age_at_april')->nullable();
            $table->unsignedSmallInteger('age_reference_year')->nullable();
        });

        $migration->up();

        $this->assertNull(DB::table('children')->where('id', $placeholder->id)->value('age_at_april'));
        $this->assertNull(DB::table('children')->where('id', $future->id)->value('age_at_april'));
    }
}
