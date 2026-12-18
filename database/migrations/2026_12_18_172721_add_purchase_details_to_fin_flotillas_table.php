<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a real estate flotilla was bought for, and what the Real Estate
 * Projector needs beyond its holdings and flows: the cash put in (down
 * payment, closing costs, improvements) that its returns are measured
 * against, the depreciable basis (price + costs + improvements, less the
 * land), when depreciation starts, and the share of rent lost to vacancy.
 *
 * All optional: a flotilla without them still projects, with no
 * depreciation and no return on cash invested.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_flotillas', function (Blueprint $table) {
            $table->decimal('purchase_price', 14, 2)->nullable()->after('name');
            $table->date('purchased_on')->nullable()->after('purchase_price');
            $table->decimal('down_payment', 14, 2)->nullable()->after('purchased_on');
            $table->decimal('closing_costs', 14, 2)->nullable()->after('down_payment');
            $table->decimal('improvements', 14, 2)->nullable()->after('closing_costs');
            $table->decimal('land_percent', 5, 2)->nullable()->after('improvements');
            $table->date('placed_in_service_on')->nullable()->after('land_percent');
            $table->decimal('vacancy_rate', 5, 2)->nullable()->after('placed_in_service_on');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_flotillas', function (Blueprint $table) {
            $table->dropColumn(['purchase_price', 'purchased_on', 'down_payment', 'closing_costs', 'improvements', 'land_percent', 'placed_in_service_on', 'vacancy_rate']);
        });
    }
};
