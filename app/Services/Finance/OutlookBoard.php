<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Armada;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\OperationPlan;
use App\Models\Finance\Outlook;
use App\Models\Finance\OutlookFlow;
use App\Models\Finance\OutlookHolding;
use App\Models\Finance\Profile;
use App\Models\Finance\Transfer;
use App\Models\User;
use Closure;

/**
 * Outlooks: every income and expense, year by year from now to
 * the end of the plan, under one outlook's assumptions.
 *
 * A year's figure for a flow is settled in two steps. The rate decides what it
 * would be — the outlook's rate for that flow when it has one, the flow's own
 * when it does not — through Flow::amountInYear(), so start and end dates and
 * the stop at retirement all still apply. Then a year the outlook has pinned
 * takes the pinned amount instead, and only that year: a pin does not move the
 * years after it — unless the outlook also starts the rate again from it, in
 * which case the years after compound from the pinned amount, up to the next
 * year it starts again from.
 *
 * Everything is in nominal dollars — the amounts as they would be written on
 * the day, not deflated to today's.
 *
 * Each year's income is then taxed as a whole (TaxCalculator::flowTaxFor()),
 * by the treatment each flow carries, on tables indexed to that year at the
 * outlook's inflation rate (the profile's with none), so "left over" is after
 * tax and after the paycheck deductions that reach no account. A flow's own row
 * stays gross: tax is a property of the year's income together, and has no
 * honest share to hang on one flow.
 *
 * A compound flow — "Household expenses" with items inside — is projected
 * item by item and listed as one group: its rate, when the outlook gives it
 * one, reaches every item that has none of its own.
 *
 * A loan's principal and interest is an expense too, worked out from the loan
 * (loanRows()) until it is paid off; its escrow is a flow already. Extra
 * payments made by a transfer are not counted, nor do they end it sooner.
 *
 * The holdings are projected beside the flows, by FleetLedger, so what an
 * asset earns is kept apart from the money moved into or out of it. An
 * outlook may give a holding its own rate and monthly contribution, and pin
 * a year-end to a value; the years after a pinned one carry on from it.
 */
class OutlookBoard
{
    public function __construct(
        private Fleet $fleet,
        private TaxCalculator $tax,
        private FleetLedger $ledger,
        private CardRewards $rewards,
    ) {}

    /**
     * The list page: each outlook's lifetime totals beside the baseline's,
     * the baseline being every flow projected as it stands.
     *
     * @return array<string, mixed>
     */
    public function listFor(User $user): array
    {
        $profile = Profile::for($user);
        $flows = $this->fleet->flows($user);
        $holdings = $this->fleet->holdings($user);
        $baseline = $this->totals($this->plan($flows, $holdings, null, $profile), $profile);

        $baselineNet = $this->summary($baseline)['net'];
        // A setting counts wherever it is: on a flow, on a group, or on an
        // item inside one.
        $flowIds = $flows->modelKeys();
        $itemIds = $this->fleet->flowLeaves($flows)->pluck('id')->all();

        $outlooks = Outlook::query()->onlyOwnedBy($user)->inDefaultOrder()->with(['outlookFlows', 'outlookHoldings'])->get();
        $plans = OperationPlan::namesBy($user, 'outlook_id');

        return [
            'horizon' => $this->horizon($profile),
            'has_flows' => $flows->isNotEmpty(),
            'baseline' => ['summary' => $this->summary($baseline), 'totals' => $baseline],
            'outlooks' => $outlooks->map(function (Outlook $outlook) use ($flows, $holdings, $profile, $baselineNet, $flowIds, $itemIds, $plans): array {
                $assumed = $profile->under($outlook);
                $totals = $this->totals($this->plan($flows, $holdings, $outlook, $assumed), $assumed);
                $summary = $this->summary($totals);

                return [
                    ...$outlook->props,
                    // The Operation Plans using it, for a removal to name.
                    'plans' => $plans[$outlook->id] ?? [],
                    'adjusted_count' => $outlook->outlookFlows->whereIn('flow_id', [...$flowIds, ...$itemIds])->unique('flow_id')->count(),
                    'summary' => $summary,
                    'net_vs_baseline' => round($summary['net'] - $baselineNet, 2),
                    'left_over' => $this->leftOver($totals),
                    'totals' => $totals,
                ];
            })->values(),
        ];
    }

    /**
     * One outlook's page: every flow with its series, and the totals.
     *
     * @return array<string, mixed>
     */
    public function for(User $user, Outlook $outlook): array
    {
        $asEntered = Profile::for($user);
        $profile = $asEntered->under($outlook);
        $flows = $this->fleet->flows($user);

        $fleet = $this->fleet->holdings($user, $profile);
        $rows = $this->plan($flows, $fleet, $outlook, $profile);
        $totals = $this->totals($rows, $profile);
        $summary = $this->summary($totals);
        $baseline = $this->summary($this->totals($this->plan($flows, $fleet, null, $asEntered), $asEntered));
        $listed = $this->grouped($flows, $rows, $outlook->outlookFlows);
        $holdings = $this->holdings($user, $rows, $totals, $outlook->outlookHoldings, $profile, $fleet);

        return [
            'outlook' => $outlook->props,
            'horizon' => $this->horizon($profile),
            // What the tax tables rise by each year: the outlook's inflation.
            'inflation_rate' => $profile->inflation_rate,
            'income' => $listed->where('direction', 'income')->values(),
            'expenses' => $listed->where('direction', 'expense')->concat($rows->where('is_loan', true))->values(),
            'totals' => $totals,
            'summary' => $summary,
            'net_vs_baseline' => round($summary['net'] - $baseline['net'], 2),
            'assets' => $holdings['rows']->where('side', 'asset')->values(),
            'liabilities' => $holdings['rows']->where('side', 'liability')->values(),
            'net_worth' => $holdings['net_worth'],
            'unfunded' => $holdings['unfunded'],
            'armadas' => $this->byArmada($user, $rows, $holdings['rows']),
        ];
    }

