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
use Carbon\CarbonInterface;
use Database\Factories\Finance\FlowFactory;

/**
 * Money moving on a schedule: an income stream or an expense.
 *
 * A flow can be compound, as a holding can: a "Household expenses" flow with
 * items inside (`parent_id`) comes to their sum, in every year and every
 * month, and its own amount, frequency, rate and dates are ignored while it
 * has any. With none it is an ordinary flow, and its amount is the estimate.
 *
 * The amounts read the items, so load `children` before reading any of them
 * across a list — Fleet::flows() does.
 *
 * Three ids, three different questions. `holding_id` is what the flow belongs
 * to (the rent on a duplex belongs to the duplex). `account_id` is the asset
 * it is paid into or out of. `armada_id` is the armada it sails in when it
 * belongs to no holding; see `armada_key`.
 *
 * An expense can be a share of an income instead of an amount of its own —
 * a property manager's 8% of the rent. `percent_of_id` names the income and
 * `percent` the share; while set, every amount below is the income's times
 * the share, so it follows the income's frequency, dates and growth, and its
 * own amount, frequency, rate and dates are ignored. Load `percentOf` before
 * reading amounts across a list — Fleet::flows() does.
 *
 * An expense can also be a percentage of its holding's value a year instead —
 * upkeep at 1% of what the house is worth (`follows_value`, with `percent`
 * the yearly percentage). Its amount is then a twelfth of that, monthly,
 * worked out from the holding's value on each read, and it rises each year
 * as the holding is expected to grow. Its stored amount is only kept for when
 * it stops following. Load `holding` (with its positions and children)
 * before reading amounts across a list — Fleet::flows() does.
 *
 * An expense can be charged to a credit card (`card_id`) instead of paid from
 * an account. It then earns cashback: the card's base rate, the rate of one
 * of its bonus categories (`card_reward_id`), or a rate of its own
 * (`cashback_rate`), in that order of precedence from last to first. An item
 * inside another is charged to the outer flow's card unless it names a card
 * or an account of its own. Load `card` and `cardReward` before reading cashback across a list —
 * Fleet::flows() does.
 *
 * An escrow expense (`is_escrow`) is the part of a loan's payment that goes to
 * property tax and insurance. It belongs to the loan and is written only from
 * it: see Holding::saveEscrow().
 *
 * An income can carry the lines of its paycheck (PaycheckLine): deductions,
 * taxes withheld, benefits. Its amount stays the gross; a W-2 wage's
 * before-tax deductions come off what is taxed (`pretax_shares`). One-time
 * W-2 pay, a bonus, has only the taxes withheld from it.
 *
 * A W-2 wage or self-employment income builds a Social Security earnings
 * record, the `earner`'s: `self` (the profile's owner) or `spouse`. How much
 * of the gross counts toward it is `covered_share`.
 *
 * An expense's history is kept as terms: each price, frequency or stretch it
 * ran for is a flow of its own, dated by its start and end, every later term
 * naming the first in `series_id` (see `series_key` and terms()).
 *
 * @property-read string $full_name
 * @property-read bool $is_compound
 * @property-read bool $is_bucket
 * @property-read array{category: string, taxation: string|null, taxed_portion: float}|null $item_treatment
 * @property-read bool $is_itemized
 * @property-read bool $is_past
 * @property-read ?int $armada_key
 * @property-read ?int $routed_account_id
 * @property-read ?int $charged_card_id
 * @property-read bool $is_card_fee
 * @property-read ?Holding $charged_card
 * @property-read float $cashback_percent
 * @property-read ?string $cashback_source
 * @property-read bool $is_income
 * @property-read float $take_home_share
 * @property-read bool $is_share
 * @property-read bool $is_value_share
 * @property-read bool $has_paycheck
 * @property-read int $paychecks_a_year
 * @property-read string|null $property_key
 * @property-read bool $is_rental
 * @property-read Collection<int, Holding> $property_loans
 * @property-read array{income: float, both: float} $pretax_shares
 * @property-read float $deduction_share
 * @property-read float $spent_deduction_share
 * @property-read float $covered_share
 * @property-read float $annual_amount
 * @property-read float $monthly_amount
 * @property-read float $current_monthly_amount
 * @property-read bool $is_earned
 * @property-read float $taxable_share
 * @property-read int $series_key
 * @property-read string $category_label
 * @property-read ?string $schedule_label
 * @property-read string $growth_mode
 * @property-read array<string, mixed> $props
 */
#[Fillable(['user_id', 'armada_id', 'holding_id', 'parent_id', 'series_id', 'percent_of_id', 'account_id', 'card_id', 'card_reward_id', 'cashback_rate', 'is_not_for_cards', 'direction', 'category', 'name', 'amount', 'percent', 'follows_value', 'frequency', 'hours_per_week', 'schedule', 'annual_growth_rate', 'is_inflation_adjusted', 'taxation', 'taxed_portion', 'item_category', 'item_taxation', 'item_taxed_portion', 'earner', 'is_essential', 'is_exact', 'exact_from', 'is_unplanned', 'is_escrow', 'starts_on', 'ends_on'])]
class Flow extends OwnedModel
{
    /** @use HasFactory<FlowFactory> */
    use HasFactory;

    protected $table = 'fin_flows';

    /**
     * When in its period each frequency lands, as the keys of `schedule`:
     * the day of the week (0 Sunday to 6 Saturday) — and for a biweekly flow
     * one payday ("Y-m-d"), which the rest fall every fourteen days from —
     * the days or day of the month (1 to 31, a short month's last day
     * standing in for one it lacks), the four months of a quarterly flow, or
     * an annual one's month and, if given, day. One-time and hourly flows
     * have no schedule.
     *
     * @var array<string, list<string>>
     */
    public const SCHEDULE_FIELDS = [
        'weekly' => ['weekday'],
        'biweekly' => ['weekday', 'payday'],
        'semimonthly' => ['days'],
        'monthly' => ['day'],
        'quarterly' => ['months'],
        'annual' => ['month', 'day'],
    ];

    /** The months a quarterly flow lands in until others are chosen. */
    public const DEFAULT_QUARTER_MONTHS = [3, 6, 9, 12];

