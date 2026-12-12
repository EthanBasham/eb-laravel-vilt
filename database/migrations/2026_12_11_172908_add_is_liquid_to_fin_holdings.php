<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether an asset of a type config marks `has_liquidity_choice` (only "Other
 * asset" today) is liquid or invested money in the fleet's net worth
 * breakdown. False, and unread, on every other type.
 *
 * Other assets were counted as liquid before the choice existed, so the ones
 * already recorded start ticked and nothing moves until somebody unticks one.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->boolean('is_liquid')->default(false)->after('credit_limit');
        });

        DB::table('fin_holdings')->where('type', 'other_asset')->update(['is_liquid' => true]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->dropColumn('is_liquid');
        });
    }
};