    /**
     * The fleet's holdings year by year under an outlook: each leaf with its
     * series, and the two sides of the balance sheet added up.
     *
     * Public for ArmadaBoard, which projects one armada's holdings as they
     * stand.
     *
     * @param  Collection<int, array<string, mixed>>  $rows  The flows, from rows().
     * @param  list<array<string, int|float>>  $totals  From totals(): the tax each year's routed income loses comes from here.
     * @param  Collection<int, OutlookHolding>  $settings  Empty for the baseline.
     * @param  Collection<int, Holding>|null  $listed  The fleet's holdings, if the caller has them already (Fleet::holdings()).
     * @return array{rows: Collection<int, array<string, mixed>>, net_worth: list<array<string, int|float>>, unfunded: float}
     */
    public function holdings(User $user, Collection $rows, array $totals, Collection $settings, Profile $profile, ?Collection $listed = null): array
    {
        $leaves = $this->fleet->leaves($listed ?? $this->fleet->holdings($user, $profile));
        $settings = $this->holdingSettings($settings);
        $run = $this->ledgerRun($user, $leaves, $rows, $totals, $profile);

        $ledger = $run($settings);

        // What each year would have come to with nothing pinned, for the
        // dashed line and to undo a pin. Only worked out when something is.
        $hasPins = collect($settings)->contains(fn (array $setting): bool => ! empty($setting['overrides']));
        $unpinned = $hasPins ? $run(array_map(fn (array $setting): array => [...$setting, 'overrides' => null], $settings)) : $ledger;

        $birthYear = $profile->birth_year;

        return [
            'rows' => $leaves->map(function (Holding $holding) use ($ledger, $unpinned, $settings, $birthYear): array {
                $setting = $settings[$holding->id] ?? [];
                $years = $ledger['holdings'][$holding->id];

                $series = array_map(fn (array $year, array $base): array => [
                    'year' => $year['year'],
                    'age' => $year['year'] - $birthYear,
                    'base' => round($base['end'], 2),
                    'amount' => round($year['end'], 2),
                    'is_pinned' => $year['is_pinned'],
                    'start' => round($year['start'], 2),
                    'growth' => round($year['growth'], 2),
                    'contributions' => round($year['contributions'], 2),
                    'deposits' => round($year['deposits'], 2),
                    'withdrawals' => round($year['withdrawals'], 2),
                    // A card's: expenses charged to it, and cashback credited back.
                    'charges' => round($year['charges'], 2),
                    'rewards' => round($year['rewards'], 2),
                    'transfers_in' => round($year['transfers_in'], 2),
                    'transfers_out' => round($year['transfers_out'], 2),
                    // Money moved in the year, less money moved out. For a
                    // debt payments, transfers in and card rewards bring the
                    // balance down, and charges put it up.
                    'moved' => round($holding->is_asset
                        ? $year['contributions'] + $year['deposits'] + $year['transfers_in'] - $year['withdrawals'] - $year['transfers_out']
                        : $year['contributions'] + $year['transfers_in'] + $year['rewards'] - $year['charges'], 2),
                    'unfunded' => round($year['unfunded'], 2),
                ], $years, $unpinned['holdings'][$holding->id]);

                return [
                    'id' => $holding->id,
                    'name' => $holding->full_name,
                    'side' => $holding->side,
                    'type_label' => $holding->type_label,
                    'armada_id' => $holding->armada_key,
                    'own_rate' => round($holding->expected_rate, 3),
                    'rate' => $setting['annual_rate'] ?? round($holding->expected_rate, 3),
                    'has_outlook_rate' => ($setting['annual_rate'] ?? null) !== null,
                    'own_contribution' => $holding->monthly_contribution,
                    'contribution' => $setting['monthly_contribution'] ?? $holding->monthly_contribution,
                    'has_outlook_contribution' => ($setting['monthly_contribution'] ?? null) !== null,
                    'pinned_count' => count(array_filter($series, fn (array $point): bool => $point['is_pinned'])),
                    'start' => round($holding->value, 2),
                    'end' => $series === [] ? round($holding->value, 2) : $series[array_key_last($series)]['amount'],
                    // The two halves of how it got there, over the whole plan.
                    'growth' => round(array_sum(array_column($series, 'growth')), 2),
                    'moved' => round(array_sum(array_column($series, 'moved')), 2),
                    'unfunded' => round(array_sum(array_column($series, 'unfunded')), 2),
                    'series' => $series,
                ];
            })->values(),
            'net_worth' => array_map(fn (array $year): array => [
                'year' => $year['year'],
                'age' => $year['year'] - $birthYear,
                'assets' => round($year['assets'], 2),
                'liabilities' => round($year['liabilities'], 2),
                'net_worth' => round($year['net_worth'], 2),
            ], $ledger['totals']),
            'unfunded' => round(array_sum(array_column($ledger['totals'], 'unfunded')), 2),
        ];
    }

    /**
     * Net worth at the end of each month from this one on, keyed "Y-m",
     * under an outlook or, with none, as entered: FleetLedger started at
     * the current month, so each month is the calendar's.
     *
     * @return array<string, float>
     */
    public function monthlyNetWorth(User $user, ?Outlook $outlook = null): array
    {
        return $this->planWithNetWorth($user, $this->fleet->flows($user), $this->fleet->holdings($user), $outlook, Profile::for($user))['net_worth'];
    }

