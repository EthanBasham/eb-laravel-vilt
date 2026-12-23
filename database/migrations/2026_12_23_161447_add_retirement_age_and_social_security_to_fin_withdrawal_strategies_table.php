<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_withdrawal_strategies', function (Blueprint $table) {
            // Null on either is as entered: the profile's age, the flows' benefit.
            $table->unsignedTinyInteger('retirement_age')->nullable();
            $table->foreignId('social_security_strategy_id')->nullable()->constrained('fin_social_security_strategies')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_withdrawal_strategies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('social_security_strategy_id');
            $table->dropColumn('retirement_age');
        });
    }
};
