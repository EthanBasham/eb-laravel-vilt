<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each account at a bank connected through Plaid, with the balance Plaid last
 * gave for it, and the holding the user matched it to. Its balance only fills
 * in the quick balance update; it never sets the holding's.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fin_plaid_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plaid_item_id')->constrained('fin_plaid_items')->cascadeOnDelete();
            // The holding it stands for, matched by the user; one account per holding.
            $table->foreignId('holding_id')->nullable()->unique()->constrained('fin_holdings')->nullOnDelete();

            $table->string('account_id')->unique();
            $table->string('name');
            $table->string('official_name')->nullable();
            $table->string('mask', 8)->nullable();
            $table->string('type');
            $table->string('subtype')->nullable();
            // Owed, for a card or a loan, as Plaid gives it.
            $table->decimal('current_balance', 15, 2)->nullable();
            $table->decimal('available_balance', 15, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->dateTime('balance_at')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fin_plaid_accounts');
    }
};
