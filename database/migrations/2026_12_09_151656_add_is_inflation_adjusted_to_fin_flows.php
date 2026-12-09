<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An income or expense can follow inflation rather than a rate of its own:
 * it then rises at whatever inflation the tool projecting it runs at — the
 * profile's, or a retirement tab's own rate where it sets one. Its
 * `annual_growth_rate` is kept, so turning the option off gives it back.
 *
 * Every existing flow starts off it, so nothing projects differently until
 * the option is chosen.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->boolean('is_inflation_adjusted')->default(false)->after('annual_growth_rate');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->dropColumn('is_inflation_adjusted');
        });
    }
};
