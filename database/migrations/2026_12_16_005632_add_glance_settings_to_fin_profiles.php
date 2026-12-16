<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Month at a Glance remembers, per user, which accounts its cash-on-hand
 * chart follows, and which account the estimated tax payments come out of.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_profiles', function (Blueprint $table) {
            $table->json('glance_account_ids')->nullable();
            $table->foreignId('tax_payment_account_id')->nullable()->constrained('fin_holdings')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_profiles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tax_payment_account_id');
            $table->dropColumn('glance_account_ids');
        });
    }
};
