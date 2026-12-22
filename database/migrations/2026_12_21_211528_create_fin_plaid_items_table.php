<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A bank login connected through Plaid (Plaid calls it an Item): the access
 * token that reads it, encrypted, and how it last went. Its accounts are
 * fin_plaid_accounts.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fin_plaid_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('item_id')->unique();
            // Encrypted by the model; long enough for the ciphertext.
            $table->text('access_token');
            $table->string('institution_id')->nullable();
            $table->string('institution_name')->nullable();
            // ok, login_required (sign in again through Link) or error.
            $table->string('status')->default('ok');
            $table->string('error_code')->nullable();
            $table->dateTime('refreshed_at')->nullable();
            // Where /transactions/sync left off; unused until transactions are read.
            $table->text('transactions_cursor')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fin_plaid_items');
    }
};
