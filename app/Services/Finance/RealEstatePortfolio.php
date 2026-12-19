<?php

namespace App\Services\Finance;

use Carbon\CarbonImmutable;
use Closure;

/**
 * One real estate strategy run month by month: a pot of cash set aside for
 * it and the rentals it owns, with the strategy's rules deciding when to
 * buy another.
 *
 * The arithmetic only. It is given the rentals already owned (as
 * RentalUnits, from the fleet), the cash and monthly contributions, the
 * property it buys more of (today's price, rent and costs) and how the
 * market moves, and works out the rest. Everything is in each month's own
 * dollars.
 *
 * Each month every rental is carried forward (RentalUnit::step); its cash
 * flow, the month's contribution and the pot's interest land in the pot.
 * Then the strategy may buy: when the pot holds what the purchase needs in
 * cash — the price (or the down payment) and the closing costs — and still
 * the reserve, `reserve_months` of every rental's costs and loan payments.
 * At most one purchase a month; a purchase is placed in service, and
 * starts earning, the month after.
 *
 * Tax is settled at the end of each calendar year, out of the pot (or into
 * it, when the rentals save more than they cost): the rentals' tax as one
 * (RentalProjection::taxYear — the passive loss allowance is for all of a
 * household's rentals together), and the pot's interest at the marginal
 * rate. Each year also says what selling everything would leave, after
 * selling costs and the tax on the sale — depreciation recaptured, the rest
 * as capital gain, suspended losses freed.
 */
class RealEstatePortfolio
{
    /** The money fields a year sums over its months. */
    private const FLOWS = [
        'contributed', 'rent', 'operating', 'noi', 'payment', 'interest', 'principal', 'cash_flow', 'appreciation', 'depreciation',
        'cash_interest', 'tax_effect', 'cash_interest_tax',
    ];

    /**
     * @param  array{
     *     start: CarbonImmutable,
     *     months: int,
     *     cash: float,
     *     contributions: list<float>,
     *     cash_yield: float,
     *     reserve_months: int,
     *     selling_percent: float,
     *     owned: list<array{name: string, unit: RentalUnit, cost_basis: float}>,
     *     buy: array{financing: string, down_percent: float|null, max: int|null},
     *     property: array{price: float, rent: float, property_tax: float, insurance: float, hoa: float, maintenance_percent: float, management_percent: float, vacancy: float, closing_percent: float, mortgage_rate: float, term_months: int, land_percent: float, depreciation_years: float},
     *     appreciation: float,
     *     rent_growth: float,
     *     inflation: float,
     *     base_year: int,
     *     marginal_rates: array<int, float>,
     *     allowances: array<int, float>,
     *     sale_tax: Closure(int, float, float, float): float,
     * }  $plan
     * @return array{years: list<array<string, mixed>>, events: list<array{month: string, kind: string, label: string, detail: string}>, properties: list<array<string, mixed>>}
     */
    public function run(array $plan): array
    {
        $owned = $plan['owned'];
        $cash = $plan['cash'];
        $suspended = 0.0;
        $bought = 0;
        $events = [];
        $short = false;
        $carrying = 0.0;
        $lastRate = end($plan['marginal_rates']) ?: 0.0;
        $lastAllowance = end($plan['allowances']) ?: 0.0;
        $monthlyYield = Amortization::monthlyGrowth($plan['cash_yield']);
        $priceGrowth = 1 + Amortization::monthlyGrowth($plan['appreciation']);
        $years = [];
        $year = null;

        for ($index = 0; $index < $plan['months']; $index++) {
            $month = $plan['start']->addMonths($index);
            $year ??= $this->openYear($month->year);

            $rows = array_map(fn (array $property): array => $property['unit']->step($month, $index), $owned);
            $sums = array_fill_keys(['rent', 'operating', 'noi', 'payment', 'interest', 'deductible_interest', 'principal', 'cash_flow', 'appreciation', 'depreciation'], 0.0);

            foreach ($rows as $row) {
                foreach ($sums as $key => $total) {
                    $sums[$key] = $total + $row[$key];
                }
            }

            $carrying = $sums['operating'] + $sums['payment'];
            $contribution = $plan['contributions'][$index] ?? 0.0;
            $interest = $cash > 0 ? $cash * $monthlyYield : 0.0;
            $cash += $sums['cash_flow'] + $contribution + $interest;

            foreach ($sums as $key => $amount) {
                $year[$key] = ($year[$key] ?? 0.0) + $amount;
            }

            $year['contributed'] += $contribution;
            $year['cash_interest'] += $interest;
            $year['months']++;

            $isYearEnd = $month->month === 12 || $index === $plan['months'] - 1;

            if ($isYearEnd) {
                $rate = $plan['marginal_rates'][$month->year] ?? $lastRate;
                $taxes = RentalProjection::taxYear(
                    beforeDepreciation: $year['noi'] - $year['deductible_interest'],
                    depreciation: $year['depreciation'],
                    suspended: $suspended,
                    rate: $rate,
                    allowance: $plan['allowances'][$month->year] ?? $lastAllowance,
                );
                $suspended = $taxes['suspended_losses'];
                $year['tax_effect'] = $taxes['tax_effect'];
                $year['cash_interest_tax'] = $year['cash_interest'] * $rate / 100;
                $year['marginal_rate'] = $rate;
                $cash += $taxes['tax_effect'] - $year['cash_interest_tax'];
            }

            if ($cash < 0 && ! $short) {
                $short = true;
                $events[] = ['month' => $month->format('Y-m'), 'kind' => 'short', 'label' => 'The cash runs out', 'detail' => 'The rentals cost more than the cash set aside and the contributions cover; the rest of the household would have to make it up.'];
            }

            // A purchase at the end of the month, while there is a month left to own it in.
            if ($index < $plan['months'] - 1 && ($plan['buy']['max'] === null || $bought < $plan['buy']['max'])) {
                $price = $plan['property']['price'] * $priceGrowth ** $index;
                $purchase = $this->purchase($plan, $price, $index + 1);

                if ($cash >= $purchase['cash'] + $plan['reserve_months'] * ($carrying + $purchase['carrying'])) {
                    $purchase = [...$purchase, ...($purchase['make'])()];
                    $cash -= $purchase['cash'];
                    $bought++;
                    $year['bought']++;
                    $owned[] = ['name' => 'Purchase '.$bought, 'unit' => $purchase['unit'], 'cost_basis' => $purchase['cost_basis'], 'bought' => $month->format('Y-m'), 'price' => $price, 'cash_invested' => $purchase['cash']];
                    $events[] = ['month' => $month->format('Y-m'), 'kind' => 'bought', 'label' => 'Buys property '.count($owned), 'detail' => $purchase['detail']];
                }
            }

            if ($isYearEnd) {
                $years[] = $this->closeYear($year, $owned, $cash, $suspended, $month, $plan);
                $year = null;
            }
        }

        return [
            'years' => $this->withRunningTotals($years),
            'events' => $events,
            'properties' => array_map(fn (array $property): array => [
                'name' => $property['name'],
                'bought' => $property['bought'] ?? null,
                'price' => isset($property['price']) ? round($property['price'], 2) : null,
                'cash_invested' => isset($property['cash_invested']) ? round($property['cash_invested'], 2) : null,
                'value' => round($property['unit']->value, 2),
                'debt' => round($property['unit']->debt(), 2),
                'equity' => round($property['unit']->value - $property['unit']->debt(), 2),
            ], $owned),
        ];
    }

