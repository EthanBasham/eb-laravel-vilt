<?php

namespace App\Services\Finance;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * A rental held and never sold or refinanced, month by month: what it
 * brings in and costs, what its loans are paid down by, what it is worth,
 * what it is depreciated by and what that and its losses save in tax, and
 * the returns all of that makes on the cash put in and on the equity in it.
 *
 * The arithmetic only. It is given each month's rent and costs, already
 * worked out from the fleet (RealEstateProjectorBoard), and works out the
 * rest. Everything is in each month's own dollars; `$deflators` turns the
 * money (never the rates) into today's when asked.
 *
 * Tax is settled by the calendar year, as it is filed: the year's rent less
 * its costs and deductible interest, less depreciation, at the year's
 * marginal rate. A loss comes off other income up to the year's passive loss
 * allowance and is otherwise carried forward, against later rental income or
 * a later year's allowance. A month shows its share of its year's tax.
 */
class RentalProjection
{
    /** The money fields a period sums over its months. */
    private const FLOWS = [
        'rent_gross', 'vacancy', 'rent', 'taxes_insurance', 'hoa', 'management', 'maintenance', 'other_costs', 'operating',
        'noi', 'payment', 'interest', 'principal', 'cash_flow', 'appreciation', 'equity_gain', 'depreciation',
        'depreciation_savings', 'loss_savings', 'rental_tax', 'tax_effect', 'after_tax_cash_flow', 'net_worth_gain',
    ];

    /** The balances a period ends on. */
    private const STOCKS = ['value', 'balance', 'equity', 'suspended_losses'];

    /**
     * @param  array{
     *     start: CarbonImmutable,
     *     months: int,
     *     value: float,
     *     appreciation: float,
     *     loans: list<array{balance: float, rate: float, payment: float, rental_share?: float}>,
     *     rent: list<float>,
     *     vacancy: float,
     *     costs: array<string, list<float>>,
     *     value_percents?: array<string, float>,
     *     depreciation?: array{basis: float, from: CarbonImmutable, years: float}|null,
     *     cash_invested?: float|null,
     *     marginal_rates: array<int, float>,
     *     allowances: array<int, float>,
     *     deflators?: list<float>|null,
     * }  $plan
     * @return array{months: list<array<string, mixed>>, years: list<array<string, mixed>>}
     */
    public function run(array $plan): array
    {
        $nominal = $this->months($plan);
        $this->settleTax($nominal, $plan);

        $years = [];

        foreach (collect($nominal)->groupBy('year') as $year => $rows) {
            $years[] = $this->period($rows->all(), $plan, ['year' => (int) $year, 'months' => $rows->count()]);
        }

        $months = array_map(fn (array $row): array => $this->period([$row], $plan, ['year' => $row['year'], 'month' => $row['month'], 'months' => 1]), $nominal);

        $deflators = $plan['deflators'] ?? null;

        if ($deflators !== null) {
            $real = array_map(fn (array $row, int $index): array => $this->deflated($row, $deflators[$index]), $nominal, array_keys($nominal));
            $byYear = collect($real)->groupBy('year');

            $years = array_map(fn (array $year): array => [...$year, ...$this->sums($byYear[$year['year']]->all())], $years);
            $months = array_map(fn (array $month, int $index): array => [...$month, ...$this->sums([$real[$index]])], $months, array_keys($months));
        }

        $shown = fn (array $row): array => array_filter($row, fn (string $key): bool => ! str_ends_with($key, '_raw'), ARRAY_FILTER_USE_KEY);

        return ['months' => array_map($shown, $months), 'years' => array_map($shown, $years)];
    }

    /**
     * Each month's figures before tax, with the year it is taxed in.
     *
     * @param  array<string, mixed>  $plan
     * @return list<array<string, mixed>>
     */
    private function months(array $plan): array
    {
        $unit = new RentalUnit(
            value: $plan['value'],
            appreciation: $plan['appreciation'],
            loans: $plan['loans'],
            rent: $plan['rent'],
            vacancy: $plan['vacancy'],
            costs: $plan['costs'],
            valuePercents: $plan['value_percents'] ?? [],
            depreciation: $plan['depreciation'] ?? null,
        );

        return array_map(fn (int $index): array => $unit->step($plan['start']->addMonths($index), $index), range(0, $plan['months'] - 1));
    }

    /**
     * How much of a basis has been depreciated by the end of `$month`:
     * straight line over `$years` from the month in service, half a month
     * in that one, capped at the basis. The one formula for depreciation —
     * the projector and the tax estimates (Flotilla::depreciationIn) both
     * read it.
     */
    public static function depreciatedThrough(float $basis, CarbonInterface $from, float $years, CarbonInterface $month): float
    {
        if ($basis <= 0 || $years <= 0) {
            return 0.0;
        }

        // Whole months between the two, by the calendar: cheap, since it is asked for every rental every month.
        $elapsed = ($month->year * 12 + $month->month) - ($from->year * 12 + $from->month);

        if ($elapsed < 0) {
            return 0.0;
        }

        return min($basis, $basis / ($years * 12) * ($elapsed + 0.5));
    }

