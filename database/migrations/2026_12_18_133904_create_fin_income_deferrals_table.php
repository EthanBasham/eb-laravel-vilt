<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pay held back and paid later: a contractor normally paid quarterly who
 * agreed to be paid the year's pay in December. Every payment an income
 * would land from `from_month` through `through_month` is held, and the lot
 * lands on `paid_on` instead. Unlike an income shift, this moves the cash,
 * and the tax goes with it.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fin_income_deferrals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('flow_id')->constrained('fin_flows')->cascadeOnDelete();
            // First days of the first and last months whose payments are held.
            $table->date('from_month');
            $table->date('through_month');
            $table->date('paid_on');
            $table->string('notes')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fin_income_deferrals');
    }
};
