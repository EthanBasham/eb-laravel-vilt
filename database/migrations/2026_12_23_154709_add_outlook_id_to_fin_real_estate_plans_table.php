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
        Schema::table('fin_real_estate_plans', function (Blueprint $table) {
            $table->foreignId('outlook_id')->nullable()->after('user_id')->constrained('fin_outlooks')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_real_estate_plans', function (Blueprint $table) {
            $table->dropConstrainedForeignId('outlook_id');
        });
    }
};
