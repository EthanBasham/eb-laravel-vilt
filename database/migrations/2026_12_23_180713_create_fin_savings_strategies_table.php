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
        Schema::create('fin_savings_strategies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->timestamps();
        });

        Schema::create('fin_savings_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('savings_strategy_id')->constrained('fin_savings_strategies')->cascadeOnDelete();
            $table->foreignId('holding_id')->constrained('fin_holdings')->cascadeOnDelete();
            // The first of its first month, and of its last: null is until retirement.
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            // What the household pays in, and what an employer adds: null
            // is today's, less a match's share of whatever is cut.
            $table->decimal('monthly_amount', 14, 2);
            $table->decimal('employer_amount', 14, 2)->nullable();
        });

        Schema::table('fin_operation_plans', function (Blueprint $table) {
            $table->foreignId('savings_strategy_id')->nullable()->after('conversion_strategy_id')->constrained('fin_savings_strategies')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_operation_plans', function (Blueprint $table) {
            $table->dropConstrainedForeignId('savings_strategy_id');
        });

        Schema::dropIfExists('fin_savings_steps');
        Schema::dropIfExists('fin_savings_strategies');
    }
};
