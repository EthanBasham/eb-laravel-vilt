<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Borrowing against a property to buy another, and 1031 exchanges, in the
 * Real Estate Strategizer.
 *
 * The plan gains the terms on offer: what a refinance or second loan costs,
 * a second loan's rate and term, and the least a rental's income has to
 * cover its payments by for a lender to agree (null: never asked). A
 * strategy gains the decisions: whether and how far it borrows, and when it
 * exchanges a rental and what for.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_real_estate_plans', function (Blueprint $table) {
            $table->decimal('refinance_percent', 5, 2)->default(2)->after('term_years');
            $table->decimal('second_rate', 5, 3)->default(8.5)->after('refinance_percent');
            $table->unsignedTinyInteger('second_term_years')->default(20)->after('second_rate');
            $table->decimal('minimum_dscr', 4, 2)->nullable()->after('second_term_years');
        });

        Schema::table('fin_real_estate_strategies', function (Blueprint $table) {
            $table->string('equity_source', 20)->default('none')->after('max_properties');
            $table->decimal('equity_max_ltv', 5, 2)->nullable()->after('equity_source');
            $table->string('exchange_trigger', 20)->default('none')->after('equity_max_ltv');
            $table->decimal('exchange_return', 5, 2)->nullable()->after('exchange_trigger');
            $table->unsignedTinyInteger('exchange_hold_years')->nullable()->after('exchange_return');
            $table->unsignedSmallInteger('exchange_year')->nullable()->after('exchange_hold_years');
            $table->string('exchange_into', 20)->nullable()->after('exchange_year');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_real_estate_plans', function (Blueprint $table) {
            $table->dropColumn(['refinance_percent', 'second_rate', 'second_term_years', 'minimum_dscr']);
        });

        Schema::table('fin_real_estate_strategies', function (Blueprint $table) {
            $table->dropColumn(['equity_source', 'equity_max_ltv', 'exchange_trigger', 'exchange_return', 'exchange_hold_years', 'exchange_year', 'exchange_into']);
        });
    }
};
