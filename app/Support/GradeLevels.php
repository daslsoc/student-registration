<?php

namespace App\Support;

/** The day-school grades the forms offer, in order. */
class GradeLevels
{
    public const ALL = [
        'Pre School', 'Kindergarten',
        'Grade 1', 'Grade 2', 'Grade 3', 'Grade 4', 'Grade 5', 'Grade 6',
        'Grade 7', 'Grade 8', 'Grade 9', 'Grade 10', 'Grade 11', 'Grade 12',
    ];

    /**
     * The grade $years later (Grade 2 + 1 = Grade 3), stopping at Grade 12.
     * An unknown grade is returned unchanged.
     */
    public static function advance(?string $grade, int $years): ?string
    {
        $i = array_search($grade, self::ALL, true);

        if ($i === false || $years <= 0) {
            return $grade;
        }

        return self::ALL[min($i + $years, count(self::ALL) - 1)];
    }
}
