<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The withdrawals tab's inflation and growth move off each strategy and onto
 * the tab, as the Roth conversion tab's did (move_conversion_rates_to_fin_profiles):
 * one pair per user, on the profile, so every strategy compared is run at the
 * same assumptions. Kept apart from the conversion tab's pair, so changing
 * one tab does not move the other.
 *
 * A blank still falls back as it did on a strategy: inflation to the
 * strategy's projection's bracket rate and then the profile's, growth to each
 * bucket's own holdings.
 *
 * Nothing is carried over: on 2026-12-09 no withdrawal strategy, locally or
 * in production, had either rate set. down() brings the strategy columns back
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
            $table->decimal('withdrawal_inflation_rate', 6, 3)->nullable();
            $table->decimal('withdrawal_growth_rate', 6, 3)->nullable();
        });

        Schema::table('fin_withdrawal_strategies', function (Blueprint $table) {
            $table->dropColumn(['inflation_rate', 'growth_rate']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_withdrawal_strategies', function (Blueprint $table) {
            $table->decimal('inflation_rate', 6, 3)->nullable();
            $table->decimal('growth_rate', 6, 3)->nullable();
        });

        Schema::table('fin_profiles', function (Blueprint $table) {
            $table->dropColumn(['withdrawal_inflation_rate', 'withdrawal_growth_rate']);
        });
    }
};
