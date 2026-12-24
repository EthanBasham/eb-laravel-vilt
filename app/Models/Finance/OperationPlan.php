<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use Database\Factories\Finance\OperationPlanFactory;

/**
 * A whole plan for the household: the fleet run on one outlook, with a
 * retirement age and up to one strategy of each kind, all against the same
 * money, so plans can be set side by side.
 *
 * It names live strategies: an edit to one reaches every plan using it. Any
 * may be left out, which is as entered — and, for Roth conversions, none.
 * The plan's outlook, age and claim replace any set on its withdrawal
 * strategy. Removing a strategy leaves its plans as entered.
 *
 * Its health premium is paid from retirement until Medicare: null is not
 * set, 0 is none needed.
 *
 * A real estate strategy buys rentals with the plan's own taxable savings
 * until retirement, leaving `purchase_cushion` of them alone.
 *
 * Scenarios are switched on for a plan one by one: a new one has none.
 *
 * It holds settings only; the figures are worked out by OperationPlanBoard.
 *
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'name', 'outlook_id', 'retirement_age', 'health_premium', 'social_security_strategy_id', 'withdrawal_strategy_id', 'conversion_strategy_id', 'savings_strategy_id', 'real_estate_strategy_id', 'purchase_cushion'])]
class OperationPlan extends OwnedModel
{
    /** @use HasFactory<OperationPlanFactory> */
    use HasFactory;

    protected $table = 'fin_operation_plans';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'outlook_id' => 'integer',
            'retirement_age' => 'integer',
            'health_premium' => 'float',
            'social_security_strategy_id' => 'integer',
            'withdrawal_strategy_id' => 'integer',
            'conversion_strategy_id' => 'integer',
            'savings_strategy_id' => 'integer',
            'real_estate_strategy_id' => 'integer',
            'purchase_cushion' => 'float',
        ];
    }

    /** Whether the user can keep another: every plan kept is compared. */
    public static function hasRoomFor(User $user): bool
    {
        return static::query()->onlyOwnedBy($user)->count() < (int) config('finance.operation_plans.max');
    }

    /**
     * The names of the plans using each outlook or strategy, by its id, for
     * a page to say what removing one would change.
     *
     * @param  string  $column  The plan's column that names it, such as `outlook_id`.
     * @return array<int, list<string>>
     */
    public static function namesBy(User $user, string $column): array
    {
        return static::query()->onlyOwnedBy($user)->whereNotNull($column)->inDefaultOrder()->get()
            ->groupBy($column)
            ->map(fn ($plans): array => $plans->pluck('name')->all())
            ->all();
    }

    /** A saved copy, its scenarios switched on too, to try a variation on. */
    public function duplicate(): static
    {
        return DB::transaction(function (): static {
            $copy = $this->replicate()->fill(['name' => static::copyName($this->name)]);
            $copy->save();
            $copy->scenarios()->attach($this->scenarios()->allRelatedIds());

            return $copy;
        });
    }

    /** The settings as saved, nulls and all: what the edit form is filled from. */
    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'name' => $this->name,
            'outlook_id' => $this->outlook_id,
            'retirement_age' => $this->retirement_age,
            'health_premium' => $this->health_premium,
            'social_security_strategy_id' => $this->social_security_strategy_id,
            'withdrawal_strategy_id' => $this->withdrawal_strategy_id,
            'conversion_strategy_id' => $this->conversion_strategy_id,
            'savings_strategy_id' => $this->savings_strategy_id,
            'real_estate_strategy_id' => $this->real_estate_strategy_id,
            'purchase_cushion' => $this->purchase_cushion,
        ]);
    }

    // Scopes

    /** As added, so a new plan takes the next column and the next colour. */
    public function scopeInDefaultOrder(Builder $query): Builder
    {
        return $query->orderBy('id');
    }

    // Relationships

    /** @return BelongsTo<ConversionStrategy, $this> */
    public function conversionStrategy(): BelongsTo
    {
        return $this->belongsTo(ConversionStrategy::class);
    }

    /** @return BelongsTo<Outlook, $this> */
    public function outlook(): BelongsTo
    {
        return $this->belongsTo(Outlook::class);
    }

    /** @return BelongsTo<RealEstateStrategy, $this> */
    public function realEstateStrategy(): BelongsTo
    {
        return $this->belongsTo(RealEstateStrategy::class);
    }

    /** @return BelongsTo<SavingsStrategy, $this> */
    public function savingsStrategy(): BelongsTo
    {
        return $this->belongsTo(SavingsStrategy::class);
    }

    /** @return BelongsToMany<Scenario, $this> */
    public function scenarios(): BelongsToMany
    {
        return $this->belongsToMany(Scenario::class, 'fin_operation_plan_scenario')->inDefaultOrder();
    }

    /** @return BelongsTo<SocialSecurityStrategy, $this> */
    public function socialSecurityStrategy(): BelongsTo
    {
        return $this->belongsTo(SocialSecurityStrategy::class);
    }

    /** @return BelongsTo<WithdrawalStrategy, $this> */
    public function withdrawalStrategy(): BelongsTo
    {
        return $this->belongsTo(WithdrawalStrategy::class);
    }
}
