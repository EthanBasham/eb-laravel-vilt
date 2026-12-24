<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * For selling a property, or renting out a home: which one, and what the
     * fleet does not record of it. Money is in today's dollars, but for
     * `cost_basis`, which is what was paid.
     */
    public function up(): void
    {
        Schema::table('fin_scenarios', function (Blueprint $table) {
            $table->foreignId('holding_id')->nullable()->after('windfall_taxation')->constrained('fin_holdings')->nullOnDelete();
            $table->decimal('selling_percent', 5, 2)->nullable()->after('holding_id');
            $table->decimal('cost_basis', 14, 2)->nullable()->after('selling_percent');
            $table->boolean('is_own_home')->nullable()->after('cost_basis');
            $table->decimal('monthly_rent', 14, 2)->nullable()->after('is_own_home');
            $table->decimal('vacancy_percent', 5, 2)->nullable()->after('monthly_rent');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_scenarios', function (Blueprint $table) {
            $table->dropConstrainedForeignId('holding_id');
            $table->dropColumn(['selling_percent', 'cost_basis', 'is_own_home', 'monthly_rent', 'vacancy_percent']);
        });
    }
};
