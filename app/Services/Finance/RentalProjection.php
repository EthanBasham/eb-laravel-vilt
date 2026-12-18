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
        $value = $plan['value'];
        $monthlyGrowth = (1 + $plan['appreciation'] / 100) ** (1 / 12);
        $loans = $plan['loans'];
        $rows = [];

        for ($index = 0; $index < $plan['months']; $index++) {
            $month = $plan['start']->addMonths($index);
            $openingValue = $value;
            $openingDebt = (float) array_sum(array_column($loans, 'balance'));
            $value *= $monthlyGrowth;

            $payment = $interest = $deductibleInterest = 0.0;

            foreach ($loans as $key => $loan) {
                if ($loan['balance'] <= 0) {
                    continue;
                }

                $charged = $loan['balance'] * $loan['rate'] / 100 / 12;
                $paid = min($loan['payment'], $loan['balance'] + $charged);
                $loans[$key]['balance'] = max(0.0, $loan['balance'] + $charged - $paid);
                $payment += $paid;
                $interest += $charged;
                $deductibleInterest += $charged * ($loan['rental_share'] ?? 1.0);
            }

            $debt = (float) array_sum(array_column($loans, 'balance'));
            $rentGross = $plan['rent'][$index] ?? 0.0;
            $vacancy = $rentGross * $plan['vacancy'] / 100;
            $costs = [];

            foreach (['taxes_insurance', 'hoa', 'management', 'maintenance', 'other_costs'] as $kind) {
                $costs[$kind] = ($plan['costs'][$kind][$index] ?? 0.0) + $openingValue * ($plan['value_percents'][$kind] ?? 0.0) / 100 / 12;
            }

            $operating = array_sum($costs);
            $rent = $rentGross - $vacancy;
            $depreciation = $this->depreciationIn($month, $plan['depreciation'] ?? null);

            $rows[] = [
                'year' => $month->year,
                'month' => $month->format('Y-m'),
                'rent_gross' => $rentGross,
                'vacancy' => $vacancy,
                'rent' => $rent,
                ...$costs,
                'operating' => $operating,
                'noi' => $rent - $operating,
                'payment' => $payment,
                'interest' => $interest,
                'deductible_interest' => $deductibleInterest,
                'principal' => $openingDebt - $debt,
                'cash_flow' => $rent - $operating - $payment,
                'appreciation' => $value - $openingValue,
                'equity_gain' => $openingDebt - $debt + $value - $openingValue,
                'depreciation' => $depreciation,
                'value' => $value,
                'balance' => $debt,
                'equity' => $value - $debt,
                'opening_equity' => $openingValue - $openingDebt,
            ];
        }

        return $rows;
    }

    /**
     * Straight line over the recovery period from the month it was placed in
     * service, half a month in that first month (the mid-month convention),
     * and never more than the basis in all.
     *
     * @param  array{basis: float, from: CarbonImmutable, years: float}|null  $schedule
     */
    private function depreciationIn(CarbonImmutable $month, ?array $schedule): float
    {
        if ($schedule === null) {
            return 0.0;
        }

        return self::depreciatedThrough($schedule['basis'], $schedule['from'], $schedule['years'], $month)
            - self::depreciatedThrough($schedule['basis'], $schedule['from'], $schedule['years'], $month->subMonth());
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

        $elapsed = (int) $from->copy()->startOfMonth()->diffInMonths($month->copy()->startOfMonth(), false);

        if ($elapsed < 0) {
            return 0.0;
        }

        return min($basis, $basis / ($years * 12) * ($elapsed + 0.5));
    }

    /**
     * Works out each year's tax and shares it over the year's months.
     *
     * Depreciation first shelters what the rent would be taxed on. A loss —
     * from depreciation beyond that, or from costs beyond the rent — comes
     * off other income up to the year's allowance, this year's first, and
     * what is left is suspended, to be used against later rental income or
     * a later year's allowance. The savings are split by what made them:
     * depreciation that sheltered rent or was deducted this year, and the
     * rest of the losses used.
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
            $rate = ($plan['marginal_rates'][$year] ?? $lastRate) / 100;
            $allowance = $plan['allowances'][$year] ?? $lastAllowance;
            $beforeDepreciation = (float) $months->sum('noi') - (float) $months->sum('deductible_interest');
            $depreciation = (float) $months->sum('depreciation');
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
            $taxes['tax_effect'] = $taxes['depreciation_savings'] + $taxes['loss_savings'] - $taxes['rental_tax'];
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
