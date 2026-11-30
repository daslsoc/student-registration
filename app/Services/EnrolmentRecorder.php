<?php

namespace App\Services;

use App\Models\Enrolment;
use App\Models\ParentModel;
use App\Support\SchoolYear;

/**
 * Writes the current school year's enrolment row for every child in a family
 * that has just become paid. Every path that marks a family completed calls
 * this after the classes are allocated, so the row holds the classes the child
 * was actually given.
 *
 * Idempotent: recording the same child for the same year again updates that row.
 */
class EnrolmentRecorder
{
    public function recordPaid(ParentModel $parent): void
    {
        $schoolYear = SchoolYear::current();
        $paidAt = now();

        // A fresh query rather than $parent->children, which can hold objects
        // loaded before allocation ran.
        foreach ($parent->children()->get() as $child) {
            Enrolment::query()->updateOrCreate(
                ['child_id' => $child->id, 'school_year' => $schoolYear],
                [
                    'day_school_year' => $child->day_school_year,
                    'allocated_dhamma_class' => $child->allocated_dhamma_class,
                    'allocated_sinhala_class' => $child->allocated_sinhala_class,
                    'paid_at' => $paidAt,
                    'estimated' => false,
                ],
            );
        }
    }
}
