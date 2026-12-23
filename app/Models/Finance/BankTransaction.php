<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Database\Factories\Finance\BankTransactionFactory;

/**
 * A transaction at a connected bank, as Plaid reports it (TransactionSync).
 *
 * It arrives `unreviewed`, with a guess at what it was for
 * (TransactionGuesser): `flow_id` and `guessed_as` (expense, income,
 * transfer, or null for not known), and the reason why. An unreviewed one
 * counts provisionally on At a Glance; approving it (TransactionReview)
 * makes it part of its expense's actual for the month of `on`, the day the
 * card was charged. A deposit approved against an income is only checked
 * against it: nothing is recorded to incomes. `transfer` and `ignored` count
 * nowhere. Deposits confirmed together against several incomes, and
 * charges split between several expenses, name their TransactionMatch
 * instead of a flow. One that is a recorded estimated tax payment is
 * `tax_payment`, names it, and counts as no expense.
 *
 * A transfer names the holding at its other end, `counter_holding_id`, when
 * it is known: where the money went, or came from.
 *
 * It counts in the month it was charged unless `counts_in` names another
 * (January's rent, paid on December 31): read `month`, never `on`, for that.
 *
 * `amount` is Plaid's: positive is money out, negative money in, so a
 * refund at a shop is negative and takes from its expense.
 *
 * @property-read bool $is_spending
 * @property-read bool $is_counted
 * @property-read bool $is_open_deposit
 * @property-read bool $is_open_charge
 * @property-read Carbon $month
 * @property-read string $merchant
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'plaid_account_id', 'flow_id', 'tax_payment_id', 'counter_holding_id', 'transaction_match_id', 'transaction_id', 'pending_transaction_id', 'on', 'posted_on', 'counts_in', 'amount', 'currency', 'name', 'merchant_name', 'merchant_key', 'category', 'category_detailed', 'is_pending', 'status', 'guessed_as', 'guess_reason', 'is_user_choice', 'reviewed_at', 'removed_at'])]
class BankTransaction extends OwnedModel
{
    /** @use HasFactory<BankTransactionFactory> */
    use HasFactory;

    public const STATUSES = ['unreviewed', 'approved', 'transfer', 'ignored', 'tax_payment'];

    protected $table = 'fin_bank_transactions';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'on' => 'date',
            'posted_on' => 'date',
            'counts_in' => 'date',
            'amount' => 'float',
            'is_pending' => 'boolean',
            'is_user_choice' => 'boolean',
            'reviewed_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }

    /**
     * The merchant as matched on: Plaid's merchant name where it has one,
     * else the description with numbers, punctuation and card noise taken
     * out, so "Uber 063015 SF**POOL**" and "Uber 072515 SF**POOL**" agree. A
     * transfer's reference goes whole ("Ref: AB31PPNXC", "REF # 24893826"):
     * its letters would make every payment a new merchant.
     */
    public static function keyFor(?string $merchantName, string $name): string
    {
        $text = strtolower($merchantName ?: $name);
        $text = preg_replace('/\bref(erence)?\s*[:#]\s*\S+/', ' ', $text);
        $text = preg_replace('/[^a-z& ]+/', ' ', $text);

        return trim(preg_replace('/\s+/', ' ', $text)) ?: strtolower(trim($name));
    }

    /** Money out: a charge rather than a deposit or a refund. */
    protected function isSpending(): Attribute
    {
        return Attribute::get(fn (): bool => $this->amount > 0);
    }

    /** Unreviewed or approved, and still at the bank. At a Glance waits for a pending one to post. */
    protected function isCounted(): Attribute
    {
        return Attribute::get(fn (): bool => $this->removed_at === null && in_array($this->status, ['unreviewed', 'approved'], true));
    }

    /** Money in, posted and still to be decided about: what can go in a match. */
    protected function isOpenDeposit(): Attribute
    {
        return Attribute::get(fn (): bool => $this->amount < 0 && $this->status === 'unreviewed' && ! $this->is_pending && $this->removed_at === null);
    }

    /** Money out, posted and still to be decided about: what can be split. */
    protected function isOpenCharge(): Attribute
    {
        return Attribute::get(fn (): bool => $this->amount > 0 && $this->status === 'unreviewed' && ! $this->is_pending && $this->removed_at === null);
    }

    /** The month it counts in: the one chosen for it, or that of the day it was charged. */
    protected function month(): Attribute
    {
        return Attribute::get(fn (): Carbon => ($this->counts_in ?? $this->on)->copy()->startOfMonth())->withoutObjectCaching();
    }

    /** The name it goes by on a page. */
    protected function merchant(): Attribute
    {
        return Attribute::get(fn (): string => $this->merchant_name ?: $this->name);
    }

    /** @return array<string, mixed> */
    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'on' => $this->on->toDateString(),
            'month' => $this->month->format('Y-m'),
            'amount' => $this->amount,
            'name' => $this->name,
            'merchant' => $this->merchant,
            'merchant_key' => $this->merchant_key,
            'category' => $this->category,
            'is_pending' => $this->is_pending,
            'status' => $this->status,
            'flow_id' => $this->flow_id,
            'counter_holding_id' => $this->counter_holding_id,
            'guessed_as' => $this->guessed_as,
            'guess_reason' => $this->guess_reason,
            'is_user_choice' => $this->is_user_choice,
            'is_removed' => $this->removed_at !== null,
        ]);
    }

    // Scopes

    /** Unreviewed or approved and still at the bank. At a Glance waits for a pending one to post. */
    public function scopeOnlyCounted(Builder $query): void
    {
        $query->whereNull('removed_at')->whereIn('status', ['unreviewed', 'approved']);
    }

    /** Up for review and posted: a pending one can't be approved yet. */
    public function scopeOnlyReviewable(Builder $query): void
    {
        $query->where('status', 'unreviewed')->where('is_pending', false)->whereNull('removed_at');
    }

    /** Counted in the month. */
    public function scopeOnlyIn(Builder $query, Carbon $month): void
    {
        $query->onlyCountedBetween($month->copy()->startOfMonth(), $month->copy()->startOfMonth()->addMonth());
    }

    /** Counted in the months from one first of a month up to, not including, another. */
    public function scopeOnlyCountedBetween(Builder $query, Carbon $from, Carbon $until): void
    {
        $isWithin = fn (Builder $query, string $column) => $query->where($column, '>=', $from->toDateString())->where($column, '<', $until->toDateString());

        $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $isWithin($query->whereNull('counts_in'), 'on'))
            ->orWhere(fn (Builder $query) => $isWithin($query, 'counts_in')));
    }

    public function scopeInDefaultOrder(Builder $query): void
    {
        $query->orderByDesc('on')->orderByDesc('id');
    }

    // Relationships

    /** @return BelongsTo<PlaidAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(PlaidAccount::class, 'plaid_account_id');
    }

    /** @return BelongsTo<Flow, $this> */
    public function flow(): BelongsTo
    {
        return $this->belongsTo(Flow::class);
    }

    /** @return BelongsTo<TaxPayment, $this> */
    public function taxPayment(): BelongsTo
    {
        return $this->belongsTo(TaxPayment::class);
    }

    /** @return BelongsTo<Holding, $this> */
    public function counterHolding(): BelongsTo
    {
        return $this->belongsTo(Holding::class);
    }

    /** @return BelongsTo<TransactionMatch, $this> */
    public function transactionMatch(): BelongsTo
    {
        return $this->belongsTo(TransactionMatch::class);
    }
}