    /**
     * totals() of plan() and monthlyNetWorth() together, from the flows and
     * holdings already listed, working the rows out once: what a page that
     * shows both (Year at a Glance) would otherwise build twice. The loans'
     * rows carry no tax, so the plan's totals tax the ledger's years as the
     * flows' alone would.
     *
     * @param  Collection<int, Flow>  $flows  As listed — Fleet::flows().
     * @param  Collection<int, Holding>  $holdings  As listed — Fleet::holdings(). Listed again under an outlook, for its market return.
     * @return array{totals: list<array<string, int|float>>, net_worth: array<string, float>}
     */
    public function planWithNetWorth(User $user, Collection $flows, Collection $holdings, ?Outlook $outlook, Profile $profile): array
    {
        if ($outlook !== null) {
            $profile = $profile->under($outlook);
            $holdings = $this->fleet->holdings($user, $profile);
        }

        $rows = $this->rows($flows, $outlook?->outlookFlows ?? collect(), $profile);
        $totals = $this->totals($rows->concat($this->loanRows($holdings, $outlook?->outlookHoldings ?? collect(), $profile)), $profile);
        $run = $this->ledgerRun($user, $this->fleet->leaves($holdings), $rows, $totals, $profile, now()->month);

        return [
            'totals' => $totals,
            'net_worth' => array_map(fn (array $month): float => round($month['net_worth'], 2), $run($this->holdingSettings($outlook?->outlookHoldings ?? collect()))['months']),
        ];
    }

    /**
     * An outlook's settings for each holding, keyed by its id.
     *
     * @param  Collection<int, OutlookHolding>  $settings
     * @return array<int, array<string, mixed>>
     */
    private function holdingSettings(Collection $settings): array
    {
        return $settings->keyBy('holding_id')
            ->map(fn (OutlookHolding $setting): array => $setting->only(['annual_rate', 'monthly_contribution', 'overrides']))
            ->all();
    }

    /**
     * FleetLedger::run() with everything but the holdings' settings filled
     * in: the routed flows, the transfers, each year's tax rate and the
     * retirement year.
     *
     * @param  Collection<int, Holding>  $leaves
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  list<array<string, int|float>>  $totals
     * @return Closure(array<int, array<string, mixed>>): array<string, mixed>
     */
    private function ledgerRun(User $user, Collection $leaves, Collection $rows, array $totals, Profile $profile, int $fromMonth = 1): Closure
    {
        $years = $this->years($profile);
        $transfers = Transfer::query()->onlyOwnedBy($user)->onlyActive()->inDefaultOrder()->get();

        $routed = $rows->filter(fn (array $row): bool => $row['account_id'] !== null || ($row['card_id'] ?? null) !== null)->map(fn (array $row): array => [
            'account_id' => $row['account_id'],
            'card_id' => $row['card_id'] ?? null,
            'cashback' => $row['cashback'] ?? 0.0,
            'direction' => $row['direction'],
            'taxable_share' => $row['taxable_share'],
            'deduction_share' => $row['deduction_share'] ?? 0.0,
            'amounts' => array_column($row['series'], 'amount', 'year'),
        ])->values()->all();

        $taxRates = $this->taxRates($rows, $totals);
        $retirementYear = $profile->retirement_year;

        return fn (array $settings): array => $this->ledger->run($leaves, $years, $routed, $transfers, $settings, $taxRates, $retirementYear, $fromMonth);
    }

    /**
     * The share of a taxed income each year loses to tax: the year's tax
     * over the taxable share of every taxed income. What FleetLedger nets a
     * routed income by, on that same base (amount × taxable_share), so that
     * were every income routed the ledger would take the year's tax exactly
     * — not more, as it would over what is left taxed once rental expenses,
     * before-tax deductions and shifts have come off.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  list<array<string, int|float>>  $totals
     * @return array<int, float>
     */
    private function taxRates(Collection $rows, array $totals): array
    {
        $taxed = [];

        foreach ($rows as $row) {
            if ($row['direction'] !== 'income' || $row['taxation'] === null) {
                continue;
            }

            foreach ($row['series'] as $point) {
                $taxed[$point['year']] = ($taxed[$point['year']] ?? 0.0) + $point['amount'] * $row['taxable_share'];
            }
        }

        $rates = [];

        foreach ($totals as $year) {
            $rates[$year['year']] = ($taxed[$year['year']] ?? 0.0) > 0 ? $year['taxes'] / $taxed[$year['year']] : 0.0;
        }

        return $rates;
    }

    /**
     * The plan added up armada by armada: what each brings in and spends
     * over the whole of it, and what its holdings are worth at each end.
     * Whatever belongs to no armada is the last row, when there is any.
     *
     * Public for ArmadaBoard.
     *
     * @param  Collection<int, array<string, mixed>>  $flowRows
     * @param  Collection<int, array<string, mixed>>  $holdingRows
     * @return list<array<string, mixed>>
     */
    public function byArmada(User $user, Collection $flowRows, Collection $holdingRows): array
    {
        $armadas = Armada::query()->onlyOwnedBy($user)->inDefaultOrder()->get()->map->only(['id', 'name']);

        $hasUnassigned = $flowRows->contains('armada_id', null) || $holdingRows->contains('armada_id', null);

        if ($armadas->isEmpty()) {
            return [];
        }

        if ($hasUnassigned) {
            $armadas->push(['id' => null, 'name' => 'Unassigned']);
        }

        $signed = fn (Collection $holdings, string $key): float => (float) $holdings->sum(fn (array $row): float => $row['side'] === 'asset' ? $row[$key] : -$row[$key]);

        return $armadas->map(function (array $armada) use ($flowRows, $holdingRows, $signed): array {
            $flows = $flowRows->where('armada_id', $armada['id']);
            $holdings = $holdingRows->where('armada_id', $armada['id']);
            $income = (float) $flows->where('direction', 'income')->sum('total');
            $expenses = (float) $flows->where('direction', 'expense')->sum('total');

            return [
                ...$armada,
                'income' => round($income, 2),
                'expenses' => round($expenses, 2),
                'cashflow' => round($income - $expenses, 2),
                'net_worth_start' => round($signed($holdings, 'start'), 2),
                'net_worth_end' => round($signed($holdings, 'end'), 2),
                'growth' => round($signed($holdings->where('side', 'asset'), 'growth') - (float) $holdings->where('side', 'liability')->sum('growth'), 2),
                'holdings_count' => $holdings->count(),
                'flows_count' => $flows->count(),
            ];
        })->values()->all();
    }

