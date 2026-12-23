<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a transfer went, or came from: the holding at its other end.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_bank_transactions', function (Blueprint $table) {
            $table->foreignId('counter_holding_id')->nullable()->after('tax_payment_id')->constrained('fin_holdings')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_bank_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('counter_holding_id');
        });
    }
};
