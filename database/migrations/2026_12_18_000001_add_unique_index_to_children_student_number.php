<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Student numbers must be unique: attendance and tea-roster key on them.
     * Production had no duplicates when this was added (checked 2026-12-18);
     * if a database does, this migration fails and nothing changes. Find them
     * with: SELECT student_number, COUNT(*) FROM children GROUP BY 1 HAVING COUNT(*) > 1;
     */
    public function up(): void
    {
        Schema::table('children', function (Blueprint $table) {
            $table->unique('student_number');
        });
    }

    public function down(): void
    {
        Schema::table('children', function (Blueprint $table) {
            $table->dropUnique(['student_number']);
        });
    }
};
