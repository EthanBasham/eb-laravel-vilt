<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An expense charged to a credit card instead of paid from an account. It
 * earns the card's base cashback unless it names one of the card's bonus
 * categories (`card_reward_id`) or a rate of its own (`cashback_rate`).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->foreignId('card_id')->nullable()->after('account_id')->constrained('fin_holdings')->nullOnDelete();
            $table->foreignId('card_reward_id')->nullable()->after('card_id')->constrained('fin_card_rewards')->nullOnDelete();
            $table->decimal('cashback_rate', 5, 2)->nullable()->after('card_reward_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->dropConstrainedForeignId('card_reward_id');
            $table->dropConstrainedForeignId('card_id');
            $table->dropColumn('cashback_rate');
        });
    }
};
