<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A change in what an income pays, from a day: a raise, a rent increase, or
 * hours cut for a few months. The income's own amount stays what it pays
 * today; these are its history, and what its earlier (or later) payments
 * were (or will be) instead.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fin_income_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('flow_id')->constrained('fin_flows')->cascadeOnDelete();
            $table->date('starts_on');
            // The last day of a temporary change; null for a lasting one.
            $table->date('ends_on')->nullable();
            // Each payment before and after, in the income's own terms.
            $table->decimal('previous_amount', 14, 2);
            $table->decimal('amount', 14, 2);
            // When a lasting change was folded into the income's own amount.
            $table->timestamp('applied_at')->nullable();
            $table->string('notes')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fin_income_adjustments');
    }
};
