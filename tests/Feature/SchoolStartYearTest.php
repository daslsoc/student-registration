<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\Enrolment;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Services\YearEndBackup;
use App\Support\SchoolYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class SchoolStartYearTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        // Keep the backups out of the real storage/ folder: point storage_path()
        // at a throwaway directory for the whole test.
        $this->storage = sys_get_temp_dir().'/school-start-year-'.uniqid();
        File::makeDirectory($this->storage, 0755, true);
        $this->app->useStoragePath($this->storage);

        SchoolYear::set(2026);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    /**
     * Seed a paid family (with a trashed child), a pending family, and the
     * enrolment history a real backfill would have written for 2026.
     */
    private function seedDatabase(): array
    {
        $paid = ParentModel::factory()->create([
            'registration_status' => ParentModel::STATUS_COMPLETED,
            'payment_token' => 'paytoken',
            'update_token' => 'updatetoken',
            'token_expires_at' => now()->addHour(),
        ]);
        $child = Child::factory()->create([
            'parent_id' => $paid->id,
            'allocated_dhamma_class' => 'Class B',
            'allocated_sinhala_class' => 'Class B',
        ]);
        $trashed = Child::factory()->create([
            'parent_id' => $paid->id,
            'allocated_dhamma_class' => 'Class C',
            'allocated_sinhala_class' => 'Class C',
        ]);
        $trashed->delete();

        Payment::create([
            'parent_id' => $paid->id,
            'amount_paid' => 100,
            'paid_date' => now(),
            'method' => 'online',
        ]);
        Enrolment::query()->create([
            'child_id' => $child->id,
            'school_year' => 2026,
            'allocated_dhamma_class' => 'Class B',
            'allocated_sinhala_class' => 'Class B',
            'paid_at' => now(),
            'estimated' => false,
        ]);

        $pending = ParentModel::factory()->create(['registration_status' => ParentModel::STATUS_PENDING]);

        return compact('paid', 'child', 'trashed', 'pending');
    }

    /** A backup double that writes two small files, like the real one would. */
    private function fakeBackupSucceeds(int $times = 1): void
    {
        $this->mock(YearEndBackup::class, function (MockInterface $mock) use ($times) {
            $mock->shouldReceive('run')
                ->times($times)
                ->andReturnUsing(function (string $directory, string $stamp) {
                    $sql = $directory.'/test-'.$stamp.'.sql';
                    $csv = $directory.'/families-'.$stamp.'.csv';
                    file_put_contents($sql, "-- fake dump\n");
                    file_put_contents($csv, "PaymentStatus,StudentID\n");

                    return ['sql' => $sql, 'csv' => $csv];
                });
        });
    }

    private function fakeBackupNeverRuns(): void
    {
        $this->mock(YearEndBackup::class, fn (MockInterface $mock) => $mock->shouldNotReceive('run'));
    }

    public function test_refuses_a_year_that_is_not_the_next_one(): void
    {
        $this->seedDatabase();
        $this->fakeBackupNeverRuns();

        $this->artisan('school:start-year', ['year' => 2028, '--force' => true])
            ->expectsOutputToContain('Refusing to start 2028')
            ->assertExitCode(1);

        $this->assertSame(2026, SchoolYear::current());
    }

    public function test_refuses_to_start_when_there_is_no_current_year_history(): void
    {
        $this->seedDatabase();
        Enrolment::query()->delete();
        $this->fakeBackupNeverRuns();

        $this->artisan('school:start-year', ['year' => 2027, '--force' => true])
            ->expectsOutputToContain('enrolments:backfill')
            ->assertExitCode(1);
    }

    public function test_a_dry_run_changes_nothing_and_takes_no_backup(): void
    {
        $data = $this->seedDatabase();
        $this->fakeBackupNeverRuns();

        $this->artisan('school:start-year', ['year' => 2027, '--dry-run' => true])
            ->expectsOutputToContain('Dry run: no backup was taken')
            ->assertSuccessful();

        $this->assertSame(2026, SchoolYear::current());
        $this->assertSame(ParentModel::STATUS_COMPLETED, $data['paid']->fresh()->registration_status);
        $this->assertSame('paytoken', $data['paid']->fresh()->payment_token);
        $this->assertSame('Class B', $data['child']->fresh()->allocated_dhamma_class);
        $this->assertFalse(File::isDirectory($this->storage.'/app/year-end/2026'));
    }

    public function test_a_real_run_resets_families_and_classes_and_sets_the_year(): void
    {
        $data = $this->seedDatabase();
        $this->fakeBackupSucceeds();

        $this->artisan('school:start-year', ['year' => 2027, '--force' => true])
            ->assertSuccessful();

        $paid = $data['paid']->fresh();
        $this->assertSame(ParentModel::STATUS_PENDING, $paid->registration_status);
        $this->assertNull($paid->payment_token);
        $this->assertNull($paid->update_token);
        $this->assertNull($paid->token_expires_at);

        $child = $data['child']->fresh();
        $this->assertNull($child->allocated_dhamma_class);
        $this->assertNull($child->allocated_sinhala_class);
        $this->assertTrue($child->updated_at->greaterThan(now()->subMinute()));

        // Trashed children are not touched.
        $this->assertSame('Class C', Child::withTrashed()->find($data['trashed']->id)->allocated_dhamma_class);

        $this->assertSame(2027, SchoolYear::current());
    }

    public function test_a_real_run_keeps_the_enrolment_history_and_payments(): void
    {
        $data = $this->seedDatabase();
        $this->fakeBackupSucceeds();

        $this->artisan('school:start-year', ['year' => 2027, '--force' => true])->assertSuccessful();

        $this->assertDatabaseHas('enrolments', [
            'child_id' => $data['child']->id,
            'school_year' => 2026,
            'allocated_dhamma_class' => 'Class B',
            'estimated' => false,
        ]);
        $this->assertDatabaseCount('enrolments', 1);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_a_real_run_writes_the_backup_files_before_changing_anything(): void
    {
        $this->seedDatabase();
        $this->fakeBackupSucceeds();

        $this->artisan('school:start-year', ['year' => 2027, '--force' => true])
            ->expectsOutputToContain('Backup written')
            ->assertSuccessful();

        $directory = $this->storage.'/app/year-end/2026';
        $this->assertTrue(File::isDirectory($directory));
        $this->assertCount(2, File::files($directory));
    }

    public function test_declining_the_confirmation_changes_nothing_and_takes_no_backup(): void
    {
        $data = $this->seedDatabase();
        $this->fakeBackupNeverRuns();

        $this->artisan('school:start-year', ['year' => 2027])
            ->expectsConfirmation('Reset 2 families to pending, clear 1 class allocations, and start 2027?', 'no')
            ->expectsOutputToContain('Aborted')
            ->assertExitCode(1);

        $this->assertSame(2026, SchoolYear::current());
        $this->assertSame(ParentModel::STATUS_COMPLETED, $data['paid']->fresh()->registration_status);
    }

    public function test_a_failing_backup_aborts_and_changes_nothing(): void
    {
        $data = $this->seedDatabase();
        $this->mock(YearEndBackup::class, function (MockInterface $mock) {
            $mock->shouldReceive('run')->once()->andThrow(new RuntimeException('mysqldump failed: disk full'));
        });

        $this->artisan('school:start-year', ['year' => 2027, '--force' => true])
            ->expectsOutputToContain('Backup failed, so nothing was changed')
            ->assertExitCode(1);

        $this->assertSame(2026, SchoolYear::current());
        $this->assertSame(ParentModel::STATUS_COMPLETED, $data['paid']->fresh()->registration_status);
        $this->assertSame('paytoken', $data['paid']->fresh()->payment_token);
        $this->assertSame('Class B', $data['child']->fresh()->allocated_dhamma_class);
        $this->assertDatabaseCount('enrolments', 1);
    }

    public function test_a_missing_mysqldump_aborts_the_real_backup_and_leaves_no_files(): void
    {
        // No fake here: the real service runs, and the binary does not exist.
        $data = $this->seedDatabase();
        config(['custom.mysqldump_path' => '/nonexistent/mysqldump-for-tests']);

        $this->artisan('school:start-year', ['year' => 2027, '--force' => true])
            ->assertExitCode(1);

        $this->assertSame(2026, SchoolYear::current());
        $this->assertSame(ParentModel::STATUS_COMPLETED, $data['paid']->fresh()->registration_status);
        $directory = $this->storage.'/app/year-end/2026';
        $this->assertTrue(File::isDirectory($directory));
        $this->assertCount(0, File::files($directory));
    }
}
