<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The day of the month a loan's payment is due, so the glance pages can put
 * it on its day rather than spread it over the month. Null for an asset, and
 * for a loan whose day is not given. A day past a month's end lands on its
 * last day.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->unsignedTinyInteger('payment_day')->nullable()->after('monthly_contribution');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->dropColumn('payment_day');
        });
    }
};
