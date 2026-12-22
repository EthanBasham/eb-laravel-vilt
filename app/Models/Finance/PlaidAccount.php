<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Database\Factories\Finance\PlaidAccountFactory;

/**
 * One account at a bank connected through Plaid, with the balance Plaid last
 * gave for it (`current_balance`, as of `balance_at`) and the holding the
 * user matched it to. A card's or a loan's balance is what is owed, positive,
 * as a liability's balance is here.
 *
 * Its balance only fills in the quick balance update (`fill_balance`): the
 * holding's own balance changes when that update is saved, never here.
 *
 * @property-read string|null $suggested_type
 * @property-read float|null $fill_balance
 * @property-read string $label
 * @property-read string $source
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'plaid_item_id', 'holding_id', 'account_id', 'name', 'official_name', 'mask', 'type', 'subtype', 'current_balance', 'available_balance', 'currency', 'balance_at'])]
class PlaidAccount extends OwnedModel
{
    /** @use HasFactory<PlaidAccountFactory> */
    use HasFactory;

    /**
     * The holding type a Plaid account most likely is, by Plaid's type and
     * subtype; the type's own entry when its subtype isn't listed.
     */
    private const HOLDING_TYPES = [
        'depository' => ['checking' => 'checking', 'hsa' => 'hsa', '*' => 'savings'],
        'credit' => ['*' => 'credit_card'],
        'loan' => ['mortgage' => 'mortgage', 'home equity' => 'heloc', 'auto' => 'auto_loan', 'student' => 'student_loan', '*' => 'personal_loan'],
        'investment' => ['hsa' => 'hsa', 'brokerage' => 'brokerage', 'crypto exchange' => 'crypto', 'non-taxable brokerage account' => 'brokerage', '*' => 'retirement'],
        'brokerage' => ['*' => 'brokerage'],
    ];

    protected $table = 'fin_plaid_accounts';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'current_balance' => 'float',
            'available_balance' => 'float',
            'balance_at' => 'datetime',
        ];
    }

    protected function suggestedType(): Attribute
    {
        return Attribute::get(function (): ?string {
            $types = self::HOLDING_TYPES[$this->type] ?? null;

            if ($types === null) {
                return null;
            }

            return $types[$this->subtype] ?? $types['*'];
        });
    }

    /**
     * What the quick balance update is filled in with: the current balance,
     * never below nothing (a card paid past its balance owes nothing).
     */
    protected function fillBalance(): Attribute
    {
        return Attribute::get(fn (): ?float => $this->current_balance === null ? null : max(0.0, round($this->current_balance, 2)));
    }

    protected function label(): Attribute
    {
        return Attribute::get(fn (): string => $this->mask ? "{$this->name} ••{$this->mask}" : $this->name);
    }

    /**
     * The account named with its bank: "Chase Checking ••0000".
     */
    protected function source(): Attribute
    {
        return Attribute::get(fn (): string => trim(($this->item->institution_name ?? '').' '.$this->label));
    }

    /**
     * Whether Plaid's balance is later news than the holding's own: from a
     * day after the holding's balance_on, or that same day but after the
     * holding was last saved. An undated holding balance is always older.
     */
    public function isNewerThan(Holding $holding): bool
    {
        if ($this->balance_at === null) {
            return false;
        }

        if ($holding->balance_on === null) {
            return true;
        }

        $day = $this->balance_at->copy()->startOfDay();

        if ($day->gt($holding->balance_on)) {
            return true;
        }

        return $day->eq($holding->balance_on) && $holding->updated_at !== null && $holding->updated_at->lt($this->balance_at);
    }

    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'holding_id' => $this->holding_id,
            'name' => $this->name,
            'official_name' => $this->official_name,
            'mask' => $this->mask,
            'label' => $this->label,
            'type' => $this->type,
            'subtype' => $this->subtype,
            'suggested_type' => $this->suggested_type,
            'current_balance' => $this->current_balance,
            'available_balance' => $this->available_balance,
            'balance_at' => $this->balance_at?->toIso8601String(),
        ]);
    }

    // Relationships

    /** @return BelongsTo<PlaidItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(PlaidItem::class, 'plaid_item_id');
    }

    /** @return BelongsTo<Holding, $this> */
    public function holding(): BelongsTo
    {
        return $this->belongsTo(Holding::class);
    }

    /** @return HasMany<BankTransaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(BankTransaction::class, 'plaid_account_id');
    }
}
