<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;

/**
 * A merchant whose charges could be for anything (Amazon), named by the
 * `merchant_key` of its transactions: TransactionGuesser guesses none of them.
 */
#[Fillable(['user_id', 'merchant_key'])]
class AskedMerchant extends OwnedModel
{
    protected $table = 'fin_asked_merchants';
}
