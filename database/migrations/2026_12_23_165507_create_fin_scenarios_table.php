<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Which columns a scenario fills depends on its kind: see
     * `finance.scenario_kinds`. The rest are null.
     */
    public function up(): void
    {
        Schema::create('fin_scenarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('kind', 20);
            $table->date('starts_on');
            // Money is in today's dollars.
            $table->decimal('price', 14, 2)->nullable();
            $table->decimal('down_percent', 5, 2)->nullable();
            $table->decimal('loan_rate', 5, 2)->nullable();
            $table->unsignedSmallInteger('loan_months')->nullable();
            $table->decimal('value_growth_rate', 5, 2)->nullable();
            $table->decimal('upfront_cost', 14, 2)->nullable();
            $table->decimal('monthly_cost', 14, 2)->nullable();
            // How long the monthly cost, or the time without pay, goes on.
            $table->unsignedSmallInteger('months')->nullable();
            $table->foreignId('replaces_flow_id')->nullable()->constrained('fin_flows')->nullOnDelete();
            // Which pay stops: all of it, or one income. Two columns, so that
            // deleting the one income does not turn it into all of them.
            $table->boolean('loses_all_pay')->default(false);
            $table->foreignId('lost_flow_id')->nullable()->constrained('fin_flows')->nullOnDelete();
            $table->decimal('interim_monthly_income', 14, 2)->nullable();
            $table->decimal('pay_after_percent', 5, 2)->nullable();
            $table->decimal('windfall_amount', 14, 2)->nullable();
            $table->string('windfall_taxation', 20)->nullable();
            $table->timestamps();
        });

        Schema::create('fin_operation_plan_scenario', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operation_plan_id')->constrained('fin_operation_plans')->cascadeOnDelete();
            $table->foreignId('scenario_id')->constrained('fin_scenarios')->cascadeOnDelete();
            $table->unique(['operation_plan_id', 'scenario_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fin_operation_plan_scenario');
        Schema::dropIfExists('fin_scenarios');
    }
};
