<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A credit card's bonus categories: 4% on groceries, 3% on gas up to
 * $1,500 a quarter. `flow_category` optionally ties one to an expense
 * category, so the card can be suggested for expenses of that kind. Spend
 * past the cap in its period earns the card's base rate.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fin_card_rewards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('holding_id')->constrained('fin_holdings')->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('flow_category', 40)->nullable();
            $table->decimal('rate', 5, 2);
            $table->decimal('cap_amount', 12, 2)->nullable();
            $table->string('cap_period', 10)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fin_card_rewards');
    }
};
