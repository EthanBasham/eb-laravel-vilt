<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An expense that is a percentage of one of the user's incomes — a property
 * manager's fee on the rent. `percent_of_id` names the income and `percent`
 * the share; while set, the expense follows that income's amounts, timing
 * and growth, and its own amount, frequency, rate and dates are ignored.
 *
 * Removing the income first turns its shares into ordinary expenses at what
 * they came to (Flow::freezeShares()); the null on delete is only a backstop.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->foreignId('percent_of_id')->nullable()->after('parent_id')->constrained('fin_flows')->nullOnDelete();
            $table->decimal('percent', 6, 3)->nullable()->after('amount');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->dropConstrainedForeignId('percent_of_id');
            $table->dropColumn('percent');
        });
    }
};