    /**
     * Works out each year's tax (taxYear) and shares it over the year's
     * months, carrying suspended losses from year to year.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $plan
     */
    private function settleTax(array &$rows, array $plan): void
    {
        $suspended = 0.0;
        $lastRate = end($plan['marginal_rates']) ?: 0.0;
        $lastAllowance = end($plan['allowances']) ?: 0.0;

        foreach (collect($rows)->groupBy('year') as $year => $months) {
            $taxes = self::taxYear(
                beforeDepreciation: (float) $months->sum('noi') - (float) $months->sum('deductible_interest'),
                depreciation: (float) $months->sum('depreciation'),
                suspended: $suspended,
                rate: $plan['marginal_rates'][$year] ?? $lastRate,
                allowance: $plan['allowances'][$year] ?? $lastAllowance,
            );
            $suspended = $taxes['suspended_losses'];
            $count = $months->count();

            foreach ($rows as $index => $row) {
                if ($row['year'] !== (int) $year) {
                    continue;
                }

                foreach (['depreciation_savings', 'loss_savings', 'rental_tax', 'tax_effect'] as $key) {
                    $rows[$index][$key] = $taxes[$key] / $count;
                }

                $rows[$index]['marginal_rate'] = $taxes['marginal_rate'];
                $rows[$index]['suspended_losses'] = $taxes['suspended_losses'];
                $rows[$index]['after_tax_cash_flow'] = $row['cash_flow'] + $rows[$index]['tax_effect'];
                $rows[$index]['net_worth_gain'] = $row['equity_gain'] + $rows[$index]['after_tax_cash_flow'];
            }
        }
    }

    /**
     * One tax year of rentals, however many: what the year's net rental
     * income (rent less costs and deductible interest, `$beforeDepreciation`)
     * and its depreciation come to in tax at `$rate` (a percentage), with
     * `$suspended` losses carried in and `$allowance` of a loss allowed off
     * other income. Returns the savings split by what made them, the tax on
     * the rent, their net (`tax_effect`, positive = saved) and the losses
     * suspended after it.
     *
     * Depreciation first shelters what the rent would be taxed on. A loss
     * comes off other income up to the allowance, carried-in losses after
     * this year's; what is left stays suspended. Net income uses up
     * suspended losses first.
     *
     * @return array{depreciation_savings: float, loss_savings: float, rental_tax: float, tax_effect: float, marginal_rate: float, suspended_losses: float}
     */
    public static function taxYear(float $beforeDepreciation, float $depreciation, float $suspended, float $rate, float $allowance): array
    {
        $rate /= 100;
        $net = $beforeDepreciation - $depreciation;
        $sheltered = min($depreciation, max(0.0, $beforeDepreciation));
        $depreciationShare = 0.0;

        if ($net >= 0) {
            $used = min($suspended, $net);
            $suspended -= $used;
            $lossesUsed = $used;
        } else {
            $loss = -$net;
            $deducted = min($loss + $suspended, $allowance);
            $ofThisYear = min($loss, $deducted);
            // The part of this year's loss that is depreciation beyond the rent.
            $depreciationShare = $ofThisYear * ($depreciation - $sheltered) / $loss;
            $suspended = $loss + $suspended - $deducted;
            $lossesUsed = $deducted - $depreciationShare;
        }

        $taxes = [
            'depreciation_savings' => $rate * ($sheltered + $depreciationShare),
            'loss_savings' => $rate * $lossesUsed,
            'rental_tax' => $rate * max(0.0, $beforeDepreciation),
            'marginal_rate' => $rate * 100,
            'suspended_losses' => $suspended,
        ];

        return [...$taxes, 'tax_effect' => $taxes['depreciation_savings'] + $taxes['loss_savings'] - $taxes['rental_tax']];
    }

    /**
     * A run of months as one period: its flows summed, its balances at its
     * end, and its returns, annualized when it is shorter than a year.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $label
     * @return array<string, mixed>
     */
    private function period(array $rows, array $plan, array $label): array
    {
        $sums = $this->sums($rows);
        $first = $rows[0];
        $last = $rows[array_key_last($rows)];
        $annualize = 12 / count($rows);
        $cashInvested = $plan['cash_invested'] ?? null;
        $of = fn (float $amount, ?float $base): ?float => $base !== null && $base > 0 ? round($amount * $annualize / $base * 100, 2) : null;

        return [
            ...$label,
            ...$sums,
            'marginal_rate' => round($last['marginal_rate'], 1),
            'equity_percent' => $last['value'] > 0 ? round($last['equity'] / $last['value'] * 100, 1) : null,
            'cash_flow_rate' => $of($sums['cash_flow_raw'], $cashInvested),
            'net_worth_roi' => $of($sums['net_worth_gain_raw'], $first['opening_equity']),
            'total_roi' => $of($sums['net_worth_gain_raw'], $cashInvested),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, float>
     */
    private function sums(array $rows): array
    {
        $last = $rows[array_key_last($rows)];
        $sums = [];

        foreach (self::FLOWS as $key) {
            $total = (float) array_sum(array_column($rows, $key));
            $sums[$key] = round($total, 2);
            $sums["{$key}_raw"] = $total;
        }

        foreach (self::STOCKS as $key) {
            $sums[$key] = round($last[$key], 2);
        }

        return $sums;
    }

    /**
     * A month's money in today's dollars.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function deflated(array $row, float $deflator): array
    {
        foreach ([...self::FLOWS, ...self::STOCKS] as $key) {
            $row[$key] /= $deflator;
        }

        return $row;
    }
}
