<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use Database\Factories\Finance\SavingsStrategyFactory;

/**
 * Where the household's saving goes while it works: steps, each an account
 * and what is paid into it over a range of months. An account with no step
 * for a month takes what it does today. Whatever is no longer paid in is
 * spare cash, which a plan saves in the taxable accounts.
 *
 * Used by Operation Plans only: no account's own contribution changes. What
 * it comes to year by year is worked out by SavingsSchedule.
 *
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'name'])]
class SavingsStrategy extends OwnedModel
{
    /** @use HasFactory<SavingsStrategyFactory> */
    use HasFactory;

    protected $table = 'fin_savings_strategies';

    /** Whether the user can keep another. */
    public static function hasRoomFor(User $user): bool
    {
        return static::query()->onlyOwnedBy($user)->count() < (int) config('finance.savings_strategies.max');
    }

    /**
     * Adds a strategy with its steps.
     *
     * @param  list<array<string, mixed>>  $steps
     */
    public static function saveFor(User $user, string $name, array $steps): self
    {
        return DB::transaction(function () use ($user, $name, $steps): self {
            $strategy = static::query()->create(['user_id' => $user->id, 'name' => $name]);
            $strategy->steps()->createMany($steps);

            return $strategy;
        });
    }

    /**
     * Renames it and puts these steps in place of its own.
     *
     * @param  list<array<string, mixed>>  $steps
     */
    public function revise(string $name, array $steps): void
    {
        DB::transaction(function () use ($name, $steps): void {
            $this->update(['name' => $name]);
            $this->steps()->delete();
            $this->steps()->createMany($steps);
        });
    }

    /** A saved copy, steps and all, to try a variation on. */
    public function duplicate(): self
    {
        return DB::transaction(function (): self {
            $copy = $this->replicate()->fill(['name' => static::copyName($this->name)]);
            $copy->save();
            $this->steps->each(fn (SavingsStep $step) => $step->replicate()->savingsStrategy()->associate($copy)->save());

            return $copy;
        });
    }

    /** The settings as saved: what the edit form is filled from. */
    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'name' => $this->name,
            'steps' => $this->steps->map->props->values()->all(),
        ]);
    }

    // Scopes

    public function scopeInDefaultOrder(Builder $query): Builder
    {
        return $query->orderBy('id');
    }

    // Relationships

    /** @return HasMany<SavingsStep, $this> */
    public function steps(): HasMany
    {
        return $this->hasMany(SavingsStep::class)->inDefaultOrder();
    }
}
