<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A credit card's statement credits: $5 a month on streaming, $100 a year on
 * travel. `amount` is what its owner uses of it, each period.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fin_card_credits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('holding_id')->constrained('fin_holdings')->cascadeOnDelete();
            $table->string('name', 60);
            $table->decimal('amount', 12, 2);
            $table->string('period', 10);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fin_card_credits');
    }
};
