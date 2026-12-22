<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each transaction Plaid reports at a connected bank. It arrives unreviewed,
 * with a guess at what it was for (flow_id, guessed_as, guess_reason), and
 * counts provisionally on At a Glance; approving it makes it part of its
 * expense's actual for the month of `on`.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fin_bank_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plaid_account_id')->constrained('fin_plaid_accounts')->cascadeOnDelete();
            // The expense or income it is guessed, or approved, to be.
            $table->foreignId('flow_id')->nullable()->constrained('fin_flows')->nullOnDelete();

            $table->string('transaction_id')->unique();
            // A posted transaction names the pending one it replaces.
            $table->string('pending_transaction_id')->nullable()->index();
            // The day the card was charged (Plaid's authorized_date), else the day it posted.
            $table->date('on');
            $table->date('posted_on');
            // As Plaid gives it: positive is money out, negative money in.
            $table->decimal('amount', 15, 2);
            $table->string('currency', 3)->nullable();
            $table->string('name');
            $table->string('merchant_name')->nullable();
            // The merchant, normalised, which past approvals are matched on.
            $table->string('merchant_key')->index();
            $table->string('category')->nullable();
            $table->string('category_detailed')->nullable();
            $table->boolean('is_pending')->default(false);

            // unreviewed, approved, transfer or ignored.
            $table->string('status')->default('unreviewed');
            // What it is guessed to be: expense, income, transfer, ignored, or null for not known.
            $table->string('guessed_as')->nullable();
            $table->string('guess_reason')->nullable();
            // Picked by the user (on a pending one, before it can be approved), so never guessed over.
            $table->boolean('is_user_choice')->default(false);
            $table->dateTime('reviewed_at')->nullable();
            // An approved one the bank has since withdrawn: kept to say so, counted nowhere.
            $table->dateTime('removed_at')->nullable();

            $table->timestamps();

            $table->index(['user_id', 'status', 'on']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fin_bank_transactions');
    }
};
