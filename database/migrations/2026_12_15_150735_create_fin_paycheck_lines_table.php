<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a paycheck is made of beyond its gross: the deductions taken from
 * it, the taxes withheld, and the benefits the employer pays on top, which
 * are worth something but are never income. Each line belongs to an income
 * (the job) and, for a 401(k) or HSA, may name the account it is paid into,
 * whose monthly contribution then follows the lines (PaycheckLine::syncAccounts()).
 *
 * `type` is a key of config finance.paycheck_line_types, which says the
 * line's section and how it is taxed. `basis` is how `amount` is read: per
 * paycheck, a percent of gross, or a year.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fin_paycheck_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('flow_id')->constrained('fin_flows')->cascadeOnDelete();
            $table->foreignId('account_id')->nullable()->constrained('fin_holdings')->nullOnDelete();

            $table->string('type', 40);
            $table->string('name')->nullable();
            $table->string('basis', 20)->default('per_paycheck');
            $table->decimal('amount', 14, 2);

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fin_paycheck_lines');
    }
};
