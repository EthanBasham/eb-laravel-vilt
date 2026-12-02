<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Named groups on the Recruits tab, and which one each recruit is in.
 *
 * A recruit is in one group or none: dragging a card into a group moves it
 * there. Deleting a group returns its recruits to ungrouped rather than taking
 * them with it, so the foreign key nulls on delete instead of cascading.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('wot_recruit_groups', function (Blueprint $table) {
            $table->id();

            $table->foreignId('wot_account_id')->constrained()->cascadeOnDelete();

            $table->string('name');

            $table->timestamps();
        });

        Schema::table('wot_recruits', function (Blueprint $table) {
            $table->foreignId('wot_recruit_group_id')
                ->nullable()
                ->after('wot_account_id')
                ->constrained()
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('wot_recruits', function (Blueprint $table) {
            $table->dropConstrainedForeignId('wot_recruit_group_id');
        });

        Schema::dropIfExists('wot_recruit_groups');
    }
};
