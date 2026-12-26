<?php

namespace App\Services;

use App\Models\Child;
use App\Models\Enrolment;
use App\Models\ParentModel;
use App\Support\SchoolYear;
use Illuminate\Database\Eloquent\Collection;

/**
 * Enrols a family's children for the current school year once the fee is
 * settled. The current-year enrolment row is what makes a child "paid" (see
 * Child::scopePaid), so only this class, called after a payment, a $0 top-up
 * or an admin mark-paid, may create one. A child added any other way (the
 * update form before paying the difference, or straight into the database)
 * stays off the roster.
 */
class EnrolmentRecorder
{
    public function __construct(private ClassAllocator $allocator) {}

    /** Children of the family with no enrolment for the current school year. */
    public function unenrolledChildren(ParentModel $parent): Collection
    {
        return $parent->children()
            ->whereDoesntHave('enrolments', fn ($q) => $q->where('school_year', SchoolYear::current()))
            ->get();
    }

    /**
     * Allocate each not-yet-enrolled child a class from their day-school year
     * and write their enrolment row. Children already enrolled this year keep
     * their (possibly admin-overridden) classes. Returns the children enrolled.
     *
     * Idempotent: running it again enrols nobody new.
     */
    public function enrolUnpaidChildren(ParentModel $parent): Collection
    {
        $schoolYear = SchoolYear::current();
        $children = $this->unenrolledChildren($parent);

        foreach ($children as $child) {
            $this->allocate($child);

            Enrolment::query()->updateOrCreate(
                ['child_id' => $child->id, 'school_year' => $schoolYear],
                [
                    'day_school_year' => $child->day_school_year,
                    'allocated_dhamma_class' => $child->allocated_dhamma_class,
                    'allocated_sinhala_class' => $child->allocated_sinhala_class,
                    'paid_at' => now(),
                    'estimated' => false,
                ],
            );
        }

        return $children;
    }

    /**
     * Remove the family's current-year enrolments (an admin revert). Past years
     * are history and stay.
     */
    public function unenrol(ParentModel $parent): void
    {
        Enrolment::query()
            ->where('school_year', SchoolYear::current())
            ->whereIn('child_id', $parent->children()->select('id'))
            ->delete();
    }

    /**
     * Allocation bumps children.updated_at, which the attendance feed uses as
     * its "what changed" clock. The child is touched even when the class is
     * unchanged or the grade maps to no class, so the feed always sees them
     * become paid.
     */
    private function allocate(Child $child): void
    {
        $class = $this->allocator->classForGrade($child->day_school_year);

        if ($class !== null) {
            $child->fill([
                'allocated_dhamma_class' => $class,
                'allocated_sinhala_class' => $class,
            ]);
        }

        $child->touch(); // saves the fill above with a fresh updated_at
    }
}
