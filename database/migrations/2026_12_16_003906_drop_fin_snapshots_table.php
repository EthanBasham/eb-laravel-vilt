<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Projected vs Reality and its snapshots are gone: quick balance updates
 * (fin_balance_updates) are the record of net worth now. The owner had not
 * used snapshots, so they are dropped rather than converted. Rolling back
 * brings the table back empty.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::dropIfExists('fin_snapshots');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::create('fin_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->date('taken_on');
            $table->decimal('assets', 15, 2);
            $table->decimal('liabilities', 15, 2);
            $table->decimal('net_worth', 15, 2);
            $table->json('projection');
            $table->string('note')->nullable();

            $table->timestamps();

            $table->unique(['user_id', 'taken_on']);
        });
    }
};
