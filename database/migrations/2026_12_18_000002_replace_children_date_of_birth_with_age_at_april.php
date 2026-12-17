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
        Schema::table('children', function (Blueprint $table) {
            $table->unsignedTinyInteger('age_at_april')->nullable()->after('gender');
            $table->unsignedSmallInteger('age_reference_year')->nullable()->after('age_at_april');
        });

        $year = SchoolYear::current();

        DB::table('children')->whereNotNull('date_of_birth')->orderBy('id')
            ->each(function ($child) use ($year) {
                DB::table('children')->where('id', $child->id)->update([
                    'age_at_april' => ChildAge::onApril30(Carbon::parse($child->date_of_birth), $year),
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
};
