<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Database\Factories\Finance\RefinanceFactory;

/**
 * One refinance of a loan: what the loan was before it closed (`old_*`,
 * `payoff_amount`) and what it did — the new loan's amount and term, its
 * first payment, the cash taken out and where it was paid in, and the
 * points and loan costs paid for it.
 *
 * The loan's own row keeps today's terms. The terms between two refinances
 * are the later one's `old_*`, so a loan's history reads from its
 * refinances alone (Holding::paymentIn(), Holding::interestByYear()).
 *
 * Month by month: the old loan is paid through the month it closes, the new
 * one from `first_payment_on`'s month, and a month between them has no
 * payment. The new loan's interest runs from the month after closing.
 *
 * @property-read Carbon $closing_month
 * @property-read Carbon $first_payment_month
 * @property-read float $personal_cash_out
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'holding_id', 'account_id', 'closed_on', 'first_payment_on', 'old_rate', 'old_payment', 'payoff_amount', 'new_amount', 'term_months', 'cash_out', 'cash_out_rental_percent', 'loan_costs', 'notes'])]
class Refinance extends OwnedModel
{
    /** @use HasFactory<RefinanceFactory> */
    use HasFactory;

    protected $table = 'fin_refinances';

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
            'old_rate' => 'float',
            'old_payment' => 'float',
            'payoff_amount' => 'float',
            'new_amount' => 'float',
            'term_months' => 'integer',
            'cash_out' => 'float',
            'cash_out_rental_percent' => 'float',
            'loan_costs' => 'float',
        ];
    }

    /**
     * Records a refinance of a loan, or saves changes to one. When it is the
     * loan's latest, the new rate and payment given become the loan's own,
     * and the balance given what is owed today: they are its terms today. An earlier one's new terms are the next
     * one's old terms, so nothing else is written for it.
     *
     * The new loan's escrow, when given, runs from its first payment, with
     * none in a month between closing and it. What the old loan's was is
     * kept as it stands in the loan's escrow history.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function record(Holding $loan, array $attributes, ?float $newRate, ?float $newPayment, ?self $refinance = null, ?float $newEscrow = null, ?float $newBalance = null): self
    {
        return DB::transaction(function () use ($loan, $attributes, $newRate, $newPayment, $refinance, $newEscrow, $newBalance): self {
            $refinance ??= new self(['user_id' => $loan->user_id, 'holding_id' => $loan->id]);
            // What it set the last time it was saved, in case its dates moved.
            $wasSet = $refinance->exists ? $refinance->escrowMonths() : [];
            $refinance->fill($attributes)->save();

            $isLatest = ! $loan->refinances()->where('closed_on', '>', $refinance->closed_on)->exists();

            if ($isLatest && $newRate !== null && $newPayment !== null) {
                $loan->update(['annual_rate' => $newRate, 'monthly_contribution' => $newPayment]);
            }

            if ($isLatest && $newBalance !== null) {
                $loan->update(['balance' => $newBalance]);
            }

            if ($isLatest && $newEscrow !== null && $loan->has_escrow) {
                [$gapFrom, $paidFrom] = $refinance->escrowMonths();

                $loan->saveEscrow([
                    ...array_filter($loan->escrowEntries(), fn (array $entry): bool => ! in_array($entry['from'], [...$wasSet, $paidFrom], true)
                        && ($entry['from'] === null || $entry['from'] < $gapFrom || $entry['from'] > $paidFrom)),
                    ...($gapFrom < $paidFrom ? [['from' => $gapFrom, 'amount' => 0]] : []),
                    ['from' => $paidFrom, 'amount' => $newEscrow],
                ]);
            }

            $loan->unsetRelation('refinances');

            return $refinance;
        });
    }

    /**
     * Removes the refinance as if it had not been done. When it is the
     * loan's latest, the loan goes back to what it was: the old rate and
     * payment, and what was paid off, less the old payments since. Its
     * escrow goes back too, unless the new loan's is the first recorded.
     */
    public function undo(): void
    {
        DB::transaction(function (): void {
            $loan = $this->holding;

            if (! $loan->refinances()->where('closed_on', '>', $this->closed_on)->exists()) {
                $balance = $this->payoff_amount;
                $monthlyRate = $this->old_rate / 100 / 12;
                $months = (int) $this->closed_on->copy()->startOfMonth()->diffInMonths(now()->startOfMonth());

                for ($month = 0; $month < $months; $month++) {
                    $balance = max(0.0, $balance * (1 + $monthlyRate) - $this->old_payment);
                }

                $loan->update(['annual_rate' => $this->old_rate, 'monthly_contribution' => $this->old_payment, 'balance' => round($balance, 2)]);

                [$gapFrom, $paidFrom] = $this->escrowMonths();
                $entries = $loan->escrowEntries();

                if (collect($entries)->contains(fn (array $entry): bool => $entry['from'] === null || $entry['from'] < $gapFrom)) {
                    $loan->saveEscrow(array_values(array_filter($entries, fn (array $entry): bool => ! in_array($entry['from'], [$gapFrom, $paidFrom], true))));
                }
            }

            $this->delete();
        });
    }

    /**
     * The month the old loan's escrow stops and the one the new loan's
     * starts ("Y-m"): the one after closing, which still pays the old loan,
     * and the first payment's. The same month when none is skipped.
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
        return Attribute::get(fn (): Carbon => $this->closed_on->copy()->startOfMonth());
    }

    protected function firstPaymentMonth(): Attribute
    {
        return Attribute::get(fn (): Carbon => $this->first_payment_on->copy()->startOfMonth());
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
            'account_id' => $this->account_id,
            'account_name' => $this->account?->full_name,
            'closed_on' => $this->closed_on->toDateString(),
            'first_payment_on' => $this->first_payment_on->toDateString(),
            'old_rate' => $this->old_rate,
            'old_payment' => $this->old_payment,
            'payoff_amount' => $this->payoff_amount,
            'new_amount' => $this->new_amount,
            'term_months' => $this->term_months,
            'cash_out' => $this->cash_out,
            'cash_out_rental_percent' => $this->cash_out_rental_percent,
            'loan_costs' => $this->loan_costs,
            'notes' => $this->notes,
        ]);
    }

    // Scopes

    /** @param  Builder<Refinance>  $query */
    public function scopeInDefaultOrder(Builder $query): void
    {
        $query->orderBy('closed_on')->orderBy('id');
    }

    // Relationships

    /**
     * The loan refinanced.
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
