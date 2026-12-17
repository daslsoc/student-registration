<?php

namespace App\Support;

use App\Models\Setting;

/**
 * The school year the app is running: the year that registrations, the
 * "paid for" check and the class allocations refer to.
 *
 * Resolution, first match wins:
 *  1. the `school_year` row in the settings table (written by school:start-year),
 *  2. SCHOOL_YEAR in .env (config custom.school.year),
 *  3. the calendar year.
 *
 * Nothing is cached: it is one indexed lookup, and it must change as soon as a
 * roll-over commits.
 */
class SchoolYear
{
    public const SETTING_KEY = 'school_year';

    public static function current(): int
    {
        $stored = Setting::query()->where('key', self::SETTING_KEY)->value('value');

        if ($stored !== null && $stored !== '') {
            return (int) $stored;
        }

        $configured = config('custom.school.year');

        if ($configured !== null && $configured !== '') {
            return (int) $configured;
        }

        return now()->year;
    }

    public static function set(int $year): void
    {
        Setting::query()->updateOrCreate(
            ['key' => self::SETTING_KEY],
            ['value' => (string) $year],
        );
    }
}
