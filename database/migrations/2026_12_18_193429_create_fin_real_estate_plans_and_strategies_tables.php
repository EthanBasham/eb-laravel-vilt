<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Real Estate Strategizer, which replaces the Real Estate Comparator.
 *
 * `fin_real_estate_plans` is one row per user: what every strategy is run
 * on — where it starts (which rental flotillas and which accounts; null
 * flotilla_ids means every rental), the cash put towards it, the property
 * bought, the loans on offer and the market. A blank appreciation, rent
 * growth or inflation follows the fleet and the profile.
 *
 * `fin_real_estate_strategies` are the decisions compared: how each buys.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fin_real_estate_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('years');
            $table->json('flotilla_ids')->nullable();
            $table->json('account_ids')->nullable();
            $table->decimal('starting_cash', 14, 2);
            $table->decimal('monthly_contribution', 12, 2);
            $table->decimal('cash_yield', 5, 2);
            $table->unsignedTinyInteger('reserve_months');
            $table->decimal('price', 14, 2);
            $table->decimal('monthly_rent', 12, 2);
            $table->decimal('property_tax', 12, 2);
            $table->decimal('insurance', 12, 2);
            $table->decimal('monthly_hoa', 12, 2);
            $table->decimal('maintenance_percent', 5, 2);
            $table->decimal('management_percent', 5, 2);
            $table->decimal('vacancy_rate', 5, 2);
            $table->decimal('closing_percent', 5, 2);
            $table->decimal('mortgage_rate', 5, 3);
            $table->unsignedTinyInteger('term_years');
            $table->decimal('selling_percent', 5, 2);
            $table->decimal('appreciation', 5, 2)->nullable();
            $table->decimal('rent_growth', 5, 2)->nullable();
            $table->decimal('inflation_rate', 5, 2)->nullable();
            $table->string('metric', 30);
            $table->timestamps();
        });

        Schema::create('fin_real_estate_strategies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('financing', 20);
            $table->decimal('down_percent', 5, 2)->nullable();
            $table->unsignedSmallInteger('max_properties')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fin_real_estate_strategies');
        Schema::dropIfExists('fin_real_estate_plans');
    }
};
