<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use Database\Factories\Finance\HoldingFactory;

/**
 * One row of the fleet: an asset or a liability.
 *
 * A holding can be compound: a retirement account holding several brokerage
 * accounts is a parent row with a child row for each (`parent_id`). A parent
 * with children is worth their sum, grows at their blended rate, and takes
 * their contributions; its own balance, rate and contribution are ignored
 * while it has any. A child is taxed as its parent is.
 *
 * `value`, `expected_rate` and `contribution` read the children and the
 * positions, so load both before reading any of them across a list —
 * Fleet::holdings() does.
 *
 * @property-read bool $has_own_name
 * @property-read bool $is_compound
 * @property-read float $contribution
 * @property-read string $full_name
 * @property-read bool $is_asset
 * @property-read float $value
 * @property-read float $signed_value
 * @property-read ?float $available_credit
 * @property-read ?float $credit_utilization
 * @property-read float $expected_rate
 * @property-read array{interest: float, dividends: float} $income_yield
 * @property-read string $type_label
 * @property-read string $group
 * @property-read string $tax_treatment
 * @property-read bool $is_investable
 * @property-read ?int $armada_key
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'armada_id', 'parent_id', 'flotilla_id', 'side', 'type', 'plan_type', 'tax_type', 'name', 'institution', 'balance', 'credit_limit', 'is_liquid', 'annual_rate', 'follows_market', 'monthly_contribution', 'secured_by_id', 'notes'])]
class Holding extends OwnedModel
{
    /** @use HasFactory<HoldingFactory> */
    use HasFactory;

    protected $table = 'fin_holdings';

    /**
     * The columns a holding's name is read from: a query that selects only
     * these still reads a built name correctly.
     *
     * @var list<string>
     */
    public const NAMING_COLUMNS = ['id', 'name', 'type', 'plan_type', 'tax_type', 'institution'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'balance' => 'float',
            'credit_limit' => 'float',
            'is_liquid' => 'boolean',
            'annual_rate' => 'float',
            'follows_market' => 'boolean',
            'monthly_contribution' => 'float',
        ];
    }

    /**
     * The name given, or for a type whose name is optional and was left
     * blank, one built from what is known about it: its institution and its
     * type label, which for a retirement account is its tax treatment and
     * plan — "Fidelity Roth IRA", "Traditional 401(k)", "HSA". Built on each
     * read, so it follows those facts when they change.
     */
    protected function name(): Attribute
    {
        return Attribute::get(function (?string $value): string {
            if ($value !== null) {
                return $value;
            }

            return trim("{$this->institution} {$this->type_label}");
        });
    }

    /** Whether the name was typed in rather than built. */
    protected function hasOwnName(): Attribute
    {
        return Attribute::get(fn (): bool => ($this->attributes['name'] ?? null) !== null);
    }

    protected function isAsset(): Attribute
    {
        return Attribute::get(fn (): bool => $this->side === 'asset');
    }

    /** Whether other holdings sit inside this one. */
    protected function isCompound(): Attribute
    {
        return Attribute::get(fn (): bool => $this->children->isNotEmpty());
    }

    /**
     * What the holding is worth: the sum of the accounts inside it when it is
     * compound, else the sum of its positions when it has any, else its own
     * balance.
     */
    protected function value(): Attribute
    {
        return Attribute::get(function (): float {
            if ($this->is_compound) {
                return (float) $this->children->sum->value;
            }

            if ($this->positions->isNotEmpty()) {
                return (float) $this->positions->sum('value');
            }

            return $this->balance;
        });
    }

    /**
     * What it pays out a year, as percentages of its value, split by how
     * each part is taxed: interest and qualified dividends. Weighted by value
     * across its accounts or positions, as expected_rate is; with neither,
     * from its type and its own rate.
     */
    protected function incomeYield(): Attribute
    {
        return Attribute::get(function (): array {
            $inside = $this->is_compound ? $this->children : $this->positions;
            $total = (float) $inside->sum('value');

            if ($total > 0) {
                return [
                    'interest' => $inside->sum(fn (self|Position $part): float => $part->value * $part->income_yield['interest']) / $total,
                    'dividends' => $inside->sum(fn (self|Position $part): float => $part->value * $part->income_yield['dividends']) / $total,
                ];
            }

            return self::yieldFrom(config("finance.holding_types.{$this->type}.yield", 0.0), $this->annual_rate);
        });
    }

    /**
     * A configured yield read against the return it is part of: 'all' is
     * the whole return as interest, a number that much of it as qualified
     * dividends. Never more than the return, nor less than nothing.
     *
     * @return array{interest: float, dividends: float}
     */
    public static function yieldFrom(string|float|int $yield, float $return): array
    {
        $return = max(0.0, $return);

        if ($yield === 'all') {
            return ['interest' => $return, 'dividends' => 0.0];
        }

        return ['interest' => 0.0, 'dividends' => min((float) $yield, $return)];
    }

    /** Positive for an asset, negative for a liability — what it adds to net worth. */
    protected function signedValue(): Attribute
    {
        return Attribute::get(fn (): float => $this->is_asset ? $this->value : -$this->value);
    }

    /**
     * Sets many of the user's balances at once, all or none. Only rows whose
     * balance changed are written, so an untouched one keeps its updated_at.
     * Returns how many changed.
     *
     * @param  array<int, float>  $balances  New balance by holding id.
     */
    public static function recordBalances(User $user, array $balances): int
    {
        return DB::transaction(function () use ($user, $balances): int {
            $changed = 0;

            static::query()->onlyOwnedBy($user)->whereKey(array_keys($balances))->get()
                ->each(function (self $holding) use ($balances, &$changed): void {
                    $holding->balance = $balances[$holding->id];

                    if ($holding->isDirty('balance')) {
                        $holding->save();
                        $changed++;
                    }
                });

            return $changed;
        });
    }

    /**
     * What is left to borrow on a debt with a limit: the limit less what is
     * owed, never below nothing for a card run over it. Null with no limit.
     */
    protected function availableCredit(): Attribute
    {
        return Attribute::get(function (): ?float {
            if ($this->credit_limit === null) {
                return null;
            }

            return round(max(0.0, $this->credit_limit - $this->value), 2);
        });
    }

    /**
     * How much of the limit is in use, as a percentage — past 100 for a card
     * run over it. Null with no limit, or a limit of nothing.
     */
    protected function creditUtilization(): Attribute
    {
        return Attribute::get(function (): ?float {
            if (! $this->credit_limit) {
                return null;
            }

            return round($this->value / $this->credit_limit * 100, 1);
        });
    }

    /**
     * The annual rate the projector should use. For a compound holding, its
     * children's rates weighted by value. One that follows the market grows
     * at the owner's market return, whatever its positions say. Otherwise the
     * positions' returns net of their expense ratios, weighted by value, when
     * there are positions; the holding's own rate when there are none (or
     * when they are worth nothing, which would otherwise divide by zero).
     *
     * The market return is the profile's. A tool run under an outlook that
     * means to use the outlook's market return instead must ask for it.
     */
    protected function expectedRate(): Attribute
    {
        return Attribute::get(function (): float {
            if ($this->is_compound) {
                $inside = $this->value;

                if ($inside > 0) {
                    return $this->children->sum(fn (self $child): float => $child->value * $child->expected_rate) / $inside;
                }

                return $this->annual_rate;
            }

            if ($this->follows_market) {
                return ($this->profile ?? new Profile)->market_return_rate;
            }

            $total = (float) $this->positions->sum('value');

            if ($total > 0) {
                return $this->positions->sum(fn (Position $position): float => $position->value * $position->net_return) / $total;
            }

            return $this->annual_rate;
        });
    }

    /**
     * What goes in (or, for a debt, is paid) each month: the children's
     * contributions for a compound holding, its own otherwise.
     */
    protected function contribution(): Attribute
    {
        return Attribute::get(function (): float {
            if ($this->is_compound) {
                return (float) $this->children->sum->contribution;
            }

            return $this->monthly_contribution;
        });
    }

    /**
     * The interest a loan charges each calendar year from this one to
     * `$lastYear`, paid down month by month by its monthly payment from
     * today's balance: what a rental's mortgage interest deduction comes to.
     * This year counts all twelve months from today's balance, as the rest
     * of a year's run rate does. Nothing once it is paid off.
     *
     * @return array<int, float>
     */
    public function interestByYear(int $lastYear): array
    {
        $balance = abs((float) $this->balance);
        $monthlyRate = (float) $this->annual_rate / 100 / 12;
        $payment = (float) $this->contribution;
        $years = [];

        for ($year = now()->year; $year <= $lastYear; $year++) {
            $years[$year] = 0.0;

            for ($month = 0; $month < 12 && $balance > 0; $month++) {
                $interest = $balance * $monthlyRate;
                $years[$year] += $interest;
                $balance = max(0.0, $balance + $interest - $payment);
            }

            $years[$year] = round($years[$year], 2);
        }

        return $years;
    }

    /**
     * Sets the monthly contribution to what the paycheck lines paid into it
     * come to a month today — a 401(k) deduction and the employer's match,
     * say. With none left, nothing is paid in by payroll any more.
     */
    public function syncPayrollContribution(): void
    {
        $lines = $this->paycheckLines()->with('flow.paycheckLines')->get();

        $this->update(['monthly_contribution' => round((float) $lines->sum->current_monthly_amount, 2)]);
    }

    /** "Work 401(k) › Fidelity account" for a child; the plain name otherwise. */
    protected function fullName(): Attribute
    {
        return Attribute::get(fn (): string => $this->parent ? "{$this->parent->name} › {$this->name}" : $this->name);
    }

    /**
     * A retirement account reads as its two facts — "Roth IRA", "Traditional
     * 401(k)" — rather than as the bare type.
     */
    protected function typeLabel(): Attribute
    {
        return Attribute::get(function (): string {
            if ($this->plan_type && $this->tax_type) {
                return config("finance.retirement_tax_types.{$this->tax_type}.label", $this->tax_type)
                    .' '.config("finance.retirement_plans.{$this->plan_type}.label", $this->plan_type);
            }

            return config("finance.holding_types.{$this->type}.label", $this->type);
        });
    }

    protected function group(): Attribute
    {
        return Attribute::get(fn (): string => config("finance.holding_types.{$this->type}.group", 'Other'));
    }

    /**
     * How money inside is taxed: `deferred`, `free` or `taxable`.
     *
     * An account inside another is taxed as the outer one is — a brokerage
     * account held in a Roth IRA is Roth money. A retirement account goes by
     * its own `tax_type`. Everything else goes by its type.
     */
    protected function taxTreatment(): Attribute
    {
        return Attribute::get(function (): string {
            if ($this->parent) {
                return $this->parent->tax_treatment;
            }

            return config("finance.retirement_tax_types.{$this->tax_type}.tax")
                ?? config("finance.holding_types.{$this->type}.tax", 'taxable');
        });
    }

    /** Whether the Portfolio Projector and the retirement tools pick it up. */
    protected function isInvestable(): Attribute
    {
        return Attribute::get(function (): bool {
            if ($this->parent) {
                return $this->parent->is_investable;
            }

            return (bool) config("finance.holding_types.{$this->type}.investable", false);
        });
    }

    /**
     * The armada the holding sails in. An account inside another goes where
     * the outer one goes, whatever its own column says.
     */
    protected function armadaKey(): Attribute
    {
        return Attribute::get(fn (): ?int => $this->parent ? $this->parent->armada_id : $this->armada_id);
    }

    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'side' => $this->side,
            'armada_id' => $this->armada_key,
            'parent_id' => $this->parent_id,
            'flotilla_id' => $this->flotilla_id,
            'type' => $this->type,
            'plan_type' => $this->plan_type,
            'tax_type' => $this->tax_type,
            'type_label' => $this->type_label,
            'group' => $this->group,
            'name' => $this->name,
            'has_own_name' => $this->has_own_name,
            'institution' => $this->institution,
            'balance' => $this->balance,
            'value' => $this->value,
            'credit_limit' => $this->credit_limit,
            'available_credit' => $this->available_credit,
            'credit_utilization' => $this->credit_utilization,
            'is_liquid' => $this->is_liquid,
            'annual_rate' => $this->annual_rate,
            'follows_market' => $this->follows_market,
            'expected_rate' => round($this->expected_rate, 3),
            'monthly_contribution' => $this->monthly_contribution,
            'contribution' => $this->contribution,
            // Its contribution is what paycheck lines pay into it, kept in
            // step by them rather than typed (Fleet::holdings() asks).
            'set_by_payroll' => (bool) ($this->set_by_payroll ?? false),
            'children_count' => $this->children->count(),
            'secured_by_id' => $this->secured_by_id,
            'notes' => $this->notes,
            'positions_count' => $this->positions->count(),
        ]);
    }

    // Scopes

    public function scopeOnlyAssets(Builder $query): Builder
    {
        return $query->where('side', 'asset');
    }

    public function scopeOnlyLiabilities(Builder $query): Builder
    {
        return $query->where('side', 'liability');
    }

    /** Holdings that stand on their own, not inside another. */
    public function scopeOnlyTopLevel(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('parent_id'));
    }

    /**
     * Assets before liabilities, then largest balance first. The balance
     * column only: Fleet::holdings() re-sorts by `value`, which also counts
     * what is inside a holding.
     */
    public function scopeInDefaultOrder(Builder $query): Builder
    {
        return $query->orderBy('side')->orderByDesc('balance')->orderBy('id');
    }

    // Relationships

    /** @return BelongsTo<Armada, $this> */
    public function armada(): BelongsTo
    {
        return $this->belongsTo(Armada::class);
    }

    /**
     * The flotilla it sails in, if any: a house with its mortgage. Its
     * armada is kept the flotilla's (Flotilla::revise()).
     *
     * @return BelongsTo<Flotilla, $this>
     */
    public function flotilla(): BelongsTo
    {
        return $this->belongsTo(Flotilla::class);
    }

    /**
     * The owner's profile, for the market return. Fleet::holdings() sets it
     * on every holding from one query.
     *
     * @return BelongsTo<Profile, $this>
     */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class, 'user_id', 'user_id');
    }

    /** @return BelongsTo<Holding, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<Holding, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return HasMany<Position, $this> */
    public function positions(): HasMany
    {
        return $this->hasMany(Position::class);
    }

    /** @return HasMany<Flow, $this> */
    public function flows(): HasMany
    {
        return $this->hasMany(Flow::class);
    }

    /**
     * The paycheck lines paid into it: a 401(k) deduction, a match.
     *
     * @return HasMany<PaycheckLine, $this>
     */
    public function paycheckLines(): HasMany
    {
        return $this->hasMany(PaycheckLine::class, 'account_id');
    }

    /** @return BelongsTo<Holding, $this> */
    public function securedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'secured_by_id');
    }

    /** @return HasMany<Holding, $this> */
    public function securedDebts(): HasMany
    {
        return $this->hasMany(self::class, 'secured_by_id');
    }
}
