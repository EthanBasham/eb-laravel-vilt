<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Database\Factories\Finance\LoanRecordFactory;

/**
 * One loan taken out, as it was signed: when it closed and was first paid,
 * how much was borrowed, at what rate and payment and for how long. A debt's
 * first record is its original loan and each one after a refinance, which
 * also says what it paid off and any cash taken out. The latest is the loan
 * as it stands: the debt itself (Holding) reads its rate and payment from it,
 * and keeps only what is true today, its balance above all.
 *
 * What a refinance changed is never stored. It is the difference from the
 * record before it (previous()).
 *
 * Month by month: a loan is paid through the month the next one closes, that
 * one from its `first_payment_on`'s month, and a month between them has no
 * payment. The new loan's interest runs from the month after closing.
 *
 * @property-read ?Carbon $closing_month
 * @property-read ?Carbon $first_payment_month
 * @property-read float $personal_cash_out
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'holding_id', 'closed_on', 'first_payment_on', 'amount', 'annual_rate', 'payment', 'term_months', 'loan_costs', 'payoff_amount', 'cash_out', 'cash_out_rental_percent', 'account_id', 'notes'])]
class LoanRecord extends OwnedModel
{
    /** @use HasFactory<LoanRecordFactory> */
    use HasFactory;

    protected $table = 'fin_loan_records';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'closed_on' => 'date',
            'first_payment_on' => 'date',
            'amount' => 'float',
            'annual_rate' => 'float',
            'payment' => 'float',
            'term_months' => 'integer',
            'loan_costs' => 'float',
            'payoff_amount' => 'float',
            'cash_out' => 'float',
            'cash_out_rental_percent' => 'float',
        ];
    }

    /**
     * Records a refinance of a loan, or saves changes to one. When it is the
     * loan's latest, the balance given is what is owed today, and the escrow
     * given runs from its first payment, with none in a month between closing
     * and it. What the loan before paid in escrow is kept as it stands.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function refinance(Holding $loan, array $attributes, ?float $balance = null, ?float $escrow = null, ?self $record = null): self
    {
        return DB::transaction(function () use ($loan, $attributes, $balance, $escrow, $record): self {
            $record ??= new self(['user_id' => $loan->user_id, 'holding_id' => $loan->id]);
            // What it set the last time it was saved, in case its dates moved.
            $wasSet = $record->exists ? $record->escrowMonths() : [];
            $record->fill($attributes)->save();
            $loan->unsetRelation('loanRecords');

            if (! $record->is($loan->currentLoan())) {
                return $record;
            }

            if ($balance !== null) {
                $loan->update(['balance' => $balance]);
            }

            if ($escrow !== null && $loan->has_escrow) {
                [$gapFrom, $paidFrom] = $record->escrowMonths();

                $loan->saveEscrow([
                    ...array_filter($loan->escrowEntries(), fn (array $entry): bool => ! in_array($entry['from'], [...$wasSet, $paidFrom], true)
                        && ($entry['from'] === null || $entry['from'] < $gapFrom || $entry['from'] > $paidFrom)),
                    ...($gapFrom < $paidFrom ? [['from' => $gapFrom, 'amount' => 0]] : []),
                    ['from' => $paidFrom, 'amount' => $escrow],
                ]);
            }

            return $record;
        });
    }

    /**
     * Removes a refinance as if it had not been done. When it is the loan's
     * latest, the one before is the loan again: its balance is what was paid
     * off, less its payments since, and its escrow goes back too, unless the
     * refinance's is the first recorded.
     */
    public function undo(): void
    {
        DB::transaction(function (): void {
            $loan = $this->holding;
            $previous = $this->previous();

            if ($previous !== null && $this->is($loan->currentLoan())) {
                $balance = $this->payoff_amount ?? $loan->balance;
                $monthlyRate = $previous->annual_rate / 100 / 12;
                $months = (int) $this->closed_on->copy()->startOfMonth()->diffInMonths(now()->startOfMonth());

                for ($month = 0; $month < $months; $month++) {
                    $balance = max(0.0, $balance * (1 + $monthlyRate) - $previous->payment);
                }

                $loan->update(['balance' => round($balance, 2)]);

                [$gapFrom, $paidFrom] = $this->escrowMonths();
                $entries = $loan->escrowEntries();

                if (collect($entries)->contains(fn (array $entry): bool => $entry['from'] === null || $entry['from'] < $gapFrom)) {
                    $loan->saveEscrow(array_values(array_filter($entries, fn (array $entry): bool => ! in_array($entry['from'], [$gapFrom, $paidFrom], true))));
                }
            }

            $this->delete();
            $loan->unsetRelation('loanRecords');
        });
    }

    /** The loan this one refinanced, or null for the original. */
    public function previous(): ?self
    {
        return $this->holding->loanRecords->takeUntil(fn (self $record): bool => $record->is($this))->last();
    }

    /**
     * The month the old loan's escrow stops and the one the new loan's
     * starts ("Y-m"): the one after closing, which still pays the old loan,
     * and the first payment's. The same month when none is skipped. Of a
     * refinance, which always has both dates.
     *
     * Read from the dates themselves: the month accessors keep the first
     * Carbon they give, and this is asked before and after the dates change.
     *
     * @return array{0: string, 1: string}
     */
    public function escrowMonths(): array
    {
        $stops = $this->closed_on->copy()->startOfMonth()->addMonth()->format('Y-m');

        return [$stops, max($stops, $this->first_payment_on->format('Y-m'))];
    }

    protected function closingMonth(): Attribute
    {
        return Attribute::get(fn (): ?Carbon => $this->closed_on?->copy()->startOfMonth());
    }

    protected function firstPaymentMonth(): Attribute
    {
        return Attribute::get(fn (): ?Carbon => $this->first_payment_on?->copy()->startOfMonth());
    }

    /** The cash taken out that did not go to the property. */
    protected function personalCashOut(): Attribute
    {
        return Attribute::get(fn (): float => $this->cash_out * (1 - $this->cash_out_rental_percent / 100));
    }

    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'holding_id' => $this->holding_id,
            'closed_on' => $this->closed_on?->toDateString(),
            'first_payment_on' => $this->first_payment_on?->toDateString(),
            'amount' => $this->amount,
            'annual_rate' => $this->annual_rate,
            'payment' => $this->payment,
            'term_months' => $this->term_months,
            'loan_costs' => $this->loan_costs,
            'payoff_amount' => $this->payoff_amount,
            'cash_out' => $this->cash_out,
            'cash_out_rental_percent' => $this->cash_out_rental_percent,
            'account_id' => $this->account_id,
            'account_name' => $this->account?->full_name,
            'notes' => $this->notes,
        ]);
    }

    // Scopes

    /**
     * Oldest first, which puts the original first: the only one that may have
     * no closing date, and so ahead of any that has.
     *
     * @param  Builder<LoanRecord>  $query
     */
    public function scopeInDefaultOrder(Builder $query): void
    {
        $query->orderByRaw('closed_on is not null')->orderBy('closed_on')->orderBy('id');
    }

    // Relationships

    /**
     * The debt it is a record of.
     *
     * @return BelongsTo<Holding, $this>
     */
    public function holding(): BelongsTo
    {
        return $this->belongsTo(Holding::class);
    }

    /**
     * Where the cash taken out was paid in.
     *
     * @return BelongsTo<Holding, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Holding::class, 'account_id');
    }
}
