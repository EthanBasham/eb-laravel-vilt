<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An expense that is a percentage of its holding's value a year — upkeep
 * budgeted at 1% of what a house is worth. While `follows_value` is set,
 * `percent` is that yearly percentage and the flow costs a twelfth of it
 * each month, rising as the holding is expected to grow.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->boolean('follows_value')->default(false)->after('percent');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->dropColumn('follows_value');
        });
    }
};
