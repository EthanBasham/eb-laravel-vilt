<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whose work an income pays for: the profile's owner (`self`) or the spouse.
 * Only read on W-2 wages and self-employment income, which build a Social
 * Security earnings record; every other flow carries the default.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->string('earner', 10)->default('self')->after('taxed_portion');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->dropColumn('earner');
        });
    }
};
