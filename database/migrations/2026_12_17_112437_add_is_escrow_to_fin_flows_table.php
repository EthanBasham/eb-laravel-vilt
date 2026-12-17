<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks an expense as the escrow part of a loan's payment. It belongs to the
 * loan (`holding_id`) and is written only from it (Holding::saveEscrow()): a
 * row for each amount the escrow has been, dated by the months it was paid.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->boolean('is_escrow')->default(false)->after('is_exact');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->dropColumn('is_escrow');
        });
    }
};
