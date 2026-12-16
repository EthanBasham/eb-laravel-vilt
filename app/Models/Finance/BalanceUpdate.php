<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Database\Factories\Finance\BalanceUpdateFactory;

/**
 * One quick balance update, kept: the fleet's totals at that moment, each
 * account's balance, and the net worth projected from it month by month
 * ("Y-m" => amount). The latest update in a month is that month's actual
 * net worth; the earlier ones stay to be looked back on.
 *
 * Written by BalanceRecorder, which also sets the holdings' balances.
 *
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'taken_at', 'assets', 'liabilities', 'net_worth', 'projection', 'note'])]
class BalanceUpdate extends OwnedModel
{
    /** @use HasFactory<BalanceUpdateFactory> */
    use HasFactory;

    protected $table = 'fin_balance_updates';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'taken_at' => 'datetime',
            'assets' => 'float',
            'liabilities' => 'float',
            'net_worth' => 'float',
            'projection' => 'array',
        ];
    }

    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'taken_at' => $this->taken_at->toIso8601String(),
            'assets' => $this->assets,
            'liabilities' => $this->liabilities,
            'net_worth' => $this->net_worth,
            'note' => $this->note,
        ]);
    }

    // Scopes

    /** @param  Builder<BalanceUpdate>  $query */
    public function scopeInDefaultOrder(Builder $query): void
    {
        $query->orderBy('taken_at')->orderBy('id');
    }

    // Relationships

    /** @return HasMany<BalanceUpdateLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BalanceUpdateLine::class);
    }
}
