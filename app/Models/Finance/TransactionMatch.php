<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Deposits confirmed together against one or more incomes, when no one of
 * them pays any one income: a year's pay on three contracts, sent as three
 * payments to stay under a transfer limit. Which deposit paid which income
 * is not asked; only the totals are compared.
 *
 * Or charges split between two or more expenses: rent and water paid as one.
 * There each line is the part the user gave that expense, the parts add up to
 * the charges exactly, and each counts in its expense's actual for the month.
 *
 * Its transactions are `approved` with no `flow_id` of their own. Like any
 * deposit's, confirming deposits records nothing to the incomes. Made and undone
 * only by TransactionReview.
 *
 * Load `lines.flow.parent` and `transactions` before reading `props`.
 *
 * @property-read float $received
 * @property-read float $expected
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id'])]
class TransactionMatch extends OwnedModel
{
    protected $table = 'fin_transaction_matches';

    /** What its deposits, or charges, came to, less any the bank has since withdrawn. */
    protected function received(): Attribute
    {
        return Attribute::get(fn (): float => round(abs($this->transactions->whereNull('removed_at')->sum('amount')), 2));
    }

    /** What its incomes were due when they were matched, or its expenses' parts. */
    protected function expected(): Attribute
    {
        return Attribute::get(fn (): float => round($this->lines->sum('amount'), 2));
    }

    /** @return array<string, mixed> */
    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'received' => $this->received,
            'expected' => $this->expected,
            'differs' => abs($this->received - $this->expected) > 1.0,
            'lines' => $this->lines->map(fn (TransactionMatchLine $line): array => ['name' => $line->flow->full_name, 'amount' => $line->amount])->values()->all(),
            'transactions' => $this->transactions->whereNull('removed_at')->sortBy('id')->sortBy('on')
                ->map(fn (BankTransaction $transaction): array => ['id' => $transaction->id, 'on' => $transaction->on->toDateString(), 'amount' => $transaction->amount])->values()->all(),
        ]);
    }

    // Relationships

    /** @return HasMany<TransactionMatchLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(TransactionMatchLine::class)->orderBy('id');
    }

    /** @return HasMany<BankTransaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(BankTransaction::class);
    }
}
