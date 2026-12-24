<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use App\Models\User;
use Database\Factories\Finance\ScenarioFactory;

/**
 * Something that might happen on a date — a house or a car bought, a child, a
 * job lost, a windfall, a property sold or a home rented out — to be switched on for an Operation Plan. It is in no
 * record of the fleet's, and only the plans it is on count it.
 *
 * Money is in today's dollars. What a kind asks for is in
 * `finance.scenario_kinds`; everything else is null. What it does to a plan is
 * worked out by ScenarioEvents.
 *
 * @property Carbon $starts_on The first of its month.
 * @property-read bool $is_past
 * @property-read string $kind_label
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'name', 'kind', 'starts_on', 'price', 'down_percent', 'loan_rate', 'loan_months', 'value_growth_rate', 'upfront_cost', 'monthly_cost', 'months', 'replaces_flow_id', 'loses_all_pay', 'lost_flow_id', 'interim_monthly_income', 'pay_after_percent', 'windfall_amount', 'windfall_taxation', 'holding_id', 'selling_percent', 'cost_basis', 'is_own_home', 'monthly_rent', 'vacancy_percent'])]
class Scenario extends OwnedModel
{
    /** @use HasFactory<ScenarioFactory> */
    use HasFactory;

    protected $table = 'fin_scenarios';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'price' => 'float',
            'down_percent' => 'float',
            'loan_rate' => 'float',
            'loan_months' => 'integer',
            'value_growth_rate' => 'float',
            'upfront_cost' => 'float',
            'monthly_cost' => 'float',
            'months' => 'integer',
            'replaces_flow_id' => 'integer',
            'loses_all_pay' => 'boolean',
            'lost_flow_id' => 'integer',
            'interim_monthly_income' => 'float',
            'pay_after_percent' => 'float',
            'windfall_amount' => 'float',
            'holding_id' => 'integer',
            'selling_percent' => 'float',
            'cost_basis' => 'float',
            'is_own_home' => 'boolean',
            'monthly_rent' => 'float',
            'vacancy_percent' => 'float',
        ];
    }

    /** Whether the user can keep another. */
    public static function hasRoomFor(User $user): bool
    {
        return static::query()->onlyOwnedBy($user)->count() < (int) config('finance.scenarios.max');
    }

    /**
     * How many months of a year fall within `$months` of its start, or, with
     * none given, on or after it.
     */
    public function monthsIn(int $year, ?int $months = null): int
    {
        // Months are counted from the start of the year.
        $from = ($this->starts_on->year - $year) * 12 + $this->starts_on->month - 1;

        return max(0, min(12, $months === null ? 12 : $from + $months) - max(0, $from));
    }

    /** Whether its month has gone by: it is in the fleet by now, or it never happened. */
    protected function isPast(): Attribute
    {
        return Attribute::get(fn (): bool => $this->starts_on->lt(today()->startOfMonth()));
    }

    protected function kindLabel(): Attribute
    {
        return Attribute::get(fn (): string => config("finance.scenario_kinds.{$this->kind}.label", $this->kind));
    }

    /** The settings as saved, nulls and all: what the edit form is filled from. */
    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            ...$this->only(['id', 'name', 'kind', 'kind_label', 'price', 'down_percent', 'loan_rate', 'loan_months', 'value_growth_rate', 'upfront_cost', 'monthly_cost', 'months', 'replaces_flow_id', 'loses_all_pay', 'lost_flow_id', 'interim_monthly_income', 'pay_after_percent', 'windfall_amount', 'windfall_taxation', 'holding_id', 'selling_percent', 'cost_basis', 'is_own_home', 'monthly_rent', 'vacancy_percent', 'is_past']),
            'starts_on' => $this->starts_on->format('Y-m'),
        ]);
    }

    // Scopes

    /** By date, as they would happen. */
    public function scopeInDefaultOrder(Builder $query): Builder
    {
        return $query->orderBy('starts_on')->orderBy('id');
    }

    // Relationships

    /** @return BelongsTo<Holding, $this> */
    public function holding(): BelongsTo
    {
        return $this->belongsTo(Holding::class);
    }

    /** @return BelongsTo<Flow, $this> */
    public function lostFlow(): BelongsTo
    {
        return $this->belongsTo(Flow::class);
    }

    /** @return BelongsToMany<OperationPlan, $this> */
    public function operationPlans(): BelongsToMany
    {
        return $this->belongsToMany(OperationPlan::class, 'fin_operation_plan_scenario');
    }

    /** @return BelongsTo<Flow, $this> */
    public function replacesFlow(): BelongsTo
    {
        return $this->belongsTo(Flow::class);
    }
}
