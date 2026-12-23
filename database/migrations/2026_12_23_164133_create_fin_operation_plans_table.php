<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fin_operation_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            // Null on any of these is as entered; on the last, no conversions.
            $table->foreignId('outlook_id')->nullable()->constrained('fin_outlooks')->nullOnDelete();
            $table->unsignedTinyInteger('retirement_age')->nullable();
            $table->foreignId('social_security_strategy_id')->nullable()->constrained('fin_social_security_strategies')->nullOnDelete();
            $table->foreignId('withdrawal_strategy_id')->nullable()->constrained('fin_withdrawal_strategies')->nullOnDelete();
            $table->foreignId('conversion_strategy_id')->nullable()->constrained('fin_conversion_strategies')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fin_operation_plans');
    }
};
