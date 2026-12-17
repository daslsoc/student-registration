<?php

namespace App\Console\Commands;

use App\Models\Child;
use App\Models\Enrolment;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Services\YearEndBackup;
use App\Support\SchoolYear;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Rolls the registration over to a new school year. This replaces the raw SQL
 * reset in docs/operations.md, which skipped the backup and did not bump
 * updated_at, so the integration feeds never reported last year's families as
 * removed.
 *
 * Order: validate, show the plan, back up (abort on any failure), then in one
 * transaction reset the families and clear last year's classes, and set the
 * year. The enrolment history and payments are never touched.
 */
class SchoolStartYear extends Command
{
    protected $signature = 'school:start-year
        {year : The school year to start. It must be the year after the current one}
        {--dry-run : Print the plan and counts. Makes no backup and no change}
        {--force : Skip the confirmation prompt}';

    protected $description = 'Start a new school year: back up, reset family registrations and clear last year\'s classes.';

    public function handle(YearEndBackup $backup): int
    {
        $year = (int) $this->argument('year');
        $current = SchoolYear::current();

        if ($year !== $current + 1) {
            $this->error("Refusing to start {$year}: the current school year is {$current}, so the next one is ".($current + 1).'.');

            return self::FAILURE;
        }

        if (! Enrolment::query()->where('school_year', $current)->exists()) {
            $this->error("Refusing to start {$year}: there are no enrolment rows for {$current}.");
            $this->line('Run `php artisan enrolments:backfill` first, so the history is in place before the reset.');

            return self::FAILURE;
        }

        $plan = $this->plan();
        $this->showPlan($current, $year, $plan);

        if ($this->option('dry-run')) {
            $this->comment('Dry run: no backup was taken and nothing was changed.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm("Reset {$plan['families']} families to pending, clear {$plan['allocations']} class allocations, and start {$year}?", false)) {
            $this->warn('Aborted. Nothing was backed up or changed.');

            return self::FAILURE;
        }

        $directory = storage_path("app/year-end/{$current}");

        try {
            File::ensureDirectoryExists($directory, 0700);
            chmod($directory, 0700);

            $files = $backup->run($directory, now()->format('Ymd-His'));
        } catch (Throwable $e) {
            $this->error('Backup failed, so nothing was changed: '.$e->getMessage());

            return self::FAILURE;
        }

        foreach ($files as $label => $path) {
            if (! is_file($path) || filesize($path) === 0) {
                $this->error(strtoupper($label)." backup is missing or empty ({$path}), so nothing was changed.");

                return self::FAILURE;
            }
        }

        $this->info('Backup written:');
        foreach ($files as $label => $path) {
            $this->line(sprintf('  %-4s %s (%s bytes)', strtoupper($label), $path, number_format(filesize($path))));
        }
        $this->line(sprintf(
            '  Rows: %d parents, %d children (including removed), %d enrolment rows.',
            ParentModel::query()->count(),
            Child::withTrashed()->count(),
            Enrolment::query()->count(),
        ));

        DB::transaction(function () use ($year) {
            // Every family back to pending with no tokens. updated_at is set
            // explicitly so the integration feeds see the change as a removal.
            ParentModel::query()->update([
                'registration_status' => ParentModel::STATUS_PENDING,
                'payment_token' => null,
                'update_token' => null,
                'token_expires_at' => null,
                'updated_at' => now(),
            ]);

            // Not trashed children only (SoftDeletes scopes the query).
            Child::query()->update([
                'allocated_dhamma_class' => null,
                'allocated_sinhala_class' => null,
                'updated_at' => now(),
            ]);

            SchoolYear::set($year);
        });

        $this->info("School year is now {$year}. Families are pending and last year's classes are cleared.");
        $this->line('Enrolment history and payments were not changed.');
        $this->warn('Reminder: tea-roster and student-attendance pick up this reset at their next sync.');

        return self::SUCCESS;
    }

    /**
     * What the roll-over will touch, counted before anything is written.
     *
     * @return array{families: int, paid_families: int, allocations: int, enrolments: int, payments: int}
     */
    private function plan(): array
    {
        return [
            'families' => ParentModel::query()->count(),
            'paid_families' => ParentModel::query()->where('registration_status', ParentModel::STATUS_COMPLETED)->count(),
            'allocations' => Child::query()
                ->where(fn ($q) => $q->whereNotNull('allocated_dhamma_class')->orWhereNotNull('allocated_sinhala_class'))
                ->count(),
            'enrolments' => Enrolment::query()->count(),
            'payments' => Payment::query()->count(),
        ];
    }

    /** @param array{families: int, paid_families: int, allocations: int, enrolments: int, payments: int} $plan */
    private function showPlan(int $current, int $year, array $plan): void
    {
        $this->info("Start school year {$year} (currently {$current}).");
        $this->table(['Change', 'Count'], [
            ['Families set to pending, tokens cleared (currently paid: '.$plan['paid_families'].')', $plan['families']],
            ['Children whose class allocations are cleared', $plan['allocations']],
            ['Children whose updated_at is bumped (not removed)', Child::query()->count()],
            ['Enrolment rows kept untouched', $plan['enrolments']],
            ['Payments kept untouched', $plan['payments']],
        ]);
    }
}
