<?php

use App\Support\ChildAge;
use App\Support\SchoolYear;
use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Keep the child's age on 30 April of the school year instead of their date
     * of birth (decided 2026-11-30, docs/2027-enrolment-proposal.md): it is all
     * the school needs, and it cuts the personal data held.
     *
     * Every child with a date of birth gets its age on 30 April of the current
     * school year, then the date of birth is DROPPED. This cannot be undone
     * from the app: the year-end SQL dump (storage/app/year-end/) and Backrest
     * hold the last copy.
     */
    public function up(): void
    {
        // MySQL can't roll DDL back, so a run that failed half-way leaves the
        // new columns behind: add them only if missing, so a re-run works.
        if (! Schema::hasColumn('children', 'age_at_april')) {
            Schema::table('children', function (Blueprint $table) {
                $table->unsignedTinyInteger('age_at_april')->nullable()->after('gender');
                $table->unsignedSmallInteger('age_reference_year')->nullable()->after('age_at_april');
            });
        }

        $year = SchoolYear::current();

        DB::table('children')->whereNotNull('date_of_birth')->orderBy('id')
            ->each(function ($child) use ($year) {
                DB::table('children')->where('id', $child->id)->update([
                    'age_at_april' => self::plausibleAge($child->date_of_birth, $year),
                    'age_reference_year' => $year,
                    // Leave updated_at alone: the feeds must not see every child as changed.
                ]);
            });

        Schema::table('children', function (Blueprint $table) {
            $table->dropColumn('date_of_birth');
        });
    }

    /** The column comes back empty: the dates themselves are gone. */
    public function down(): void
    {
        Schema::table('children', function (Blueprint $table) {
            $table->date('date_of_birth')->nullable()->after('gender');
        });

        Schema::table('children', function (Blueprint $table) {
            $table->dropColumn(['age_at_april', 'age_reference_year']);
        });
    }

    /**
     * The age on 30 April, or null when the date of birth on file is a
     * placeholder (0000-00-00, a future date) or gives an age no student has:
     * an admin fills those in, rather than the migration storing nonsense.
     */
    private static function plausibleAge(mixed $dateOfBirth, int $year): ?int
    {
        if (! is_string($dateOfBirth) || str_starts_with($dateOfBirth, '0000')) {
            return null;
        }

        try {
            $age = ChildAge::onApril30(Carbon::parse($dateOfBirth), $year);
        } catch (Throwable) {
            return null;
        }

        return $age >= 0 && $age <= 25 ? $age : null;
    }
};
