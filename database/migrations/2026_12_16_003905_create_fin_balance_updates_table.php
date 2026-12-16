<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every quick balance update is kept: the fleet's totals at that moment,
 * each account's balance (by name too, so a deleted account still reads),
 * and the net worth projected from it, month by month, for comparing later
 * months against.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fin_balance_updates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->dateTime('taken_at');
            $table->decimal('assets', 15, 2);
            $table->decimal('liabilities', 15, 2);
            $table->decimal('net_worth', 15, 2);
            // Net worth at the end of each month from the update's own, "Y-m" => amount.
            $table->json('projection');
            $table->string('note')->nullable();

            $table->timestamps();

            $table->index(['user_id', 'taken_at']);
        });

        Schema::create('fin_balance_update_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('balance_update_id')->constrained('fin_balance_updates')->cascadeOnDelete();
            $table->foreignId('holding_id')->nullable()->constrained('fin_holdings')->nullOnDelete();

            $table->string('name');
            $table->string('side');
            $table->decimal('balance', 15, 2);
            // Whether this update typed a new figure for it, or only carried its balance along.
            $table->boolean('is_changed')->default(false);

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fin_balance_update_lines');
        Schema::dropIfExists('fin_balance_updates');
    }
};
