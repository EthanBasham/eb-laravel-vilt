<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The savings goals tool has been removed, and its table with it. Rolling
 * back brings the table back empty; the rows are not recoverable.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::dropIfExists('fin_goals');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::create('fin_goals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('name');
            $table->decimal('target_amount', 15, 2);
            $table->decimal('saved_amount', 15, 2)->default(0);
            $table->date('target_date');

            $table->timestamps();
        });
    }
};
