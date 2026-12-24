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
        Schema::create('fin_followed_plans', function (Blueprint $table) {
            $table->id();
            // One plan is followed at a time.
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            // The plan may go; what it expected is kept here.
            $table->foreignId('operation_plan_id')->nullable()->constrained('fin_operation_plans')->nullOnDelete();
            $table->string('name', 80);
            $table->timestamp('followed_at');
            $table->decimal('opening_money', 16, 2);
            $table->decimal('opening_net_worth', 16, 2);
            // What it expected at the end of each year, in that year's dollars: year => amount.
            $table->json('money');
            $table->json('net_worth');
            // For each year after it was followed, a bad and a good market's share of the money expected.
            $table->json('spread');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fin_followed_plans');
    }
};