    /**
     * What buying one more property at `$price` takes: the cash it needs and
     * its monthly costs and payment at the start (for the reserve). `make`
     * builds the rental itself, earning from month `$from` of the run — only
     * once it is bought, since it is asked every month.
     *
     * @param  array<string, mixed>  $plan
     * @return array{cash: float, carrying: float, make: Closure(): array{cost_basis: float, unit: RentalUnit, detail: string}}
     */
    private function purchase(array $plan, float $price, int $from): array
    {
        $property = $plan['property'];
        $closing = $price * $property['closing_percent'] / 100;
        $isCash = $plan['buy']['financing'] === 'cash';
        $borrowed = $isCash ? 0.0 : $price * (1 - ($plan['buy']['down_percent'] ?? 0.0) / 100);
        $payment = $borrowed > 0 ? Amortization::payment($borrowed, $property['mortgage_rate'], $property['term_months']) : 0.0;
        $rentFactor = fn (int $year): float => (1 + $plan['rent_growth'] / 100) ** max(0, $year - $plan['base_year']);
        $costFactor = fn (int $year): float => (1 + $plan['inflation'] / 100) ** max(0, $year - $plan['base_year']);

        $first = $plan['start']->addMonths($from)->year;
        $firstRent = $property['rent'] * $rentFactor($first);

        return [
            'cash' => $price - $borrowed + $closing,
            'carrying' => $payment + ($property['property_tax'] + $property['insurance']) / 12 * $costFactor($first) + $property['hoa'] * $costFactor($first)
                + $firstRent * (1 - $property['vacancy'] / 100) * $property['management_percent'] / 100 + $price * $property['maintenance_percent'] / 100 / 12,
            'make' => fn (): array => $this->purchased($plan, $price, $from, $closing, $borrowed, $payment, $rentFactor, $costFactor),
        ];
    }

