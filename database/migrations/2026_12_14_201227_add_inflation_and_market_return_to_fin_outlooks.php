<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two figures an outlook assumes about the world, beside what it says about
 * each flow and holding: how fast prices rise, and what the stock market
 * returns. Every outlook starts at 2.5% and 8%, existing ones included.
 *
 * Only the IRA Projector reads them so far: inflation for its today's
 * dollars, the market return for the IRAs an outlook gives no rate of their
 * own.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_outlooks', function (Blueprint $table) {
            $table->decimal('inflation_rate', 6, 3)->default(2.5)->after('description');
            $table->decimal('market_return_rate', 6, 3)->default(8.0)->after('inflation_rate');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_outlooks', function (Blueprint $table) {
            $table->dropColumn(['inflation_rate', 'market_return_rate']);
        });
    }
};
