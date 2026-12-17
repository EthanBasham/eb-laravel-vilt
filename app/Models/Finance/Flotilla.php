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
use Illuminate\Support\Facades\DB;
use App\Models\User;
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
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'armada_id', 'kind', 'name', 'notes'])]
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
                $escrow = $loan['escrow'] ?? null;
                unset($loan['escrow']);

                Holding::query()->create([
                    'name' => trim($flotilla->name.' '.config("finance.holding_types.{$loan['type']}.label")),
                    'side' => 'liability',
                    ...$loan,
                    ...$shared,
                    'secured_by_id' => $property->id,
                ])->syncEscrow($escrow);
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
                $this->holdings()->where('name', 'like', addcslashes($oldName, '%_\\').'%')->get()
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
        return Attribute::get(fn (): float => (float) $this->loans->sum->contribution);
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

    /**
     * What was paid on its loans in a given month, escrow and all, by their history:
     * a refinance changes the payment from its first, and a month between
     * closing and that first payment has none (Holding::paymentIn()).
     */
    public function loanPaymentsIn(Carbon $month, ?float $inflationRate = null): float
    {
        return (float) $this->loans->sum(fn (Holding $loan): float => $loan->paymentIn($month) + $loan->escrowIn($month, $inflationRate));
    }

    /**
     * Its loans' payments in a month as Flow::occurrencesIn() gives a flow's:
     * each on its loan's payment day (the month's last day for a day past
     * it), or `on` null for a loan with none, to be spread over the month.
     *
     * @return list<array{on: string|null, amount: float, escrow: float}>
     */
    public function loanLandingsIn(Carbon $month, ?float $inflationRate = null): array
    {
        return $this->loans
            ->map(fn (Holding $loan): array => [
                'on' => $loan->payment_day ? $month->copy()->day(min($loan->payment_day, $month->daysInMonth))->toDateString() : null,
                'amount' => $loan->paymentIn($month) + $loan->escrowIn($month, $inflationRate),
                // How much of it is escrow.
                'escrow' => $loan->escrowIn($month, $inflationRate),
            ])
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
            'asset' => $this->asset?->props,
            'loans' => $this->loans->map->props->values(),
            'value' => round($this->value, 2),
            'owed' => round($this->owed, 2),
            'equity' => round($this->equity, 2),
            'monthly_income' => round($this->monthly_income, 2),
            'monthly_expenses' => round($this->monthly_expenses, 2),
            'monthly_net' => round($this->monthly_income - $this->monthly_expenses, 2),
            'loan_payments' => round($this->loan_payments, 2),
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
