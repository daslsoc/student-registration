<?php

namespace App\Console\Commands;

use App\Models\Child;
use App\Models\Enrolment;
use App\Models\ParentModel;
use App\Support\SchoolYear;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Builds the enrolment history for children who enrolled before the app kept
 * one. Run once, before the first school:start-year.
 *
 * For every child (trashed ones included):
 *  - a CURRENT-year row (actual) when the family is paid now, carrying the
 *    child's current classes and the latest payment time;
 *  - an ACTUAL row for each earlier calendar year in which the family has a
 *    payment, from the child's first registration year onwards;
 *  - an ESTIMATED row for every other year from first registration up to last
 *    year, on the school's decision that families paid every year once they
 *    had registered. Estimated rows carry no classes.
 *
 * Idempotent. Existing actual rows are never changed. An estimated row is
 * upgraded to actual only when a real payment exists for that year. Running it
 * again creates nothing new.
 */
class BackfillEnrolments extends Command
{
    protected $signature = 'enrolments:backfill {--dry-run : Show what would be written, then roll it back}';

    protected $description = 'Back-fill the enrolment history (years attended) from payments and first-registration years.';

    /** @var array<int, array{actual: int, estimated: int, upgraded: int}> keyed by school year */
    private array $tally = [];

    private int $children = 0;

    private int $withoutFirstYear = 0;

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $current = SchoolYear::current();

        if ($dryRun) {
            // Same code path as a real run, inside a transaction that is always
            // rolled back, so the summary is exact and nothing persists.
            DB::beginTransaction();
            try {
                $this->backfill($current);
            } finally {
                DB::rollBack();
            }
        } else {
            DB::transaction(fn () => $this->backfill($current));
        }

        $this->printSummary($current, $dryRun);

        return self::SUCCESS;
    }

    private function backfill(int $current): void
    {
        $this->tally = [];
        $this->children = 0;
        $this->withoutFirstYear = 0;

        Child::withTrashed()
            ->with('parent.payments')
            ->orderBy('id')
            ->get()
            ->each(fn (Child $child) => $this->backfillChild($child, $current));
    }

    private function backfillChild(Child $child, int $current): void
    {
        $this->children++;

        $parent = $child->parent;
        $payments = $parent->payments;
        $firstYear = $child->year_of_first_registration;

        if ($firstYear === null) {
            $this->withoutFirstYear++;
        }

        // Current school year: only when the family is paid now.
        if ($parent->registration_status === ParentModel::STATUS_COMPLETED) {
            $this->upsert($child, $current, actual: true, attributes: [
                'day_school_year' => $child->day_school_year,
                'allocated_dhamma_class' => $child->allocated_dhamma_class,
                'allocated_sinhala_class' => $child->allocated_sinhala_class,
                'paid_at' => $payments->max('created_at'),
            ]);
        }

        // Earlier years with a real payment on record.
        $paidYears = $payments
            ->filter(fn ($payment) => $payment->created_at !== null)
            ->groupBy(fn ($payment) => $payment->created_at->year);

        foreach ($paidYears as $year => $yearPayments) {
            if ($year >= $current) {
                continue;
            }
            if ($firstYear !== null && $year < $firstYear) {
                continue;
            }

            $this->upsert($child, (int) $year, actual: true, attributes: [
                'paid_at' => $yearPayments->max('created_at'),
            ]);
        }

        // Estimated years: first registration up to last year, where nothing
        // is recorded yet. The school decided to assume payment for these.
        if ($firstYear !== null) {
            for ($year = $firstYear; $year < $current; $year++) {
                $this->upsert($child, $year, actual: false, attributes: []);
            }
        }
    }

    /**
     * Create the row for this child and year if it is missing, or upgrade an
     * existing estimated row when an actual one is due. Never changes an actual row.
     */
    private function upsert(Child $child, int $year, bool $actual, array $attributes): void
    {
        $this->tally[$year] ??= ['actual' => 0, 'estimated' => 0, 'upgraded' => 0];

        $existing = Enrolment::query()
            ->where('child_id', $child->id)
            ->where('school_year', $year)
            ->first();

        if ($existing === null) {
            Enrolment::query()->create(array_merge($attributes, [
                'child_id' => $child->id,
                'school_year' => $year,
                'estimated' => ! $actual,
            ]));

            $this->tally[$year][$actual ? 'actual' : 'estimated']++;

            return;
        }

        if ($existing->estimated && $actual) {
            $existing->update(array_merge($attributes, ['estimated' => false]));
            $this->tally[$year]['upgraded']++;
        }
    }

    private function printSummary(int $current, bool $dryRun): void
    {
        if ($dryRun) {
            $this->comment('Dry run: nothing was written. Every row below was rolled back.');
        }

        $this->info("Children processed: {$this->children}");

        if ($this->withoutFirstYear > 0) {
            $this->warn("{$this->withoutFirstYear} child(ren) have no year of first registration, so no estimated years were added for them.");
        }

        $rows = [];
        ksort($this->tally);

        foreach ($this->tally as $year => $counts) {
            $rows[] = [
                $year === $current ? "{$year} (current)" : (string) $year,
                $counts['actual'],
                $counts['estimated'],
                $counts['upgraded'],
            ];
        }

        if ($rows === []) {
            $this->line('No rows to create.');

            return;
        }

        $this->table(['School year', 'Actual created', 'Estimated created', 'Estimated upgraded to actual'], $rows);
    }
}