    /**
     * Everything that comes in and goes out, year by year: the flows
     * (rows()) and what is paid on the loans (loanRows()), under an outlook
     * or, with none, as entered. What anything adding up expenses reads;
     * rows() alone will do where only the tax matters.
     *
     * @param  Collection<int, Flow>  $flows  As listed — Fleet::flows().
     * @param  Collection<int, Holding>  $holdings  As listed — Fleet::holdings().
     * @return Collection<int, array<string, mixed>>
     */
    public function plan(Collection $flows, Collection $holdings, ?Outlook $outlook, Profile $profile, ?float $inflationRate = null): Collection
    {
        return $this->rows($flows, $outlook?->outlookFlows ?? collect(), $profile, $inflationRate)
            ->concat($this->loanRows($holdings, $outlook?->outlookHoldings ?? collect(), $profile));
    }

    /**
     * Each loan's principal and interest as an expense's row, as far as the
     * totals and the page read one. It names no account and no property:
     * FleetLedger takes the payment out of its account itself, and principal
     * is no deduction (the interest is set against the rent by rows()).
     *
     * @param  Collection<int, Holding>  $holdings
     * @param  Collection<int, OutlookHolding>  $settings  Empty for the baseline.
     * @return Collection<int, array<string, mixed>>
     */
    private function loanRows(Collection $holdings, Collection $settings, Profile $profile): Collection
    {
        $settings = $this->holdingSettings($settings);
        $years = $this->years($profile);
        $birthYear = $profile->birth_year;

        return $holdings->where('side', 'liability')->map(function (Holding $loan) use ($settings, $years, $birthYear): array {
            $payments = $years === [] ? [] : $loan->paymentsByYear(max($years), $settings[$loan->id] ?? []);
            $series = array_map(fn (int $year): array => [
                'year' => $year,
                'age' => $year - $birthYear,
                'amount' => round($payments[$year] ?? 0.0, 2),
            ], $years);
            $paid = array_filter($series, fn (array $point): bool => $point['amount'] > 0);

            return [
                'id' => "loan-{$loan->id}",
                'is_loan' => true,
                'holding_id' => $loan->id,
                'name' => "{$loan->name} payment",
                'direction' => 'expense',
                'category' => 'debt',
                'category_label' => 'Loan payments',
                'armada_id' => $loan->armada_key,
                'account_id' => null,
                'is_group' => false,
                'is_rental' => false,
                'taxation' => null,
                'taxable_share' => 0.0,
                'last_year' => $paid === [] ? null : end($paid)['year'],
                'total' => round(array_sum(array_column($series, 'amount')), 2),
                'series' => $series,
            ];
        })->filter(fn (array $row): bool => $row['total'] > 0)->values();
    }

    /**
     * Each flow that carries an amount of its own, under an outlook's
     * settings: a compound flow is replaced by its items, so adding these up
     * counts every dollar once.
     *
     * An item with no setting of its own takes the rate the outlook gave the
     * flow it sits inside, if it gave one.
     *
     * A flow that follows inflation, with no rate from the outlook, grows at
     * `$inflationRate`: the inflation of whatever is projecting it. Null is
     * the profile's, which under an outlook (Profile::under()) is the outlook's.
     *
     * An expense that is a share of an income is that income's row, year by
     * year, times the share — the outlook's rate and pinned years for the
     * income included — and only a year pinned on the expense itself differs.
     * It has no rate of its own to give.
     *
     * @param  Collection<int, Flow>  $flows  As listed — Fleet::flows().
     * @param  Collection<int, OutlookFlow>  $settings  Empty for the baseline.
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(Collection $flows, Collection $settings, Profile $profile, ?float $inflationRate = null): Collection
    {
        $settings = $settings->keyBy('flow_id');

        // Worked out once for every row: each reads the profile's birth
        // date, which is parsed afresh on every read.
        $plan = [
            'years' => $this->years($profile),
            'retirement_year' => $profile->retirement_year,
            'birth_year' => $profile->birth_year,
            'inflation_rate' => $inflationRate ?? $profile->inflation_rate,
            'rental_losses' => $profile->rental_losses,
        ];

        $leaves = $this->fleet->flowLeaves($flows);
        // What each expense charged to a card earns back, after caps.
        $cards = $leaves->map(fn (Flow $flow): ?Holding => $flow->charged_card)->filter()->unique('id')->each->loadMissing('cardRewards');
        $cashback = $this->rewards->shares($leaves, $cards);
        $rows = $leaves
            ->map(fn (Flow $flow): array => [
                ...$this->row($flow, $settings->get($flow->id), $plan, $settings->get($flow->parent_id)?->annual_growth_rate),
                'cashback' => $cashback[$flow->id] ?? 0.0,
            ])
            ->keyBy('id');

        // A rental property's mortgage interest and depreciation each year, carried once on
        // the first of its rents for yearly() to set against them.
        $interestCarried = [];

        return $leaves->map(function (Flow $flow) use ($rows, $plan, &$interestCarried): array {
            if ($flow->is_share && $rows->has($flow->percent_of_id)) {
                return $this->shareRow($rows[$flow->id], $rows[$flow->percent_of_id], $flow->percent);
            }

            if ($flow->is_rental && ! isset($interestCarried[$flow->property_key])) {
                $interestCarried[$flow->property_key] = true;
                $lastYear = max($plan['years'] ?: [now()->year]);

                $deductions = $flow->property_loans->reduce(function (array $years, Holding $loan) use ($lastYear): array {
                    foreach ($loan->rentalLoanDeductionsByYear($lastYear) as $year => $interest) {
                        $years[$year] = ($years[$year] ?? 0.0) + $interest;
                    }

                    return $years;
                }, []);

                // And what the property is depreciated by, which needs no cash.
                foreach ($plan['years'] as $year) {
                    $depreciation = $flow->propertyDepreciationIn($year);

                    if ($depreciation > 0) {
                        $deductions[$year] = ($deductions[$year] ?? 0.0) + $depreciation;
                    }
                }

                return [...$rows[$flow->id], 'property_deductions' => $deductions, 'rental_losses' => $plan['rental_losses']];
            }

            return $rows[$flow->id];
        })->values();
    }

    /**
     * A share's row, put on its income's figures: each year is the income's
     * as projected here times the share, unless the share has that year
     * pinned itself.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $income
     * @return array<string, mixed>
     */
    private function shareRow(array $row, array $income, float $percent): array
    {
        foreach ($row['series'] as $index => $point) {
            $from = $income['series'][$index];
            $unpinned = round($from['amount'] * $percent / 100, 2);

            $row['series'][$index] = [
                ...$point,
                'base' => round($from['base'] * $percent / 100, 2),
                'unpinned' => $unpinned,
                'amount' => $point['is_pinned'] ? $point['amount'] : $unpinned,
                'is_restart' => false,
            ];
        }

        return [
            ...$row,
            'rate' => $income['rate'],
            'follows_inflation' => $income['follows_inflation'],
            'total' => round(array_sum(array_column($row['series'], 'amount')), 2),
        ];
    }

