<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\StudentNumberTracker;
use App\Models\User;
use App\Services\StudentNumbers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class StudentNumbersTest extends TestCase
{
    use RefreshDatabase;

    public function test_numbers_count_up_from_the_tracker(): void
    {
        $numbers = app(StudentNumbers::class);

        $this->assertSame(1, $numbers->next());
        $this->assertSame(2, $numbers->next());
        $this->assertSame(2, StudentNumberTracker::query()->findOrFail(1)->current_number);
    }

    public function test_a_tracker_behind_the_numbers_in_use_skips_past_them(): void
    {
        // e.g. a CSV import or a manual entry used 500 without moving the tracker.
        StudentNumberTracker::query()->forceCreate(['id' => 1, 'current_number' => 10]);
        Child::factory()->create(['student_number' => 500]);

        $this->assertSame(501, app(StudentNumbers::class)->next());
    }

    public function test_a_removed_childs_number_is_not_reused(): void
    {
        Child::factory()->create(['student_number' => 42])->delete(); // soft delete

        $this->assertSame(43, app(StudentNumbers::class)->next());
    }

    public function test_catch_up_moves_the_tracker_to_the_highest_number(): void
    {
        StudentNumberTracker::query()->forceCreate(['id' => 1, 'current_number' => 3]);
        Child::factory()->create(['student_number' => 77]);

        app(StudentNumbers::class)->catchUp();

        $this->assertSame(77, StudentNumberTracker::query()->findOrFail(1)->current_number);
    }

    public function test_the_database_rejects_a_duplicate_student_number(): void
    {
        Child::factory()->create(['student_number' => 9]);

        $this->expectException(UniqueConstraintViolationException::class);
        Child::factory()->create(['student_number' => 9]);
    }

    public function test_a_csv_import_with_a_number_in_use_imports_nothing(): void
    {
        $this->actingAs(User::factory()->create());
        Child::factory()->create(['student_number' => 7]);

        $header = 'Parent1FirstName,Parent1LastName,Parent1Email,Parent1Phone,Parent2FirstName,Parent2LastName,Parent2Email,Parent2Phone,'
            .'EmergencyContactName,EmergencyContactPhone,RelationshipToFamily,Postcode,'
            .'Child1FirstName,Child1LastName,Child1Gender,Child1AgeAtApril,Child1ResidencyStatus,Child1DaySchoolName,Child1DaySchoolYear,'
            .'Child1Allergies,Child1SpecialNeeds,Child1StudentNumber,Child1PhotographyAllowed';
        $csv = $header."\n"
            ."Ann,One,ann@example.com,1,,,,,E,2,Aunt,2600,Kid,One,Male,8,Citizen,S,Grade 2,,,300,\n"
            ."Bob,Two,bob@example.com,1,,,,,E,2,Aunt,2600,Kid,Two,Male,8,Citizen,S,Grade 2,,,7,\n";

        $this->post('/admin/import-csv', [
            'csv_file' => UploadedFile::fake()->createWithContent('f.csv', $csv),
            'default_registration_year' => 2026,
        ])->assertSessionHasErrors('csv_file');

        $this->assertDatabaseMissing('parents', ['parent1_email' => 'ann@example.com']);
        $this->assertSame(1, Child::query()->count());
    }

    public function test_a_csv_import_fills_blank_numbers_and_advances_the_tracker(): void
    {
        $this->actingAs(User::factory()->create());

        $header = 'Parent1FirstName,Parent1LastName,Parent1Email,Parent1Phone,Parent2FirstName,Parent2LastName,Parent2Email,Parent2Phone,'
            .'EmergencyContactName,EmergencyContactPhone,RelationshipToFamily,Postcode,'
            .'Child1FirstName,Child1LastName,Child1Gender,Child1AgeAtApril,Child1ResidencyStatus,Child1DaySchoolName,Child1DaySchoolYear,'
            .'Child1Allergies,Child1SpecialNeeds,Child1StudentNumber,Child1PhotographyAllowed,'
            .'Child2FirstName,Child2LastName,Child2Gender,Child2AgeAtApril,Child2ResidencyStatus,Child2DaySchoolName,Child2DaySchoolYear,'
            .'Child2Allergies,Child2SpecialNeeds,Child2StudentNumber,Child2PhotographyAllowed';
        $csv = $header."\n"
            ."Ann,One,ann@example.com,1,,,,,E,2,Aunt,2600,Kid,One,Male,8,Citizen,S,Grade 2,,,300,,Sib,One,Female,6,Citizen,S,Kindergarten,,,,\n";

        $this->post('/admin/import-csv', [
            'csv_file' => UploadedFile::fake()->createWithContent('f.csv', $csv),
            'default_registration_year' => 2026,
        ])->assertSessionHas('status');

        $this->assertSame(301, Child::query()->where('first_name', 'Sib')->value('student_number'));
        $this->assertSame(302, app(StudentNumbers::class)->next(), 'imported numbers are never handed out again');
    }
}
