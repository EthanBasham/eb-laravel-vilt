<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a credit card pays back and how its bill is settled: the cashback it
 * earns on everything (`cashback_rate`, a percentage, null for none), the day
 * each statement closes, whether autopay clears the whole statement each
 * month, and the account its rewards are paid into — null is a statement
 * credit on the card itself.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->decimal('cashback_rate', 5, 2)->nullable()->after('credit_limit');
            $table->unsignedTinyInteger('statement_day')->nullable()->after('payment_day');
            $table->boolean('pays_in_full')->default(false)->after('statement_day');
            $table->foreignId('rewards_account_id')->nullable()->after('payment_account_id')->constrained('fin_holdings')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('rewards_account_id');
            $table->dropColumn(['cashback_rate', 'statement_day', 'pays_in_full']);
        });
    }
};
