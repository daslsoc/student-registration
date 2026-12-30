<?php

use App\Support\SchoolYear;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * payments.school_year: the school year a payment pays for, so the fee
     * already paid THIS year can be summed (a paid family that adds a child is
     * charged only the difference). Older rows stay null: they belong to past
     * years. Payments taken since the last roll-over are set to the current year.
     *
     * payments.stripe_session_id: the Checkout session a payment came from.
     * Unique, so the success page and the webhook (or a double click) can't
     * record the same payment twice.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedSmallInteger('school_year')->nullable()->after('method')->index();
            $table->string('stripe_session_id')->nullable()->unique()->after('school_year');
        });

        // school:start-year writes the school_year setting, so its updated_at is
        // the moment of the last roll-over. Anything paid since is this year's.
        $rollover = DB::table('settings')->where('key', SchoolYear::SETTING_KEY)->first();

        if ($rollover !== null && $rollover->updated_at !== null) {
            DB::table('payments')
                ->whereNull('school_year')
                ->where('created_at', '>=', $rollover->updated_at)
                ->update(['school_year' => (int) $rollover->value]);
        }
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['stripe_session_id']);
            $table->dropIndex(['school_year']);
            $table->dropColumn(['school_year', 'stripe_session_id']);
        });
    }
};
