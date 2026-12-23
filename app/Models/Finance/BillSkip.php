<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;

/**
 * A bill BillChecker, or a loan payment LoanPayments, is not to report as missing: in `month`, when it was paid
 * some other way, or with no month, ever. `flow_id` is the first term of the
 * expense's history (Flow::series_key), and it holds for every term; a loan's
 * payment names the loan, `holding_id`, instead.
 */
#[Fillable(['user_id', 'flow_id', 'holding_id', 'month'])]
class BillSkip extends OwnedModel
{
    protected $table = 'fin_bill_skips';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'month' => 'date',
        ];
    }
}
