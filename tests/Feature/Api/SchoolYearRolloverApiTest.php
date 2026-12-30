<?php

namespace Tests\Feature\Api;

use App\Models\Child;
use App\Models\Enrolment;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Services\YearEndBackup;
use App\Support\SchoolYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The proof that a roll-over reaches the consumers: after school:start-year,
 * every family that was paid is reported in `removed` by both feeds, when the
 * consumer asks with a `since` from before the reset. The old manual SQL didn't
 * bump updated_at, so this never happened.
 */
class SchoolYearRolloverApiTest extends TestCase
{
    use RefreshDatabase;

    private string $token = 'test-rollover-token';

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        config(['integration.api_tokens' => [
            'attendance' => $this->token,
            'tea-roster' => $this->token.'-tea-roster',
        ]]);

        $this->storage = sys_get_temp_dir().'/rollover-api-'.uniqid();
        File::makeDirectory($this->storage, 0755, true);
        $this->app->useStoragePath($this->storage);

        SchoolYear::set(2026);
    }

    /** The mysqldump step is faked: the test box has no MySQL client. */
    private function fakeBackup(): void
    {
        $this->mock(YearEndBackup::class, function (MockInterface $mock) {
            $mock->shouldReceive('run')->once()->andReturnUsing(function (string $directory, string $stamp) {
                $sql = $directory.'/test-'.$stamp.'.sql';
                $csv = $directory.'/families-'.$stamp.'.csv';
                file_put_contents($sql, "-- fake dump\n");
                file_put_contents($csv, "PaymentStatus\n");

                return ['sql' => $sql, 'csv' => $csv];
            });
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.$this->token];
    }

    /** A paid family from before the reset: its records were touched an hour ago. */
    private function paidFamily(int $studentNumber): ParentModel
    {
        $parent = ParentModel::factory()->create(['registration_status' => ParentModel::STATUS_COMPLETED]);
        $child = Child::factory()->create([
            'parent_id' => $parent->id,
            'student_number' => $studentNumber,
            'allocated_dhamma_class' => 'Class C',
            'allocated_sinhala_class' => 'Class C',
        ]);
        Payment::create(['parent_id' => $parent->id, 'amount_paid' => 100, 'paid_date' => now(), 'method' => 'online']);
        Enrolment::query()->create(['child_id' => $child->id, 'school_year' => 2026, 'estimated' => false]);

        ParentModel::query()->whereKey($parent->id)->update(['updated_at' => now()->subHour()]);
        Child::query()->whereKey($child->id)->update(['updated_at' => now()->subHour()]);

        return $parent;
    }

    public function test_after_the_roll_over_every_formerly_paid_family_is_in_removed_on_the_parents_feed(): void
    {
        $first = $this->paidFamily(4001);
        $second = $this->paidFamily(4002);
        $this->fakeBackup();

        // The consumer last synced before the reset.
        $since = now()->subMinutes(30)->toDateTimeString();

        $this->artisan('school:start-year', ['year' => 2027, '--force' => true])->assertSuccessful();

        $response = $this->getJson('/api/integration/parents?since='.urlencode($since), ['Authorization' => 'Bearer '.$this->token.'-tea-roster'])
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            [(string) $first->id, (string) $second->id],
            $response->json('removed'),
        );
        $this->assertSame([], $response->json('parents'));
        $response->assertJsonPath('school_year', 2027);
    }

    public function test_after_the_roll_over_every_formerly_paid_child_is_in_removed_on_the_changes_feed(): void
    {
        $this->paidFamily(4001);
        $this->paidFamily(4002);
        $this->fakeBackup();

        $since = now()->subMinutes(30)->toDateTimeString();

        $this->artisan('school:start-year', ['year' => 2027, '--force' => true])->assertSuccessful();

        $response = $this->getJson('/api/integration/changes?since='.urlencode($since), $this->auth())
            ->assertOk();

        $this->assertEqualsCanonicalizing(['4001', '4002'], $response->json('removed'));
        $this->assertSame([], $response->json('students'));
        $response->assertJsonPath('school_year', 2027);
    }

    public function test_the_feeds_report_the_school_year_before_a_roll_over(): void
    {
        $this->getJson('/api/integration/changes', $this->auth())->assertJsonPath('school_year', 2026);
        $this->getJson('/api/integration/parents', ['Authorization' => 'Bearer '.$this->token.'-tea-roster'])->assertJsonPath('school_year', 2026);
    }
}