    /**
     * The rental a purchase makes, with its basis and a line saying what it
     * cost.
     *
     * @param  array<string, mixed>  $plan
     * @param  Closure(int): float  $rentFactor
     * @param  Closure(int): float  $costFactor
     * @return array{cost_basis: float, unit: RentalUnit, detail: string}
     */
    private function purchased(array $plan, float $price, int $from, float $closing, float $borrowed, float $payment, Closure $rentFactor, Closure $costFactor): array
    {
        $property = $plan['property'];
        $isCash = $borrowed <= 0;
        $rent = [];
        $costs = array_fill_keys(RentalUnit::COST_KINDS, []);

        for ($index = $from; $index < $plan['months']; $index++) {
            $year = $plan['start']->addMonths($index)->year;
            $rent[$index] = $property['rent'] * $rentFactor($year);
            $costs['taxes_insurance'][$index] = ($property['property_tax'] + $property['insurance']) / 12 * $costFactor($year);
            $costs['hoa'][$index] = $property['hoa'] * $costFactor($year);
            // A manager is paid on the rent collected.
            $costs['management'][$index] = $rent[$index] * (1 - $property['vacancy'] / 100) * $property['management_percent'] / 100;
        }

        $first = $plan['start']->addMonths($from)->year;
        $costBasis = $price + $closing;

        return [
            'cost_basis' => $costBasis,
            'unit' => new RentalUnit(
                value: $price,
                appreciation: $plan['appreciation'],
                loans: $borrowed > 0 ? [['balance' => $borrowed, 'rate' => $property['mortgage_rate'], 'payment' => $payment]] : [],
                rent: $rent,
                vacancy: $property['vacancy'],
                costs: $costs,
                valuePercents: ['maintenance' => $property['maintenance_percent']],
                depreciation: [
                    'basis' => $costBasis * (1 - $property['land_percent'] / 100),
                    'from' => $plan['start']->addMonths($from),
                    'years' => $property['depreciation_years'],
                ],
            ),
            'detail' => $isCash
                ? sprintf('$%s in cash, with $%s of closing costs. Rent starts at $%s a month in %d.', number_format($price), number_format($closing), number_format($property['rent'] * $rentFactor($first)), $first)
                : sprintf('$%s, with $%s down and $%s of closing costs; $%s borrowed at %s%%, $%s a month.', number_format($price), number_format($price - $borrowed), number_format($closing), number_format($borrowed), $property['mortgage_rate'] + 0, number_format($payment)),
        ];
    }

    /**
     * A year's running figures, all at nothing.
     *
     * @return array<string, mixed>
     */
    private function openYear(int $year): array
    {
        return [
            'year' => $year,
            'months' => 0,
            'bought' => 0,
            ...array_fill_keys([...self::FLOWS, 'deductible_interest'], 0.0),
            'marginal_rate' => 0.0,
        ];
    }

    /**
     * A year as it ends: its flows, what everything stands at, and what
     * selling it all would leave.
     *
     * @param  array<string, mixed>  $year
     * @param  list<array<string, mixed>>  $owned
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function closeYear(array $year, array $owned, float $cash, float $suspended, CarbonImmutable $month, array $plan): array
    {
        $value = $debt = $selling = $gain = $depreciated = 0.0;

        foreach ($owned as $property) {
            $unit = $property['unit'];
            $sold = $unit->value * (1 - $plan['selling_percent'] / 100);
            $accumulated = $unit->depreciatedThrough($month);
            $value += $unit->value;
            $debt += $unit->debt();
            $selling += $unit->value - $sold;
            $gain += $sold - ($property['cost_basis'] - $accumulated);
            $depreciated += $accumulated;
        }

        $recapture = min($depreciated, max(0.0, $gain));
        $saleTax = $owned === [] ? 0.0 : ($plan['sale_tax'])($month->year, $recapture, max(0.0, $gain - $recapture), $suspended);
        $netWorth = $value - $debt + $cash;
        $flows = array_map(fn (float $amount): float => round($amount, 2), array_intersect_key($year, array_flip(self::FLOWS)));
        $afterTax = $year['cash_flow'] + $year['tax_effect'];

        return [
            'year' => $year['year'],
            'months' => $year['months'],
            'doors' => count($owned),
            'bought' => $year['bought'],
            ...$flows,
            'after_tax_cash_flow' => round($afterTax, 2),
            'marginal_rate' => round($year['marginal_rate'], 1),
            'value' => round($value, 2),
            'debt' => round($debt, 2),
            'equity' => round($value - $debt, 2),
            'cash' => round($cash, 2),
            'net_worth' => round($netWorth, 2),
            'selling_costs' => round($selling, 2),
            'sale_tax' => round($saleTax, 2),
            'net_worth_sold' => round($netWorth - $selling - $saleTax, 2),
            'suspended_losses' => round($suspended, 2),
            'ltv' => $value > 0 ? round($debt / $value * 100, 1) : null,
            'dscr' => $year['payment'] > 0 ? round($year['noi'] / $year['payment'], 2) : null,
        ];
    }

    /**
     * Each year with the contributions put in so far.
     *
     * @param  list<array<string, mixed>>  $years
     * @return list<array<string, mixed>>
     */
    private function withRunningTotals(array $years): array
    {
        $contributed = 0.0;

        return array_map(function (array $year) use (&$contributed): array {
            $contributed += $year['contributed'];

            return [...$year, 'contributed_total' => round($contributed, 2)];
        }, $years);
    }
}
