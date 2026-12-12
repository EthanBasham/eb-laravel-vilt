<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An expense can be marked exact: it costs what it is planned at, so each
 * month from `exact_from` up to the current one has its actual recorded at
 * that month's planned amount without being typed. The months are written
 * as rows, so a later change of amount leaves the months before it alone.
 *
 * Every existing flow starts off it.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->boolean('is_exact')->default(false)->after('is_essential');
            $table->date('exact_from')->nullable()->after('is_exact');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->dropColumn(['is_exact', 'exact_from']);
        });
    }
};
