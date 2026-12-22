<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;

/**
 * A bill BillChecker is not to report as missing: in `month`, when it was paid
 * some other way, or with no month, ever. `flow_id` is the first term of the
 * expense's history (Flow::series_key), and it holds for every term.
 */
#[Fillable(['user_id', 'flow_id', 'month'])]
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
