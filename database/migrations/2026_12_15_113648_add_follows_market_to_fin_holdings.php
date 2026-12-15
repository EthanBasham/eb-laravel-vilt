<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A holding can follow the market: it grows at the profile's market return
 * (or an outlook's, where one is chosen) rather than its own `annual_rate`,
 * which is kept for when it is turned off again. Every existing holding
 * starts off it, so nothing projected moves.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->boolean('follows_market')->default(false)->after('annual_rate');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->dropColumn('follows_market');
        });
    }
};
