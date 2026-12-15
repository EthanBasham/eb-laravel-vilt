<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The flotilla a holding sails in, if any. Removing a flotilla either
 * ungroups its holdings or deletes them, as asked (Flotilla::ungroup(),
 * Flotilla::scuttle()); the null on delete is only a backstop.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->foreignId('flotilla_id')->nullable()->after('parent_id')->constrained('fin_flotillas')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('flotilla_id');
        });
    }
};
