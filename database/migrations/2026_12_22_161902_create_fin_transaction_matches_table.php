<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bank transactions settled together against several flows: three deposits
 * that between them paid three contracts. The transactions name their match,
 * and each line is one flow with what it was put down for.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fin_transaction_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('fin_transaction_match_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_match_id')->constrained('fin_transaction_matches')->cascadeOnDelete();
            $table->foreignId('flow_id')->constrained('fin_flows')->cascadeOnDelete();
            // What the flow was due when it was matched, always positive.
            $table->decimal('amount', 15, 2);
            $table->timestamps();

            $table->unique(['transaction_match_id', 'flow_id']);
        });

        Schema::table('fin_bank_transactions', function (Blueprint $table) {
            // Set instead of flow_id when it was approved together with others.
            $table->foreignId('transaction_match_id')->nullable()->after('flow_id')->constrained('fin_transaction_matches')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_bank_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('transaction_match_id');
        });

        Schema::dropIfExists('fin_transaction_match_lines');
        Schema::dropIfExists('fin_transaction_matches');
    }
};
