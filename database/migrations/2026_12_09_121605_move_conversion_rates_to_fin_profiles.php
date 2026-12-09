<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Roth conversion tab's inflation and growth rates move off each strategy
 * and onto the tab itself, one pair per user, kept on the profile. Every
 * column of the report is then run under the same assumptions, so the
 * strategies are compared on what they do rather than on what they assume.
 *
 * A blank still falls back as it did on a strategy: inflation to each
 * projection's bracket rate and then the profile's, growth to each bucket's
 * own holdings.
 *
 * Nothing is carried over: on 2026-12-09 no strategy, locally or in
 * production, had either rate set. down() brings the strategy columns back
 * empty, and the tab's own rates are lost.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_profiles', function (Blueprint $table) {
            $table->decimal('conversion_inflation_rate', 6, 3)->nullable();
            $table->decimal('conversion_growth_rate', 6, 3)->nullable();
        });

        Schema::table('fin_conversion_strategies', function (Blueprint $table) {
            $table->dropColumn(['inflation_rate', 'growth_rate']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_conversion_strategies', function (Blueprint $table) {
            $table->decimal('inflation_rate', 6, 3)->nullable();
            $table->decimal('growth_rate', 6, 3)->nullable();
        });

        Schema::table('fin_profiles', function (Blueprint $table) {
            $table->dropColumn(['conversion_inflation_rate', 'conversion_growth_rate']);
        });
    }
};