    /**
     * An income is taxed whole unless a smaller portion is set.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'taxed_portion' => 100,
        'earner' => 'self',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'percent' => 'float',
            'follows_value' => 'boolean',
            'hours_per_week' => 'float',
            'schedule' => 'array',
            'annual_growth_rate' => 'float',
            'is_inflation_adjusted' => 'boolean',
            'taxed_portion' => 'float',
            'item_taxed_portion' => 'float',
            'is_essential' => 'boolean',
            'is_not_for_cards' => 'boolean',
            'is_exact' => 'boolean',
            'is_unplanned' => 'boolean',
            'exact_from' => 'date',
            'is_escrow' => 'boolean',
            'cashback_rate' => 'float',
            'starts_on' => 'date',
            'ends_on' => 'date',
        ];
    }

    /**
     * What the flow comes to in a given calendar year.
     *
     * Three things move it off the plain run rate: the growth rate compounds
     * from this year forward, a start or end date inside the year keeps only
     * the months it covers, and earned income with no end date of its own
     * stops at `$retirementYear` — nobody types an end date on their salary.
     *
     * A one-time flow lands whole in the year of its start date (this year,
     * when it has none) and nowhere else.
     *
     * Pay a deferral holds in one year and pays in another (IncomeDeferral)
     * leaves the first and is added to the second, at the flow's own growth.
     * An income's adjustments (IncomeAdjustment) scale each month they touch,
     * read on its first day.
     *
     * `$growthRate` stands in for the flow's own rate when an outlook has
     * given it a different one. Without one, the flow grows at its own rate,
     * or at `$inflationRate` if it follows inflation: see growthRateFor().
     *
     * `$restart` is a year an outlook set by hand and started the rate again
     * from: the years after it compound from that amount, taken as a whole
     * year's, instead of from today's. Dates and retirement apply as ever.
     *
     * A share of an income is the income's own year, by its own rate, times
     * the share: neither `$growthRate` nor `$restart` reaches it.
     * OutlookBoard::rows() puts it on the income's outlook figures instead.
     *
     * @param  array{year: int, amount: float}|null  $restart
     */
    public function amountInYear(int $year, ?int $retirementYear = null, ?float $growthRate = null, ?array $restart = null, ?float $inflationRate = null): float
    {
        if ($this->is_share) {
            return $this->percentOf->amountInYear($year, $retirementYear, inflationRate: $inflationRate) * $this->percent / 100;
        }

        if ($this->is_compound) {
            return (float) $this->children->sum(fn (self $item): float => $item->amountInYear($year, $retirementYear, $growthRate, inflationRate: $inflationRate));
        }

        if ($this->frequency === 'once') {
            if (($this->starts_on?->year ?? now()->year) === $year) {
                return $this->amount;
            }

            return 0.0;
        }

        $deferred = $this->deferredInto($year, $inflationRate, $retirementYear);

        if ($retirementYear !== null && $this->is_earned && $this->ends_on === null && $year >= $retirementYear) {
            return $deferred;
        }

        $firstMonth = match (true) {
            $this->starts_on === null || $this->starts_on->year < $year => 1,
            $this->starts_on->year > $year => 13,
            default => $this->starts_on->month,
        };

        $lastMonth = match (true) {
            $this->ends_on === null || $this->ends_on->year > $year => 12,
            $this->ends_on->year < $year => 0,
            default => $this->ends_on->month,
        };

        $monthsActive = max(0, $lastMonth - $firstMonth + 1);
        $adjustedMonths = $this->adjustedMonthsIn($year, $firstMonth, $lastMonth);
        $growth = 1 + ($growthRate ?? $this->growthRateFor($inflationRate)) / 100;

        if ($restart !== null && $year > $restart['year']) {
            return $restart['amount'] * $growth ** ($year - $restart['year']) * $monthsActive / 12 + $deferred;
        }

        $yearsOut = $this->yearsOfGrowth($year);

        return $this->annual_amount * $growth ** $yearsOut * $adjustedMonths / 12 + $deferred;
    }

    /**
     * This flow's run rate in one month, as Income & expenses counts it: its monthly amount
     * while the flow is active — grown at its own rate (or `$inflationRate`,
     * if it follows inflation) for a month in a later year, as amountInYear()
     * grows the year — the whole amount in the month a one-time flow lands,
     * and nothing otherwise.
     */
    public function plannedFor(CarbonInterface $month, ?float $inflationRate = null): float
    {
        if ($this->is_share) {
            return $this->percentOf->plannedFor($month, $inflationRate) * $this->percent / 100;
        }

        if ($this->is_compound) {
            return (float) $this->children->sum(fn (self $item): float => $item->plannedFor($month, $inflationRate));
        }

        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();

        if ($this->frequency === 'once') {
            if (($this->starts_on ?? now())->isSameMonth($start)) {
                return $this->amount;
            }

            return 0.0;
        }

        if ($this->starts_on?->greaterThan($end) || $this->ends_on?->lessThan($start)) {
            return 0.0;
        }

        return $this->monthly_amount * (1 + $this->growthRateFor($inflationRate) / 100) ** $this->yearsOfGrowth($month->year);
    }

    /**
     * When in one month it lands, and how much each time: a dated payment
     * for each day its schedule puts in the month, and `on` null for money
     * with no day to land on, which a calendar spreads over the month.
     *
     * - Weekly flows land on their weekday, biweekly ones every fourteen days
     *   from their payday; without one, the month's share is spread.
     * - Semimonthly and monthly flows land on their days, spread without.
     * - A quarterly flow lands in its four months (it has no day): an income
     *   on the month's last day, an expense spread over it. An annual one
     *   lands in its month, on its day if it has one and otherwise as a
     *   quarterly one does; with no month set a twelfth is spread over every
     *   month.
     * - Hourly pay is spread. A one-time flow lands whole on its date.
     *
     * Amounts grow as plannedFor() grows them; a flow lands only between its
     * start and end dates, and earned income with no end date stops at
     * `$retirementYear`, as amountInYear() stops it.
     *
     * An income's adjustments (IncomeAdjustment) scale each payment on the
     * day it lands. Its deferrals (IncomeDeferral) hold back every payment
     * landing in their months, and pay the lot on their `paid_on` instead.
     *
     * @return list<array{on: string|null, amount: float}>
     */
    public function occurrencesIn(CarbonInterface $month, ?float $inflationRate = null, ?int $retirementYear = null): array
    {
        if ($this->is_share) {
            return array_map(
                fn (array $occurrence): array => [...$occurrence, 'amount' => $occurrence['amount'] * $this->percent / 100],
                $this->percentOf->occurrencesIn($month, $inflationRate, $retirementYear),
            );
        }

        if ($this->is_compound) {
            return $this->children->flatMap(fn (self $item): array => $item->occurrencesIn($month, $inflationRate, $retirementYear))->values()->all();
        }

        $deferrals = $this->deferrals();

        if ($deferrals->isEmpty()) {
            return $this->scheduledIn($month, $inflationRate, $retirementYear);
        }

        $start = Carbon::instance($month)->startOfMonth();
        $landings = array_values(array_filter(
            $this->scheduledIn($start, $inflationRate, $retirementYear),
            fn (array $landing): bool => ! $deferrals->contains(fn (IncomeDeferral $deferral): bool => $deferral->holds($start, $landing['on'])),
        ));

        foreach ($deferrals as $deferral) {
            $held = $deferral->paid_on->isSameMonth($start) ? $this->heldBy($deferral, $inflationRate, $retirementYear) : 0.0;

            if ($held > 0) {
                $landings[] = ['on' => $deferral->paid_on->toDateString(), 'amount' => $held];
            }
        }

        return $landings;
    }

    /**
     * When it lands in a month by its schedule, each payment as its
     * adjustments make it on its day (pay spread over the month, on the
     * month's first), before any deferral holds a payment back: see
     * occurrencesIn().
     *
     * @return list<array{on: string|null, amount: float}>
     */
    private function scheduledIn(CarbonInterface $month, ?float $inflationRate, ?int $retirementYear): array
    {
        $landings = $this->landingsBySchedule($month, $inflationRate, $retirementYear);

        if ($this->adjustments()->isEmpty()) {
            return $landings;
        }

        $first = Carbon::instance($month)->startOfMonth()->toDateString();

        return array_map(fn (array $landing): array => [...$landing, 'amount' => $landing['amount'] * $this->adjustmentFactorOn($landing['on'] ?? $first)], $landings);
    }

