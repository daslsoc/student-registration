<?php

namespace App\Services;

use App\Models\ParentModel;
use App\Support\SchoolYear;

/**
 * Writes the parents-and-children CSV: one row per enrolled child, with the
 * family's contact details. Used by the admin download and by the year-end
 * backup, so both always produce the same file.
 */
class FamilyCsvExporter
{
    /** Column order is part of the contract: consumers read by position. Append, don't reorder. */
    public const COLUMNS = [
        'PaymentStatus', 'StudentID', 'Parent1FirstName', 'Parent1LastName', 'Parent1Email', 'Parent1Phone',
        'Parent2FirstName', 'Parent2LastName', 'Parent2Email', 'Parent2Phone',
        'EmergencyContact', 'EmergencyPhone', 'Relationship', 'ChildFirstName',
        'ChildLastName', 'AgeAt30April', 'Residency', 'SchoolName', 'SchoolYear', 'Allergies',
        'SpecialNeeds', 'AllocatedDhammaClass', 'AllocatedSinhalaClass', 'YearsAttended',
    ];

    /**
     * Write the header and one row per child to $handle (any writable stream).
     *
     * @param  resource  $handle
     * @return int the number of child rows written (excluding the header)
     */
    public function write($handle): int
    {
        // escape: '' writes RFC 4180 CSV (PHP 8.4 deprecates the "\\" default).
        fputcsv($handle, self::COLUMNS, escape: '');

        $rows = 0;

        $year = SchoolYear::current();
        $parents = ParentModel::with(['children' => fn ($q) => $q->withCount('enrolments')
            ->withExists(['enrolments as enrolled_this_year' => fn ($e) => $e->where('school_year', $year)])])->get();

        foreach ($parents as $parent) {
            foreach ($parent->children as $child) {
                $row = [
                    // Same per-child truth as Child::scopePaid(): family paid AND child enrolled this year.
                    $parent->registration_status !== ParentModel::STATUS_COMPLETED ? 'Pending'
                        : ($child->enrolled_this_year ? 'Paid' : 'NotPaid'),
                    $child->student_number,
                    $parent->parent1_first_name,
                    $parent->parent1_last_name,
                    $parent->parent1_email,
                    $parent->parent1_phone,
                    $parent->parent2_first_name,
                    $parent->parent2_last_name,
                    $parent->parent2_email,
                    $parent->parent2_phone,
                    $parent->emergency_contact_name,
                    $parent->emergency_contact_phone,
                    $parent->relationship_to_family,
                    $child->first_name,
                    $child->last_name,
                    $child->ageAtApril(), // projected to the current school year
                    $child->residency_status,
                    $child->day_school_name,
                    $child->day_school_year,
                    $child->allergies,
                    $child->special_needs,
                    $child->allocated_dhamma_class,
                    $child->allocated_sinhala_class,
                    $child->yearsAttended(),
                ];

                fputcsv($handle, $row, escape: '');
                $rows++;
            }
        }

        return $rows;
    }
}
