<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use Database\Factories\Finance\SocialSecurityEarningFactory;

/**
 * One past year of a person's Social Security earnings, as their statement
 * gives it. `person` is `self` (the profile's owner) or `spouse`.
 *
 * Only years before this one are kept: the projector works out this year
 * and those to come from the income flows, under an outlook.
 */
#[Fillable(['user_id', 'person', 'year', 'amount'])]
class SocialSecurityEarning extends OwnedModel
{
    /** @use HasFactory<SocialSecurityEarningFactory> */
    use HasFactory;

    /** Whose record a row can be on. */
    public const PEOPLE = ['self', 'spouse'];

    protected $table = 'fin_social_security_earnings';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'amount' => 'float',
        ];
    }

    /**
     * A person's record, year => amount, in year order.
     *
     * @return array<int, float>
     */
    public static function recordFor(User $user, string $person): array
    {
        return static::query()->onlyOwnedBy($user)->onlyFor($person)->orderBy('year')->pluck('amount', 'year')
            ->map(fn (mixed $amount): float => (float) $amount)
            ->all();
    }

    /**
     * Saves a person's record whole: each year given is written, and any
     * year left out (or given as null) is removed.
     *
     * @param  array<int|string, float|int|string|null>  $amounts  year => amount
     */
    public static function replaceFor(User $user, string $person, array $amounts): void
    {
        $amounts = array_filter($amounts, fn (mixed $amount): bool => $amount !== null && $amount !== '');

        DB::transaction(function () use ($user, $person, $amounts): void {
            static::query()->onlyOwnedBy($user)->onlyFor($person)->whereNotIn('year', array_keys($amounts))->delete();

            foreach ($amounts as $year => $amount) {
                static::query()->updateOrCreate(
                    ['user_id' => $user->id, 'person' => $person, 'year' => (int) $year],
                    ['amount' => round((float) $amount, 2)],
                );
            }
        });
    }

    // Scopes

    /** @param  Builder<SocialSecurityEarning>  $query */
    public function scopeOnlyFor(Builder $query, string $person): void
    {
        $query->where('person', $person);
    }
}
