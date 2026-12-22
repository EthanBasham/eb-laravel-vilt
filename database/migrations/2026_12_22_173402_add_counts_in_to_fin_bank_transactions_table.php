<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The month a transaction counts in when it is not the one it was charged
 * in, as its first day: January's rent, paid on December 31.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_bank_transactions', function (Blueprint $table) {
            $table->date('counts_in')->nullable()->after('posted_on');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_bank_transactions', function (Blueprint $table) {
            $table->dropColumn('counts_in');
        });
    }
};
