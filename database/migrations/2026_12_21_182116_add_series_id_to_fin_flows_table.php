<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An expense's history: each price, frequency or stretch it ran for is a
 * flow of its own (a term), and every term after the first names the first
 * in `series_id`. Netflix at one price, stopped, then back on a cheaper plan
 * is three terms of one expense.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->foreignId('series_id')->nullable()->after('parent_id')->constrained('fin_flows')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->dropConstrainedForeignId('series_id');
        });
    }
};
