<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * How much of a Roth account was paid in rather than earned: the part
     * that can be taken out at any age. Null is not known.
     */
    public function up(): void
    {
        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->decimal('contributed', 15, 2)->nullable()->after('balance');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->dropColumn('contributed');
        });
    }
};