    /**
     * The rows as the page lists them: each compound flow as one group
     * carrying its items, everything else as it is.
     *
     * A group's series is its items' added up. It has no pins of its own —
     * a year is moved on the item it belongs to.
     *
     * @param  Collection<int, Flow>  $flows
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  Collection<int, OutlookFlow>  $settings
     * @return Collection<int, array<string, mixed>>
     */
    private function grouped(Collection $flows, Collection $rows, Collection $settings): Collection
    {
        $settings = $settings->keyBy('flow_id');
        $rows = $rows->keyBy('id');

        // What an escrow was in years gone by is its loan's history, with
        // nothing in it to project.
        $flows = $flows->reject(fn (Flow $flow): bool => $flow->is_escrow && $flow->ends_on !== null && $flow->ends_on->year < now()->year);

        return $flows->map(function (Flow $flow) use ($rows, $settings): array {
            if (! $flow->is_compound) {
                return $rows[$flow->id];
            }

            $items = $flow->children->map(fn (Flow $item): array => $rows[$item->id])->values();
            $series = [];

            foreach ($items as $item) {
                foreach ($item['series'] as $index => $point) {
                    $series[$index] ??= ['year' => $point['year'], 'age' => $point['age'], 'base' => 0.0, 'amount' => 0.0, 'is_pinned' => false];
                    $series[$index]['base'] = round($series[$index]['base'] + $point['base'], 2);
                    $series[$index]['amount'] = round($series[$index]['amount'] + $point['amount'], 2);
                }
            }

            $rate = $settings->get($flow->id)?->annual_growth_rate;

            return [
                'id' => $flow->id,
                'name' => $flow->name,
                'direction' => $flow->direction,
                'category_label' => $flow->category_label,
                'armada_id' => $flow->armada_key,
                'account_name' => $flow->account?->name,
                'is_group' => true,
                // Null leaves each item on its own rate.
                'rate' => $rate,
                'has_outlook_rate' => $rate !== null,
                'pinned_count' => (int) $items->sum('pinned_count'),
                'total' => round((float) $items->sum('total'), 2),
                'series' => $series,
                'items' => $items,
            ];
        })->values();
    }

