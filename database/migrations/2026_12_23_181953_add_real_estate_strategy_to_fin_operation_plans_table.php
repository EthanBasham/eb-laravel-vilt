<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * `purchase_cushion` is the taxable savings a purchase may not dip into,
     * in today's dollars, beyond the rentals' own reserve.
     */
    public function up(): void
    {
        Schema::table('fin_operation_plans', function (Blueprint $table) {
            $table->foreignId('real_estate_strategy_id')->nullable()->after('savings_strategy_id')->constrained('fin_real_estate_strategies')->nullOnDelete();
            $table->decimal('purchase_cushion', 14, 2)->nullable()->after('real_estate_strategy_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_operation_plans', function (Blueprint $table) {
            $table->dropConstrainedForeignId('real_estate_strategy_id');
            $table->dropColumn('purchase_cushion');
        });
    }
};
