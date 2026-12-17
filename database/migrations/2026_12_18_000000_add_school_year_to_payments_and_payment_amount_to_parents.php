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
     * parents.payment_amount: what the open Stripe Checkout session was told to
     * charge, so the success callback records exactly that figure.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedSmallInteger('school_year')->nullable()->after('method')->index();
        });

        Schema::table('parents', function (Blueprint $table) {
            $table->decimal('payment_amount', 8, 2)->nullable()->after('payment_token');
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
            $table->dropIndex(['school_year']);
            $table->dropColumn('school_year');
        });

        Schema::table('parents', function (Blueprint $table) {
            $table->dropColumn('payment_amount');
        });
    }
};
