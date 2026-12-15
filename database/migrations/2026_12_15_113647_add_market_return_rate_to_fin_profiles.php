<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The market return: one rate every holding marked "follows market" grows at,
 * so the stock accounts across the fleet can be moved together from the
 * settings page. Existing profiles take the 8% default.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_profiles', function (Blueprint $table) {
            $table->decimal('market_return_rate', 6, 3)->default(8)->after('inflation_rate');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_profiles', function (Blueprint $table) {
            $table->dropColumn('market_return_rate');
        });
    }
};
