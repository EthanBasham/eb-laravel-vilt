<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A projection no longer sets how fast its own tax tables rise. The tables
 * rise at whatever inflation the calculation running the projection uses:
 * the profile's on the projection pages, and each retirement tab's own rate
 * (the profile's when blank) on the Roth conversion and withdrawals tabs.
 *
 * Nothing is carried over: on 2026-12-09 no projection, locally or in
 * production, had the rate set. down() brings the column back empty.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_scenarios', function (Blueprint $table) {
            $table->dropColumn('bracket_inflation_rate');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_scenarios', function (Blueprint $table) {
            $table->decimal('bracket_inflation_rate', 6, 3)->nullable()->after('description');
        });
    }
};
