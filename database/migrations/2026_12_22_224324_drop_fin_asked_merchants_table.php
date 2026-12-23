<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every merchant's charges are guessed: having some never guessed is gone.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::dropIfExists('fin_asked_merchants');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::create('fin_asked_merchants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('merchant_key');
            $table->timestamps();

            $table->unique(['user_id', 'merchant_key']);
        });
    }
};
