<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tea-roster availability given while enrolling (2027 proposal, step 2 of
     * the re-enrol wizard). Kept here, not pushed: tea-roster reads it for paid
     * families through GET /api/integration/parents.
     *
     * parents.roster_note / roster_note_year: "none of these dates work" and
     * why, for the tea-roster admin to follow up.
     *
     * children.grade_confirmed_year: the school year the child's day-school
     * grade was last entered or confirmed for, so the form can move it up one
     * grade a year exactly once.
     */
    public function up(): void
    {
        Schema::create('roster_availability', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->constrained('parents')->cascadeOnDelete();
            $table->unsignedSmallInteger('school_year');
            $table->date('roster_date');
            $table->string('response', 3); // yes | no
            $table->timestamp('responded_at');
            $table->timestamps();

            $table->unique(['parent_id', 'school_year', 'roster_date']);
        });

        Schema::table('parents', function (Blueprint $table) {
            $table->text('roster_note')->nullable()->after('registration_status');
            $table->unsignedSmallInteger('roster_note_year')->nullable()->after('roster_note');
        });

        Schema::table('children', function (Blueprint $table) {
            $table->unsignedSmallInteger('grade_confirmed_year')->nullable()->after('day_school_year');
        });

        // The grade on file was confirmed for the latest year the child was
        // enrolled (no updated_at bump: the feeds must not see a change).
        DB::table('children')->update([
            'grade_confirmed_year' => DB::raw('(SELECT MAX(e.school_year) FROM enrolments e WHERE e.child_id = children.id)'),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('roster_availability');

        Schema::table('parents', function (Blueprint $table) {
            $table->dropColumn(['roster_note', 'roster_note_year']);
        });

        Schema::table('children', function (Blueprint $table) {
            $table->dropColumn('grade_confirmed_year');
        });
    }
};
