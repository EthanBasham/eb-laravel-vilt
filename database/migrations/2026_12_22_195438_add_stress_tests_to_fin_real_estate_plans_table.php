<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How hard the Real Estate Strategizer's stress tests push: points a year
 * off appreciation, points on the rate of new loans, and the share of the
 * rent lost.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_real_estate_plans', function (Blueprint $table) {
            $table->decimal('stress_appreciation', 4, 2)->default(2)->after('inflation_rate');
            $table->decimal('stress_rates', 4, 2)->default(2)->after('stress_appreciation');
            $table->decimal('stress_rent', 5, 2)->default(10)->after('stress_rates');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_real_estate_plans', function (Blueprint $table) {
            $table->dropColumn(['stress_appreciation', 'stress_rates', 'stress_rent']);
        });
    }
};