    /**
     * @param  array{years: list<int>, retirement_year: int, birth_year: int, inflation_rate: float}  $plan
     * @param  float|null  $groupRate  The rate the outlook gave the flow this one sits inside.
     * @return array<string, mixed>
     */
    private function row(Flow $flow, ?OutlookFlow $settings, array $plan, ?float $groupRate = null): array
    {
        // What it falls back to with no rate of its own here: the rate of the
        // group it sits in, when the outlook set one, else its own — which
        // for a flow that follows inflation is the inflation in effect.
        $ownRate = $groupRate ?? $flow->growthRateFor($plan['inflation_rate']);
        $rate = $settings?->annual_growth_rate ?? $ownRate;
        $followsInflation = $flow->is_inflation_adjusted && $settings?->annual_growth_rate === null && $groupRate === null;
        $pins = $settings?->overrides ?? [];
        $restarts = $settings?->restarts ?? [];

        // The latest pinned year the rate started again from, and its amount.
        $restart = null;
        $series = [];

        foreach ($plan['years'] as $year) {
            // The inflation reaches only a share of an income, which takes
            // no rate and follows the income's own.
            $base = round($flow->amountInYear($year, $plan['retirement_year'], $rate, inflationRate: $plan['inflation_rate']), 2);
            $unpinned = $restart === null ? $base : round($flow->amountInYear($year, $plan['retirement_year'], $rate, $restart, $plan['inflation_rate']), 2);
            $isPinned = array_key_exists($year, $pins);
            $isRestart = $isPinned && in_array($year, $restarts, true);
            $amount = $isPinned ? round((float) $pins[$year], 2) : $unpinned;

            $series[] = [
                'year' => $year,
                'age' => $year - $plan['birth_year'],
                // What the rate alone makes of the year, from today and with
                // nothing set by hand: the line the page draws beside the
                // figure used.
                'base' => $base,
                // What the year comes to with no pin of its own, which is
                // what undoing its pin gives: the rate, from wherever it
                // last started again.
                'unpinned' => $unpinned,
                'amount' => $amount,
                'is_pinned' => $isPinned,
                'is_restart' => $isRestart,
            ];

            if ($isRestart) {
                $restart = ['year' => $year, 'amount' => $amount];
            }
        }

        return [
            'id' => $flow->id,
            // Shared by every term of its history.
            'series_key' => $flow->series_key,
            'parent_id' => $flow->parent_id,
            'name' => $flow->name,
            'direction' => $flow->direction,
            'category' => $flow->category,
            'category_label' => $flow->category_label,
            'frequency_label' => $flow->is_share
                ? "{$flow->percent}% of {$flow->percentOf->name}"
                : config("finance.frequencies.{$flow->frequency}.label", $flow->frequency),
            'holding_name' => $flow->holding?->name,
            'armada_id' => $flow->armada_key,
            // The asset it is paid into or out of, if it names one, or the
            // credit card it is charged to.
            'account_id' => $flow->routed_account_id,
            'card_id' => $flow->charged_card_id,
            'account_name' => ($flow->account ?? $flow->parent?->account)?->name,
            'is_group' => false,
            // A share of an income, which grows as the income does.
            'percent' => $flow->is_share ? $flow->percent : null,
            'percent_of_id' => $flow->is_share ? $flow->percent_of_id : null,
            'percent_of_name' => $flow->is_share ? $flow->percentOf->name : null,
            // A one-time amount lands once; no rate has anything to compound.
            'is_one_time' => $flow->frequency === 'once',
            'taxation' => $flow->taxation,
            'taxation_label' => config("finance.flow_taxations.{$flow->taxation}.label"),
            'taxed_portion' => $flow->taxed_portion,
            'taxable_share' => $flow->taxable_share,
            // A W-2 wage's before-tax deductions, as shares of it.
            'pretax' => $flow->pretax_shares,
            // What its paycheck deductions take before it reaches the bank.
            'deduction_share' => $flow->deduction_share,
            // The part of them that reaches no account: premiums, an FSA.
            'spent_deduction_share' => $flow->spent_deduction_share,
            // Whose Social Security record it builds, and how much of it
            // counts there (SocialSecurityProjectorBoard).
            'earner' => $flow->earner,
            'covered_share' => $flow->covered_share,
            // The rental property it belongs to, whose rent its expenses
            // are set against for tax (yearly()).
            'property' => $flow->property_key,
            'is_rental' => $flow->is_rental,
            // Pay moved into (or out of) a year for tax: IncomeShift.
            'shifts' => $flow->is_income ? $flow->shiftsByYear() : [],
            'own_rate' => $ownRate,
            // Its own rate is the inflation in effect.
            'own_is_inflation' => $flow->is_inflation_adjusted && $groupRate === null,
            'rate' => $rate,
            // The rate it grows at here is the inflation in effect, so a
            // market whose prices run ahead of that should move it too.
            'follows_inflation' => $flow->is_share
                ? $flow->percentOf->is_inflation_adjusted && $flow->percentOf->frequency !== 'once'
                : $followsInflation && $flow->frequency !== 'once',
            'has_outlook_rate' => $settings?->annual_growth_rate !== null,
            'pinned_count' => count(array_filter($series, fn (array $point): bool => $point['is_pinned'])),
            'total' => round(array_sum(array_column($series, 'amount')), 2),
            'series' => $series,
        ];
    }