    /**
     * When it lands in a month by its schedule alone, at the income's own
     * amount: see scheduledIn().
     *
     * @return list<array{on: string|null, amount: float}>
     */
    private function landingsBySchedule(CarbonInterface $month, ?float $inflationRate, ?int $retirementYear): array
    {
        $start = Carbon::instance($month)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        if ($this->frequency === 'once') {
            $on = $this->starts_on ?? now();

            return $on->isSameMonth($start) ? [['on' => $on->toDateString(), 'amount' => $this->amount]] : [];
        }

        if ($this->starts_on?->greaterThan($end) || $this->ends_on?->lessThan($start)) {
            return [];
        }

        if ($retirementYear !== null && $this->is_earned && $this->ends_on === null && $start->year >= $retirementYear) {
            return [];
        }

        $growth = (1 + $this->growthRateFor($inflationRate) / 100) ** $this->yearsOfGrowth($start->year);
        $each = $this->amount * $growth;
        $schedule = $this->schedule ?? [];
        $spread = fn (float $amount): array => [['on' => null, 'amount' => $amount]];
        $onDay = fn (int $day): CarbonInterface => $start->copy()->day(min($day, $start->daysInMonth));
        $everyDay = collect(range(1, $start->daysInMonth))->map(fn (int $day): CarbonInterface => $start->copy()->day($day));

        $landings = match ($this->frequency) {
            'weekly' => isset($schedule['weekday'])
                ? $everyDay->filter(fn (CarbonInterface $day): bool => $day->dayOfWeek === $schedule['weekday'])->values()->all()
                : null,
            'biweekly' => isset($schedule['payday'])
                ? $everyDay->filter(fn (CarbonInterface $day): bool => (int) abs($day->diffInDays(Carbon::parse($schedule['payday']))) % 14 === 0)->values()->all()
                : null,
            'semimonthly' => count($schedule['days'] ?? []) === 2 ? array_map($onDay, $schedule['days']) : null,
            'monthly' => isset($schedule['day']) ? [$onDay($schedule['day'])] : null,
            default => null,
        };

        if ($landings !== null) {
            return collect($landings)
                ->filter(fn (CarbonInterface $day): bool => ! $this->starts_on?->greaterThan($day) && ! $this->ends_on?->lessThan($day))
                ->map(fn (CarbonInterface $day): array => ['on' => $day->toDateString(), 'amount' => $each])
                ->values()->all();
        }

        // Quarterly or yearly income with no day of its own is paid when the
        // period closes: on the last day of its month.
        $inMonth = fn (float $amount): array => $this->is_income ? [['on' => $end->toDateString(), 'amount' => $amount]] : $spread($amount);

        return match ($this->frequency) {
            'quarterly' => in_array($start->month, $schedule['months'] ?? self::DEFAULT_QUARTER_MONTHS, true) ? $inMonth($each) : [],
            'annual' => match (true) {
                ! isset($schedule['month']) => $spread($each / 12),
                $schedule['month'] !== $start->month => [],
                isset($schedule['day']) => [['on' => $onDay($schedule['day'])->toDateString(), 'amount' => $each]],
                default => $inMonth($each),
            },
            default => $spread($this->monthly_amount * $growth),
        };
    }

    /**
     * All that lands in one month — occurrencesIn() added up: what Month at
     * a Glance plans for it, and what an exact expense records.
     */
    public function landedIn(CarbonInterface $month, ?float $inflationRate = null): float
    {
        return array_sum(array_column($this->occurrencesIn($month, $inflationRate), 'amount'));
    }

    /**
     * All that lands in one calendar year, month by month: a one-time amount
     * in its year, a quarterly one in each quarter's month it is running —
     * what the year's tax is figured on, where amountInYear() prorates.
     */
    public function landedInYear(int $year, ?float $inflationRate = null): float
    {
        $total = 0.0;

        foreach (range(1, 12) as $month) {
            $total += $this->landedIn(now()->setDate($year, $month, 1)->startOfDay(), $inflationRate);
        }

        return $total;
    }

    /**
     * The deferrals that hold its pay back: a recurring income's, read from
     * the relation (Fleet::flows() loads it). Nothing for anything else.
     *
     * @return Collection<int, IncomeDeferral>
     */
    private function deferrals(): Collection
    {
        if (! $this->is_income || $this->frequency === 'once' || (! $this->exists && ! $this->relationLoaded('incomeDeferrals'))) {
            return collect();
        }

        return $this->incomeDeferrals;
    }

    /**
     * The changes in what it pays: a recurring income's, read from the
     * relation (Fleet::flows() loads it). Nothing for anything else.
     *
     * @return Collection<int, IncomeAdjustment>
     */
    private function adjustments(): Collection
    {
        if (! $this->is_income || $this->frequency === 'once' || (! $this->exists && ! $this->relationLoaded('incomeAdjustments'))) {
            return collect();
        }

        return $this->incomeAdjustments;
    }

    /**
     * What a payment on a day ("Y-m-d") is, as a share of its own amount:
     * every adjustment's share, together. 1 with none.
     */
    public function adjustmentFactorOn(string $on): float
    {
        return $this->adjustments()->reduce(fn (float $factor, IncomeAdjustment $adjustment): float => $factor * $adjustment->factorOn($on), 1.0);
    }

    /**
     * Its active months in a year, each counted at its adjustments' share on
     * its first day: plainly the months, with no adjustments.
     */
    private function adjustedMonthsIn(int $year, int $firstMonth, int $lastMonth): float
    {
        if ($firstMonth > $lastMonth) {
            return 0.0;
        }

        if ($this->adjustments()->isEmpty()) {
            return (float) ($lastMonth - $firstMonth + 1);
        }

        $months = 0.0;

        foreach (range($firstMonth, $lastMonth) as $month) {
            $months += $this->adjustmentFactorOn(sprintf('%04d-%02d-01', $year, $month));
        }

        return $months;
    }

    /**
     * Folds the lasting changes that have taken effect since they were
     * recorded into its amount, in the order they took effect, so its amount
     * stays what it pays today.
     */
    public function applyDueAdjustments(): void
    {
        $due = $this->adjustments()->filter(fn (IncomeAdjustment $adjustment): bool => ! $adjustment->is_temporary && $adjustment->applied_at === null && ! $adjustment->starts_on->isAfter(today()));

        $due->sortBy('starts_on')->each(fn (IncomeAdjustment $adjustment) => $adjustment->setRelation('flow', $this)->applyIfDue());
    }

    /** What a deferral holds back of its pay: every payment in its months. */
    public function heldBy(IncomeDeferral $deferral, ?float $inflationRate, ?int $retirementYear): float
    {
        return array_sum($this->heldByMonth($deferral, $inflationRate, $retirementYear));
    }

    /**
     * What a deferral holds back in each of its months, keyed "Y-m".
     *
     * @return array<string, float>
     */
    public function heldByMonth(IncomeDeferral $deferral, ?float $inflationRate, ?int $retirementYear): array
    {
        $held = [];

        for ($month = $deferral->from_month->copy()->startOfMonth(); $month <= $deferral->through_month; $month->addMonth()) {
            $landings = array_filter($this->scheduledIn($month, $inflationRate, $retirementYear), fn (array $landing): bool => $deferral->holds($month, $landing['on']));
            $held[$month->format('Y-m')] = array_sum(array_column($landings, 'amount'));
        }

        return $held;
    }

    /**
     * What its deferrals move into a year, less what they move out: pay
     * held in one year and paid in another. Nothing for a deferral paid in
     * the year it holds.
     */
    private function deferredInto(int $year, ?float $inflationRate, ?int $retirementYear): float
    {
        $net = 0.0;

        foreach ($this->deferrals() as $deferral) {
            // Working out what it holds is costly, and a projection asks
            // for every year: one that touches none of its years moves nothing.
            if ($deferral->paid_on->year !== $year && ($year < $deferral->from_month->year || $year > $deferral->through_month->year)) {
                continue;
            }

            foreach ($this->heldByMonth($deferral, $inflationRate, $retirementYear) as $month => $amount) {
                $net += ($deferral->paid_on->year === $year ? $amount : 0.0) - ((int) substr($month, 0, 4) === $year ? $amount : 0.0);
            }
        }

        return $net;
    }

    /**
     * What it grows at a year: the inflation rate in effect when it follows
     * inflation, otherwise its own. The inflation is the caller's to give —
     * the profile's, or an outlook's — since the flow cannot know
     * which tool is projecting it. Given none, an inflation-adjusted flow
     * falls back to the rate saved on it.
     */
    public function growthRateFor(?float $inflationRate): float
    {
        if ($this->is_value_share) {
            return $this->holding->expected_rate;
        }

        if ($this->is_inflation_adjusted && $inflationRate !== null) {
            return $inflationRate;
        }

        return $this->annual_growth_rate;
    }

    /**
     * How many years its amount has grown by a given one: from this year, or
     * for an escrow from the year it starts in, since a servicer's notice
     * gives the amount as it will be paid.
     */
    private function yearsOfGrowth(int $year): int
    {
        $from = $this->is_escrow ? max(now()->year, $this->starts_on?->year ?? 0) : now()->year;

        return max(0, $year - $from);
    }

