<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The loan as it was taken out, beside what is owed on it today: when it
 * closed, when it was first paid, how much was borrowed and for how long.
 * What fin_refinances records of each refinance, for the loan before any.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->date('closed_on')->nullable()->after('payment_account_id');
            $table->date('first_payment_on')->nullable()->after('closed_on');
            $table->decimal('original_amount', 15, 2)->nullable()->after('first_payment_on');
            $table->unsignedSmallInteger('term_months')->nullable()->after('original_amount');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->dropColumn(['closed_on', 'first_payment_on', 'original_amount', 'term_months']);
        });
    }
};
