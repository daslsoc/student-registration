<?php

namespace App\Services;

use App\Models\Child;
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
     * @param  bool  $includeMedical  false blanks Allergies and SpecialNeeds (columns stay, for position-based readers)
     * @return int the number of child rows written (excluding the header)
     */
    public function write($handle, bool $includeMedical = true): int
    {
        // escape: '' writes RFC 4180 CSV (PHP 8.4 deprecates the "\\" default).
        fputcsv($handle, self::COLUMNS, escape: '');

        $rows = 0;

        $year = SchoolYear::current();
        $enrolledThisYear = fn ($enrolments) => $enrolments->where('school_year', $year);
        $children = fn ($query) => $query
            ->withCount('enrolments')
            ->withExists(['enrolments as enrolled_this_year' => $enrolledThisYear]);

        $parents = ParentModel::with(['children' => $children])->get();

        foreach ($parents as $parent) {
            foreach ($parent->children as $child) {
                $row = [
                    $this->paymentStatus($parent, $child),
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
                    $includeMedical ? $child->allergies : '',
                    $includeMedical ? $child->special_needs : '',
                    $child->allocated_dhamma_class,
                    $child->allocated_sinhala_class,
                    $child->yearsAttended(),
                ];

                fputcsv($handle, array_map($this->safeCell(...), $row), escape: '');
                $rows++;
            }
        }

        return $rows;
    }

    /**
     * Neutralise spreadsheet formulas: a cell that starts with = @ tab or CR,
     * or with + or - (unless it is just a number or phone number such as
     * "+61 400 000 000"), gets a leading single quote.
     */
    public static function safeCell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        $first = $value[0];

        if (in_array($first, ['=', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        if (($first === '+' || $first === '-') && ! preg_match('/^[+-][\d\s().]+$/', $value)) {
            return "'".$value;
        }

        return $value;
    }

    /**
     * Paid, NotPaid or Pending for one child: the same per-child rule as
     * Child::scopePaid(). A child is paid for only when the family has paid
     * this year AND the child is enrolled this year; a child added after the
     * family paid stays NotPaid until the difference is paid.
     */
    private function paymentStatus(ParentModel $parent, Child $child): string
    {
        if ($parent->registration_status !== ParentModel::STATUS_COMPLETED) {
            return 'Pending';
        }

        return $child->enrolled_this_year ? 'Paid' : 'NotPaid';
    }
}