    /**
     * Saves changes to the flow without rewriting what an exact flow has
     * already recorded. Its months so far are recorded first, at the amount
     * they were planned at, so a new amount reaches only this month onward —
     * and this month only if its figure is still the one filled in for it,
     * not one typed over it.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function revise(array $attributes, ?float $inflationRate): void
    {
        $this->recordExactActuals($inflationRate);

        $month = now()->startOfMonth();
        $wasPlanned = round($this->landedIn($month, $inflationRate), 2);

        $this->update($attributes);

        $current = $this->actuals()->whereDate('month', $month)->first();

        if ($this->is_exact && $current && abs($current->amount - $wasPlanned) < 0.005) {
            Actual::record($this, $month, round($this->landedIn($month, $inflationRate), 2));
        }

        $this->recordExactActuals($inflationRate);

        // A new gross or schedule moves what its paycheck pays into accounts.
        $this->paycheckLines()->with('flow')->get()->each->syncAccounts();

        $this->applyItemTreatment();
    }

    /**
     * Gives every income in this bucket the category and tax treatment it
     * sets for them, when it sets one. An earner only a wage or
     * self-employment income has goes back to the owner.
     */
    public function applyItemTreatment(): void
    {
        if ($this->item_treatment === null) {
            return;
        }

        $this->children()->update([
            ...$this->item_treatment,
            ...(in_array($this->item_treatment['taxation'], ['w2', 'self_employed'], true) ? [] : ['earner' => 'self']),
        ]);
        $this->unsetRelation('children');
    }

    /**
     * Charges this expense to a credit card instead of whatever paid it, at
     * one of the card's bonus categories or else its base rate. An item
     * already on the card through the outer flow goes on following it. The
     * card's own fee earns nothing on it, whatever is asked for.
     */
    public function chargeTo(Holding $card, ?CardReward $reward): void
    {
        $this->update([
            ...($this->charged_card_id === $card->id ? [] : ['card_id' => $card->id, 'account_id' => null]),
            ...($this->holding_id === $card->id
                ? ['card_reward_id' => null, 'cashback_rate' => 0]
                : ['card_reward_id' => $reward?->id, 'cashback_rate' => null]),
        ]);
    }

    /**
     * Says it can't go on a credit card, or that it can after all, through
     * the whole of its history: CardRewards then suggests it for none.
     */
    public function keepOffCards(bool $isOff = true): void
    {
        self::query()->whereKey($this->terms()->pluck('id'))->update(['is_not_for_cards' => $isOff]);
        $this->is_not_for_cards = $isOff;
        $this->syncOriginalAttribute('is_not_for_cards');
    }

    /**
     * Removes its paycheck's lines the long way, so the accounts they paid
     * into stop counting them, before the flow itself goes.
     */
    public function forgetPaycheck(): void
    {
        $this->paycheckLines()->get()->each->remove();
    }

    /**
     * Puts one-time incomes into this bucket as its items. Each keeps its
     * date and account, and its category and tax treatment unless the bucket
     * sets those for every item; its armada and holding go, an item following
     * its bucket's. Returns how many moved.
     *
     * @param  Collection<int, self>  $incomes
     */
    public function gather(Collection $incomes): int
    {
        $incomes = $incomes->filter(fn (self $income): bool => $income->canJoinBucket($this));

        $incomes->each(fn (self $income) => $income->update(['parent_id' => $this->id, 'armada_id' => null, 'holding_id' => null]));
        $this->applyItemTreatment();

        return $incomes->count();
    }

    /**
     * Takes a bucket's items back out to stand on their own, in the bucket's
     * armada, before the bucket itself is removed: removing a bucket never
     * removes the income in it.
     */
    public function ungroup(): void
    {
        $this->children()->update(['parent_id' => null, 'armada_id' => $this->armada_id]);
        $this->unsetRelation('children');
    }

    /**
     * Whether this flow can go into a bucket: another of the same user's
     * incomes, one-time, standing on its own and not itself a bucket.
     */
    public function canJoinBucket(self $bucket): bool
    {
        return $bucket->is_bucket
            && $this->user_id === $bucket->user_id
            && $this->isNot($bucket)
            && $this->direction === 'income'
            && $this->frequency === 'once'
            && $this->parent_id === null
            && ! $this->is_itemized
            && $this->percent_of_id === null;
    }

    /**
     * Records each month of an exact expense, from the month it was marked
     * exact up to the current one, at what that month was planned at. A
     * month that already has a figure keeps it, and one that plans nothing
     * — before it starts, after it ends, an annual bill's other months — is
     * left empty. Months still to come are never filled: they have not
     * happened yet.
     */
    public function recordExactActuals(?float $inflationRate): void
    {
        if (! $this->is_exact || $this->exact_from === null || $this->is_income || $this->is_compound) {
            return;
        }

        $recorded = $this->actuals()->pluck('month')->map(fn (CarbonInterface $month): string => $month->format('Y-m'));

        for ($month = $this->exact_from->copy()->startOfMonth(); $month <= now(); $month->addMonth()) {
            $planned = round($this->landedIn($month, $inflationRate), 2);

            if ($planned != 0.0 && ! $recorded->contains($month->format('Y-m'))) {
                Actual::record($this, $month->copy(), $planned);
            }
        }
    }

    /**
     * Records a one-time amount's month at what it was entered at, for one
     * added on Month at a Glance: it is written down because it happened.
     * One dated in a month still to come is left to be recorded when it does.
     */
    public function recordOneOffActual(?float $inflationRate): void
    {
        if ($this->frequency !== 'once' || $this->starts_on === null || $this->starts_on->isAfter(now()->endOfMonth())) {
            return;
        }

        $month = $this->starts_on->copy()->startOfMonth();
        $landed = round($this->landedIn($month, $inflationRate), 2);

        if ($landed != 0.0) {
            Actual::record($this, $month, $landed);
        }
    }

    /**
     * Records what an unplanned income came to in its month, unless that
     * month has a figure already: it is left out of what was planned, so
     * what came in is the only place it counts.
     */
    public function recordUnplannedActual(?float $inflationRate): void
    {
        if (! $this->is_unplanned || $this->starts_on === null || $this->actuals()->whereDate('month', $this->starts_on->copy()->startOfMonth())->exists()) {
            return;
        }

        $this->recordOneOffActual($inflationRate);
    }

    /**
     * Turns the expenses that are a share of this income into ordinary ones
     * at what they come to today — monthly, on the income's dates and
     * growth — so removing the income does not leave them meaning nothing.
     */
    public function freezeShares(): void
    {
        $this->shares->each(fn (self $share) => $share->update([
            'percent_of_id' => null,
            'percent' => null,
            'amount' => round($this->annual_amount * $share->percent / 100 / 12, 2),
            'frequency' => 'monthly',
            'hours_per_week' => null,
            'schedule' => null,
            'annual_growth_rate' => $this->annual_growth_rate,
            'is_inflation_adjusted' => $this->is_inflation_adjusted,
            'starts_on' => $this->starts_on,
            'ends_on' => $this->ends_on,
        ]));
    }

    /**
     * Its terms: every flow in its history, itself included, from the first
     * to start (an undated start first).
     *
     * @return Collection<int, self>
     */
    public function terms(): Collection
    {
        return self::query()->where(fn (Builder $query) => $query->whereKey($this->series_key)->orWhere('series_id', $this->series_key))
            ->get()->sortBy([fn (self $a, self $b): int => [$a->starts_on?->toDateString() ?? '', $a->id] <=> [$b->starts_on?->toDateString() ?? '', $b->id]])
            ->values();
    }

