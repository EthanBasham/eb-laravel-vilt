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
 * (cash, or a mortgage with so much down) and how many to stop at. Every
 * strategy is run on the user's RealEstatePlan.
 *
 * Settings only; the figures are worked out by RealEstateStrategizerBoard.
 *
 * @property-read string $description
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'name', 'financing', 'down_percent', 'max_properties'])]
class RealEstateStrategy extends OwnedModel
{
    /** @use HasFactory<RealEstateStrategyFactory> */
    use HasFactory;

    protected $table = 'fin_real_estate_strategies';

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

    /** What it does, in a line: "25% down · up to 4 properties". */
    protected function description(): Attribute
    {
        return Attribute::get(function (): string {
            $buys = $this->financing === 'cash' ? 'Pays cash' : "{$this->formattedPercent()}% down";

            return $this->max_properties === null ? $buys : "{$buys} · up to {$this->max_properties} bought";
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
            'description' => $this->description,
        ]);
    }

    private function formattedPercent(): string
    {
        return rtrim(rtrim(number_format((float) $this->down_percent, 2, '.', ''), '0'), '.');
    }

    // Scopes

    /** As added, so a new strategy takes the next column and the next colour. */
    public function scopeInDefaultOrder(Builder $query): Builder
    {
        return $query->orderBy('id');
    }
}
