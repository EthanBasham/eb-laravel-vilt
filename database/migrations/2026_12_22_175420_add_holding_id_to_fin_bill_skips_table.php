<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A loan's payment can be one not to look for too: a skip names an expense or
 * a loan.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_bill_skips', function (Blueprint $table) {
            $table->foreignId('flow_id')->nullable()->change();
            $table->foreignId('holding_id')->nullable()->after('flow_id')->constrained('fin_holdings')->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('fin_bill_skips')->whereNull('flow_id')->delete();

        Schema::table('fin_bill_skips', function (Blueprint $table) {
            $table->dropConstrainedForeignId('holding_id');
            $table->foreignId('flow_id')->nullable(false)->change();
        });
    }
};
