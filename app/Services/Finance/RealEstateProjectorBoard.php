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
 * How the fleet's rent and costs are carried forward is RentalInputs'.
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
        private RentalInputs $inputs,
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
        $options = $this->options($input, $flotillas, $profile);

        $base = [
            'options' => $options,
            'flotillas' => $flotillas->map(fn (Flotilla $flotilla): array => ['id' => $flotilla->id, 'name' => $flotilla->name])->all(),
        ];

        $flotilla = $flotillas->firstWhere('id', $options['flotilla']);

        if ($flotilla === null) {
            return [...$base, 'flotilla' => null];
        }

        $asset = $flotilla->asset;
        $isRental = $this->inputs->isRental($flotilla);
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
        ['marginal_rates' => $marginalRates, 'incomes' => $incomes] = $this->inputs->household($others, $profile, $start->year, $lastYear, $this->number($options['marginal_rate']));
        $basis = $isRental ? $flotilla->depreciable_basis : null;
        $inService = $flotilla->in_service_on;

        $result = $this->projection->run([
            'start' => $start,
            'months' => $months,
            ...$this->inputs->forFlotilla($flotilla, $start, $months, $inflation, $assumptions['rent_growth'], $assumptions['vacancy']),
            'appreciation' => $assumptions['appreciation'],
            'vacancy' => $assumptions['vacancy'],
            'cash_invested' => $flotilla->cash_invested,
            'marginal_rates' => $marginalRates,
            'allowances' => $this->inputs->allowances($options['losses'], $incomes),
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
    private function options(array $input, Collection $flotillas, Profile $profile): array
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
            // The profile's treatment, as the Taxes page uses, unless the tool asks another.
            'losses' => array_key_exists($input['losses'] ?? '', config('finance.real_estate.loss_treatments')) ? $input['losses'] : $profile->rental_losses,
            'roe_target' => $blankable('roe_target', 0, 50),
        ];
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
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
