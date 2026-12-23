<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use Database\Factories\Finance\RealEstateStrategyFactory;

/**
 * One way of building a rental portfolio: how each property is paid for
 * (cash, or a mortgage with so much down) and how many to stop at, whether
 * it borrows against what it owns to buy sooner, and when it sells a rental
 * into others by a 1031 exchange. Every strategy is run on the user's
 * RealEstatePlan.
 *
 * Settings only; the figures are worked out by RealEstateStrategizerBoard.
 *
 * @property-read string $description
 * @property-read array<string, mixed> $props
 */
#[Fillable([
    'user_id', 'name', 'financing', 'down_percent', 'max_properties', 'equity_source', 'equity_max_ltv', 'exchange_trigger', 'exchange_return',
    'exchange_hold_years', 'exchange_year', 'exchange_into',
])]
class RealEstateStrategy extends OwnedModel
{
    /** @use HasFactory<RealEstateStrategyFactory> */
    use HasFactory;

    protected $table = 'fin_real_estate_strategies';

    protected $attributes = ['equity_source' => 'none', 'exchange_trigger' => 'none'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'down_percent' => 'float',
            'max_properties' => 'integer',
            'equity_max_ltv' => 'float',
            'exchange_return' => 'float',
            'exchange_hold_years' => 'integer',
            'exchange_year' => 'integer',
        ];
    }

    /**
     * The strategies offered before any are built, so there is something to
     * compare: buying with cash, and buying with a quarter down.
     */
    public static function createStarters(User $user): void
    {
        DB::transaction(function () use ($user): void {
            foreach (config('finance.real_estate_strategizer.starters') as $starter) {
                static::query()->create(['user_id' => $user->id, ...$starter]);
            }
        });
    }

    /** Whether `$count` more strategies fit under the most compared at once. */
    public static function hasRoomFor(User $user, int $count = 1): bool
    {
        return static::query()->onlyOwnedBy($user)->count() + $count <= (int) config('finance.real_estate_strategizer.max_strategies');
    }

    /** What is said when there is no room for another. */
    public static function fullMessage(): string
    {
        $most = (int) config('finance.real_estate_strategizer.max_strategies');

        return "No more than {$most} strategies can be compared at once. Remove one first.";
    }

    /** A saved copy, to try a variation on. */
    public function duplicate(): static
    {
        $copy = $this->replicate()->fill(['name' => static::copyName($this->name)]);
        $copy->save();

        return $copy;
    }

    /** What it does, in a line: "25% down · up to 4 bought · refinances to 75%". */
    protected function description(): Attribute
    {
        return Attribute::get(function (): string {
            $percent = fn (?float $value): string => (round((float) $value, 2) + 0).'%';

            return implode(' · ', array_filter([
                $this->financing === 'cash' ? 'Pays cash' : "{$percent($this->down_percent)} down",
                $this->max_properties === null ? null : "up to {$this->max_properties} bought",
                match ($this->equity_source) {
                    'refinance' => "refinances to {$percent($this->equity_max_ltv)}",
                    'second' => "second loans to {$percent($this->equity_max_ltv)}",
                    default => null,
                },
                match ($this->exchange_trigger) {
                    'return' => "1031 below a {$percent($this->exchange_return)} return",
                    'year' => "1031 in {$this->exchange_year}",
                    default => null,
                },
            ]));
        });
    }

    /** The settings as saved, nulls and all: what the edit form is filled from. */
    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'name' => $this->name,
            'financing' => $this->financing,
            'down_percent' => $this->down_percent,
            'max_properties' => $this->max_properties,
            'equity_source' => $this->equity_source,
            'equity_max_ltv' => $this->equity_max_ltv,
            'exchange_trigger' => $this->exchange_trigger,
            'exchange_return' => $this->exchange_return,
            'exchange_hold_years' => $this->exchange_hold_years,
            'exchange_year' => $this->exchange_year,
            'exchange_into' => $this->exchange_into,
            'description' => $this->description,
        ]);
    }

    // Scopes

    /** As added, so a new strategy takes the next column and the next colour. */
    public function scopeInDefaultOrder(Builder $query): Builder
    {
        return $query->orderBy('id');
    }
}
