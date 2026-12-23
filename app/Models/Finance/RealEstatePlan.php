<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\User;
use Database\Factories\Finance\RealEstatePlanFactory;

/**
 * What every real estate strategy is run on: where it starts (the rental
 * flotillas and the accounts it draws on), the cash put towards it each
 * month, the property it buys more of, the loans on offer and the market.
 * One per user, shared by every strategy so a comparison is of what the
 * strategies decide, not of what each assumes.
 *
 * `flotilla_ids` null means every rental in the fleet; an empty list,
 * none. Inflation is the outlook's (`outlook_id`; null is as entered), and a
 * blank appreciation or rent growth follows the fleet and inflation
 * (RealEstateStrategizerBoard).
 *
 * @property-read array<string, mixed> $props
 */
#[Fillable([
    'user_id', 'outlook_id', 'years', 'flotilla_ids', 'account_ids', 'starting_cash', 'monthly_contribution', 'cash_yield', 'reserve_months',
    'price', 'monthly_rent', 'property_tax', 'insurance', 'monthly_hoa', 'maintenance_percent', 'management_percent', 'vacancy_rate',
    'closing_percent', 'mortgage_rate', 'term_years', 'refinance_percent', 'second_rate', 'second_term_years', 'minimum_dscr', 'selling_percent',
    'appreciation', 'rent_growth', 'stress_appreciation', 'stress_rates', 'stress_rent', 'metric',
])]
class RealEstatePlan extends OwnedModel
{
    /** @use HasFactory<RealEstatePlanFactory> */
    use HasFactory;

    protected $table = 'fin_real_estate_plans';

    /** The money and rate fields: what the form sends and the props carry. */
    public const FIELDS = [
        'years', 'starting_cash', 'monthly_contribution', 'cash_yield', 'reserve_months', 'price', 'monthly_rent', 'property_tax',
        'insurance', 'monthly_hoa', 'maintenance_percent', 'management_percent', 'vacancy_rate', 'closing_percent', 'mortgage_rate',
        'term_years', 'refinance_percent', 'second_rate', 'second_term_years', 'minimum_dscr', 'selling_percent', 'appreciation',
        'rent_growth', 'stress_appreciation', 'stress_rates', 'stress_rent',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'years' => 'integer',
            'flotilla_ids' => 'array',
            'account_ids' => 'array',
            'starting_cash' => 'float',
            'monthly_contribution' => 'float',
            'cash_yield' => 'float',
            'reserve_months' => 'integer',
            'price' => 'float',
            'monthly_rent' => 'float',
            'property_tax' => 'float',
            'insurance' => 'float',
            'monthly_hoa' => 'float',
            'maintenance_percent' => 'float',
            'management_percent' => 'float',
            'vacancy_rate' => 'float',
            'closing_percent' => 'float',
            'mortgage_rate' => 'float',
            'term_years' => 'integer',
            'refinance_percent' => 'float',
            'second_rate' => 'float',
            'second_term_years' => 'integer',
            'minimum_dscr' => 'float',
            'selling_percent' => 'float',
            'appreciation' => 'float',
            'rent_growth' => 'float',
            'stress_appreciation' => 'float',
            'stress_rates' => 'float',
            'stress_rent' => 'float',
        ];
    }

    /**
     * This user's plan, or an unsaved one on the defaults. Not
     * firstOrCreate: a GET should not write a row just because someone
     * looked.
     */
    public static function for(User $user): self
    {
        return static::query()->onlyOwnedBy($user)->first()
            ?? new static(['user_id' => $user->id, ...config('finance.real_estate_strategizer.plan')]);
    }

    /**
     * Saves these settings on the user's plan, making it — on the defaults
     * for anything not given — if this is the first thing saved.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function saveFor(User $user, array $attributes): self
    {
        $plan = static::for($user);
        $plan->fill($attributes)->save();

        return $plan;
    }

    /** The settings as saved, nulls and all: what the edit form is filled from. */
    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            ...collect(self::FIELDS)->mapWithKeys(fn (string $field): array => [$field => $this->{$field}])->all(),
            'outlook_id' => $this->outlook_id,
            'flotilla_ids' => $this->flotilla_ids,
            'account_ids' => $this->account_ids ?? [],
            'metric' => $this->metric,
        ]);
    }

    // Relationships

    /** @return BelongsTo<Outlook, $this> */
    public function outlook(): BelongsTo
    {
        return $this->belongsTo(Outlook::class);
    }
}
