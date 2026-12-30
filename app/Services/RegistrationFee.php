<?php

namespace App\Services;

use App\Models\ParentModel;
use App\Models\PaymentOverride;
use App\Support\SchoolYear;

/**
 * The registration fee, and what a family still owes for the current school year.
 *
 * The fee is per family: the single-child price for one child, the family price
 * for two or more (a third child and beyond adds nothing). A family that has
 * already paid this year and adds a child owes only the difference, which is
 * $0 when they already paid the family price. A waived family owes nothing.
 */
class RegistrationFee
{
    public function priceFor(int $childCount): float
    {
        return (float) ($childCount > 1
            ? config('custom.pricing.multiple_children')
            : config('custom.pricing.single_child'));
    }

    /** Total recorded against the current school year. */
    public function paidThisYear(ParentModel $parent): float
    {
        return (float) $parent->payments()
            ->where('school_year', SchoolYear::current())
            ->sum('amount_paid');
    }

    public function waivedThisYear(ParentModel $parent): bool
    {
        return $parent->payments()
            ->where('school_year', SchoolYear::current())
            ->where('method', PaymentOverride::METHOD_WAIVED)
            ->exists();
    }

    /**
     * What the family must pay now for its current children: the full fee if
     * it has not paid this year, otherwise the fee for the larger family less
     * what it already paid, never below zero.
     */
    public function dueFor(ParentModel $parent): float
    {
        if ($this->waivedThisYear($parent)) {
            return 0.0;
        }

        $price = $this->priceFor($parent->children()->count());

        return max(0.0, round($price - $this->paidThisYear($parent), 2));
    }
}
