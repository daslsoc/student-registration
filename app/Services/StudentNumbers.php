<?php

namespace App\Services;

use App\Models\Child;
use App\Models\StudentNumberTracker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Hands out student numbers. Numbers are unique (a DB index enforces it) and
 * are given out under a row lock, so many families re-enrolling at once on
 * opening night can't be handed the same number.
 *
 * The counter lives in student_number_trackers row 1. It never falls behind
 * the highest number already in use, so numbers that arrived some other way
 * (CSV import, a manual entry) are never handed out again.
 */
class StudentNumbers
{
    private const TRACKER_ID = 1;

    public function next(): int
    {
        return DB::transaction(function () {
            $tracker = $this->lockedTracker();
            $next = max($tracker->current_number, $this->highestInUse()) + 1;
            $tracker->update(['current_number' => $next]);

            Log::info('Assigned student number', ['student_number' => $next]);

            return $next;
        });
    }

    /** Move the counter up to the highest number in use, e.g. after a CSV import. */
    public function catchUp(): void
    {
        DB::transaction(function () {
            $tracker = $this->lockedTracker();
            $highest = $this->highestInUse();

            if ($highest > $tracker->current_number) {
                $tracker->update(['current_number' => $highest]);
            }
        });
    }

    private function lockedTracker(): StudentNumberTracker
    {
        // forceCreate with an explicit id: a plain firstOrCreate(['id' => 1])
        // drops the non-fillable id and gets whatever auto-increment is next.
        return StudentNumberTracker::query()->lockForUpdate()->find(self::TRACKER_ID)
            ?? StudentNumberTracker::query()->forceCreate([
                'id' => self::TRACKER_ID,
                'current_number' => $this->highestInUse(),
            ]);
    }

    private function highestInUse(): int
    {
        // Removed (soft-deleted) children keep their number.
        return (int) Child::withTrashed()->max('student_number');
    }
}