    /**
     * Records the next term of this expense: a new price, a move to another
     * frequency, or a restart after it was stopped. `$attributes` are the new
     * term's columns, `starts_on` included. This term, if it runs into that
     * day, ends the day before it, at `$previousAmount` when one is given
     * (a change recorded after the fact, when the amount had already been
     * typed over). Months it no longer lands in hand what was recorded for
     * them to the new term — but one an exact expense filled in itself is
     * dropped, for the new term to fill at its own amount.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function continueWith(array $attributes, ?float $previousAmount, ?float $inflationRate): self
    {
        $from = Carbon::parse($attributes['starts_on']);
        $revision = [];

        if ($this->ends_on === null || $this->ends_on->gte($from)) {
            $revision['ends_on'] = $from->copy()->subDay()->toDateString();
        }

        if ($previousAmount !== null && abs($previousAmount - $this->amount) >= 0.005) {
            $revision['amount'] = $previousAmount;
        }

        $planned = $this->plannedByRecordedMonth($inflationRate);

        if ($revision !== []) {
            $this->revise($revision, $inflationRate);
        }

        $next = self::query()->create([
            ...$attributes,
            'user_id' => $this->user_id,
            'series_id' => $this->series_key,
            'is_not_for_cards' => $this->is_not_for_cards ?? false,
            // An exact expense stays exact from when it was first marked so.
            'exact_from' => ($attributes['is_exact'] ?? false) && $this->is_exact ? $this->exact_from : ($attributes['exact_from'] ?? null),
        ]);

        $this->handOverActuals($planned, $next, $inflationRate);
        $next->recordExactActuals($inflationRate);

        return $next;
    }

    /**
     * Stops it on a day: its end date, as an edit would set it. What was
     * recorded for months it no longer lands in is kept, but for months an
     * exact expense filled in itself.
     */
    public function stopOn(CarbonInterface $on, ?float $inflationRate): void
    {
        $planned = $this->plannedByRecordedMonth($inflationRate);

        $this->revise(['ends_on' => $on->toDateString()], $inflationRate);
        $this->handOverActuals($planned, null, $inflationRate);
    }

    /**
     * Puts other expenses into this one's history as terms of it — two
     * Netflix records from before there was a history to keep them in. A
     * flow with a history of its own brings all of it.
     *
     * @param  Collection<int, self>  $flows
     */
    public function joinTerms(Collection $flows): void
    {
        foreach ($flows as $flow) {
            self::query()->where('series_id', $flow->series_key)->update(['series_id' => $this->series_key]);
            $flow->update(['series_id' => $this->series_key]);
        }
    }

    /**
     * Takes it out of its history, to stand on its own: before it is
     * removed, or when it was put in one by mistake. The first term handing
     * the history on to the next.
     */
    public function leaveSeries(): void
    {
        if ($this->series_id !== null) {
            $this->update(['series_id' => null]);

            return;
        }

        $terms = $this->terms()->reject(fn (self $term): bool => $term->is($this));

        if ($terms->isEmpty()) {
            return;
        }

        $first = $terms->first();
        self::query()->whereKey($terms->pluck('id'))->update(['series_id' => $first->id]);
        $first->update(['series_id' => null]);
    }

    /**
     * Whether its dates and another's share a day: two terms of one expense
     * never may. An undated start or end runs without limit; a one-time
     * amount is its one day.
     */
    public function overlaps(self $other): bool
    {
        [$start, $end] = $this->dateSpan();
        [$otherStart, $otherEnd] = $other->dateSpan();

        return $start <= $otherEnd && $otherStart <= $end;
    }

    /**
     * Its first and last days, "Y-m-d", open ends as far as they go.
     *
     * @return array{0: string, 1: string}
     */
    private function dateSpan(): array
    {
        if ($this->frequency === 'once') {
            $on = ($this->starts_on ?? today())->toDateString();

            return [$on, $on];
        }

        return [$this->starts_on?->toDateString() ?? '0000-01-01', $this->ends_on?->toDateString() ?? '9999-12-31'];
    }

    /**
     * What it planned for each month it has a figure recorded for, "Y-m"
     * keyed, before a change to its dates: what tells a figure an exact
     * expense filled in itself from one typed.
     *
     * @return array<string, float>
     */
    private function plannedByRecordedMonth(?float $inflationRate): array
    {
        return $this->actuals()->get()->mapWithKeys(fn (Actual $actual): array => [
            $actual->month->format('Y-m') => round($this->landedIn($actual->month, $inflationRate), 2),
        ])->all();
    }

    /**
     * Sees to what was recorded for months it no longer lands in after its
     * dates changed: a figure an exact expense filled in itself goes, and
     * any other moves to the term that follows it, if that has none of its
     * own for the month, or stays.
     *
     * @param  array<string, float>  $plannedBefore
     */
    private function handOverActuals(array $plannedBefore, ?self $next, ?float $inflationRate): void
    {
        foreach ($this->actuals()->get() as $actual) {
            $isAfterEnd = $this->ends_on !== null && $actual->month->gte($this->ends_on->copy()->startOfMonth());

            if (! $isAfterEnd || round($this->landedIn($actual->month, $inflationRate), 2) != 0.0) {
                continue;
            }

            if ($this->is_exact && abs($actual->amount - ($plannedBefore[$actual->month->format('Y-m')] ?? 0.0)) < 0.005) {
                $actual->delete();
            } elseif ($next !== null && ! $next->actuals()->whereDate('month', $actual->month)->exists()) {
                $actual->update(['flow_id' => $next->id]);
            }
        }
    }

    /** Its name in a list: an item's with what it is inside. Load `parent` first. */
    protected function fullName(): Attribute
    {
        return Attribute::get(fn (): string => $this->parent === null ? $this->name : "{$this->parent->name} › {$this->name}");
    }

    protected function isIncome(): Attribute
    {
        return Attribute::get(fn (): bool => $this->direction === 'income');
    }

    /**
     * The share of an income that reaches the bank: what its paycheck leaves
     * after taxes and deductions, or all of it without one.
     */
    protected function takeHomeShare(): Attribute
    {
        return Attribute::get(function (): float {
            // A one-time amount comes to nothing a year, so it is weighed as it stands.
            $isOnce = $this->frequency === 'once';
            $gross = $isOnce ? $this->amount : $this->annual_amount;

            if (! $this->has_paycheck || $this->paycheckLines->isEmpty() || $gross <= 0) {
                return 1.0;
            }

            $withheld = (float) $this->paycheckLines->whereIn('section', ['deduction', 'tax'])
                ->each(fn (PaycheckLine $line) => $line->setRelation('flow', $this))
                ->sum(fn (PaycheckLine $line): float => $isOnce ? $line->per_paycheck : $line->annual_amount);

            return max(0.0, 1 - $withheld / $gross);
        });
    }

