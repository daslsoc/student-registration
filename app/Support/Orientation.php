<?php

namespace App\Support;

/**
 * Orientation day comes from ORIENTATION_DAY in .env, e.g. "6 February 2027".
 * "TBD" (or no value) means the date isn't set yet, and pages say so instead
 * of showing a date.
 */
class Orientation
{
    /** The date to show, or null while it is still to be confirmed. */
    public static function day(): ?string
    {
        $day = trim((string) config('custom.school.orientation_day'));

        return ($day === '' || strcasecmp($day, 'TBD') === 0) ? null : $day;
    }
}
