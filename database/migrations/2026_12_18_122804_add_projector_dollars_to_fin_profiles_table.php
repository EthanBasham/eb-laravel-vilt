<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which dollars the projectors show their figures in: `today` (inflation
 * taken out) or `each_year` (each year's own). One choice for every
 * projector, set from their tab bar and kept until changed.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_profiles', function (Blueprint $table) {
            $table->string('projector_dollars', 10)->default('each_year')->after('market_return_rate');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_profiles', function (Blueprint $table) {
            $table->dropColumn('projector_dollars');
        });
    }
};
