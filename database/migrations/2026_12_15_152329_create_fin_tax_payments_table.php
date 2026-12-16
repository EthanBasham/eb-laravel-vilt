<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Estimated tax payments made by hand, for income no paycheck withholds
 * from: contract work, a rental. `tax_year` is the year a payment is for,
 * which for the fourth quarter's, due in January, is the year before it was
 * paid. `quarter` is the installment it covers, null for one outside them.
 * `jurisdiction` is a key of config finance.tax_payment_jurisdictions.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fin_tax_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('tax_year');
            $table->unsignedTinyInteger('quarter')->nullable();
            $table->string('jurisdiction', 20)->default('federal');
            $table->date('paid_on');
            $table->decimal('amount', 14, 2);
            $table->string('notes')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'tax_year']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fin_tax_payments');
    }
};
