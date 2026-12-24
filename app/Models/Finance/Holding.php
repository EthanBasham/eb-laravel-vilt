<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use App\Services\Finance\Amortization;
use Carbon\CarbonInterface;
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
 * A loan borrowed once and paid down (`has_loan_records`: not a card or a
 * HELOC) keeps its balance here, and its terms in a LoanRecord for each time
 * it was taken out: the original and each refinance. Its `annual_rate` and
 * `monthly_contribution` are its latest record's, with nothing in the columns
 * of those names. saveDetails() writes both.
 *
 * `value`, `expected_rate` and `contribution` read the children and the
 * positions, so load both before reading any of them across a list —
 * Fleet::holdings() does.
 *
 * A credit card (`has_rewards`) earns `cashback_rate` on what is charged to
 * it (Flow::card_id), more in its bonus categories (CardReward), paid as a
 * statement credit or into `rewards_account_id`. On autopay (`pays_in_full`)
 * each statement is cleared from `payment_account_id`: it charges no
 * interest, and its `monthly_contribution` is nothing, the spending being
 * the charged expenses themselves. See CardRewards and CardStatements.
 *
 * `balance_on` is the day the balance was true, as at the end of that day.
 * Whatever changes the balance dates it today unless it gives a day of its
 * own; a balance from before the column has none. Cash on hand walks from it.
 *
 * @property-read bool $has_own_name
 * @property-read bool $is_compound
 * @property-read float $contribution
 * @property-read bool $has_escrow
 * @property-read bool $has_loan_records
 * @property-read float $annual_rate
 * @property-read float $monthly_contribution
 * @property-read bool $holds_cash
 * @property-read float $escrow
 * @property-read float $principal_and_interest
 * @property-read float $monthly_principal
 * @property-read float $payment
 * @property-read string $property_key
 * @property-read array{on: string|null, interest: float, payments: int}|null $payoff
 * @property-read string $full_name
 * @property-read bool $is_asset
 * @property-read bool $is_rented
 * @property-read float $value
 * @property-read float $signed_value
 * @property-read ?float $available_credit
 * @property-read bool $has_rewards
 * @property-read bool $is_autopaid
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
#[Fillable(['user_id', 'armada_id', 'parent_id', 'flotilla_id', 'side', 'type', 'plan_type', 'tax_type', 'name', 'institution', 'balance', 'contributed', 'balance_on', 'credit_limit', 'cashback_rate', 'is_liquid', 'annual_rate', 'follows_market', 'monthly_contribution', 'payment_day', 'statement_day', 'pays_in_full', 'payment_account_id', 'rewards_account_id', 'secured_by_id', 'notes'])]
class Holding extends OwnedModel
{
    /** @use HasFactory<HoldingFactory> */
    use HasFactory;

    protected $table = 'fin_holdings';

