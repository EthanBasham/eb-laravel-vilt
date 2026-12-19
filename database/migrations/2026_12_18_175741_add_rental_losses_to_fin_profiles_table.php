<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a rental loss is treated for tax: `active` (an actively managed
 * rental: the special allowance, phased out by income), `professional` (a
 * real estate professional: every loss comes off other income) or `passive`
 * (none does; each is carried forward). See config finance.real_estate.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_profiles', function (Blueprint $table) {
            $table->string('rental_losses', 20)->default('active')->after('se_tax_rate');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_profiles', function (Blueprint $table) {
            $table->dropColumn('rental_losses');
        });
    }
};
