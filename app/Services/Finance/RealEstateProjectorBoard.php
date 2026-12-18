<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * The Real Estate Projector: one real estate flotilla held and never sold or
 * refinanced, year by year and month by month, from next month on.
 *
 * Its starting point is the fleet: the property's value and expected growth,
 * its loans as they stand, its rent and costs as entered, and its purchase
 * details (Flotilla). The tool's own inputs change only how those are
 * carried forward; blank, each follows the fleet.
 *
 * Amounts are carried forward as entered where an amount has a yearly change
 * of its own (Fixed, or following inflation); a Static one — the default for
 * a new flow — is taken to rise with inflation here, since thirty years of
 * flat property tax would flatter any rental. Escrow rises with inflation as
 * everywhere. Upkeep entered as a share of the property's value follows the
 * projected value.
 *
 * The marginal rate a rental's deductions save at is the household's, worked
 * out each year from the income projection (no outlook) as the tax on one
 * more thousand dollars of ordinary income, state tax included — unless the
 * tool is given a rate.
 */
class RealEstateProjectorBoard
{
    /** The equity milestones worth knowing the date of. */
    private const EQUITY_MARKS = [25, 50, 75];

    public function __construct(
        private Fleet $fleet,
        private OutlookBoard $outlooks,
        private TaxCalculator $tax,
        private RentalProjection $projection,
    ) {}