    /** The assets money is not paid into or out of. */
    private const NOT_CASH_TYPES = ['real_estate', 'vehicle', 'business'];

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
            'contributed' => 'float',
            'balance_on' => 'date',
            'credit_limit' => 'float',
            'cashback_rate' => 'float',
            'is_liquid' => 'boolean',
            'annual_rate' => 'float',
            'follows_market' => 'boolean',
            'monthly_contribution' => 'float',
            'payment_day' => 'integer',
            'statement_day' => 'integer',
            'pays_in_full' => 'boolean',
        ];
    }

    /**
     * Dates a changed balance today, unless the change gave it a day.
     */
    protected static function booted(): void
    {
        static::saving(function (self $holding): void {
            if ($holding->isDirty('balance') && ! $holding->isDirty('balance_on')) {
                $holding->balance_on = today();
            }
        });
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

    /** Growth a year for an asset, interest for a debt: a loan's is its latest record's. */
    protected function annualRate(): Attribute
    {
        return Attribute::get(fn (mixed $value): float => $this->currentLoan()?->annual_rate ?? (float) $value);
    }

    /** What is paid in or on it a month: for a loan its latest record's payment, principal and interest. */
    protected function monthlyContribution(): Attribute
    {
        return Attribute::get(fn (mixed $value): float => $this->currentLoan()?->payment ?? (float) $value);
    }

    /** A loan as it stands: its latest record. Null for anything without one. */
    public function currentLoan(): ?LoanRecord
    {
        return $this->is_asset ? null : $this->loanRecords->last();
    }

    /**
     * Saves the holding as its form gives it. A loan's rate and payment, with
     * the dates, amount and term given in `$terms`, go to its latest record,
     * made here for a new one; a debt changed to a type with none loses
     * any it had.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array{closed_on?: string|null, first_payment_on?: string|null, amount?: float|null, term_months?: int|null}  $terms
     */
    public function saveDetails(array $attributes, array $terms = [], ?float $escrow = null, ?string $escrowFrom = null): void
    {
        DB::transaction(function () use ($attributes, $terms, $escrow, $escrowFrom): void {
            // Read before anything moves: where a rate and payment left out stay.
            $rate = $attributes['annual_rate'] ?? $this->annual_rate;
            $payment = $attributes['monthly_contribution'] ?? $this->monthly_contribution;
            $this->fill($attributes);

            if ($this->has_loan_records) {
                $this->fill(['annual_rate' => null, 'monthly_contribution' => null])->save();

                ($this->currentLoan() ?? new LoanRecord(['user_id' => $this->user_id, 'holding_id' => $this->id]))
                    ->fill([...$terms, 'annual_rate' => $rate, 'payment' => $payment])->save();
            } else {
                $this->fill(['annual_rate' => $rate, 'monthly_contribution' => $payment])->save();
                $this->loanRecords()->delete();
            }

            $this->unsetRelation('loanRecords');
            $this->syncEscrow($escrow, $escrowFrom);
        });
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
     * @param  Carbon|null  $on  The day they were true; today when null.
     */
    public static function recordBalances(User $user, array $balances, ?Carbon $on = null): int
    {
        return DB::transaction(function () use ($user, $balances, $on): int {
            $changed = 0;

            static::query()->onlyOwnedBy($user)->whereKey(array_keys($balances))->get()
                ->each(function (self $holding) use ($balances, $on, &$changed): void {
                    $holding->balance = $balances[$holding->id];

                    if ($holding->isDirty('balance')) {
                        $holding->balance_on = $on ?? today();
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
     * today's balance. This year counts all twelve months from today's
     * balance, as the rest of a year's run rate does — unless the loan was
     * refinanced this year, when this year follows its history instead
     * (interestSegments()). Nothing once it is paid off.
     *
     * @return array<int, float>
     */
    public function interestByYear(int $lastYear): array
    {
        return array_map(
            fn (array $segments): float => round(array_sum(array_column($segments, 'interest')), 2),
            $this->interestSegments($lastYear),
        );
    }

    /**
     * What a rental can set against its rent for this loan each year from
     * this one to `$lastYear`: its interest, less the share of the loan that
     * paid for something other than the property (cash taken out for
     * personal use, rentalShares()), and the points and loan costs of its
     * refinances spread over each new loan's term (loanCostsByYear()).
     *
     * @return array<int, float>
     */
    public function rentalLoanDeductionsByYear(int $lastYear): array
    {
        $years = array_map(
            fn (array $segments): float => array_sum(array_map(fn (array $segment): float => $segment['interest'] * $segment['rental_share'], $segments)),
            $this->interestSegments($lastYear),
        );

        foreach ($this->loanCostsByYear($lastYear) as $year => $costs) {
            $years[$year] = ($years[$year] ?? 0.0) + $costs;
        }

        return array_map(fn (float $amount): float => round($amount, 2), $years);
    }

    /**
     * What the loan is paid down by in a month: by its history for one gone
     * by (refinancedPaymentIn(), else today's payment), and from this month
     * on by paying off what is owed, so nothing once it is cleared.
     */
    public function paymentIn(Carbon $month): float
    {
        $month = $month->copy()->startOfMonth();

        if ($month->lt(now()->startOfMonth())) {
            return $this->refinancedPaymentIn($month) ?? $this->contribution;
        }

        return $this->paymentsAhead($month->year)[$month->format('Y-m')] ?? 0.0;
    }

    /**
     * Its principal and interest each year from this one to `$lastYear`: the
     * months of this year gone by as they were paid, and the rest until
     * nothing is owed. Escrow is not in it, being an expense of its own.
     *
     * @param  array{annual_rate?: float|null, monthly_contribution?: float|null, overrides?: array<int|string, float|int>|null}  $setting  An outlook's say on the loan.
     * @return array<int, float>
     */
    public function paymentsByYear(int $lastYear, array $setting = []): array
    {
        $years = [];

        for ($month = now()->startOfYear(); $month->lt(now()->startOfMonth()); $month->addMonth()) {
            $years[$month->year] = ($years[$month->year] ?? 0.0) + $this->paymentIn($month);
        }

        foreach ($this->paymentsAhead($lastYear, $setting) as $month => $amount) {
            $year = (int) substr($month, 0, 4);
            $years[$year] = ($years[$year] ?? 0.0) + $amount;
        }

        return $years;
    }

    /**
     * Each payment from this month to the end of `$lastYear`, keyed "Y-m".
     * This month's counts as made, its balance being today's, unless its day
     * has yet to come. The last is only what is left, and a month between a
     * refinance and its first payment has none.
     *
     * An outlook may give the loan another rate or payment, or pin a
     * year-end balance, which the next year carries on from.
     *
     * @param  array{annual_rate?: float|null, monthly_contribution?: float|null, overrides?: array<int|string, float|int>|null}  $setting
     * @return array<string, float>
     */
    private function paymentsAhead(int $lastYear, array $setting = []): array
    {
        return $this->ahead($lastYear, $setting)['payments'];
    }

    /**
     * What will be owed at the end of each year from this one to
     * `$lastYear`, by the payments paymentsByYear() gives.
     *
     * @param  array{annual_rate?: float|null, monthly_contribution?: float|null, overrides?: array<int|string, float|int>|null}  $setting
     * @return array<int, float>
     */
    public function balancesByYear(int $lastYear, array $setting = []): array
    {
        return $this->ahead($lastYear, $setting)['balances'];
    }

    /**
     * What will be owed as a month opens, before its payment: today's
     * balance for this one.
     *
     * @param  array{annual_rate?: float|null, monthly_contribution?: float|null, overrides?: array<int|string, float|int>|null}  $setting
     */
    public function balanceBefore(Carbon $month, array $setting = []): float
    {
        return $this->ahead($month->year, $setting)['openings'][$month->format('Y-m')] ?? 0.0;
    }

    /**
     * The walk behind these: each month's payment and what is owed as it
     * opens, keyed "Y-m", and what is owed at the end of each year.
     *
     * @param  array{annual_rate?: float|null, monthly_contribution?: float|null, overrides?: array<int|string, float|int>|null}  $setting
     * @return array{payments: array<string, float>, openings: array<string, float>, balances: array<int, float>}
     */
    private function ahead(int $lastYear, array $setting): array
    {
        $balance = $this->is_asset ? 0.0 : $this->value;
        $monthlyRate = ($setting['annual_rate'] ?? (float) $this->annual_rate) / 100 / 12;
        $payment = $setting['monthly_contribution'] ?? $this->contribution;
        $pins = $setting['overrides'] ?? [];
        $today = now();
        $isMade = ! $this->isPaymentToCome();
        $settledFrom = $this->firstPaymentDue()?->format('Y-m') ?? '';
        $months = [];
        $openings = [];
        $balances = [];

        for ($year = $today->year; $year <= $lastYear; $year++) {
            $isThisYear = $year === $today->year;

            for ($month = $isThisYear ? $today->month : 1; $month <= 12; $month++) {
                $key = sprintf('%d-%02d', $year, $month);
                $openings[$key] = $balance;
                $refinanced = $key < $settledFrom ? $this->refinancedPaymentIn(Carbon::create($year, $month, 1)) : null;

                if ($refinanced !== null) {
                    $months[$key] = $refinanced;
                } elseif ($balance < 0.005) {
                    $months[$key] = 0.0;
                } elseif ($isThisYear && $month === $today->month && $isMade) {
                    $months[$key] = $this->contribution;
                } else {
                    $owed = $balance * (1 + $monthlyRate);
                    $months[$key] = min($payment, $owed);
                    $balance = $owed - $months[$key];
                }
            }

            if (array_key_exists($year, $pins)) {
                $balance = max(0.0, (float) $pins[$year]);
            }

            $balances[$year] = $balance;
        }

        return ['payments' => $months, 'openings' => $openings, 'balances' => $balances];
    }

    /** The month the loan as it stands is first paid: after its latest refinance, or else its closing. Null when not recorded. */
    private function firstPaymentDue(): ?Carbon
    {
        return $this->currentLoan()?->first_payment_on?->copy()->startOfMonth();
    }

    /** Whether this month's payment has a day, and it has yet to come. */
    private function isPaymentToCome(): bool
    {
        return $this->payment_day !== null && now()->day < min($this->payment_day, now()->daysInMonth);
    }

    /** How many monthly payments are still to be made by a day, that day's included. */
    private function paymentsThrough(CarbonInterface $day): int
    {
        $month = now()->startOfMonth()->addMonths($this->isPaymentToCome() ? 0 : 1);
        $payments = 0;

        while ($month->copy()->day(min($this->payment_day ?? 31, $month->daysInMonth))->toDateString() <= $day->toDateString()) {
            $payments++;
            $month->addMonth();
        }

        return $payments;
    }

    /**
     * What was paid in a month its history settles: nothing before its first
     * payment; before a refinance, the payment it replaced, through the
     * month it closed; after closing and
     * before the new loan's first payment, nothing. Null from the latest
     * one's first payment on, when today's terms apply.
     */
    private function refinancedPaymentIn(Carbon $month): ?float
    {
        $records = $this->loanRecords->values();

        foreach ($records as $index => $record) {
            $next = $records[$index + 1] ?? null;
            $isBeforeFirst = $record->first_payment_month !== null && $month->lt($record->first_payment_month);

            if ($next !== null && $month->lte($next->closing_month)) {
                return $isBeforeFirst ? 0.0 : $record->payment;
            }

            if ($next === null && $isBeforeFirst) {
                return 0.0;
            }
        }

        return null;
    }

    /**
     * Its payment in a month as Flow::occurrencesIn() gives a flow's: on its
     * payment day (the month's last day for a day past it), or `on` null
     * with none, to be spread over the month. `escrow` is how much of the
     * amount that is.
     *
     * @return array{on: string|null, amount: float, escrow: float}
     */
    public function landingIn(Carbon $month, ?float $inflationRate = null): array
    {
        $escrow = $this->escrowIn($month, $inflationRate);

        return [
            'on' => $this->payment_day ? $month->copy()->day(min($this->payment_day, $month->daysInMonth))->toDateString() : null,
            'amount' => $this->paymentIn($month) + $escrow,
            'escrow' => $escrow,
        ];
    }

    /** Whether money can be paid into it or out of it: an asset that is not a house, a car or a business. */
    protected function holdsCash(): Attribute
    {
        return Attribute::get(fn (): bool => $this->is_asset && ! in_array($this->type, self::NOT_CASH_TYPES, true));
    }

    /** Whether its type is borrowed once and paid down, so has a closing to record: not a card or a HELOC. */
    protected function hasLoanRecords(): Attribute
    {
        return Attribute::get(fn (): bool => (bool) config("finance.holding_types.{$this->type}.has_loan_records", false));
    }

    /**
     * A card's APR on a day: its intro rate while it has one, else its own.
     * Its page, statements and payoff date know of an intro rate; the
     * projections use `annual_rate`.
     */
    public function aprOn(CarbonInterface $day): float
    {
        return (float) ($this->cardOffers->first(fn (CardOffer $offer): bool => $offer->kind === 'intro_apr' && $offer->covers($day))->rate ?? $this->annual_rate);
    }

    /** Whether its type is a card expenses are charged to, earning cashback: a credit card. */
    protected function hasRewards(): Attribute
    {
        return Attribute::get(fn (): bool => (bool) config("finance.holding_types.{$this->type}.has_rewards", false));
    }

    /**
     * Whether autopay clears each statement from an account: a card on
     * autopay with one to pay from. Without an account, nothing is paid
     * from anywhere, and the card is treated as carrying its balance.
     */
    protected function isAutopaid(): Attribute
    {
        return Attribute::get(fn (): bool => $this->has_rewards && $this->pays_in_full && $this->payment_account_id !== null);
    }

    /** Whether its type of loan is paid with escrow: a mortgage. */
    protected function hasEscrow(): Attribute
    {
        return Attribute::get(fn (): bool => (bool) config("finance.holding_types.{$this->type}.has_escrow", false));
    }

    /** The escrow paid with it a month today. */
    protected function escrow(): Attribute
    {
        return Attribute::get(fn (): float => $this->escrowIn(now()));
    }

    /** The part of a loan's payment that pays it down, a month today: nothing once nothing is owed. */
    protected function principalAndInterest(): Attribute
    {
        return Attribute::get(fn (): float => $this->is_asset || $this->value <= 0 ? 0.0 : $this->contribution);
    }

    /**
     * What a loan's payment pays down a month today: its principal and
     * interest less a month's interest at its rate, as FleetProjector
     * charges it, never more than is owed. Nothing on an asset, or once
     * nothing is owed.
     */
    protected function monthlyPrincipal(): Attribute
    {
        return Attribute::get(function (): float {
            if ($this->is_asset || $this->value <= 0) {
                return 0.0;
            }

            return min($this->value, max(0.0, $this->principal_and_interest - $this->value * $this->expected_rate / 100 / 12));
        });
    }

    /** What is paid on a loan a month today, escrow and all; on an asset, what is paid into it. */
    protected function payment(): Attribute
    {
        return Attribute::get(fn (): float => $this->is_asset ? $this->contribution : $this->principal_and_interest + $this->escrow);
    }

    /**
     * When a debt is paid off at today's payment, and the interest it costs
     * from here. `on` is null when the payment never clears it; null itself
     * with nothing owed or nothing paid.
     */
    protected function payoff(): Attribute
    {
        return Attribute::get(fn (): ?array => $this->payoffPaying($this->contribution));
    }

    /**
     * When a debt would be paid off at a payment a month, and the interest it
     * would cost from here, with a card's intro APR for the payments made
     * while it lasts. As payoff() is.
     *
     * @return array{on: string|null, interest: float, payments: int}|null
     */
    public function payoffPaying(float $payment): ?array
    {
        if ($this->is_asset || $this->value <= 0 || $payment <= 0) {
            return null;
        }

        $offer = $this->has_rewards ? $this->cardOffers->first(fn (CardOffer $offer): bool => $offer->kind === 'intro_apr' && $offer->is_running) : null;
        $intro = Amortization::schedule($this->value, (float) $offer?->rate, $payment, $offer === null ? 0 : $this->paymentsThrough($offer->ends_on));
        $schedule = Amortization::schedule(end($intro['balances']), (float) $this->annual_rate, $payment);
        $payments = $intro['months'] + $schedule['months'];

        return [
            'on' => $schedule['paid_off'] ? $this->nextPaymentMonth()->addMonths($payments - 1)->toDateString() : null,
            'interest' => round($intro['total_interest'] + $schedule['total_interest'], 2),
            'payments' => $payments,
        ];
    }

    /**
     * The month of a debt's next payment: this one while its day is still to
     * come, else the next, and never before a first payment yet to come.
     */
    public function nextPaymentMonth(): Carbon
    {
        return max(now()->startOfMonth()->addMonths($this->isPaymentToCome() ? 0 : 1), $this->firstPaymentDue())->copy();
    }

    /**
     * The escrow paid with it in a month, rising at the inflation given in
     * years to come. Nothing on an asset.
     */
    public function escrowIn(CarbonInterface $month, ?float $inflationRate = null): float
    {
        if ($this->is_asset) {
            return 0.0;
        }

        // An escrow holds no items; said here so it is not looked up.
        return (float) $this->escrowFlows->each->setRelation('children', $this->newCollection())
            ->sum(fn (Flow $flow): float => $flow->plannedFor($month, $inflationRate));
    }

    /**
     * Its escrow over time, oldest first: each amount and the month ("Y-m")
     * it was first paid, null for one paid from the start. A stretch with
     * none, such as between a refinance and its first payment, is a 0.
     *
     * @return list<array{from: string|null, amount: float}>
     */
    public function escrowEntries(): array
    {
        $entries = [];
        $nextFrom = null;

        foreach ($this->is_asset ? [] : $this->escrowFlows as $flow) {
            $from = $flow->starts_on?->format('Y-m');

            if ($nextFrom !== null && $nextFrom !== $from) {
                $entries[] = ['from' => $nextFrom, 'amount' => 0.0];
            }

            $entries[] = ['from' => $from, 'amount' => $flow->amount];
            $nextFrom = $flow->ends_on?->copy()->startOfMonth()->addMonth()->format('Y-m');
        }

        if ($nextFrom !== null) {
            $entries[] = ['from' => $nextFrom, 'amount' => 0.0];
        }

        return $entries;
    }

    /**
     * Saves its escrow over time, as escrowEntries() gives it: each amount
     * runs until the next. Every stretch with an amount is one expense on
     * the loan, dated by its months, so each tool that reads expenses has it
     * without knowing what escrow is. It is deducted from rent and rises with
     * inflation as they do, and outlives the loan's balance, since the tax
     * and insurance it pays do.
     *
     * The rows are matched to the stretches from the latest back, so the one
     * running now stays the same row and keeps what outlooks set on it.
     *
     * @param  list<array{from: string|null, amount: float|int|string}>  $entries
     */
    public function saveEscrow(array $entries): void
    {
        $entries = collect($entries)->sortBy(fn (array $entry): string => $entry['from'] ?? '')->values();

        $stretches = $entries
            ->map(fn (array $entry, int $index): array => [
                'amount' => (float) $entry['amount'],
                'starts_on' => $entry['from'] === null ? null : "{$entry['from']}-01",
                'ends_on' => isset($entries[$index + 1]) ? Carbon::parse("{$entries[$index + 1]['from']}-01")->subDay()->toDateString() : null,
            ])
            ->filter(fn (array $stretch): bool => $stretch['amount'] > 0)
            ->reverse()->values();

        DB::transaction(function () use ($stretches): void {
            $rows = $this->escrowFlows()->get()->reverse()->values();

            $rows->slice($stretches->count())->each->delete();

            foreach ($stretches as $index => $stretch) {
                ($rows[$index] ?? new Flow([
                    'user_id' => $this->user_id,
                    'holding_id' => $this->id,
                    'direction' => 'expense',
                    'category' => 'taxes',
                    'name' => 'Escrow',
                    'frequency' => 'monthly',
                    'annual_growth_rate' => 0,
                    'is_inflation_adjusted' => true,
                    'is_essential' => true,
                    'is_escrow' => true,
                ]))->fill([
                    ...$stretch,
                    'schedule' => $this->payment_day ? ['day' => $this->payment_day] : null,
                    'account_id' => $this->payment_account_id,
                ])->save();
            }
        });

        $this->unsetRelation('escrowFlows');
    }

    /**
     * Sets its escrow from a month ("Y-m") on, up to any later amount already
     * there, and leaves what was paid before it alone.
     */
    public function setEscrow(float $amount, ?string $from): void
    {
        $this->saveEscrow([
            ...array_filter($this->escrowEntries(), fn (array $entry): bool => $entry['from'] !== $from),
            ['from' => $from, 'amount' => $amount],
        ]);
    }

    /**
     * Brings its escrow in step after the loan is saved: the amount sent, if
     * it is not today's already, and the day and account it is paid on and from. The first amount a
     * loan is given is taken as paid from its first payment; a change to one starts
     * this month unless another is given. A loan changed to a type with no
     * escrow loses it.
     */
    public function syncEscrow(?float $amount, ?string $from = null): void
    {
        if (! $this->has_escrow) {
            $this->saveEscrow([]);

            return;
        }

        if ($amount !== null && abs($amount - $this->escrow) >= 0.005) {
            $this->setEscrow($amount, $from ?? ($this->escrowEntries() === [] ? $this->loanRecords->first()?->first_payment_on?->format('Y-m') : now()->format('Y-m')));

            return;
        }

        $this->saveEscrow($this->escrowEntries());
    }

    /**
     * The share of each of its loans that paid for the property, keyed by
     * the record's id. Money borrowed keeps the use it was put to: what a
     * refinance paid off carries the share it had, and cash taken out adds
     * its own (LoanRecord::cash_out_rental_percent). The original is taken to
     * be the property's own.
     *
     * @return array<int, float>
     */
    public function rentalShares(): array
    {
        $personal = 0.0;
        $shares = [];

        foreach ($this->loanRecords as $record) {
            $personalDollars = $personal * ($record->payoff_amount ?? 0.0) + $record->personal_cash_out;
            $personal = $record->amount > 0 ? min(1.0, $personalDollars / $record->amount) : 0.0;
            $shares[$record->id] = 1 - $personal;
        }

        return $shares;
    }

    /**
     * Each year's interest as the stretches it ran in, each with the share
     * of the loan that was the property's then: from this year to
     * `$lastYear`.
     *
     * Every year is one stretch, run from today's balance at today's terms
     * as interestByYear() describes, except this year when the loan was
     * taken out or refinanced in it, and so charged none before it closed. Then each loan this year is its own stretch: an old
     * one worked back from what paid it off, at its old rate and payment,
     * from January (or the previous closing) to its closing month; the
     * latest worked forward from its new amount at today's terms, from the
     * month after closing, paid from its first payment.
     *
     * @return array<int, list<array{interest: float, rental_share: float}>>
     */
    private function interestSegments(int $lastYear): array
    {
        $shares = $this->rentalShares();
        $share = $shares === [] ? 1.0 : end($shares);
        $balance = abs((float) $this->balance);
        $monthlyRate = (float) $this->annual_rate / 100 / 12;
        $payment = (float) $this->contribution;
        $years = [];

        for ($year = now()->year; $year <= $lastYear; $year++) {
            $interest = 0.0;

            for ($month = 0; $month < 12 && $balance > 0; $month++) {
                $charged = $balance * $monthlyRate;
                $interest += $charged;
                $balance = max(0.0, $balance + $charged - $payment);
            }

            $years[$year] = [['interest' => $interest, 'rental_share' => $share]];

            // This year counts twelve months, but only the payments it has
            // left bring down what next year opens with.
            if ($year === now()->year) {
                $balance = $this->balanceAtYearEnd();
            }
        }

        $thisYear = $this->loanRecords->filter(fn (LoanRecord $record): bool => $record->closed_on?->year === now()->year)->values();

        if ($thisYear->isNotEmpty() && isset($years[now()->year])) {
            $years[now()->year] = $this->changedYear($thisYear, $shares);
        }

        return $years;
    }

    /**
     * What will be owed at the end of this year: today's balance, less the
     * payments still to come in it. This month's counts as made unless its
     * day has yet to come, and none is due before the first.
     */
    private function balanceAtYearEnd(): float
    {
        $balance = abs((float) $this->balance);
        $monthlyRate = (float) $this->annual_rate / 100 / 12;
        $next = $this->nextPaymentMonth();
        $payments = $next->year === now()->year ? 13 - $next->month : 0;

        for ($payment = 0; $payment < $payments; $payment++) {
            $balance = max(0.0, $balance * (1 + $monthlyRate) - (float) $this->contribution);
        }

        return $balance;
    }

    /**
     * This year's stretches for a loan taken out or refinanced in it
     * (interestSegments()).
     *
     * @param  Collection<int, LoanRecord>  $thisYear  Its records closed this year, in order.
     * @param  array<int, float>  $shares
     * @return list<array{interest: float, rental_share: float}>
     */
    private function changedYear(Collection $thisYear, array $shares): array
    {
        $year = now()->year;
        // The loan the year opened with: none, for one taken out in it.
        $before = $this->loanRecords->takeUntil(fn (LoanRecord $record): bool => $record->is($thisYear->first()))->last();
        $from = 1;
        $segments = [];

        foreach ($thisYear as $record) {
            $closing = $record->closed_on->month;

            if ($before !== null) {
                $monthlyRate = $before->annual_rate / 100 / 12;
                $balance = $record->payoff_amount ?? 0.0;
                $interest = 0.0;

                // Back from the payoff: each month's opening balance is what
                // its interest and payment brought down to the next.
                for ($month = $closing; $month >= $from; $month--) {
                    $isPaid = $before->first_payment_month === null || Carbon::create($year, $month)->gte($before->first_payment_month);
                    $balance = ($balance + ($isPaid ? $before->payment : 0.0)) / (1 + $monthlyRate);
                    $interest += $balance * $monthlyRate;
                }

                $segments[] = ['interest' => $interest, 'rental_share' => $shares[$before->id]];
            }

            $from = $closing + 1;
            $before = $record;
        }

        $monthlyRate = $before->annual_rate / 100 / 12;
        $balance = $before->amount ?? $this->value;
        $share = $shares[$before->id];
        $interest = 0.0;

        for ($month = $from; $month <= 12 && $balance > 0; $month++) {
            $charged = $balance * $monthlyRate;
            $isPaid = $before->first_payment_month === null || Carbon::create($year, $month)->gte($before->first_payment_month);
            $interest += $charged;
            $balance = max(0.0, $balance + $charged - ($isPaid ? $before->payment : 0.0));
        }

        $segments[] = ['interest' => $interest, 'rental_share' => $share];

        return $segments;
    }

    /**
     * Each loan's points and loan costs, deducted a month at a time over its
     * term from its first payment, from this year to `$lastYear`, at the
     * property's share of that loan. When a later refinance pays the loan
     * off, what is left is deducted in the year it closes. (A refinance with
     * the same lender spreads what is left over the new loan instead; that
     * case is not told apart.)
     *
     * @return array<int, float>
     */
    private function loanCostsByYear(int $lastYear): array
    {
        $index = fn (Carbon $month): int => $month->year * 12 + $month->month - 1;
        $shares = $this->rentalShares();
        $records = $this->loanRecords->values();
        $years = [];

        foreach ($records as $position => $record) {
            if ($record->loan_costs <= 0 || ! $record->term_months || $record->first_payment_month === null) {
                continue;
            }

            $monthly = $record->loan_costs / $record->term_months;
            $start = $index($record->first_payment_month);
            $end = $start + $record->term_months - 1;
            $next = $records[$position + 1] ?? null;
            $writtenOff = 0.0;

            if ($next !== null && $index($next->closing_month) < $end) {
                $end = $index($next->closing_month);
                $writtenOff = $record->loan_costs - $monthly * max(0, $end - $start + 1);
            }

            for ($year = now()->year; $year <= $lastYear; $year++) {
                $months = max(0, min($end, $year * 12 + 11) - max($start, $year * 12) + 1);
                $amount = $months * $monthly + ($next !== null && $next->closed_on->year === $year ? $writtenOff : 0.0);
                $years[$year] = ($years[$year] ?? 0.0) + $amount * $shares[$record->id];
            }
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

    /**
     * The property it belongs to, for setting a rental's costs against its
     * rent: its flotilla, else the asset itself or the one a loan is
     * secured by.
     */
    protected function propertyKey(): Attribute
    {
        return Attribute::get(fn (): string => $this->flotilla_id ? "flotilla-{$this->flotilla_id}" : 'holding-'.($this->secured_by_id ?? $this->id));
    }

    /** Whether rent comes in from it, now or to come: from its flotilla, if it is in one. */
    protected function isRented(): Attribute
    {
        return Attribute::get(fn (): bool => ($this->flotilla?->flows ?? $this->flows)->contains(fn (Flow $flow): bool => $flow->is_rental && ! $flow->is_past));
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
            'balance_on' => $this->balance_on?->toDateString(),
            'value' => $this->value,
            // Of a Roth account, how much was paid in; null is not known.
            'contributed' => $this->contributed,
            'credit_limit' => $this->credit_limit,
            'available_credit' => $this->available_credit,
            'credit_utilization' => $this->credit_utilization,
            'is_liquid' => $this->is_liquid,
            'annual_rate' => $this->annual_rate,
            'follows_market' => $this->follows_market,
            'expected_rate' => round($this->expected_rate, 3),
            'monthly_contribution' => $this->monthly_contribution,
            'contribution' => $this->contribution,
            'payment_day' => $this->payment_day,
            'payment_account_id' => $this->payment_account_id,
            'payment_account_name' => $this->payment_account_id ? $this->paymentAccount?->full_name : null,
            // A credit card's rewards and how its statements are paid.
            'has_rewards' => $this->has_rewards,
            'cashback_rate' => $this->cashback_rate,
            'statement_day' => $this->statement_day,
            'pays_in_full' => $this->pays_in_full,
            'is_autopaid' => $this->is_autopaid,
            'rewards_account_id' => $this->rewards_account_id,
            'rewards_account_name' => $this->rewards_account_id ? $this->rewardsAccount?->full_name : null,
            // The rest of a loan's latest record, beside its rate and payment above.
            'has_loan_records' => $this->has_loan_records,
            'closed_on' => $this->currentLoan()?->closed_on?->toDateString(),
            'first_payment_on' => $this->currentLoan()?->first_payment_on?->toDateString(),
            'amount' => $this->currentLoan()?->amount,
            'term_months' => $this->currentLoan()?->term_months,
            'is_refinanced' => ! $this->is_asset && $this->loanRecords->count() > 1,
            'has_escrow' => $this->has_escrow,
            'escrow' => round($this->escrow, 2),
            'escrow_entries' => $this->escrowEntries(),
            // What is paid a month in all: principal, interest and escrow.
            'payment' => round($this->payment, 2),
            'payoff' => $this->payoff,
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
     * The escrow paid with a loan, oldest first: one row for each amount it
     * has been. Written only by saveEscrow().
     *
     * @return HasMany<Flow, $this>
     */
    public function escrowFlows(): HasMany
    {
        return $this->hasMany(Flow::class)->where('is_escrow', true)->orderByRaw('starts_on is not null')->orderBy('starts_on');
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

    /**
     * Each loan taken out, oldest first: the original, then each refinance.
     *
     * @return HasMany<LoanRecord, $this>
     */
    public function loanRecords(): HasMany
    {
        return $this->hasMany(LoanRecord::class)->inDefaultOrder()->chaperone('holding');
    }

    /**
     * The account a loan is paid from.
     *
     * @return BelongsTo<Holding, $this>
     */
    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(self::class, 'payment_account_id');
    }

    /**
     * The account a card's cashback is paid into; none is a statement credit.
     *
     * @return BelongsTo<Holding, $this>
     */
    public function rewardsAccount(): BelongsTo
    {
        return $this->belongsTo(self::class, 'rewards_account_id');
    }

    /**
     * A card's bonus categories, best rate first.
     *
     * @return HasMany<CardReward, $this>
     */
    public function cardRewards(): HasMany
    {
        return $this->hasMany(CardReward::class)->inDefaultOrder();
    }

    /**
     * A card's statement credits.
     *
     * @return HasMany<CardCredit, $this>
     */
    public function cardCredits(): HasMany
    {
        return $this->hasMany(CardCredit::class)->inDefaultOrder();
    }

    /**
     * A card's welcome bonuses and intro APRs, over or not.
     *
     * @return HasMany<CardOffer, $this>
     */
    public function cardOffers(): HasMany
    {
        return $this->hasMany(CardOffer::class)->inDefaultOrder();
    }

    /**
     * The expenses charged to a card.
     *
     * @return HasMany<Flow, $this>
     */
    public function chargedFlows(): HasMany
    {
        return $this->hasMany(Flow::class, 'card_id');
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
