<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * Children are placed by their age on 30 April of the school year. The app
 * stores that age and the year it refers to, not a date of birth.
 */
class ChildAge
{
    public const REFERENCE_MONTH = 4;

    public const REFERENCE_DAY = 30;

    /** Age on 30 April of $schoolYear for someone born on $dateOfBirth. */
    public static function onApril30(CarbonInterface $dateOfBirth, int $schoolYear): int
    {
        return (int) $dateOfBirth->copy()->startOfDay()
            ->diffInYears(self::referenceDate($schoolYear), absolute: false);
    }

    /** "30 April 2027" */
    public static function referenceLabel(int $schoolYear): string
    {
        return self::REFERENCE_DAY.' April '.$schoolYear;
    }

    public static function minimum(): int
    {
        $configured = config('custom.school.minimum_child_age');

        return ($configured === null || $configured === '') ? 4 : (int) $configured;
    }

    private static function referenceDate(int $schoolYear): CarbonInterface
    {
        return now()->setDate($schoolYear, self::REFERENCE_MONTH, self::REFERENCE_DAY)->startOfDay();
    }
}
