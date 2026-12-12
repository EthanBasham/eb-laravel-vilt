<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A holding of a type config marks `builds_name` (retirement accounts and
 * HSAs) may be saved without a name. The model then names it from its
 * institution, tax treatment and plan — "Fidelity Roth IRA" — each time it
 * is read, so the name follows those facts when they change.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->string('name')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations. A holding saved without a name is given its
     * type's label, so the column can hold no nulls again.
     */
    public function down(): void
    {
        DB::table('fin_holdings')->whereNull('name')->where('type', 'hsa')->update(['name' => 'HSA']);
        DB::table('fin_holdings')->whereNull('name')->update(['name' => 'Retirement account']);

        Schema::table('fin_holdings', function (Blueprint $table) {
            $table->string('name')->nullable(false)->change();
        });
    }
};
