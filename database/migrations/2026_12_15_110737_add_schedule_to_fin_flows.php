<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When in its period a flow lands: the day of the week for a weekly or
 * biweekly one, the days of the month for a semi-monthly or monthly one,
 * the months for a quarterly one, and the month (and day) for an annual
 * one. Its shape follows the frequency; see Flow::SCHEDULE_FIELDS.
 *
 * Every existing flow starts without one.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->json('schedule')->nullable()->after('hours_per_week');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->dropColumn('schedule');
        });
    }
};
