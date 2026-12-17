<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\StudentNumberTracker;
use App\Services\StudentNumbers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
