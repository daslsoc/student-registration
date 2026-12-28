<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\Enrolment;
use App\Models\ParentModel;
use App\Models\PaymentOverride;
use App\Models\User;
use App\Services\EnrolmentRecorder;
use App\Support\SchoolYear;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PaysWithStripe;
use Tests\TestCase;

/**
 * The enrolment history: a row per child per school year, written when a family
 * becomes paid, kept through deletes, and counted as "years attended".
 */
class EnrolmentHistoryTest extends TestCase
{
    use PaysWithStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        SchoolYear::set(2026);
        config(['integration.api_tokens' => ['attendance' => 'test-integration-token']]);
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        return $user;
    }

    public function test_handle_success_records_an_enrolment_with_the_allocated_classes(): void
    {
        $parent = ParentModel::factory()->create();
        $child = Child::factory()->create([
            'parent_id' => $parent->id,
            'day_school_year' => 'Grade 2',
        ]);
        $this->payViaStripe($parent)->assertOk();

        $this->assertDatabaseHas('enrolments', [
            'child_id' => $child->id,
            'school_year' => 2026,
            'day_school_year' => 'Grade 2',
            'allocated_dhamma_class' => 'Class B',
            'allocated_sinhala_class' => 'Class B',
            'estimated' => false,
        ]);
        $this->assertNotNull(Enrolment::query()->where('child_id', $child->id)->value('paid_at'));
    }

    public function test_marking_a_family_paid_by_hand_records_an_enrolment(): void
    {
        $this->admin();
        $parent = ParentModel::factory()->create(['registration_status' => ParentModel::STATUS_PENDING]);
        $child = Child::factory()->create(['parent_id' => $parent->id, 'day_school_year' => 'Grade 3']);

        $this->post('/admin/payment-override', [
            'parent_id' => $parent->id,
            'action' => PaymentOverride::ACTION_MARKED_PAID,
            'method' => PaymentOverride::METHOD_CASH,
            'amount' => 50,
        ])->assertRedirect();

        $this->assertDatabaseHas('enrolments', [
            'child_id' => $child->id,
            'school_year' => 2026,
            'day_school_year' => 'Grade 3',
            'allocated_dhamma_class' => 'Class C',
            'estimated' => false,
        ]);
    }

    public function test_recording_twice_in_the_same_year_keeps_one_row(): void
    {
        $parent = ParentModel::factory()->create();
        $child = Child::factory()->create(['parent_id' => $parent->id]);

        app(EnrolmentRecorder::class)->enrolUnpaidChildren($parent);
        app(EnrolmentRecorder::class)->enrolUnpaidChildren($parent);

        $this->assertSame(1, Enrolment::query()->where('child_id', $child->id)->count());
    }

    public function test_years_attended_counts_every_enrolment_row(): void
    {
        $child = Child::factory()->create();
        Enrolment::factory()->create(['child_id' => $child->id, 'school_year' => 2024, 'estimated' => true]);
        Enrolment::query()->create(['child_id' => $child->id, 'school_year' => 2025, 'estimated' => false]);

        $this->assertSame(2, $child->yearsAttended());
    }

    public function test_a_child_with_enrolments_cannot_be_hard_deleted(): void
    {
        // The FK is RESTRICT, so history can't be lost by a forced delete.
        $child = Child::factory()->create();
        Enrolment::query()->create(['child_id' => $child->id, 'school_year' => 2025, 'estimated' => false]);

        $this->expectException(QueryException::class);

        DB::table('children')->where('id', $child->id)->delete();
    }

    public function test_removing_a_child_from_a_family_soft_deletes_and_keeps_their_history(): void
    {
        $parent = ParentModel::factory()->create([
            'registration_status' => ParentModel::STATUS_COMPLETED,
            'update_token' => 'validtoken',
            'token_expires_at' => Carbon::now()->addHours(2),
        ]);
        // A paid family: the child it keeps is enrolled this year, so removing
        // the other one costs nothing and no Checkout is opened.
        $kept = Child::factory()->enrolledThisYear()->create(['parent_id' => $parent->id, 'student_number' => 1001]);
        $removed = Child::factory()->create(['parent_id' => $parent->id, 'student_number' => 1002]);
        Enrolment::query()->create(['child_id' => $removed->id, 'school_year' => 2025, 'estimated' => false]);

        $this->post('/registration/update/validtoken', $this->updatePayload($parent, [$kept]))
            ->assertRedirect()
            ->assertSessionHas('status', 'Your details have been updated.');

        $this->assertSoftDeleted('children', ['id' => $removed->id]);
        $this->assertDatabaseHas('children', ['id' => $kept->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('enrolments', ['child_id' => $removed->id, 'school_year' => 2025]);
        $this->assertSame(1, Child::withTrashed()->find($removed->id)->yearsAttended());
    }

    public function test_a_removed_child_is_hidden_from_the_admin_list_and_the_csv(): void
    {
        $this->admin();
        $parent = ParentModel::factory()->create(['registration_status' => ParentModel::STATUS_COMPLETED]);
        Child::factory()->create(['parent_id' => $parent->id, 'first_name' => 'Zedstays']);
        Child::factory()->create(['parent_id' => $parent->id, 'first_name' => 'Zedremoved'])->delete();

        $this->get('/admin/parents-students')
            ->assertOk()
            ->assertSee('Zedstays', false)
            ->assertDontSee('Zedremoved', false);

        $csv = $this->streamed($this->get('/admin/export-csv'));
        $this->assertStringContainsString('Zedstays', $csv);
        $this->assertStringNotContainsString('Zedremoved', $csv);
    }

    public function test_the_admin_list_shows_years_attended(): void
    {
        $this->admin();
        $parent = ParentModel::factory()->create(['registration_status' => ParentModel::STATUS_COMPLETED]);
        $child = Child::factory()->create(['parent_id' => $parent->id, 'first_name' => 'Veteran']);
        Enrolment::factory()->count(3)->sequence(
            ['school_year' => 2023],
            ['school_year' => 2024],
            ['school_year' => 2025],
        )->create(['child_id' => $child->id, 'estimated' => true]);

        $this->get('/admin/parents-students')
            ->assertOk()
            ->assertSee('Years attended')
            ->assertSeeInOrder(['Veteran', '<td class="small text-center">3</td>'], false);
    }

    public function test_the_csv_has_a_years_attended_column_at_the_end(): void
    {
        $this->admin();
        $parent = ParentModel::factory()->create(['registration_status' => ParentModel::STATUS_COMPLETED]);
        $child = Child::factory()->create(['parent_id' => $parent->id, 'first_name' => 'Counted']);
        Enrolment::query()->create(['child_id' => $child->id, 'school_year' => 2025, 'estimated' => false]);
        Enrolment::query()->create(['child_id' => $child->id, 'school_year' => 2026, 'estimated' => false]);

        $csv = $this->streamed($this->get('/admin/export-csv'));
        $lines = array_values(array_filter(explode("\n", $csv)));

        $this->assertStringEndsWith(',YearsAttended', $lines[0]);
        $this->assertStringEndsWith(',2', $lines[1]);
    }

    public function test_a_soft_deleted_child_is_off_the_roster_and_reported_as_removed(): void
    {
        $parent = ParentModel::factory()->create(['registration_status' => ParentModel::STATUS_COMPLETED]);
        $gone = Child::factory()->enrolledThisYear()->create(['parent_id' => $parent->id, 'student_number' => 5555]);
        $gone->delete();

        // Attendance drops a child from its class lists only when the child is
        // in `removed`, so a child taken off the family's form must be listed.
        $response = $this->getJson('/api/integration/changes', ['Authorization' => 'Bearer test-integration-token'])
            ->assertOk();

        $this->assertContains('5555', $response->json('removed'));
        $this->assertNotContains('5555', collect($response->json('students'))->pluck('student_number')->all());
    }

    /**
     * Render a streamed download's body (the export is a StreamedResponse).
     */
    private function streamed($response): string
    {
        ob_start();
        $response->baseResponse->send();

        return ob_get_clean();
    }

    /**
     * A valid update-form payload for $parent, keeping only the given children.
     *
     * @param  array<int, Child>  $children
     */
    private function updatePayload(ParentModel $parent, array $children): array
    {
        return [
            'parent1_first_name' => $parent->parent1_first_name,
            'parent1_last_name' => $parent->parent1_last_name,
            'parent1_email' => $parent->parent1_email,
            'parent1_phone' => '0412345678',
            'emergency_contact_name' => 'Contact',
            'emergency_contact_phone' => '0412999888',
            'relationship_to_family' => 'Aunt',
            'guidelines_accepted' => true,
            'children' => array_map(fn (Child $child) => [
                'id' => $child->id,
                'first_name' => $child->first_name,
                'last_name' => $child->last_name,
                'gender' => 'Male',
                'age_at_april' => 12,
                'residency_status' => 'Citizen',
                'day_school_name' => 'XYZ School',
                'day_school_year' => 'Grade 2',
                'photography_allowed' => true,
            ], $children),
        ];
    }
}
