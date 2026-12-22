<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Database\Factories\Finance\PlaidItemFactory;

/**
 * A bank login connected through Plaid — what Plaid calls an Item. Its
 * `access_token` reads the bank and is kept encrypted, hidden from every
 * array and never sent to a page. `status` is how the last refresh went:
 * `ok`, `login_required` (the bank wants the user to sign in again, through
 * Link's update mode) or `error`, with Plaid's `error_code`.
 *
 * Written by PlaidConnections, which is the only caller of PlaidClient.
 *
 * @property-read bool $needs_login
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'item_id', 'access_token', 'institution_id', 'institution_name', 'status', 'error_code', 'refreshed_at', 'transactions_cursor'])]
#[Hidden(['access_token', 'transactions_cursor'])]
class PlaidItem extends OwnedModel
{
    /** @use HasFactory<PlaidItemFactory> */
    use HasFactory;

    public const STATUSES = ['ok', 'login_required', 'error'];

    protected $table = 'fin_plaid_items';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refreshed_at' => 'datetime',
        ];
    }

    protected function needsLogin(): Attribute
    {
        return Attribute::get(fn (): bool => $this->status === 'login_required');
    }

    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'institution_name' => $this->institution_name ?? 'Bank',
            'status' => $this->status,
            'error_code' => $this->error_code,
            'needs_login' => $this->needs_login,
            'refreshed_at' => $this->refreshed_at?->toIso8601String(),
        ]);
    }

    // Relationships

    /** @return HasMany<PlaidAccount, $this> */
    public function accounts(): HasMany
    {
        return $this->hasMany(PlaidAccount::class);
    }
}