    /** Whether there is real estate for it to project: a real estate flotilla. */
    public function appliesTo(User $user): bool
    {
        return Flotilla::query()->onlyOwnedBy($user)->where('kind', 'real_estate')->exists();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function for(User $user, array $input): array
    {
        $profile = Profile::for($user);
        $holdings = $this->fleet->holdings($user);
        $flows = $this->fleet->flows($user);
        $flotillas = $this->fleet->flotillas($user, $holdings, $flows)->where('kind', 'real_estate')->filter(fn (Flotilla $flotilla): bool => $flotilla->asset !== null)->values();
        $options = $this->options($input, $flotillas);

        $base = [
            'options' => $options,
            'flotillas' => $flotillas->map(fn (Flotilla $flotilla): array => ['id' => $flotilla->id, 'name' => $flotilla->name])->all(),
        ];

        $flotilla = $flotillas->firstWhere('id', $options['flotilla']);

        if ($flotilla === null) {
            return [...$base, 'flotilla' => null];
        }

        $asset = $flotilla->asset;
        $isRental = $flotilla->flows->contains(fn (Flow $flow): bool => $flow->is_income);
        $start = CarbonImmutable::now()->startOfMonth()->addMonth();
        $months = (int) $options['years'] * 12;
        $inflation = $this->number($options['inflation']) ?? $profile->inflation_rate;
        $assumptions = [
            'appreciation' => $this->number($options['appreciation']) ?? round($asset->expected_rate, 3),
            'rent_growth' => $this->number($options['rent_growth']),
            'inflation' => $inflation,
            'vacancy' => $this->number($options['vacancy']) ?? (float) $flotilla->vacancy_rate,
            'roe_target' => $this->number($options['roe_target']) ?? $profile->market_return_rate,
        ];

        $lastYear = $start->addMonths($months - 1)->year;
        // The rest of the household: what the property's deductions come off.
        $others = $flows->reject(fn (Flow $flow): bool => $flow->property_key === "flotilla-{$flotilla->id}");
        ['marginal_rates' => $marginalRates, 'incomes' => $incomes] = $this->household($others, $profile, $start->year, $lastYear, $this->number($options['marginal_rate']));
        $rent = $this->rentSeries($flotilla, $start, $months, $inflation, $assumptions['rent_growth']);
        $basis = $isRental ? $flotilla->depreciable_basis : null;
        $inService = $flotilla->in_service_on;

        $result = $this->projection->run([
            'start' => $start,
            'months' => $months,
            'value' => $asset->value,
            'appreciation' => $assumptions['appreciation'],
            'loans' => $flotilla->loans->filter(fn (Holding $loan): bool => $loan->value > 0)->map(fn (Holding $loan): array => [
                'balance' => $loan->value,
                'rate' => $loan->annual_rate,
                'payment' => $loan->principal_and_interest,
                'rental_share' => collect($loan->rentalShares())->last() ?? 1.0,
            ])->values()->all(),
            'rent' => $rent['total'],
            'vacancy' => $assumptions['vacancy'],
            ...$this->costs($flotilla, $start, $months, $inflation, $rent['by_flow'], $assumptions['vacancy']),
            'depreciation' => $basis !== null && $inService !== null
                ? ['basis' => $basis, 'from' => CarbonImmutable::instance($inService), 'years' => (float) config('finance.real_estate.depreciation_years')]
                : null,
            'cash_invested' => $flotilla->cash_invested,
            'marginal_rates' => $marginalRates,
            'allowances' => $this->allowances($options['losses'], $incomes),
            'deflators' => ($input['dollars'] ?? null) === 'today'
                ? array_map(fn (int $index): float => (1 + $inflation / 100) ** (($index + 1) / 12), range(0, $months - 1))
                : null,
        ]);

        $years = $this->withCumulative($result['years'], $flotilla->cash_invested);
        $first = $years[0];

        return [
            ...$base,
            'assumptions' => $assumptions,
            'flotilla' => [
                'id' => $flotilla->id,
                'name' => $flotilla->name,
                'value' => round($asset->value, 2),
                'owed' => round($flotilla->owed, 2),
                'equity' => round($flotilla->equity, 2),
                'own_appreciation' => round($asset->expected_rate, 3),
                'own_vacancy' => $flotilla->vacancy_rate,
                'monthly_rent' => round($flotilla->monthly_income, 2),
                'is_rental' => $isRental,
                'purchase_price' => $flotilla->purchase_price,
                'purchased_on' => $flotilla->purchased_on?->toDateString(),
                'cash_invested' => $flotilla->cash_invested === null ? null : round($flotilla->cash_invested, 2),
                'depreciation' => $basis === null || $inService === null ? null : [
                    'basis' => round($basis, 2),
                    'yearly' => round($basis / (float) config('finance.real_estate.depreciation_years'), 2),
                    'from' => $inService->toDateString(),
                    'ends_on' => $inService->copy()->startOfMonth()->addMonths((int) ceil((float) config('finance.real_estate.depreciation_years') * 12))->toDateString(),
                ],
                'loans' => $flotilla->loans->map(fn (Holding $loan): array => [
                    'id' => $loan->id,
                    'name' => $loan->name,
                    'balance' => round($loan->value, 2),
                    'rate' => $loan->annual_rate,
                    'payment' => round($loan->principal_and_interest, 2),
                ])->values()->all(),
            ],
            'start' => $start->format('Y-m'),
            'years' => $years,
            'months' => $result['months'],
            'summary' => [
                'first_year' => $first['year'],
                'monthly_cash_flow' => round($first['cash_flow'] / $first['months'], 2),
                'monthly_after_tax' => round($first['after_tax_cash_flow'] / $first['months'], 2),
                'first_total_roi' => $first['total_roi'],
                'first_net_worth_roi' => $first['net_worth_roi'],
                'first_cash_flow_rate' => $first['cash_flow_rate'],
                'end' => $years[array_key_last($years)],
                'totals' => collect(['cash_flow', 'principal', 'appreciation', 'tax_effect', 'net_worth_gain', 'depreciation'])
                    ->mapWithKeys(fn (string $key): array => [$key => round((float) collect($years)->sum($key), 2)])->all(),
            ],
            'milestones' => $this->milestones($years, $result['months'], $flotilla, $assumptions['roe_target']),
        ];
    }

    /**
     * The tool's inputs as sent, blank where the fleet decides. Every key is
     * always there, as useToolQuery needs.
     *
     * @param  array<string, mixed>  $input
     * @param  Collection<int, Flotilla>  $flotillas
     * @return array<string, mixed>
     */
    private function options(array $input, Collection $flotillas): array
    {
        $flotilla = (int) ($input['flotilla'] ?? 0);
        $blankable = fn (string $key, float $min, float $max): string|float => is_numeric($input[$key] ?? null) ? (float) min($max, max($min, (float) $input[$key])) : '';

        return [
            'flotilla' => $flotillas->contains('id', $flotilla) ? $flotilla : $flotillas->first()?->id,
            'years' => ToolInput::numbers($input, ['years' => [30, 1, 40]])['years'],
            'view' => in_array($input['view'] ?? null, ['annual', 'monthly'], true) ? $input['view'] : 'annual',
            'appreciation' => $blankable('appreciation', -20, 20),
            'rent_growth' => $blankable('rent_growth', -20, 20),
            'inflation' => $blankable('inflation', 0, 20),
            'vacancy' => $blankable('vacancy', 0, 100),
            'marginal_rate' => $blankable('marginal_rate', 0, 70),
            'losses' => in_array($input['losses'] ?? null, ['active', 'professional', 'passive'], true) ? $input['losses'] : 'active',
            'roe_target' => $blankable('roe_target', 0, 50),
        ];
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * The household's marginal rate each year (a percentage), and its
     * income, which the passive loss allowance phases out on (modified AGI,
     * roughly), from every flow but the property's own. A rate given is
     * used every year.
     *
     * @param  Collection<int, Flow>  $flows
     * @return array{marginal_rates: array<int, float>, incomes: array<int, float>}
     */
    private function household(Collection $flows, Profile $profile, int $firstYear, int $lastYear, ?float $givenRate): array
    {
        $years = $this->outlooks->yearly($this->outlooks->rows($flows, collect(), $profile));
        $taxOn = $this->tax->flowTaxFor($profile);
        $inflation = 1 + $profile->inflation_rate / 100;
        $rates = [];
        $incomes = [];
        $last = null;

        for ($year = $firstYear; $year <= $lastYear; $year++) {
            $plan = $years[$year] ?? $last;
            $last = $plan;

            if ($plan === null) {
                $rates[$year] = $givenRate ?? 0.0;
                $incomes[$year] = 0.0;

                continue;
            }

            $taxed = $plan['taxed'];
            $incomes[$year] = (float) array_sum(array_diff_key($taxed, [TaxCalculator::PAYROLL_ONLY => true]));

            if ($givenRate !== null) {
                $rates[$year] = $givenRate;

                continue;
            }

            $index = $inflation ** ($year - now()->year);
            $age = $plan['age'] + ($year - $plan['year']);
            $before = $taxOn($taxed, $index, $age, $plan['kinds'])['total'];
            $after = $taxOn([...$taxed, 'income_only' => ($taxed['income_only'] ?? 0.0) + 1000], $index, $age, $plan['kinds'])['total'];
            $rates[$year] = round(($after - $before) / 10, 2);
        }

        return ['marginal_rates' => $rates, 'incomes' => $incomes];
    }

    /**
     * How much of a rental loss can come off other income each year: all of
     * it for a real estate professional, none for a passive investor (it is
     * carried forward), and the special allowance phased out by income for
     * one who actively manages it.
     *
     * @param  array<int, float>  $incomes
     * @return array<int, float>
     */
    private function allowances(string $losses, array $incomes): array
    {
        $rule = config('finance.real_estate.passive_loss');

        return array_map(fn (float $income): float => match ($losses) {
            'professional' => PHP_FLOAT_MAX,
            'passive' => 0.0,
            default => max(0.0, $rule['allowance'] - $rule['phase_out_rate'] / 100 * max(0.0, $income - $rule['phase_out_from'])),
        }, $incomes);
    }

    /**
     * Each month's rent, in all and by income.
     *
     * @return array{total: list<float>, by_flow: array<int, list<float>>}
     */
    private function rentSeries(Flotilla $flotilla, CarbonImmutable $start, int $months, float $inflation, ?float $growth): array
    {
        $byFlow = [];

        foreach ($flotilla->flows->where('direction', 'income') as $flow) {
            $byFlow[$flow->id] = array_map(fn (int $index): float => $this->monthly($flow, $start->addMonths($index), $inflation, $growth), range(0, $months - 1));
        }

        return [
            'total' => array_map(fn (int $index): float => (float) array_sum(array_column($byFlow, $index)), range(0, $months - 1)),
            'by_flow' => $byFlow,
        ];
    }

    /**
     * Each month's costs by kind, and the shares of the property's value
     * that are upkeep (or anything else) a year.
     *
     * A cost that is a percentage of one of its rents follows that rent as
     * projected, less vacancy: a manager is paid on rent collected.
     *
     * @param  array<int, list<float>>  $rentByFlow
     * @return array{costs: array<string, list<float>>, value_percents: array<string, float>}
     */
    private function costs(Flotilla $flotilla, CarbonImmutable $start, int $months, float $inflation, array $rentByFlow, float $vacancy): array
    {
        $kinds = ['taxes' => 'taxes_insurance', 'insurance' => 'taxes_insurance', 'hoa' => 'hoa', 'management' => 'management', 'maintenance' => 'maintenance'];
        $costs = array_fill_keys(['taxes_insurance', 'hoa', 'management', 'maintenance', 'other_costs'], array_fill(0, $months, 0.0));
        $valuePercents = [];

        foreach ($flotilla->flows->where('direction', 'expense') as $flow) {
            $kind = $kinds[$flow->category] ?? 'other_costs';

            if ($flow->is_value_share) {
                $valuePercents[$kind] = ($valuePercents[$kind] ?? 0.0) + $flow->percent;

                continue;
            }

            for ($index = 0; $index < $months; $index++) {
                $costs[$kind][$index] += $flow->is_share && isset($rentByFlow[$flow->percent_of_id])
                    ? $rentByFlow[$flow->percent_of_id][$index] * $flow->percent / 100 * (1 - $vacancy / 100)
                    : $this->monthly($flow, $start->addMonths($index), $inflation, null);
            }
        }

        // Escrow is property tax and insurance, paid with the loan.
        foreach ($flotilla->loans as $loan) {
            for ($index = 0; $index < $months; $index++) {
                $costs['taxes_insurance'][$index] += $loan->escrowIn($start->addMonths($index), $inflation);
            }
        }

        return ['costs' => $costs, 'value_percents' => $valuePercents];
    }

    /**
     * What a flow comes to in a month. One with a yearly change of its own
     * (Fixed) keeps it, unless `$growth` is given; anything Static, or
     * following inflation, rises with `$inflation`. One-time, compound and
     * share flows are as planned.
     */
    private function monthly(Flow $flow, CarbonImmutable $month, float $inflation, ?float $growth): float
    {
        $planned = $flow->plannedFor($month, $inflation);

        if ($flow->frequency === 'once' || $flow->is_compound || $flow->is_share || $planned == 0) {
            return $planned;
        }

        $rate = $growth ?? ($flow->growth_mode === 'fixed' ? $flow->annual_growth_rate : $inflation);

        return $flow->monthly_amount * (1 + $rate / 100) ** max(0, $month->year - now()->year);
    }

    /**
     * Each year with what it has come to so far: the net worth gained since
     * the projection began, and that as a share of the cash put in.
     *
     * @param  list<array<string, mixed>>  $years
     * @return list<array<string, mixed>>
     */
    private function withCumulative(array $years, ?float $cashInvested): array
    {
        $gained = 0.0;
        $cash = 0.0;

        return array_map(function (array $year) use (&$gained, &$cash, $cashInvested): array {
            $gained += $year['net_worth_gain'];
            $cash += $year['after_tax_cash_flow'];

            return [
                ...$year,
                'cumulative_net_worth_gain' => round($gained, 2),
                'cumulative_after_tax_cash_flow' => round($cash, 2),
                'cumulative_roi' => $cashInvested > 0 ? round($gained / $cashInvested * 100, 1) : null,
            ];
        }, $years);
    }

    /**
     * When things worth knowing happen: the cash flow turning positive, the
     * equity passing each mark, the loans paid off, the cash put in earned
     * back, depreciation running out, and the year the equity starts earning
     * less than the target — the signal that it might work harder elsewhere
     * (a refinance, or a 1031 exchange).
     *
     * @param  list<array<string, mixed>>  $years
     * @param  list<array<string, mixed>>  $months
     * @return list<array{key: string, label: string, on: string, detail: string}>
     */
    private function milestones(array $years, array $months, Flotilla $flotilla, float $roeTarget): array
    {
        $milestones = [];
        $first = $years[0];
        $add = function (string $key, string $label, string $on, string $detail) use (&$milestones): void {
            $milestones[] = compact('key', 'label', 'on', 'detail');
        };

        if ($first['cash_flow'] < 0 && ($turn = collect($years)->first(fn (array $year): bool => $year['cash_flow'] >= 0))) {
            $add('cash_flow', 'Cash flow turns positive', (string) $turn['year'], 'Rent covers every cost and the loan payments.');
        }

        $equityToday = $flotilla->value > 0 ? $flotilla->equity / $flotilla->value * 100 : 0.0;

        foreach (self::EQUITY_MARKS as $mark) {
            if ($equityToday < $mark && ($month = collect($months)->first(fn (array $row): bool => $row['value'] > 0 && $mark <= $row['equity'] / $row['value'] * 100))) {
                $add("equity_{$mark}", "{$mark}% equity", $month['month'], 'Of what it is worth then.');
            }
        }

        if ($flotilla->owed > 0 && ($paid = collect($months)->first(fn (array $row): bool => $row['balance'] <= 0.005))) {
            $add('paid_off', 'Owned outright', $paid['month'], 'The last loan payment.');
        }

        if ($flotilla->cash_invested > 0 && ($back = collect($years)->first(fn (array $year): bool => $year['cumulative_after_tax_cash_flow'] >= $flotilla->cash_invested))) {
            $add('cash_back', 'Cash put in paid back', (string) $back['year'], 'By its cash flow and tax savings alone.');
        }

        if ($flotilla->cash_invested > 0 && ($doubled = collect($years)->first(fn (array $year): bool => $year['cumulative_net_worth_gain'] >= $flotilla->cash_invested))) {
            $add('doubled', 'Cash put in doubled', (string) $doubled['year'], 'Net worth gained since now equals the cash put in.');
        }

        $depreciating = collect($months)->contains(fn (array $row): bool => $row['depreciation'] > 0);

        if ($depreciating && ($ends = collect($months)->first(fn (array $row, int $index): bool => $index > 0 && $row['depreciation'] <= 0 && $months[$index - 1]['depreciation'] > 0))) {
            $add('depreciation_ends', 'Depreciation runs out', $ends['month'], 'Its rent is taxed in full from here.');
        }

        if (($low = collect($years)->first(fn (array $year): bool => $year['net_worth_roi'] !== null && $year['net_worth_roi'] < $roeTarget))) {
            $add('roe', "Equity earns under {$roeTarget}%", (string) $low['year'], 'Return on the equity in it falls below the target — where a refinance or a 1031 exchange starts to be worth a look.');
        }

        return collect($milestones)->sortBy('on')->values()->all();
    }
}