    /**
     * Each year of the plan before any tax: what comes in, what goes out, and
     * how much of the income is taxed under each treatment. Keyed by year.
     *
     * Public for the Retirement Strategizer, which adds RMDs and conversions
     * to a year's income before taxing it and so cannot use totals().
     *
     * `indexed_income` and `indexed_taxed` are the part of `income` and
     * `taxed` that rises with inflation, already counted in both. `kinds` is
     * how much of what is taxed is Social Security or a pension, for a state
     * that excludes them, or qualified business income, for the QBI
     * deduction (TaxCalculator::flowTaxFor()).
     *
     * `fixed_expenses` is the part of `expenses` no inflation moves: what is
     * paid on the loans.
     *
     * `payroll_spending` is what paychecks lose to deductions that reach no
     * account (premiums, an FSA). It is in neither `income`, which is gross,
     * nor `expenses`: a caller working out what a year has to spare takes it
     * off too, as the retirement tabs do.
     *
     * With `$socialSecurityWhole`, a taxed Social Security benefit is left out
     * of `taxed`, `indexed_taxed` and `kinds` and given in full as
     * `social_security` (`indexed_social_security` the part of it that rises
     * with inflation), for a caller that works out how much of it is taxed
     * by the provisional-income test, on everything else the year brings in.
     * The retirement tabs do: a conversion or an RMD makes more of the
     * benefit taxable, which one fixed share cannot show. A benefit whose
     * flow is not taxed at all is still left untaxed.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, array{year: int, age: int, income: float, expenses: float, fixed_expenses: float, payroll_spending: float, taxed: array<string, float>, indexed_income: float, indexed_taxed: array<string, float>, kinds: array{social_security: float, retirement: float, qualified_business: float, spouse_wages?: float, spouse_self_employed?: float}, social_security: float, indexed_social_security: float}>
     */
    public function yearly(Collection $rows, bool $socialSecurityWhole = false): array
    {
        $years = [];
        // Each year's rental properties: their taxed rent by treatment, the
        // part of it that rises with inflation, and what is set against it.
        $properties = [];
        $rentals = $rows->where('is_rental', true)->pluck('property')->flip();
        // A plan's properties sold, by year (PropertyEvents).
        $sales = $rows->pluck('sale')->filter()->groupBy('year');

        foreach ($rows as $row) {
            $property = $row['property'] ?? null;

            if ($property !== null && $rentals->has($property)) {
                foreach ($row['property_deductions'] ?? [] as $year => $interest) {
                    $properties[$year][$property]['deductions'] = ($properties[$year][$property]['deductions'] ?? 0.0) + $interest;
                }

                foreach ($row['series'] as $point) {
                    if ($row['is_rental'] && $row['taxation'] !== null) {
                        $taxed = $point['amount'] * $row['taxable_share'];
                        $properties[$point['year']][$property]['taxed'][$row['taxation']] = ($properties[$point['year']][$property]['taxed'][$row['taxation']] ?? 0.0) + $taxed;

                        if ($row['follows_inflation'] ?? false) {
                            $properties[$point['year']][$property]['indexed'][$row['taxation']] = ($properties[$point['year']][$property]['indexed'][$row['taxation']] ?? 0.0) + $taxed;
                        }
                    } elseif ($row['direction'] === 'expense' && TaxCalculator::isRentalExpense($row['category'])) {
                        $properties[$point['year']][$property]['deductions'] = ($properties[$point['year']][$property]['deductions'] ?? 0.0) + $point['amount'];
                    }
                }
            }

            // Income that rises with inflation, counted again on its own so a
            // Monte Carlo market can move it with that market's inflation.
            $indexed = $row['direction'] === 'income' && ($row['follows_inflation'] ?? false);
            $isWholeBenefit = $socialSecurityWhole && $row['direction'] === 'income' && $row['category'] === 'social_security' && $row['taxation'] !== null;

            foreach ($row['series'] as $point) {
                $years[$point['year']] ??= ['year' => $point['year'], 'age' => $point['age'], 'income' => 0.0, 'expenses' => 0.0, 'fixed_expenses' => 0.0, 'payroll_spending' => 0.0, 'taxed' => [], 'indexed_income' => 0.0, 'indexed_taxed' => [], 'kinds' => ['social_security' => 0.0, 'retirement' => 0.0, 'qualified_business' => 0.0], 'social_security' => 0.0, 'indexed_social_security' => 0.0];
                $years[$point['year']][$row['direction'] === 'income' ? 'income' : 'expenses'] += $point['amount'];
                $years[$point['year']]['payroll_spending'] += $point['amount'] * ($row['spent_deduction_share'] ?? 0.0);

                if ($row['is_loan'] ?? false) {
                    $years[$point['year']]['fixed_expenses'] += $point['amount'];
                }

                if ($indexed) {
                    $years[$point['year']]['indexed_income'] += $point['amount'];
                }

                if ($isWholeBenefit) {
                    $years[$point['year']]['social_security'] += $point['amount'];

                    if ($indexed) {
                        $years[$point['year']]['indexed_social_security'] += $point['amount'];
                    }
                } elseif ($row['taxation'] !== null) {
                    $taxed = $point['amount'] * $row['taxable_share'];

                    // A wage's before-tax deductions come out first.
                    $parts = TaxCalculator::splitWages($row['taxation'], $taxed, $point['amount'], $row['pretax_by_year'][$point['year']] ?? $row['pretax'] ?? null);

                    foreach ($parts as $taxation => $part) {
                        $years[$point['year']]['taxed'][$taxation] = ($years[$point['year']]['taxed'][$taxation] ?? 0.0) + $part;

                        if ($indexed) {
                            $years[$point['year']]['indexed_taxed'][$taxation] = ($years[$point['year']]['indexed_taxed'][$taxation] ?? 0.0) + $part;
                        }
                    }

                    // Each earner has a wage base of their own.
                    foreach (TaxCalculator::spousePayroll($row['earner'] ?? null, $parts) as $kind => $amount) {
                        $years[$point['year']]['kinds'][$kind] = ($years[$point['year']]['kinds'][$kind] ?? 0.0) + $amount;
                    }

                    foreach (TaxCalculator::kindsOf([$row], fn (): float => $taxed) as $kind => $amount) {
                        $years[$point['year']]['kinds'][$kind] += $amount;
                    }
                }
            }
        }

        // Pay taxed in another year than it arrives: moved for tax alone,
        // never below nothing, and never part of what rises with inflation.
        foreach ($rows as $row) {
            if ($row['taxation'] === null || ($socialSecurityWhole && $row['category'] === 'social_security')) {
                continue;
            }

            foreach ($row['shifts'] ?? [] as $year => $pay) {
                if (! isset($years[$year])) {
                    continue;
                }

                $parts = TaxCalculator::shifted($row['taxation'], $pay, $row['taxable_share'], $row['pretax_by_year'][$year] ?? $row['pretax'] ?? null);

                foreach ($parts as $taxation => $amount) {
                    $years[$year]['taxed'][$taxation] = max(0.0, ($years[$year]['taxed'][$taxation] ?? 0.0) + $amount);

                    if (isset($years[$year]['indexed_taxed'][$taxation])) {
                        $years[$year]['indexed_taxed'][$taxation] = min($years[$year]['indexed_taxed'][$taxation], $years[$year]['taxed'][$taxation]);
                    }
                }

                // Its kinds move with it, or the QBI deduction and a state's
                // exclusions would be figured on pay no longer in the year.
                foreach (TaxCalculator::shiftedKinds($row, $pay * $row['taxable_share'], $parts) as $kind => $amount) {
                    $years[$year]['kinds'][$kind] = max(0.0, ($years[$year]['kinds'][$kind] ?? 0.0) + $amount);
                }
            }
        }

        // The rent comes in less its property's expenses, interest and
        // depreciation, and a loss comes off other income as far as the
        // profile's treatment allows, the rest carried into the next year
        // (TaxCalculator::applyRentals). The part of a rent that rises with
        // inflation loses its share of what came off it.
        $treatment = $rows->firstWhere('is_rental', true)['rental_losses'] ?? 'active';
        $carried = 0.0;
        ksort($years);

        foreach (array_keys($years) as $year) {
            $byProperty = $properties[$year] ?? [];

            if ($byProperty === [] && $carried <= 0 && ! $sales->has($year)) {
                continue;
            }

            $rentals = TaxCalculator::applyRentals($years[$year]['taxed'], $byProperty, $treatment, $carried);
            $years[$year]['taxed'] = $rentals['amounts'];
            $years[$year]['rental_loss'] = $rentals['loss'];
            $years[$year]['suspended_losses'] = $rentals['suspended'];
            $carried = $rentals['suspended'];

            foreach ($rentals['by_property'] as $key => $reductions) {
                $property = $byProperty[$key];

                foreach ($reductions as $taxation => $reduction) {
                    if (isset($property['indexed'][$taxation]) && $property['taxed'][$taxation] > 0) {
                        $years[$year]['indexed_taxed'][$taxation] -= $reduction * $property['indexed'][$taxation] / $property['taxed'][$taxation];
                    }
                }
            }

            if (! $sales->has($year)) {
                continue;
            }

            // A sale's gain is taxed once the rents are settled. A rental's
            // takes up losses carried so far, and the last rental's all that
            // are left, against other income too.
            [$ofRentals, $ofHomes] = $sales[$year]->partition(fn (array $sale): bool => $sale['is_rental']);
            $isLast = $ofRentals->isNotEmpty() && ! collect($properties)->contains(fn (array $rented, int $in): bool => $in > $year && collect($rented)->contains(fn (array $property): bool => array_sum($property['taxed'] ?? []) > 0));
            $freed = $isLast ? $carried : min($carried, $ofRentals->sum('recapture') + $ofRentals->sum('gain'));
            $carried -= $freed;
            $years[$year]['suspended_losses'] = $carried;
            $years[$year]['recapture'] = $sales[$year]->sum('recapture');
            $years[$year]['sale_taxed'] = [
                'income_only' => $years[$year]['recapture'] - $freed,
                'capital_gains' => $ofRentals->sum('gain') + $ofHomes->sum('gain'),
            ];

            foreach ($years[$year]['sale_taxed'] as $taxation => $amount) {
                $years[$year]['taxed'][$taxation] = ($years[$year]['taxed'][$taxation] ?? 0.0) + $amount;
            }
        }

        return $years;
    }

