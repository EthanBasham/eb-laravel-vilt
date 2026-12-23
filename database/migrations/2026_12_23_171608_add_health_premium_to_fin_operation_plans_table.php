<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Health insurance a month, in today's dollars, from retirement until
     * Medicare. Null is not set, which the page asks about; 0 is none needed.
     */
    public function up(): void
    {
        Schema::table('fin_operation_plans', function (Blueprint $table) {
            $table->decimal('health_premium', 10, 2)->nullable()->after('retirement_age');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_operation_plans', function (Blueprint $table) {
            $table->dropColumn('health_premium');
        });
    }
};
