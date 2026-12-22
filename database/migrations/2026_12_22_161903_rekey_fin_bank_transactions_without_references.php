<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use App\Models\Finance\BankTransaction;

/**
 * Merchant keys now leave out a transfer's reference code, whose letters
 * made every payment from one payer look like a different merchant.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('fin_bank_transactions')->select(['id', 'merchant_name', 'name', 'merchant_key'])->chunkById(500, function ($transactions): void {
            foreach ($transactions as $transaction) {
                $key = BankTransaction::keyFor($transaction->merchant_name, $transaction->name);

                if ($key !== $transaction->merchant_key) {
                    DB::table('fin_bank_transactions')->where('id', $transaction->id)->update(['merchant_key' => $key]);
                }
            }
        });
    }

    /**
     * Reverse the migrations. The old keys are not worth restoring.
     */
    public function down(): void {}
};
