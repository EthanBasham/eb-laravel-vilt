<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A person's past Social Security earnings, a year to a row, typed in from
 * their statement. `person` is `self` or `spouse`. Years still to come are
 * not kept here: the projector works them out from the income flows.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fin_social_security_earnings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('person', 10);
            $table->unsignedSmallInteger('year');
            $table->decimal('amount', 12, 2);
            $table->timestamps();

            $table->unique(['user_id', 'person', 'year']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fin_social_security_earnings');
    }
};
