<?php

namespace Tests\Feature\Api;

use App\Models\Child;
use App\Models\ParentModel;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChangesApiTest extends TestCase
{
    use RefreshDatabase;

    private string $token = 'test-integration-token';

    private string $endpoint = '/api/integration/changes';

    protected function setUp(): void
    {
        parent::setUp();
        config(['integration.api_tokens' => ['attendance' => $this->token]]);
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.$this->token];
    }

    private function paidChild(array $childAttributes = []): Child
    {
        // Paying sets BOTH the status and the payment row (see handleSuccess).
        $parent = ParentModel::factory()->create([
            'registration_status' => ParentModel::STATUS_COMPLETED,
        ]);
        Payment::create([
            'parent_id' => $parent->id,
            'amount_paid' => 50,
            'paid_date' => now(),
        ]);

        return Child::factory()->enrolledThisYear()->create(array_merge([
            'parent_id' => $parent->id,
            'allocated_dhamma_class' => 'Class C',
            'allocated_sinhala_class' => 'Class C',
        ], $childAttributes));
    }

    private function unpaidChild(array $childAttributes = []): Child
    {
        $parent = ParentModel::factory()->create([
            'registration_status' => ParentModel::STATUS_PENDING,
        ]);

        return Child::factory()->create(array_merge(['parent_id' => $parent->id], $childAttributes));
    }

    /**
     * A family that paid LAST year and hasn't renewed: the annual reset flips
     * them back to pending but keeps the old payment row on file.
     */
    private function lastYearPayerChild(array $childAttributes = []): Child
    {
        $parent = ParentModel::factory()->create([
            'registration_status' => ParentModel::STATUS_PENDING,
        ]);
        Payment::create([
            'parent_id' => $parent->id,
            'amount_paid' => 50,
            'paid_date' => now()->subYear(),
        ]);

        return Child::factory()->create(array_merge(['parent_id' => $parent->id], $childAttributes));
    }

    public function test_it_rejects_without_a_token(): void
    {
        $this->paidChild();

        $this->getJson($this->endpoint)->assertStatus(401);
    }

    public function test_it_rejects_a_wrong_token(): void
    {
        $this->paidChild();

        $this->getJson($this->endpoint, ['Authorization' => 'Bearer nope'])->assertStatus(401);
    }

    public function test_it_returns_paid_children_with_allocations_and_metadata(): void
    {
        $this->paidChild([
            'first_name' => 'Amara',
            'last_name' => 'Perera',
            'student_number' => 4321,
            'allocated_dhamma_class' => 'Class C',
            'allocated_sinhala_class' => 'Class D',
        ]);
        $this->unpaidChild(['first_name' => 'Unpaid', 'student_number' => 9999]);

        $response = $this->getJson($this->endpoint, $this->auth());

        $response->assertStatus(200);
        $response->assertJsonCount(1, 'students');
        $response->assertJsonPath('count', 1);
        $response->assertJsonFragment([
            'student_number' => '4321',
            'first_name' => 'Amara',
            'last_name' => 'Perera',
            'allocated_dhamma_class' => 'Class C',
            'allocated_sinhala_class' => 'Class D',
        ]);
        $response->assertJsonMissing(['first_name' => 'Unpaid']);
        $this->assertNotNull($response->json('last_changed_at'));
    }

    public function test_it_lists_unpaid_students_in_removed(): void
    {
        $this->paidChild(['student_number' => 4321, 'first_name' => 'Paid']);
        $this->unpaidChild(['student_number' => 9999, 'first_name' => 'Gone']);

        $response = $this->getJson($this->endpoint, $this->auth());

        $response->assertStatus(200);
        // Paid child is in students; the unpaid one is reported for deletion.
        $response->assertJsonPath('students.0.student_number', '4321');
        $this->assertSame(['9999'], $response->json('removed'));
    }

    public function test_a_family_who_paid_last_year_but_has_not_renewed_is_removed(): void
    {
        // The regression this guards: "paid" used to mean "has any payment with
        // a paid_date", so last year's payers stayed on the roster forever and
        // never appeared in `removed` after the annual reset.
        $this->paidChild(['student_number' => 4321, 'first_name' => 'Renewed']);
        $this->lastYearPayerChild(['student_number' => 8888, 'first_name' => 'NotReturning']);

        $response = $this->getJson($this->endpoint, $this->auth());

        $response->assertStatus(200);
        // Only the family who paid for THIS year is on the active roster...
        $this->assertSame(['4321'], collect($response->json('students'))->pluck('student_number')->all());
        $this->assertSame(1, $response->json('count'));
        // ...and last year's payer is signalled for removal.
        $this->assertSame(['8888'], $response->json('removed'));
    }

    public function test_a_child_taken_off_a_paid_familys_form_is_removed(): void
    {
        // The regression this guards: children are soft-deleted when a family
        // removes them on the update form, and soft-deleted rows never reached
        // `removed`, so attendance kept them on the roll.
        $kept = $this->paidChild(['student_number' => 4321]);
        $taken = Child::factory()->enrolledThisYear()->create([
            'parent_id' => $kept->parent_id, 'student_number' => 4322,
        ]);
        $cutoff = now()->subSecond()->toDateTimeString();
        $this->travel(5)->seconds();
        $taken->delete();

        $full = $this->getJson($this->endpoint, $this->auth())->assertOk();
        $this->assertSame(['4321'], collect($full->json('students'))->pluck('student_number')->all());
        $this->assertSame(['4322'], $full->json('removed'));

        // A delta sync since before the removal also reports it.
        $delta = $this->getJson($this->endpoint.'?since='.urlencode($cutoff), $this->auth());
        $this->assertContains('4322', $delta->json('removed'));
        $this->assertSame((string) Child::withTrashed()->find($taken->id)->updated_at, $delta->json('last_changed_at'));
    }

    public function test_removed_respects_since(): void
    {
        $old = $this->unpaidChild(['student_number' => 1]);
        Child::where('id', $old->id)->update(['updated_at' => now()->subDays(2)]);

        $cutoff = now()->subDay()->toDateTimeString();

        $this->unpaidChild(['student_number' => 2]);

        $removed = $this->getJson($this->endpoint.'?since='.urlencode($cutoff), $this->auth())
            ->json('removed');

        // Only the recently-changed unpaid student is in the delta.
        $this->assertSame(['2'], $removed);
    }

    public function test_it_does_not_leak_parent_or_contact_fields(): void
    {
        $this->paidChild();

        $row = $this->getJson($this->endpoint, $this->auth())->json('students.0');

        $this->assertSame(
            ['student_number', 'first_name', 'last_name', 'allocated_dhamma_class', 'allocated_sinhala_class'],
            array_keys($row),
        );
    }

    public function test_since_returns_only_children_changed_after_the_timestamp(): void
    {
        // An old paid child, then a cutoff, then a newer one.
        $old = $this->paidChild(['student_number' => 1, 'first_name' => 'Old']);
        // Query-builder update sets updated_at exactly (no auto-timestamp).
        Child::where('id', $old->id)->update(['updated_at' => now()->subDays(2)]);

        $cutoff = now()->subDay()->toDateTimeString();

        $this->paidChild(['student_number' => 2, 'first_name' => 'New']);

        $response = $this->getJson($this->endpoint.'?since='.urlencode($cutoff), $this->auth());

        $response->assertStatus(200);
        // count stays the total (2); students is just the delta (1).
        $response->assertJsonPath('count', 2);
        $response->assertJsonCount(1, 'students');
        $response->assertJsonFragment(['first_name' => 'New']);
        $response->assertJsonMissing(['first_name' => 'Old']);
    }
}
