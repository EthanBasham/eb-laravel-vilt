<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Refinances: the dated history of a loan's terms. The loan's own row keeps
 * today's terms (rate, payment, balance); each refinance records what the
 * loan was before it closed — the rate, the payment, and what was paid off —
 * and what the refinance did: the new loan's amount and term, its first
 * payment, the cash taken out and where it went, and the points and loan
 * costs paid to get it.
 *
 * The terms between two refinances are the later one's `old_*`; after the
 * last, the loan's own. `cash_out_rental_percent` is how much of the cash
 * taken out went to the property, which decides how much of the new loan's
 * interest a rental can deduct.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fin_refinances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('holding_id')->constrained('fin_holdings')->cascadeOnDelete();
            // Where the cash taken out was paid in.
            $table->foreignId('account_id')->nullable()->constrained('fin_holdings')->nullOnDelete();

            $table->date('closed_on');
            $table->date('first_payment_on');

            $table->decimal('old_rate', 7, 3);
            $table->decimal('old_payment', 15, 2);
            $table->decimal('payoff_amount', 15, 2);

            $table->decimal('new_amount', 15, 2);
            $table->unsignedSmallInteger('term_months')->nullable();
            $table->decimal('cash_out', 15, 2)->default(0);
            $table->decimal('cash_out_rental_percent', 5, 2)->default(100);
            $table->decimal('loan_costs', 15, 2)->default(0);

            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['holding_id', 'closed_on']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fin_refinances');
    }
};
