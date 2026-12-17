<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\DB;
use Database\Factories\Finance\ArmadaFactory;

/**
 * A named part of the fleet: the holdings that belong together, with the
 * income and expenses that come with them — "Real estate", "Foundational",
 * "Retirement".
 *
 * It holds nothing but its name. What is in it is whatever points at it, and
 * what it comes to is worked out by ArmadaBoard. One of a user's armadas
 * may be the default, which forms opened elsewhere start a new row in.
 *
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'name', 'description', 'is_default'])]
class Armada extends OwnedModel
{
    /** @use HasFactory<ArmadaFactory> */
    use HasFactory;

    protected $table = 'fin_armadas';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }

    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'is_default' => $this->is_default,
        ]);
    }

    /**
     * Saves its name, description and whether it is the default. Made the
     * default, it takes that from whichever of the user's armadas had it.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function revise(array $attributes): void
    {
        DB::transaction(function () use ($attributes): void {
            $this->fill($attributes)->save();

            if ($this->is_default) {
                static::query()->where('user_id', $this->user_id)->whereKeyNot($this->id)->update(['is_default' => false]);
            }
        });
    }

    // Scopes

    public function scopeInDefaultOrder(Builder $query): Builder
    {
        return $query->orderBy('name')->orderBy('id');
    }
}
