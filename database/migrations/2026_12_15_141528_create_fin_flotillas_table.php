<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Flotillas: one named record tying together an asset, the loans secured by
 * it and, through those holdings, the income and expenses hung off them — a
 * rental house with its mortgage, rent and costs. The holdings stay ordinary
 * rows; `fin_holdings.flotilla_id` says which flotilla each sails in.
 *
 * `kind` picks the config entry (finance.flotilla_kinds) that says which
 * holding types it takes. Only real estate today.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fin_flotillas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('armada_id')->nullable()->constrained('fin_armadas')->nullOnDelete();

            $table->string('kind', 30)->default('real_estate');
            $table->string('name');
            $table->text('notes')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fin_flotillas');
    }
};
