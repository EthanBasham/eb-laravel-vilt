<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A credit card's limit, so the fleet can say how much of it is still
 * available. Null for a card whose limit has not been given, and for every
 * type config does not mark `has_credit_limit`.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->decimal('credit_limit', 15, 2)->nullable()->after('balance');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->dropColumn('credit_limit');
        });
    }
};
