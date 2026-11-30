<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Permanent enrolment history: one row per child per school year they were
 * enrolled and paid for. Nothing resets or deletes these rows (the roll-over
 * never touches them), and a child can't be hard-deleted while they have any,
 * so "years attended" is always the row count.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enrolments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('child_id')->constrained('children')->restrictOnDelete();
            $table->smallInteger('school_year');
            $table->string('day_school_year')->nullable();
            $table->string('allocated_dhamma_class')->nullable();
            $table->string('allocated_sinhala_class')->nullable();
            $table->timestamp('paid_at')->nullable();
            // True for years back-filled from first registration (no payment record).
            $table->boolean('estimated')->default(false);
            $table->timestamps();

            $table->unique(['child_id', 'school_year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enrolments');
    }
};
