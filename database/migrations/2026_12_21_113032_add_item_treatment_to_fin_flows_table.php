<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An income bucket can set one category and tax treatment for every income
 * in it. `item_category` set is the switch: while it is, every item takes it,
 * `item_taxation` (null = not taxed) and `item_taxed_portion`. Null leaves
 * each item its own.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->string('item_category')->nullable()->after('taxed_portion');
            $table->string('item_taxation', 20)->nullable()->after('item_category');
            $table->decimal('item_taxed_portion', 6, 3)->nullable()->after('item_taxation');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fin_flows', function (Blueprint $table) {
            $table->dropColumn(['item_category', 'item_taxation', 'item_taxed_portion']);
        });
    }
};