    /**
     * Income, the tax on it, expenses and what is left, for each year of the
     * plan. `take_home` is income after tax; `net` is that less expenses and
     * `payroll_spending`, the paycheck deductions that reach no account.
     *
     * Public for ArmadaBoard, which needs the baseline's tax to run the ledger.
     *
     * The tax tables rise at the profile's inflation rate: pass the profile
     * under the outlook (Profile::under()) for the outlook's.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<array{year: int, age: int, income: float, taxes: float, take_home: float, expenses: float, payroll_spending: float, net: float}>
     */
    public function totals(Collection $rows, Profile $profile): array
    {
        $totals = $this->yearly($rows);

        $taxOn = $this->tax->flowTaxFor($profile);
        $inflation = 1 + $profile->inflation_rate / 100;
        $thisYear = now()->year;

        return array_values(array_map(function (array $year) use ($taxOn, $inflation, $thisYear): array {
            // The tables rise each year, as the IRS raises them; held still,
            // a growing income would drift up the brackets for nothing.
            $taxes = $taxOn($year['taxed'], $inflation ** ($year['year'] - $thisYear), $year['age'], $year['kinds'])['total'];

            return [
                'year' => $year['year'],
                'age' => $year['age'],
                'income' => round($year['income'], 2),
                'taxes' => round($taxes, 2),
                'take_home' => round($year['income'] - $taxes, 2),
                'expenses' => round($year['expenses'], 2),
                'payroll_spending' => round($year['payroll_spending'], 2),
                'net' => round($year['income'] - $taxes - $year['expenses'] - $year['payroll_spending'], 2),
            ];
        }, $totals));
    }

    /**
     * The whole plan added up.
     *
     * @param  list<array<string, int|float>>  $totals
     * @return array{income: float, taxes: float, expenses: float, payroll_spending: float, net: float}
     */
    private function summary(array $totals): array
    {
        return [
            'income' => round(array_sum(array_column($totals, 'income')), 2),
            'taxes' => round(array_sum(array_column($totals, 'taxes')), 2),
            'expenses' => round(array_sum(array_column($totals, 'expenses')), 2),
            'payroll_spending' => round(array_sum(array_column($totals, 'payroll_spending')), 2),
            'net' => round(array_sum(array_column($totals, 'net')), 2),
        ];
    }

    /**
     * What is left over the whole plan, and in its leanest and best years.
     * The total is the headline because a negative one is what savings and
     * retirement accounts would have to cover across the plan.
     * Null when there is nothing to project. On a tie the earlier year is named.
     *
     * @param  list<array<string, int|float>>  $totals
     * @return array{total: float, min: array{amount: float, year: int}, max: array{amount: float, year: int}}|null
     */
    private function leftOver(array $totals): ?array
    {
        if ($totals === []) {
            return null;
        }

        $years = collect($totals);
        $leanest = $years->firstWhere('net', $years->min('net'));
        $best = $years->firstWhere('net', $years->max('net'));

        return [
            'total' => round($years->sum('net'), 2),
            'min' => ['amount' => $leanest['net'], 'year' => $leanest['year']],
            'max' => ['amount' => $best['net'], 'year' => $best['year']],
        ];
    }

    /**
     * This year through the year the profile plans to — never fewer than the
     * one year, for someone already past it.
     *
     * @return list<int>
     */
    private function years(Profile $profile): array
    {
        $from = now()->year;

        return range($from, max($from, $profile->birth_year + $profile->life_expectancy));
    }

    /**
     * @return array{from: int, to: int, retirement_year: int, life_expectancy: int, has_birth_date: bool}
     */
    private function horizon(Profile $profile): array
    {
        $years = $this->years($profile);

        return [
            'from' => $years[0],
            'to' => $years[array_key_last($years)],
            'retirement_year' => $profile->retirement_year,
            'life_expectancy' => $profile->life_expectancy,
            'has_birth_date' => $profile->birth_date !== null,
        ];
    }
}
