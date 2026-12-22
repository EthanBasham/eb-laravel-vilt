<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A charge that is one of the user's recorded estimated tax payments names
 * it, so it is not asked about as an expense.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_bank_transactions', function (Blueprint $table) {
            $table->foreignId('tax_payment_id')->nullable()->after('flow_id')->constrained('fin_tax_payments')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_bank_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tax_payment_id');
        });
    }
};