    /**
     * The property it belongs to, for setting a rental's expenses against its
     * rent: the flotilla its holding is in, else the asset itself (or the
     * one a loan is secured by). Null for a flow that belongs to none.
     */
    protected function propertyKey(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->holding?->property_key);
    }

    /** Rent: income from a property, which its expenses are set against for tax. */
    protected function isRental(): Attribute
    {
        return Attribute::get(fn (): bool => $this->is_income && $this->category === 'rental' && $this->property_key !== null);
    }

    /**
     * The loans against a rental's property, whose interest is deducted from
     * its rent: its flotilla's, or those secured by its asset.
     */
    protected function propertyLoans(): Attribute
    {
        return Attribute::get(function (): Collection {
            if (! $this->is_rental) {
                return collect();
            }

            if ($this->holding->flotilla_id) {
                return $this->holding->flotilla->holdings->where('side', 'liability')->values();
            }

            return Holding::query()->whereKey($this->holding->secured_by_id ?? $this->holding->id)->first()?->securedDebts ?? collect();
        });
    }

    /**
     * What its property is depreciated by in a calendar year, for a rent:
     * its flotilla's (Flotilla::depreciationIn), the only place a property's
     * purchase is recorded. Nothing for anything but a rent, or for a
     * property in no flotilla.
     */
    public function propertyDepreciationIn(int $year): float
    {
        if (! $this->is_rental || ! $this->holding->flotilla_id) {
            return 0.0;
        }

        return $this->holding->flotilla->depreciationIn($year);
    }

    /**
     * How much of its pay its shifts move into `$year` for tax, less what
     * they move out: positive for a year that is taxed on pay from another,
     * negative for one whose pay is taxed elsewhere. Nothing with no shifts
     * loaded.
     */
    public function shiftIn(int $year): float
    {
        if (! $this->relationLoaded('incomeShifts')) {
            return 0.0;
        }

        return (float) $this->incomeShifts->where('to_year', $year)->sum('amount')
            - (float) $this->incomeShifts->where('from_year', $year)->sum('amount');
    }

    /**
     * Each year its shifts move pay into (positive) or out of (negative)
     * for tax.
     *
     * @return array<int, float>
     */
    public function shiftsByYear(): array
    {
        $years = [];

        foreach ($this->relationLoaded('incomeShifts') ? $this->incomeShifts : [] as $shift) {
            $years[$shift->from_year] = ($years[$shift->from_year] ?? 0.0) - $shift->amount;
            $years[$shift->to_year] = ($years[$shift->to_year] ?? 0.0) + $shift->amount;
        }

        return $years;
    }

    /**
     * Whether it is paid as a paycheck, with deductions, withholding and
     * benefits of its own (PaycheckLine): a W-2 wage. A one-time one (a
     * bonus) takes tax lines alone: see SavePaycheckLineRequest.
     */
    protected function hasPaycheck(): Attribute
    {
        return Attribute::get(fn (): bool => $this->is_income && $this->taxation === 'w2');
    }

    /**
     * How many paychecks it pays a year: its frequency's count, an hourly
     * wage's taken as weekly. None for a one-time amount.
     */
    protected function paychecksAYear(): Attribute
    {
        return Attribute::get(fn (): int => (int) config("finance.frequencies.{$this->frequency}.per_year", 0));
    }

    /**
     * The shares of a W-2 wage its before-tax deductions take out ahead of
     * tax: `income` skips income tax only (a traditional 401(k)), `both`
     * skips payroll tax too (an HSA, a premium through a cafeteria plan).
     * Shares of the gross, so they follow it through the years. Nothing for
     * any other income, or with no paycheck lines loaded.
     */
    protected function pretaxShares(): Attribute
    {
        return Attribute::get(function (): array {
            $shares = ['income' => 0.0, 'both' => 0.0];

            if ($this->taxation !== 'w2' || ! $this->relationLoaded('paycheckLines') || $this->annual_amount <= 0) {
                return $shares;
            }

            foreach ($this->paycheckLines as $line) {
                $type = config("finance.paycheck_line_types.{$line->type}");

                if (($type['section'] ?? null) !== 'deduction' || ! ($type['skips_income_tax'] ?? false)) {
                    continue;
                }

                $shares[($type['skips_payroll_tax'] ?? false) ? 'both' : 'income'] += $line->setRelation('flow', $this)->annual_amount / $this->annual_amount;
            }

            return array_map(fn (float $share): float => min(1.0, $share), $shares);
        });
    }

    /**
     * The share of a paycheck's gross its deductions take before it reaches
     * the bank: before- and after-tax alike, a 401(k) or HSA (which reach
     * their account as its monthly contribution) as much as a premium.
     * Withholding is not counted: what tax takes is figured elsewhere.
     * Nothing for an income with no paycheck lines loaded.
     */
    protected function deductionShare(): Attribute
    {
        return Attribute::get(function (): float {
            if (! $this->has_paycheck || ! $this->relationLoaded('paycheckLines') || $this->annual_amount <= 0) {
                return 0.0;
            }

            $taken = (float) $this->paycheckLines->where('section', 'deduction')
                ->sum(fn (PaycheckLine $line): float => $line->setRelation('flow', $this)->annual_amount);

            return min(1.0, $taken / $this->annual_amount);
        });
    }

    /**
     * The part of deduction_share that reaches no account of the fleet:
     * premiums, an FSA, a 401(k) naming no account. Spent, as far as a
     * projection can tell, where the rest is a contribution.
     */
    protected function spentDeductionShare(): Attribute
    {
        return Attribute::get(function (): float {
            if (! $this->has_paycheck || ! $this->relationLoaded('paycheckLines') || $this->annual_amount <= 0) {
                return 0.0;
            }

            $spent = (float) $this->paycheckLines->where('section', 'deduction')->whereNull('account_id')
                ->sum(fn (PaycheckLine $line): float => $line->setRelation('flow', $this)->annual_amount);

            return min(1.0, $spent / $this->annual_amount);
        });
    }

    /**
     * The share of the gross that counts as Social Security earnings: a W-2
     * wage less what its before-tax deductions take out ahead of payroll tax
     * (an HSA, a premium; a traditional 401(k) still counts), self-employment
     * income on the share self-employment tax is charged on. None for any
     * other income, which pays no Social Security tax. Capped at the wage
     * base by whatever adds it up, not here.
     */
    protected function coveredShare(): Attribute
    {
        return Attribute::get(fn (): float => match (true) {
            ! $this->is_income => 0.0,
            $this->taxation === 'w2' => max(0.0, 1 - $this->pretax_shares['both']),
            $this->taxation === 'self_employed' => (float) config('finance.tax.se_earnings_share'),
            default => 0.0,
        });
    }

    /**
     * What it costs each time: for a percentage of its holding's value, a
     * twelfth of that percentage of what the holding is worth today.
     */
    protected function amount(): Attribute
    {
        return Attribute::get(fn (mixed $value): float => $this->is_value_share
            ? round($this->holding->value * $this->percent / 100 / 12, 2)
            : (float) $value);
    }

    /**
     * Whether it is a percentage of its holding's value a year rather than
     * an amount of its own: only an expense, only of an asset.
     */
    protected function isValueShare(): Attribute
    {
        return Attribute::get(fn (): bool => (bool) $this->follows_value
            && $this->direction === 'expense'
            && $this->percent !== null
            && $this->holding_id !== null
            && $this->holding?->is_asset === true);
    }

    /** Whether it is a percentage of an income rather than an amount of its own. */
    protected function isShare(): Attribute
    {
        return Attribute::get(fn (): bool => $this->percent_of_id !== null && $this->percentOf !== null);
    }

    /** Whether other flows sit inside this one. */
    protected function isCompound(): Attribute
    {
        return Attribute::get(fn (): bool => $this->children->isNotEmpty());
    }

    /**
     * Whether it is over: a one-time amount dated before today, or a flow
     * whose end date has passed. A share of an income is over when the
     * income is.
     */
    protected function isPast(): Attribute
    {
        return Attribute::get(function (): bool {
            if ($this->is_share) {
                return $this->percentOf->is_past;
            }

            if ($this->frequency === 'once') {
                return $this->starts_on !== null && $this->starts_on->lt(today());
            }

            return $this->ends_on !== null && $this->ends_on->lt(today());
        });
    }

    /** Whether its category lets it hold items — "Household expenses" does. */
    protected function isItemized(): Attribute
    {
        return Attribute::get(fn (): bool => (bool) config("finance.flow_categories.{$this->direction}.{$this->category}.itemized", false));
    }

    /**
     * Whether it is an income bucket: a name over one-time incomes, its items,
     * with no amount of its own. See gather() and ungroup().
     */
    protected function isBucket(): Attribute
    {
        return Attribute::get(fn (): bool => $this->direction === 'income' && $this->is_itemized);
    }

    /**
     * The category and tax treatment a bucket sets for every income in it,
     * as the items' columns, or null when each keeps its own. A set
     * `item_category` is the switch; `item_taxation` null is not taxed.
     */
    protected function itemTreatment(): Attribute
    {
        return Attribute::get(function (): ?array {
            if (! $this->is_bucket || $this->item_category === null) {
                return null;
            }

            return [
                'category' => $this->item_category,
                'taxation' => $this->item_taxation,
                'taxed_portion' => $this->item_taxed_portion ?? 100.0,
            ];
        });
    }

    /**
     * The armada the flow sails in: its holding's when it belongs to one, the
     * outer flow's when it is an item, its own otherwise.
     */
    protected function armadaKey(): Attribute
    {
        return Attribute::get(function (): ?int {
            if ($this->holding) {
                return $this->holding->armada_key;
            }

            if ($this->parent) {
                return $this->parent->armada_key;
            }

            return $this->armada_id;
        });
    }

    /**
     * The asset the flow is paid into or out of, if any. An item inside
     * another is paid from wherever the outer flow is unless it names its
     * own, or is charged to a card: then it leaves no account until the
     * card is paid.
     */
    protected function routedAccountId(): Attribute
    {
        return Attribute::get(fn (): ?int => $this->charged_card_id !== null ? null : $this->account_id ?? $this->parent?->account_id);
    }

    /**
     * The credit card it is charged to, if any. An item inside another is
     * charged wherever the outer flow is unless it names a card of its own,
     * or an account: then it is paid from that, off the card.
     */
    protected function chargedCardId(): Attribute
    {
        return Attribute::get(function (): ?int {
            if ($this->direction !== 'expense') {
                return null;
            }

            return $this->card_id ?? ($this->account_id === null ? $this->parent?->card_id : null);
        });
    }

    /**
     * Whether it is a credit card's own fee, such as its annual fee: an
     * expense that belongs to the card (`holding_id`), and not only one
     * charged to it.
     */
    protected function isCardFee(): Attribute
    {
        return Attribute::get(fn (): bool => $this->direction === 'expense' && $this->holding_id !== null && (bool) $this->holding?->has_rewards);
    }

    /** The card itself, read from whichever of the two names it. */
    protected function chargedCard(): Attribute
    {
        return Attribute::get(function (): ?Holding {
            if ($this->charged_card_id === null) {
                return null;
            }

            return $this->card_id !== null ? $this->card : $this->parent->card;
        });
    }

    /**
     * Where its cashback rate comes from: `custom` (a rate of its own),
     * `category` (one of the card's bonus categories) or `base` (the card's
     * rate on everything). Null when it is charged to no card.
     */
    protected function cashbackSource(): Attribute
    {
        return Attribute::get(function (): ?string {
            if ($this->charged_card === null) {
                return null;
            }

            if ($this->cashback_rate !== null) {
                return 'custom';
            }

            if ($this->card_reward_id !== null && $this->cardReward?->holding_id === $this->charged_card_id) {
                return 'category';
            }

            return 'base';
        });
    }

    /**
     * The cashback it earns, as a percentage of what is charged, before any
     * bonus category's cap: see CardRewards for what the caps leave of it.
     */
    protected function cashbackPercent(): Attribute
    {
        return Attribute::get(fn (): float => match ($this->cashback_source) {
            'custom' => $this->cashback_rate,
            'category' => $this->cardReward->rate,
            'base' => (float) $this->charged_card->cashback_rate,
            default => 0.0,
        });
    }

    /**
     * The run rate: what the flow comes to over a full year at today's amount,
     * whatever its dates. Zero for a one-time flow, which has no run rate.
     */
    protected function annualAmount(): Attribute
    {
        return Attribute::get(function (): float {
            if ($this->is_share) {
                return $this->percentOf->annual_amount * $this->percent / 100;
            }

            if ($this->is_compound) {
                return (float) $this->children->sum->annual_amount;
            }

            $perYear = (float) config("finance.frequencies.{$this->frequency}.per_year", 0);

            if ($this->frequency === 'hourly') {
                return $this->amount * ($this->hours_per_week ?? 0) * $perYear;
            }

            return $this->amount * $perYear;
        });
    }

    protected function monthlyAmount(): Attribute
    {
        return Attribute::get(fn (): float => $this->annual_amount / 12);
    }

    /**
     * What the flow is contributing to this month's run rate: its monthly
     * amount if it is running now, nothing if it has not started, has ended,
     * or is a one-time amount.
     *
     * `monthly_amount` answers "what is this flow worth a month"; this answers
     * "what is coming in a month today". A pension that starts in 2039 has the
     * first and not the second, and totalling the first is how a household
     * ends up credited with income it will not see for thirteen years.
     */
    protected function currentMonthlyAmount(): Attribute
    {
        return Attribute::get(function (): float {
            if ($this->is_share) {
                return $this->percentOf->current_monthly_amount * $this->percent / 100;
            }

            if ($this->is_compound) {
                return (float) $this->children->sum->current_monthly_amount;
            }

            if ($this->frequency === 'once') {
                return 0.0;
            }

            return $this->plannedFor(now());
        });
    }

    /** Whether this is income from working, which stops at retirement. */
    protected function isEarned(): Attribute
    {
        return Attribute::get(fn (): bool => (bool) config("finance.flow_categories.income.{$this->category}.earned", false));
    }

    /**
     * The share of the flow that is taxed at all: none of an expense or of an
     * income with no tax treatment, otherwise its taxed portion.
     */
    protected function taxableShare(): Attribute
    {
        return Attribute::get(function (): float {
            if ($this->is_income && $this->taxation !== null) {
                return $this->taxed_portion / 100;
            }

            return 0.0;
        });
    }

    /** The first term of its history, by id: its own when it is the first or has none. */
    protected function seriesKey(): Attribute
    {
        return Attribute::get(fn (): int => $this->series_id ?? $this->id);
    }

    protected function categoryLabel(): Attribute
    {
        return Attribute::get(fn (): string => config("finance.flow_categories.{$this->direction}.{$this->category}.label", $this->category));
    }

    /**
     * How it changes from year to year, as the form offers it: `inflation`
     * follows the inflation of whatever projects it, `fixed` rises by a
     * known rate of its own (a lease escalator, a set pension increase), and
     * `static` never changes. Fixed at 0% is static: the two differ only in
     * name, so the columns hold no mode of their own.
     */
    protected function growthMode(): Attribute
    {
        return Attribute::get(function (): string {
            if ($this->is_inflation_adjusted) {
                return 'inflation';
            }

            return $this->annual_growth_rate == 0 ? 'static' : 'fixed';
        });
    }

    /**
     * When it lands, in words — "Fridays", "1st & 15th", "Mar, Jun, Sep,
     * Dec", "Apr 15" — or null with no schedule.
     */
    protected function scheduleLabel(): Attribute
    {
        return Attribute::get(function (): ?string {
            if ($this->is_share) {
                return $this->percentOf->schedule_label;
            }

            $schedule = $this->schedule ?? [];
            $ordinal = fn (int $day): string => $day.match (true) {
                in_array($day % 100, [11, 12, 13], true) => 'th',
                $day % 10 === 1 => 'st',
                $day % 10 === 2 => 'nd',
                $day % 10 === 3 => 'rd',
                default => 'th',
            };
            $weekday = fn (int $day): string => now()->startOfWeek(CarbonInterface::SUNDAY)->addDays($day)->format('l');
            $month = fn (int $month, string $format = 'M'): string => now()->setDate(2000, $month, 1)->format($format);

            return match (true) {
                isset($schedule['weekday']) && $this->frequency === 'biweekly' => 'Every other '.$weekday($schedule['weekday']),
                isset($schedule['weekday']) => $weekday($schedule['weekday']).'s',
                ! empty($schedule['days']) => implode(' & ', array_map($ordinal, $schedule['days'])),
                ! empty($schedule['months']) => implode(', ', array_map($month, $schedule['months'])),
                isset($schedule['month'], $schedule['day']) => $month($schedule['month']).' '.$schedule['day'],
                isset($schedule['month']) => 'In '.$month($schedule['month'], 'F'),
                isset($schedule['day']) => 'On the '.$ordinal($schedule['day']),
                default => null,
            };
        });
    }

    protected function props(): Attribute
    {
        return Attribute::get(fn (): array => [
            'id' => $this->id,
            'armada_id' => $this->armada_key,
            'holding_id' => $this->holding_id,
            'holding_name' => $this->holding?->name,
            'parent_id' => $this->parent_id,
            // The first term of the expense's history it is a later term of.
            'series_id' => $this->series_id,
            // The bucket or household expense it is an item of.
            'parent_name' => $this->parent_id ? $this->parent?->name : null,
            'is_bucket' => $this->is_bucket,
            'account_id' => $this->account_id,
            'account_name' => $this->account?->name,
            // The card it is charged to, and the cashback that earns.
            'card_id' => $this->card_id,
            'card_name' => $this->charged_card?->name,
            'is_card_inherited' => $this->card_id === null && $this->charged_card_id !== null,
            'card_reward_id' => $this->card_reward_id,
            'card_reward_name' => $this->cashback_source === 'category' ? $this->cardReward->name : null,
            'cashback_rate' => $this->cashback_rate,
            'cashback_percent' => $this->cashback_percent,
            'cashback_source' => $this->cashback_source,
            'is_itemized' => $this->is_itemized,
            'items_count' => $this->children->count(),
            // A bucket's items landing this calendar year, and the next to come.
            'bucket_year_amount' => $this->is_bucket ? round((float) $this->children->sum(fn (self $item): float => $item->landedInYear(now()->year)), 2) : null,
            'bucket_next_on' => $this->is_bucket ? $this->children->filter(fn (self $item): bool => $item->starts_on?->gte(today()) ?? false)->min('starts_on')?->toDateString() : null,
            'direction' => $this->direction,
            'category' => $this->category,
            'category_label' => $this->category_label,
            'name' => $this->name,
            'amount' => $this->amount,
            'percent_of_id' => $this->percent_of_id,
            'percent' => $this->percent,
            'follows_value' => $this->is_value_share,
            'percent_of_name' => $this->percentOf?->name,
            'frequency' => $this->frequency,
            'frequency_label' => $this->is_share
                ? config("finance.frequencies.{$this->percentOf->frequency}.label", $this->percentOf->frequency)
                : config("finance.frequencies.{$this->frequency}.label", $this->frequency),
            'hours_per_week' => $this->hours_per_week,
            'schedule' => $this->schedule,
            'schedule_label' => $this->schedule_label,
            'annual_growth_rate' => $this->annual_growth_rate,
            'is_inflation_adjusted' => $this->is_inflation_adjusted,
            'growth_mode' => $this->growth_mode,
            'taxation' => $this->taxation,
            'taxation_label' => config("finance.flow_taxations.{$this->taxation}.label"),
            'taxed_portion' => $this->taxed_portion,
            // What a bucket sets for every income in it; null leaves each its own.
            'item_category' => $this->item_category,
            'item_taxation' => $this->item_taxation,
            'item_taxed_portion' => $this->item_taxed_portion,
            'earner' => $this->earner,
            'is_essential' => $this->is_essential,
            'is_exact' => $this->is_exact,
            // A one-time income that came in without being counted on.
            'is_unplanned' => $this->is_unplanned,
            'is_escrow' => (bool) $this->is_escrow,
            'starts_on' => $this->starts_on?->toDateString(),
            'ends_on' => $this->ends_on?->toDateString(),
            // Pay held back and paid later, still to land or landing this year.
            'deferrals' => $this->deferrals()->filter(fn (IncomeDeferral $deferral): bool => $deferral->paid_on->year >= now()->year)->map(fn (IncomeDeferral $deferral): array => $deferral->setRelation('flow', $this)->props)->values()->all(),
            // One with items inside costs what they come to today: those that
            // have ended, a bill's old prices among them, are not in it.
            'monthly_amount' => round($this->is_compound ? $this->current_monthly_amount : $this->monthly_amount, 2),
            'annual_amount' => round($this->annual_amount, 2),
            // What it brings in or costs a month today, which a table totals.
            'current_monthly_amount' => round($this->current_monthly_amount, 2),
            'is_running' => $this->is_share
                ? $this->percentOf->current_monthly_amount > 0 || $this->percentOf->amount == 0 || $this->percentOf->is_compound
                : $this->is_compound || $this->frequency === 'once' || $this->current_monthly_amount > 0 || $this->amount == 0,
            // Not running because it has yet to begin, rather than because
            // it is over. Decided here, in app time: a browser's idea of
            // today is UTC's by the evening.
            'starts_later' => (bool) ($this->is_share ? $this->percentOf : $this)->starts_on?->isAfter(today()),
            // A wage's paycheck: whether it has one, and what its taxes and
            // deductions take a month, beside `monthly_amount`, before the
            // rest lands in the bank. Nothing for any other income.
            'has_paycheck' => $this->has_paycheck,
            'withheld_monthly' => $this->relationLoaded('paycheckLines')
                ? round((float) $this->paycheckLines->whereIn('section', ['deduction', 'tax'])->each->setRelation('flow', $this)->sum->annual_amount / 12, 2)
                : 0.0,
        ]);
    }

    // Scopes

    public function scopeOnlyIncome(Builder $query): Builder
    {
        return $query->where('direction', 'income');
    }

    public function scopeOnlyExpenses(Builder $query): Builder
    {
        return $query->where('direction', 'expense');
    }

    /** Flows that stand on their own, not items inside another. */
    public function scopeOnlyTopLevel(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('parent_id'));
    }

    /** Income before expenses, then by category, then as entered. */
    public function scopeInDefaultOrder(Builder $query): Builder
    {
        return $query->orderByDesc('direction')->orderBy('category')->orderBy('id');
    }

    // Relationships

    /** @return BelongsTo<Armada, $this> */
    public function armada(): BelongsTo
    {
        return $this->belongsTo(Armada::class);
    }

    /** @return BelongsTo<Holding, $this> */
    public function holding(): BelongsTo
    {
        return $this->belongsTo(Holding::class);
    }

    /** @return BelongsTo<Holding, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Holding::class, 'account_id');
    }

    /**
     * The credit card it is charged to.
     *
     * @return BelongsTo<Holding, $this>
     */
    public function card(): BelongsTo
    {
        return $this->belongsTo(Holding::class, 'card_id');
    }

    /**
     * The card's bonus category it earns, if one was chosen.
     *
     * @return BelongsTo<CardReward, $this>
     */
    public function cardReward(): BelongsTo
    {
        return $this->belongsTo(CardReward::class);
    }

    /** @return BelongsTo<Flow, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<Flow, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * The income this expense is a percentage of.
     *
     * @return BelongsTo<Flow, $this>
     */
    public function percentOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'percent_of_id');
    }

    /**
     * The expenses that are a percentage of this income.
     *
     * @return HasMany<Flow, $this>
     */
    public function shares(): HasMany
    {
        return $this->hasMany(self::class, 'percent_of_id');
    }

    /** @return HasMany<IncomeShift, $this> */
    public function incomeShifts(): HasMany
    {
        return $this->hasMany(IncomeShift::class);
    }

    /** @return HasMany<IncomeDeferral, $this> */
    public function incomeDeferrals(): HasMany
    {
        return $this->hasMany(IncomeDeferral::class)->orderBy('from_month');
    }

    /** @return HasMany<IncomeAdjustment, $this> */
    public function incomeAdjustments(): HasMany
    {
        return $this->hasMany(IncomeAdjustment::class)->orderBy('starts_on');
    }

    /** @return HasMany<PaycheckLine, $this> */
    public function paycheckLines(): HasMany
    {
        return $this->hasMany(PaycheckLine::class);
    }

    /**
     * The later terms of the expense this is the first term of.
     *
     * @return HasMany<Flow, $this>
     */
    public function seriesTerms(): HasMany
    {
        return $this->hasMany(self::class, 'series_id');
    }

    /** @return HasMany<Actual, $this> */
    public function actuals(): HasMany
    {
        return $this->hasMany(Actual::class);
    }
}
