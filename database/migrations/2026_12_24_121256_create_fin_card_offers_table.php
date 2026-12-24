<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a credit card came with for a while: a welcome bonus (`bonus` for
 * spending `spend` by `ends_on`) or an intro APR (`rate` through `ends_on`).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fin_card_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('holding_id')->constrained('fin_holdings')->cascadeOnDelete();
            $table->string('kind', 20);
            $table->decimal('bonus', 12, 2)->nullable();
            $table->decimal('spend', 12, 2)->nullable();
            $table->decimal('rate', 5, 2)->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fin_card_offers');
    }
};
