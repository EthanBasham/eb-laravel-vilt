<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Checking / cash" becomes two holding types: `checking` and `cash` (money
 * on hand). Every top-level cash holding was a checking account unless its
 * name says cash and not checking ("Cash on Hand"). One inside a retirement
 * account stays cash: that is a sweep, and a retirement account holds no
 * checking.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('fin_holdings')
            ->where('type', 'cash')
            ->whereNull('parent_id')
            ->where(fn ($query) => $query->whereNull('name')->orWhereRaw('lower(name) not like ?', ['%cash%'])->orWhereRaw('lower(name) like ?', ['%check%']))
            ->update(['type' => 'checking']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('fin_holdings')->where('type', 'checking')->update(['type' => 'cash']);
    }
};
