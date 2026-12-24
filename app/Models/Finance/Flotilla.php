<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use App\Services\Finance\RentalProjection;
use Database\Factories\Finance\FlotillaFactory;

/**
 * A small fleet of its own under one name: one asset, the loans secured by
 * it, and the income and expenses hung off either — "753 Radiant Dr", with
 * the house, its mortgage, the rent and the manager's fee.
 *
 * It holds nothing but its name, armada and notes. Its holdings are ordinary
 * rows pointing at it (`fin_holdings.flotilla_id`), and every tool keeps
 * reading them as such; the flotilla is how they are listed and edited
 * together. Two things are kept in step on its holdings when it changes, so
 * nothing else has to know flotillas exist: their armada is the flotilla's,
 * and a name that began with the flotilla's follows a rename.
 *
 * Which holding types it takes is its kind's, in config finance.flotilla_kinds.
 *
 * A real estate flotilla also records how it was bought, for the Real Estate
 * Projector: the price and date, the cash put in (down payment, closing
 * costs, improvements before it was rented), the share of the price that was
 * land, when it was placed in service as a rental, and the share of its rent
 * expected to be lost to vacancy. All optional.
 *
 * The figures read its holdings and their flows, so load both before reading
 * them across a list — Fleet::flotillas() does.
 *
 * @property-read ?Holding $asset
 * @property-read Collection<int, Holding> $loans
 * @property-read string $kind_label
 * @property-read float $value
 * @property-read float $owed
 * @property-read float $equity
 * @property-read Collection<int, Flow> $flows
 * @property-read float $monthly_income
 * @property-read float $monthly_expenses
 * @property-read float $principal_and_interest
 * @property-read float $escrow
 * @property-read float $loan_payments
 * @property-read float $cash_flow
 * @property-read float $vacancy_loss
 * @property-read array{total: float, appreciation: float, principal: float, cash_flow: float}|null $return_on_equity
 * @property-read ?float $cash_invested
 * @property-read ?float $cost_basis
 * @property-read ?float $depreciable_basis
 * @property-read ?Carbon $in_service_on
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'armada_id', 'kind', 'name', 'purchase_price', 'purchased_on', 'down_payment', 'closing_costs', 'improvements', 'land_percent', 'placed_in_service_on', 'vacancy_rate', 'notes'])]
class Flotilla extends OwnedModel
{
    /** @use HasFactory<FlotillaFactory> */
    use HasFactory;

    protected $table = 'fin_flotillas';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'kind' => 'real_estate',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'purchase_price' => 'float',
            'purchased_on' => 'date',
            'down_payment' => 'float',
            'closing_costs' => 'float',
            'improvements' => 'float',
            'land_percent' => 'float',
            'placed_in_service_on' => 'date',
            'vacancy_rate' => 'float',
        ];
    }

    /**
     * Puts a flotilla to sea: the flotilla, its asset, and the loan against
     * it if one is given, all at once. The asset is named for the flotilla
     * and the loan for the flotilla and its type ("753 Radiant Dr Mortgage")
     * unless names are given.
     *
     * @param  array{name: string, armada_id?: ?int, kind?: string, notes?: ?string}  $attributes
     * @param  array<string, mixed>  $asset  The asset's columns: type, balance, annual_rate, ...
     * @param  array<string, mixed>|null  $loan  The loan's columns, or null for none.
     */
    public static function launch(User $user, array $attributes, array $asset, ?array $loan = null): self
    {
        return DB::transaction(function () use ($user, $attributes, $asset, $loan): self {
            $flotilla = static::query()->create([...$attributes, 'user_id' => $user->id]);
            $shared = ['user_id' => $user->id, 'flotilla_id' => $flotilla->id, 'armada_id' => $flotilla->armada_id];

            $property = Holding::query()->create([
                'name' => $flotilla->name,
                'side' => 'asset',
                ...$asset,
                ...$shared,
            ]);

            if ($loan !== null) {
                (new Holding)->saveDetails([
                    ...Arr::except($loan, ['escrow', 'terms']),
                    'name' => trim($flotilla->name.' '.config("finance.holding_types.{$loan['type']}.label")),
                    'side' => 'liability',
                    ...$shared,
                    'secured_by_id' => $property->id,
                ], $loan['terms'] ?? [], $loan['escrow'] ?? null);
            }

            return $flotilla;
        });
    }

    /**
     * Saves its name, armada and notes, and keeps its holdings in step: they
     * sail in its armada, and those whose names began with its old name
     * begin with the new one.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function revise(array $attributes): void
    {
        DB::transaction(function () use ($attributes): void {
            $oldName = $this->name;

            $this->update($attributes);

            $this->holdings()->update(['armada_id' => $this->armada_id]);

            if ($oldName !== $this->name) {
                // Named after it: its name, alone or followed by a space —
                // not "753 Radiant Drive" when it was "753 Radiant Dr".
                $this->holdings()->where('name', 'like', addcslashes($oldName, '%_\\').'%')->get()
                    ->filter(fn (Holding $holding): bool => str_starts_with($holding->name, $oldName) && in_array(substr($holding->name, strlen($oldName), 1), ['', ' '], true))
                    ->each(fn (Holding $holding) => $holding->update(['name' => str($this->name.substr($holding->name, strlen($oldName)))->limit(80, '')->toString()]));
            }
        });
    }

    /**
     * Breaks the flotilla up and keeps everything in it: its holdings stand
     * on their own again, still in its armada and still secured as they were.
     */
    public function ungroup(): void
    {
        DB::transaction(function (): void {
            $this->holdings()->update(['flotilla_id' => null]);
            $this->delete();
        });
    }

    /**
     * Removes the flotilla and everything in it: its holdings, and with them
     * the income and expenses hung off them. An expense elsewhere that was a
     * percentage of its income is kept, as an amount of its own.
     */
    public function scuttle(): void
    {
        DB::transaction(function (): void {
            $holdings = $this->holdings()->with('flows.shares')->get();

            $holdings->flatMap->flows->each->freezeShares();
            // The loans first: a holding secured by one about to go would
            // only be set loose, but there is no reason to.
            $holdings->sortBy(fn (Holding $holding): int => $holding->is_asset ? 1 : 0)->each->delete();

            $this->delete();
        });
    }

    /** Its asset: the house, for a real estate flotilla. */
    protected function asset(): Attribute
    {
        return Attribute::get(fn (): ?Holding => $this->holdings->firstWhere('side', 'asset'));
    }

    /** The debts against its asset. */
    protected function loans(): Attribute
    {
        return Attribute::get(fn (): Collection => $this->holdings->where('side', 'liability')->values());
    }

    protected function kindLabel(): Attribute
    {
        return Attribute::get(fn (): string => config("finance.flotilla_kinds.{$this->kind}.label", $this->kind));
    }

    protected function value(): Attribute
    {
        return Attribute::get(fn (): float => (float) $this->asset?->value);
    }

    protected function owed(): Attribute
    {
        return Attribute::get(fn (): float => (float) $this->loans->sum->value);
    }

    protected function equity(): Attribute
    {
        return Attribute::get(fn (): float => $this->value - $this->owed);
    }

    /** The income and expenses hung off its holdings, less the escrow, which is in its loans' payments. */
    protected function flows(): Attribute
    {
        return Attribute::get(fn (): Collection => new Collection($this->holdings->flatMap->flows->reject->is_escrow->values()->all()));
    }

    /** What it brings in a month today. */
    protected function monthlyIncome(): Attribute
    {
        return Attribute::get(fn (): float => (float) $this->flows->where('direction', 'income')->sum->current_monthly_amount);
    }

    /** What it costs a month today, its loans' payments and their escrow aside. */
    protected function monthlyExpenses(): Attribute
    {
        return Attribute::get(fn (): float => (float) $this->flows->where('direction', 'expense')->sum->current_monthly_amount);
    }

    /** The part of its loans' payments that pays them down, a month. */
    protected function principalAndInterest(): Attribute
    {
        return Attribute::get(fn (): float => (float) $this->loans->sum->principal_and_interest);
    }

    /** The escrow paid with its loans a month. */
    protected function escrow(): Attribute
    {
        return Attribute::get(fn (): float => (float) $this->loans->sum->escrow);
    }

    /** What is paid on its loans a month, escrow and all. */
    protected function loanPayments(): Attribute
    {
        return Attribute::get(fn (): float => $this->principal_and_interest + $this->escrow);
    }

    /** What it clears a month once its loans are paid. */
    protected function cashFlow(): Attribute
    {
        return Attribute::get(fn (): float => $this->monthly_income - $this->monthly_expenses - $this->loan_payments);
    }

    /** The rent it can expect to lose to vacancy a month, at the rate recorded: nothing without one. */
    protected function vacancyLoss(): Attribute
    {
        return Attribute::get(fn (): float => $this->monthly_income * (float) $this->vacancy_rate / 100);
    }

    /**
     * What it earns a year on the equity in it, before tax, as percentages of
     * that equity: its asset's growth, the principal its loans' payments pay
     * down and its cash flow, all at today's run rate. The cash flow is
     * after vacancy, unlike `cash_flow`, and a cost that is a share of the
     * rent falls with it (a manager is paid on rent collected), as
     * RentalInputs::costs() has it. RealEstatePortfolio measures the
     * Strategizer's years the same way. The principal is
     * negative on a loan whose payment does not cover its interest. Null
     * with no equity to earn on.
     */
    protected function returnOnEquity(): Attribute
    {
        return Attribute::get(function (): ?array {
            if ($this->equity <= 0) {
                return null;
            }

            $share = fn (float $amount): float => $amount / $this->equity * 100;
            $appreciation = $share($this->value * (float) $this->asset?->expected_rate / 100);
            $principal = $share(12 * (float) $this->loans->sum(fn (Holding $loan): float => min($loan->value, $loan->principal_and_interest - $loan->value * $loan->expected_rate / 100 / 12)));
            $incomes = $this->flows->where('direction', 'income')->pluck('id');
            $paidOnRent = (float) $this->flows->where('direction', 'expense')
                ->filter(fn (Flow $flow): bool => $flow->is_share && $incomes->contains($flow->percent_of_id))
                ->sum->current_monthly_amount;
            $cashFlow = $share(12 * ($this->cash_flow - $this->vacancy_loss + $paidOnRent * (float) $this->vacancy_rate / 100));

            return [
                'total' => round($appreciation + $principal + $cashFlow, 2),
                'appreciation' => round($appreciation, 2),
                'principal' => round($principal, 2),
                'cash_flow' => round($cashFlow, 2),
            ];
        });
    }

    /**
     * The cash put into it: the down payment, closing costs and improvements.
     * Without a down payment recorded, the price less what its loans first
     * borrowed, when both are known. Null when there is nothing to go on.
     */
    protected function cashInvested(): Attribute
    {
        return Attribute::get(function (): ?float {
            $down = $this->down_payment;

            if ($down === null && $this->purchase_price !== null) {
                $borrowed = $this->loans->map(fn (Holding $loan): ?float => $loan->loanRecords->first()?->amount);

                $down = $borrowed->isNotEmpty() && $borrowed->every(fn (?float $amount): bool => $amount !== null)
                    ? max(0.0, $this->purchase_price - (float) $borrowed->sum())
                    : null;
            }

            if ($down === null && $this->closing_costs === null && $this->improvements === null) {
                return null;
            }

            return (float) $down + (float) $this->closing_costs + (float) $this->improvements;
        });
    }

    /** What it cost, for tax: the price, closing costs and improvements. Null without a price. */
    protected function costBasis(): Attribute
    {
        return Attribute::get(fn (): ?float => $this->purchase_price === null ? null : $this->purchase_price + (float) $this->closing_costs + (float) $this->improvements);
    }

    /**
     * What a rental is depreciated on: the price, closing costs and
     * improvements, less the land (config finance.real_estate.land_percent
     * when none is recorded). Null without a price.
     */
    protected function depreciableBasis(): Attribute
    {
        return Attribute::get(function (): ?float {
            if ($this->cost_basis === null) {
                return null;
            }

            $land = $this->land_percent ?? (float) config('finance.real_estate.land_percent');

            return $this->cost_basis * (1 - $land / 100);
        });
    }

    /**
     * What it is depreciated by in a calendar year, as a rental: nothing
     * without a basis and a date in service. Whether it is a rental at all
     * is the caller's question — only rent is set against it.
     */
    public function depreciationIn(int $year): float
    {
        $basis = $this->depreciable_basis;
        $from = $this->in_service_on;

        if ($basis === null || $from === null) {
            return 0.0;
        }

        $years = (float) config('finance.real_estate.depreciation_years');
        $through = fn (int $endingYear): float => RentalProjection::depreciatedThrough($basis, $from, $years, Carbon::create($endingYear, 12, 1));

        return $through($year) - $through($year - 1);
    }

    /** When it began to be rented, and so to be depreciated: as recorded, else when it was bought. */
    protected function inServiceOn(): Attribute
    {
        return Attribute::get(fn (): ?Carbon => ($this->placed_in_service_on ?? $this->purchased_on)?->copy())->withoutObjectCaching();
    }

    /**
     * Its loans' payments in a month, each as Holding::landingIn() gives it,
     * less those with nothing paid.
     *
     * @return list<array{on: string|null, amount: float, escrow: float}>
     */
    public function loanLandingsIn(Carbon $month, ?float $inflationRate = null): array
    {
        return $this->loans
            ->map(fn (Holding $loan): array => $loan->landingIn($month, $inflationRate))
            ->filter(fn (array $landing): bool => $landing['amount'] > 0)
            ->values()->all();
    }

    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'name' => $this->name,
            'kind' => $this->kind,
            'kind_label' => $this->kind_label,
            'armada_id' => $this->armada_id,
            'notes' => $this->notes,
            'purchase_price' => $this->purchase_price,
            'purchased_on' => $this->purchased_on?->toDateString(),
            'down_payment' => $this->down_payment,
            'closing_costs' => $this->closing_costs,
            'improvements' => $this->improvements,
            'land_percent' => $this->land_percent,
            'placed_in_service_on' => $this->placed_in_service_on?->toDateString(),
            'vacancy_rate' => $this->vacancy_rate,
            'cash_invested' => $this->cash_invested === null ? null : round($this->cash_invested, 2),
            'asset' => $this->asset?->props,
            'loans' => $this->loans->map->props->values(),
            'value' => round($this->value, 2),
            'owed' => round($this->owed, 2),
            'equity' => round($this->equity, 2),
            'monthly_income' => round($this->monthly_income, 2),
            'monthly_expenses' => round($this->monthly_expenses, 2),
            'monthly_net' => round($this->monthly_income - $this->monthly_expenses, 2),
            'loan_payments' => round($this->loan_payments, 2),
            'cash_flow' => round($this->cash_flow, 2),
            'return_on_equity' => $this->return_on_equity,
            'escrow' => round($this->escrow, 2),
        ]);
    }

    // Scopes

    public function scopeInDefaultOrder(Builder $query): Builder
    {
        return $query->orderBy('name')->orderBy('id');
    }

    // Relationships

    /** @return BelongsTo<Armada, $this> */
    public function armada(): BelongsTo
    {
        return $this->belongsTo(Armada::class);
    }

    /** @return HasMany<Holding, $this> */
    public function holdings(): HasMany
    {
        return $this->hasMany(Holding::class);
    }
}
