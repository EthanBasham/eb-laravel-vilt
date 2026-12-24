<?php

namespace App\Services\Finance;

use Carbon\CarbonImmutable;
use Closure;
use App\Models\Finance\RealEstatePlan;

/**
 * One real estate strategy run month by month: a pot of cash set aside for
 * it and the rentals it owns, with the strategy's rules deciding when to
 * exchange one, borrow against one and buy another.
 *
 * The arithmetic only. It is given the rentals already owned (as
 * RentalUnits, from the fleet), the cash and monthly contributions, the
 * property it buys more of (today's price, rent and costs) and how the
 * market moves, and works out the rest. Everything is in each month's own
 * dollars.
 *
 * Each month every rental is carried forward (RentalUnit::step); its cash
 * flow, the month's contribution and the pot's interest land in the pot. A
 * pot that would go below nothing is covered by the household: that money
 * counts as put in, and comes off net worth with the interest it would have
 * earned in the pot, so a strategy is never flattered by being bailed out.
 *
 * Then, in this order, the strategy may:
 *
 * 1. Exchange (each December): sell a rental and roll the proceeds into
 *    one or more others under §1031 (exchange()).
 * 2. Buy: when the pot holds what the purchase needs in cash — the price
 *    (or the down payment) and the closing costs — and still the reserve,
 *    `reserve_months` of every rental's costs and loan payments. When it
 *    doesn't, a strategy that uses equity borrows the difference against
 *    what it owns, but only when that completes the purchase (borrowing()).
 *    At most one purchase a month; a purchase is placed in service, and
 *    starts earning, the month after.
 *
 * While the household has had to cover a shortfall in the last twelve
 * months, it takes on no more debt: it neither borrows to buy nor makes an
 * exchange its return on equity calls for. Without that, a rental that
 * loses money would be bailed out by borrowing for the next one, for ever.
 *
 * Tax is settled at the end of each calendar year, out of the pot (or into
 * it, when the rentals save more than they cost): the rentals' tax as one
 * (RentalProjection::taxYear — the passive loss allowance is for all of a
 * household's rentals together), and the pot's interest at the marginal
 * rate. Each year also says what selling everything would leave, after
 * selling costs and the tax on the sale — depreciation recaptured, the rest
 * as capital gain (deferred gains included), suspended losses freed.
 */
class RealEstatePortfolio
{
    /** The money fields a year sums over its months. */
    private const FLOWS = [
        'contributed', 'covered', 'rent', 'operating', 'noi', 'payment', 'interest', 'principal', 'cash_flow', 'appreciation', 'depreciation',
        'cash_interest', 'tax_effect', 'cash_interest_tax', 'borrowed', 'loan_costs', 'exchange_tax', 'tax_deferred',
    ];

    /**
     * The part of a run's plan that is the user's settings: the property,
     * the loans on offer and the market.
     *
     * @return array<string, mixed>
     */
    public static function terms(RealEstatePlan $plan, float $inflation, CarbonImmutable $start, int $months): array
    {
        return [
            'start' => $start,
            'months' => $months,
            'reserve_months' => $plan->reserve_months,
            'selling_percent' => $plan->selling_percent,
            'lending' => [
                'refinance_percent' => $plan->refinance_percent,
                'second_rate' => $plan->second_rate,
                'second_term_months' => $plan->second_term_years * 12,
                'minimum_dscr' => $plan->minimum_dscr,
                'seasoning_months' => (int) config('finance.real_estate_strategizer.seasoning_months'),
            ],
            'property' => [
                'price' => $plan->price,
                'rent' => $plan->monthly_rent,
                'property_tax' => $plan->property_tax,
                'insurance' => $plan->insurance,
                'hoa' => $plan->monthly_hoa,
                'maintenance_percent' => $plan->maintenance_percent,
                'management_percent' => $plan->management_percent,
                'vacancy' => $plan->vacancy_rate,
                'closing_percent' => $plan->closing_percent,
                'mortgage_rate' => $plan->mortgage_rate,
                'term_months' => $plan->term_years * 12,
                'land_percent' => (float) config('finance.real_estate.land_percent'),
                'depreciation_years' => (float) config('finance.real_estate.depreciation_years'),
            ],
            'appreciation' => $plan->appreciation ?? (float) config('finance.holding_types.real_estate.rate'),
            'rent_growth' => $plan->rent_growth ?? $inflation,
            'inflation' => $inflation,
            'base_year' => now()->year,
        ];
    }

    /**
     * What one more of the property takes to buy, earning from month `$from`
     * of the run, for a caller that pays from money of its own
     * (PlanPurchases). It is priced at the end of the month before, as run()
     * prices one. `make` builds the rental.
     *
     * @param  array<string, mixed>  $plan  terms(), and run()'s `buy`.
     * @return array{from: int, price: float, cash: float, borrowed: float, carrying: float, payment: float, noi: float, is_lendable: bool, make: Closure(): array{cost_basis: float, unit: RentalUnit, detail: string}}
     */
    public function quote(array $plan, int $from): array
    {
        $price = $plan['property']['price'] * (1 + Amortization::monthlyGrowth($plan['appreciation'])) ** max(0, $from - 1);
        $purchase = $this->purchase($plan, $price, $from);

        return [
            ...$purchase,
            'from' => $from,
            'price' => $price,
            'borrowed' => $price * (1 + $plan['property']['closing_percent'] / 100) - $purchase['cash'],
            'is_lendable' => $this->isLendable($plan, $purchase),
        ];
    }

    /**
     * @param  array{
     *     start: CarbonImmutable,
     *     months: int,
     *     cash: float,
     *     contributions: list<float>,
     *     cash_yield: float,
     *     reserve_months: int,
     *     selling_percent: float,
     *     owned: list<array{name: string, unit: RentalUnit, cost_basis: float, is_rental: bool, held_since: CarbonImmutable|null, cash_invested?: float|null}>,
     *     buy: array{financing: string, down_percent: float|null, max: int|null},
     *     equity: array{source: string, max_ltv: float|null},
     *     exchange: array{trigger: string, return: float|null, hold_years: int|null, year: int|null, into: string|null},
     *     lending: array{refinance_percent: float, second_rate: float, second_term_months: int, minimum_dscr: float|null, seasoning_months: int},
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
        $owned = array_map(fn (array $property): array => [...$property, 'financed_at' => null], $plan['owned']);
        $cash = $plan['cash'];
        $suspended = 0.0;
        $coveredCost = 0.0;
        $lastCovered = null;
        $bought = 0;
        $replacements = 0;
        $events = [];
        $said = [];
        $lastRate = end($plan['marginal_rates']) ?: 0.0;
        $lastAllowance = end($plan['allowances']) ?: 0.0;
        $monthlyYield = Amortization::monthlyGrowth($plan['cash_yield']);
        $priceGrowth = 1 + Amortization::monthlyGrowth($plan['appreciation']);
        $years = [];
        $year = null;

        // Something that would otherwise be said every month: once is enough.
        $sayOnce = function (CarbonImmutable $month, string $kind, string $label, string $detail) use (&$events, &$said): void {
            if (! isset($said[$kind])) {
                $said[$kind] = true;
                $events[] = ['month' => $month->format('Y-m'), 'kind' => $kind, 'label' => $label, 'detail' => $detail];
            }
        };

        $cover = function (CarbonImmutable $month) use (&$cash, &$coveredCost, &$year, &$lastCovered, &$index, $sayOnce): void {
            if ($cash < 0) {
                $lastCovered = $index;
                $year['covered'] -= $cash;
                $coveredCost -= $cash;
                $cash = 0.0;
                $sayOnce($month, 'short', 'The cash runs out', 'The rentals cost more than the cash set aside and the contributions cover. From here the rest of the household makes up any shortfall; it counts as money put in.');
            }
        };

        for ($index = 0; $index < $plan['months']; $index++) {
            $month = $plan['start']->addMonths($index);

            if ($year === null) {
                $year = $this->openYear($month->year);
                $owned = array_map(fn (array $property): array => [...$property, ...self::freshReturn()], $owned);
            }

            $sums = array_fill_keys(['rent', 'operating', 'noi', 'payment', 'interest', 'deductible_interest', 'principal', 'cash_flow', 'appreciation', 'depreciation'], 0.0);

            foreach ($owned as $key => $property) {
                $row = $property['unit']->step($month, $index);
                $owned[$key]['carrying'] = $row['operating'] + $row['payment'];
                $owned[$key]['noi'] = $row['noi'];
                $owned[$key]['year_equity'] ??= $row['opening_equity'];
                $owned[$key]['year_gain'] += $row['cash_flow'] + $row['equity_gain'];
                $owned[$key]['year_months']++;

                foreach ($sums as $field => $total) {
                    $sums[$field] = $total + $row[$field];
                }
            }

            $contribution = $plan['contributions'][$index] ?? 0.0;
            $interest = $cash > 0 ? $cash * $monthlyYield : 0.0;
            $foregone = $coveredCost * $monthlyYield;
            $cash += $sums['cash_flow'] + $contribution + $interest;
            $coveredCost += $foregone;

            foreach ($sums as $key => $amount) {
                $year[$key] += $amount;
            }

            $year['contributed'] += $contribution;
            $year['cash_interest'] += $interest;
            $year['foregone'] += $foregone;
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
                $year['return_on_equity'] = $this->returnOnEquity($owned, $year['months']);
                $cash += $taxes['tax_effect'] - $year['cash_interest_tax'];
                // The interest it would have earned would have been taxed too.
                $coveredCost -= $year['foregone'] * $rate / 100;
            }

            $cover($month);

            // Decisions are made at the end of a month, while there is a month left to own the result in.
            if ($index < $plan['months'] - 1) {
                $price = $plan['property']['price'] * $priceGrowth ** $index;
                $isShort = $lastCovered !== null && $index - $lastCovered < 12;
                $exchanges = $month->month === 12 && ! ($isShort && $plan['exchange']['trigger'] === 'return');

                foreach ($exchanges ? $this->dueForExchange($plan, $owned, $month) : [] as $key) {
                    $property = $owned[$key];
                    $others = array_sum(array_column($owned, 'carrying')) - $property['carrying'];
                    $exchange = $this->exchange($plan, $property, $this->shareOfValue($owned, $key), $price, $month, $index, $cash, $others, $suspended);

                    if (isset($exchange['refused'])) {
                        $sayOnce($month, 'blocked', "{$property['name']} can't be exchanged", $exchange['refused']);

                        continue;
                    }

                    $cash += $exchange['cash'];
                    $suspended -= $exchange['freed_losses'];
                    $year['exchanged']++;
                    $year['exchange_tax'] += $exchange['tax'];
                    // A gain already deferred by an earlier exchange is counted once.
                    $year['tax_deferred'] += $exchange['tax_deferred'] - ($property['tax_deferred'] ?? 0.0);
                    $events[] = ['month' => $month->format('Y-m'), 'kind' => 'exchanged', 'label' => "Exchanges {$property['name']}", 'detail' => $exchange['detail']];
                    unset($owned[$key]);

                    foreach ($exchange['replacements'] as $replacement) {
                        $replacements++;
                        $owned[] = ['name' => "Replacement {$replacements}", ...$replacement];
                    }

                    $cover($month);
                }

                $owned = array_values($owned);

                if ($plan['buy']['max'] === null || $bought < $plan['buy']['max']) {
                    $purchase = $this->purchase($plan, $price, $index + 1);
                    $needed = $purchase['cash'] + $plan['reserve_months'] * (array_sum(array_column($owned, 'carrying')) + $purchase['carrying']);
                    $loans = match (true) {
                        $cash >= $needed => [],
                        $isShort => null,
                        default => $this->borrowing($plan, $owned, $needed - $cash, $index),
                    };

                    if ($loans !== null && ! $this->isLendable($plan, $purchase)) {
                        $sayOnce($month, 'refused', 'A lender turns the purchase down', sprintf('The rent left after costs is %s× the payment; the plan asks for %s×.', number_format($purchase['noi'] / $purchase['payment'], 2), $plan['lending']['minimum_dscr'] + 0));
                    } elseif ($loans !== null) {
                        foreach ($loans as $key => $loan) {
                            $owned[$key]['unit']->loans = $loan['loans'];
                            $owned[$key]['financed_at'] = $index;
                            $owned[$key]['carrying'] += $loan['payment_change'];
                            $cash += $loan['proceeds'];
                            $year['borrowed'] += $loan['proceeds'] + $loan['costs'];
                            $year['loan_costs'] += $loan['costs'];
                            $events[] = ['month' => $month->format('Y-m'), 'kind' => 'borrowed', 'label' => "Borrows against {$owned[$key]['name']}", 'detail' => $loan['detail']];
                        }

                        $made = ($purchase['make'])();
                        $cash -= $purchase['cash'];
                        $bought++;
                        $year['bought']++;
                        $owned[] = [
                            'name' => 'Purchase '.$bought, 'unit' => $made['unit'], 'cost_basis' => $made['cost_basis'], 'bought' => $month->format('Y-m'), 'price' => $price, 'cash_invested' => $purchase['cash'],
                            'is_rental' => true, 'held_since' => $month, 'financed_at' => $index, 'carrying' => $purchase['carrying'], ...self::freshReturn(),
                        ];
                        $events[] = ['month' => $month->format('Y-m'), 'kind' => 'bought', 'label' => 'Buys property '.count($owned), 'detail' => $made['detail']];
                    }
                }
            }

            if ($isYearEnd) {
                $years[] = $this->closeYear($year, $owned, $cash, $coveredCost, $suspended, $month, $plan);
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
     * What a property's return on equity is measured from, at the start of
     * a year or on the day it is bought.
     *
     * @return array{year_equity: null, year_gain: float, year_months: int}
     */
    private static function freshReturn(): array
    {
        return ['year_equity' => null, 'year_gain' => 0.0, 'year_months' => 0];
    }

    /**
     * What everything owned made this year — cash flow, principal paid and
     * appreciation, before tax — as a yearly percentage of the equity it
     * started with.
     *
     * @param  list<array<string, mixed>>  $owned
     */
    private function returnOnEquity(array $owned, int $months): ?float
    {
        $equity = (float) array_sum(array_column($owned, 'year_equity'));

        return $equity > 0 ? array_sum(array_column($owned, 'year_gain')) / $equity * 12 / $months * 100 : null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $owned
     */
    private function shareOfValue(array $owned, int $key): float
    {
        $value = array_sum(array_map(fn (array $property): float => $property['unit']->value, $owned));

        return $value > 0 ? $owned[$key]['unit']->value / $value : 0.0;
    }

    /**
     * Whether the plan's lender would make the loan a purchase needs: its
     * rent less costs has to be so many times its payment, if the plan says
     * so.
     *
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $purchase
     */
    private function isLendable(array $plan, array $purchase): bool
    {
        $minimum = $plan['lending']['minimum_dscr'];

        return $minimum === null || $purchase['payment'] <= 0 || $minimum <= $purchase['noi'] / $purchase['payment'];
    }

    /**
     * The loans that raise `$shortage` against what is owned, by property,
     * or null when the equity can't (or the strategy doesn't use it).
     *
     * A refinance replaces a property's loans with one at the plan's
     * mortgage rate; a second loan leaves them alone and sits behind them
     * at its own. Either way what is owed stays within the strategy's
     * loan-to-value, a rental's payments within the plan's minimum
     * coverage, and a property bought or borrowed against lately is left
     * to season. The property that can raise the most goes first, so as few
     * loans are taken as will do, and the last is only as big as it has to
     * be. Each has to raise its own costs and the reserve its payment adds.
     *
     * @param  array<string, mixed>  $plan
     * @param  list<array<string, mixed>>  $owned
     * @return array<int, array{loans: list<array<string, float>>, proceeds: float, costs: float, payment_change: float, detail: string}>|null
     */
    private function borrowing(array $plan, array $owned, float $shortage, int $index): ?array
    {
        if ($plan['equity']['source'] === 'none') {
            return null;
        }

        $lending = $plan['lending'];
        $isRefinance = $plan['equity']['source'] === 'refinance';
        $rate = $isRefinance ? $plan['property']['mortgage_rate'] : $lending['second_rate'];
        $paymentPerDollar = Amortization::payment(1, $rate, $isRefinance ? $plan['property']['term_months'] : $lending['second_term_months']);
        $costPerDollar = $lending['refinance_percent'] / 100;
        $raisedPerDollar = 1 - $costPerDollar - $plan['reserve_months'] * $paymentPerDollar;

        if ($raisedPerDollar <= 0) {
            return null;
        }

        $offers = [];

        foreach ($owned as $key => $property) {
            if ($property['financed_at'] !== null && $index - $property['financed_at'] < $lending['seasoning_months']) {
                continue;
            }

            $unit = $property['unit'];
            $payoff = $isRefinance ? $unit->debt() : 0.0;
            $freed = $isRefinance ? $unit->payments() : 0.0;
            $most = $unit->value * $plan['equity']['max_ltv'] / 100 - ($unit->debt() - $payoff);

            if ($property['is_rental'] && $lending['minimum_dscr'] > 0) {
                $most = min($most, ($property['noi'] / $lending['minimum_dscr'] - ($unit->payments() - $freed)) / $paymentPerDollar);
            }

            $raises = $most * $raisedPerDollar - $payoff + $plan['reserve_months'] * $freed;
            // It has at least to pay off what it replaces, and its own costs.
            $least = $payoff / (1 - $costPerDollar);

            if ($raises > 0 && $most > $least) {
                $offers[$key] = compact('payoff', 'freed', 'most', 'least', 'raises');
            }
        }

        uasort($offers, fn (array $a, array $b): int => $b['raises'] <=> $a['raises']);
        $loans = [];

        foreach ($offers as $key => $offer) {
            $amount = $offer['raises'] > $shortage
                ? max($offer['least'], ($shortage + $offer['payoff'] - $plan['reserve_months'] * $offer['freed']) / $raisedPerDollar)
                : $offer['most'];
            $loans[$key] = $this->loanAgainst($owned[$key]['unit'], $amount, $offer['payoff'], $rate, $amount * $paymentPerDollar, $amount * $costPerDollar);
            $shortage -= $offer['raises'];

            if ($shortage <= 0) {
                return $loans;
            }
        }

        return null;
    }

    /**
     * A property's loans once `$amount` is borrowed against it, paying off
     * `$payoff` of what it owes (all of it, or nothing). What is raised
     * goes into another rental, so its interest is deductible; what
     * replaces an old loan keeps that loan's share.
     *
     * @return array{loans: list<array<string, float>>, proceeds: float, costs: float, payment_change: float, detail: string}
     */
    private function loanAgainst(RentalUnit $unit, float $amount, float $payoff, float $rate, float $payment, float $costs): array
    {
        $deductible = $payoff > 0 ? array_sum(array_map(fn (array $loan): float => $loan['balance'] * ($loan['rental_share'] ?? 1.0), $unit->loans)) : 0.0;
        $new = ['balance' => $amount, 'rate' => $rate, 'payment' => $payment, 'rental_share' => ($deductible + $amount - $payoff) / $amount];
        $before = $unit->payments();
        $loans = $payoff > 0 ? [$new] : [...$unit->loans, $new];
        $proceeds = $amount - $payoff - $costs;

        return [
            'loans' => $loans,
            'proceeds' => $proceeds,
            'costs' => $costs,
            'payment_change' => $payoff > 0 ? $payment - $before : $payment,
            'detail' => $payoff > 0
                ? sprintf('A new $%s loan at %s%% pays off the $%s owed and $%s of costs, and leaves $%s. The payment goes from $%s to $%s a month.', number_format($amount), $rate + 0, number_format($payoff), number_format($costs), number_format($proceeds), number_format($before), number_format($payment))
                : sprintf('$%s at %s%%, leaving $%s after $%s of costs. It adds $%s a month in payments.', number_format($amount), $rate + 0, number_format($proceeds), number_format($costs), number_format($payment)),
        ];
    }

    /**
     * The rentals a strategy exchanges this December: those held long
     * enough whose year's return on equity fell under its mark, or every
     * one held at least a year when it goes by the calendar. A home isn't
     * investment property, so it is never exchanged.
     *
     * @param  array<string, mixed>  $plan
     * @param  list<array<string, mixed>>  $owned
     * @return list<int>
     */
    private function dueForExchange(array $plan, array $owned, CarbonImmutable $month): array
    {
        $rule = $plan['exchange'];

        if ($rule['trigger'] === 'none' || ($rule['trigger'] === 'year' && $month->year !== $rule['year'])) {
            return [];
        }

        $due = [];

        foreach ($owned as $key => $property) {
            $since = $property['held_since'];
            $held = $since === null ? PHP_INT_MAX : ($month->year * 12 + $month->month) - ($since->year * 12 + $since->month);

            if (! $property['is_rental'] || $held < ($rule['trigger'] === 'year' ? 12 : max(1, $rule['hold_years']) * 12)) {
                continue;
            }

            $isLow = $property['year_months'] === 12 && $property['year_equity'] > 0
                && $rule['return'] > $property['year_gain'] / $property['year_equity'] * 100;

            if ($rule['trigger'] === 'year' || $isLow) {
                $due[] = $key;
            }
        }

        return $due;
    }

    /**
     * Sells a rental and rolls the proceeds into its replacement under
     * §1031: one property as large as they buy (the plan's, scaled), or as
     * many of the plan's as they buy, paid for the way the strategy buys.
     *
     * To defer all of the tax, everything the sale leaves has to go in and
     * the replacement cost at least what was sold for (net of selling
     * costs): cash from the pot, beyond the reserve, makes up what it can
     * of a gap. Whatever is still missing — cash left over, or debt not
     * replaced — is boot, and that much of the gain is taxed now,
     * depreciation recaptured first; suspended losses come off it.
     *
     * The old basis and its depreciation schedules carry over, and only
     * what the replacement costs beyond the sale starts a new one, so the
     * deferred gain is still there to be taxed when it is finally sold.
     * More than three replacements may be worth at most twice what was
     * sold (the 200% rule).
     *
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $property
     * @param  float  $share  Its share of everything owned: the suspended losses taken as its own.
     * @param  float  $price  What the plan's property costs now.
     * @param  float  $others  What every other rental costs a month, for the reserve.
     * @return array<string, mixed> `refused`, why it can't be done; or what it comes to.
     */
    private function exchange(array $plan, array $property, float $share, float $price, CarbonImmutable $month, int $index, float $cash, float $others, float $suspended): array
    {
        $unit = $property['unit'];
        $sold = $unit->value * (1 - $plan['selling_percent'] / 100);
        $equity = $sold - $unit->debt();

        if ($equity <= 0) {
            return ['refused' => 'Selling it would not pay off what is owed on it.'];
        }

        $closing = $plan['property']['closing_percent'] / 100;
        $down = $plan['buy']['financing'] === 'cash' ? 1.0 : ($plan['buy']['down_percent'] ?? 0.0) / 100;
        $cashPerDollar = max(0.01, $down + $closing);
        $spare = fn (float $total): float => $cash - $plan['reserve_months'] * ($others + $this->purchase($plan, $total, $index + 1, $total / $price)['carrying']);

        if ($plan['exchange']['into'] === 'several') {
            $most = max(3, (int) floor(2 * $sold / $price));
            $count = min($most, (int) floor($equity / ($price * $cashPerDollar) + 1e-9));

            while ($count < $most && $count * $price < $sold && ($count + 1) * $price * $cashPerDollar - $equity <= $spare(($count + 1) * $price)) {
                $count++;
            }

            if ($count === 0) {
                return ['refused' => sprintf("The $%s the sale leaves, with the cash beyond the reserve, doesn't cover the down payment and closing costs on one of the plan's properties.", number_format($equity))];
            }

            $each = $price;
        } else {
            $count = 1;
            $each = $equity / $cashPerDollar;

            if ($each < $sold) {
                $each = ($equity + min(max(0.0, $spare($sold)), $sold * $cashPerDollar - $equity)) / $cashPerDollar;
            }
        }

        $total = $each * $count;
        $cost = $total * (1 + $closing);
        $added = max(0.0, $total * $cashPerDollar - $equity);
        // Anything the sale leaves beyond the down payments goes in too: kept back, it would be taxed.
        $borrowed = $down >= 1 ? 0.0 : max(0.0, $cost - $equity - $added);
        $purchase = $this->purchase($plan, $each, $index + 1, $each / $price, $borrowed / $count);

        if (! $this->isLendable($plan, $purchase)) {
            return ['refused' => sprintf("The replacement's rent left after costs would be %s× its payment; the plan asks for %s×.", number_format($purchase['noi'] / $purchase['payment'], 2), $plan['lending']['minimum_dscr'] + 0)];
        }

        $depreciated = $unit->depreciatedThrough($month);
        $gain = max(0.0, $sold - ($property['cost_basis'] - $depreciated));
        $boot = max(0.0, $sold - $cost);
        $taxedGain = $boot < 0.01 ? 0.0 : min($gain, $boot);
        $recapture = min($taxedGain, $depreciated);
        $freed = min($suspended, $taxedGain);
        $tax = $taxedGain > 0 ? ($plan['sale_tax'])($month->year, $recapture, $taxedGain - $recapture, $freed) : 0.0;
        $taxIfSold = ($plan['sale_tax'])($month->year, min($gain, $depreciated), max(0.0, $gain - $depreciated), $suspended * $share);
        $deferred = max(0.0, $taxIfSold - $tax);
        $excess = $cost - $sold + $taxedGain;
        $change = $equity - ($cost - $borrowed);

        $replacements = [];

        for ($made = 0; $made < $count; $made++) {
            $replacement = ($purchase['make'])()['unit'];
            $replacement->depreciation = $excess > 0
                ? [...$replacement->depreciation, 'basis' => $excess / $count * (1 - $plan['property']['land_percent'] / 100)]
                : null;
            $replacement->carriedDepreciation = array_map(fn (array $schedule): array => [...$schedule, 'basis' => $schedule['basis'] / $count], $unit->depreciationSchedules());

            $replacements[] = [
                'unit' => $replacement,
                'cost_basis' => ($property['cost_basis'] + $excess) / $count,
                'bought' => $month->format('Y-m'),
                'price' => $each,
                'cash_invested' => ((float) ($property['cash_invested'] ?? 0.0) + max(0.0, -$change)) / $count,
                'is_rental' => true,
                'held_since' => $month,
                'financed_at' => $index,
                'carrying' => $purchase['carrying'],
                'tax_deferred' => $deferred / $count,
                ...self::freshReturn(),
            ];
        }

        return [
            'replacements' => $replacements,
            'cash' => $change - $tax,
            'tax' => $tax,
            'tax_deferred' => $deferred,
            'freed_losses' => $freed,
            'detail' => implode(' ', array_filter([
                sprintf('Sells for $%s, leaving $%s after selling costs and its loans.', number_format($unit->value), number_format($equity)),
                $count === 1 ? sprintf('Buys one for $%s', number_format($each)) : sprintf('Buys %d for $%s each', $count, number_format($each)),
                sprintf('with $%s borrowed%s.', number_format($borrowed), $change < -0.5 ? sprintf(' and $%s added from cash', number_format(-$change)) : ''),
                sprintf('Defers $%s of tax.', number_format($deferred)),
                $taxedGain > 0 ? sprintf('$%s of the gain is taxed now, because the replacement costs less than what was sold: $%s.', number_format($taxedGain), number_format($tax)) : null,
            ])),
        ];
    }

    /**
     * What buying one more property at `$price` takes: the cash it needs and
     * its monthly costs and payment at the start (for the reserve). `$scale`
     * is how much bigger than the plan's property it is, in rent and costs;
     * `$borrowed`, when given, stands in for the strategy's down payment.
     * `make` builds the rental itself, earning from month `$from` of the run — only
     * once it is bought, since it is asked every month.
     *
     * @param  array<string, mixed>  $plan
     * @return array{cash: float, carrying: float, payment: float, noi: float, make: Closure(): array{cost_basis: float, unit: RentalUnit, detail: string}}
     */
    private function purchase(array $plan, float $price, int $from, float $scale = 1.0, ?float $borrowed = null): array
    {
        $property = $this->scaled($plan['property'], $scale);
        $closing = $price * $property['closing_percent'] / 100;
        $isCash = $plan['buy']['financing'] === 'cash';
        $borrowed ??= $isCash ? 0.0 : $price * (1 - ($plan['buy']['down_percent'] ?? 0.0) / 100);
        $payment = $borrowed > 0 ? Amortization::payment($borrowed, $property['mortgage_rate'], $property['term_months']) : 0.0;
        $rentFactor = fn (int $year): float => (1 + $plan['rent_growth'] / 100) ** max(0, $year - $plan['base_year']);
        $costFactor = fn (int $year): float => (1 + $plan['inflation'] / 100) ** max(0, $year - $plan['base_year']);

        $first = $plan['start']->addMonths($from)->year;
        $firstRent = $property['rent'] * $rentFactor($first);
        $operating = ($property['property_tax'] + $property['insurance']) / 12 * $costFactor($first) + $property['hoa'] * $costFactor($first)
            + $firstRent * (1 - $property['vacancy'] / 100) * $property['management_percent'] / 100 + $price * $property['maintenance_percent'] / 100 / 12;

        return [
            'cash' => $price - $borrowed + $closing,
            'carrying' => $payment + $operating,
            'payment' => $payment,
            'noi' => $firstRent * (1 - $property['vacancy'] / 100) - $operating,
            'make' => fn (): array => $this->purchased($plan, $property, $price, $from, $closing, $borrowed, $payment, $rentFactor, $costFactor),
        ];
    }

    /**
     * The plan's property at another size: the same rent and costs for each
     * dollar of price.
     *
     * @param  array<string, mixed>  $property
     * @return array<string, mixed>
     */
    private function scaled(array $property, float $scale): array
    {
        foreach (['rent', 'property_tax', 'insurance', 'hoa'] as $field) {
            $property[$field] *= $scale;
        }

        return $property;
    }

    /**
     * The rental a purchase makes, with its basis and a line saying what it
     * cost.
     *
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $property  The plan's, at this one's size.
     * @param  Closure(int): float  $rentFactor
     * @param  Closure(int): float  $costFactor
     * @return array{cost_basis: float, unit: RentalUnit, detail: string}
     */
    private function purchased(array $plan, array $property, float $price, int $from, float $closing, float $borrowed, float $payment, Closure $rentFactor, Closure $costFactor): array
    {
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
            'exchanged' => 0,
            'return_on_equity' => null,
            ...array_fill_keys([...self::FLOWS, 'deductible_interest', 'foregone'], 0.0),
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
    private function closeYear(array $year, array $owned, float $cash, float $coveredCost, float $suspended, CarbonImmutable $month, array $plan): array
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
        $netWorth = $value - $debt + $cash - $coveredCost;
        $flows = array_map(fn (float $amount): float => round($amount, 2), array_intersect_key($year, array_flip(self::FLOWS)));
        $afterTax = $year['cash_flow'] + $year['tax_effect'];

        return [
            'year' => $year['year'],
            'months' => $year['months'],
            'doors' => count($owned),
            'bought' => $year['bought'],
            'exchanged' => $year['exchanged'],
            ...$flows,
            'after_tax_cash_flow' => round($afterTax, 2),
            'marginal_rate' => round($year['marginal_rate'], 1),
            'value' => round($value, 2),
            'debt' => round($debt, 2),
            'equity' => round($value - $debt, 2),
            'cash' => round($cash, 2),
            'covered_cost' => round($coveredCost, 2),
            'return_on_equity' => $year['return_on_equity'] === null ? null : round($year['return_on_equity'], 1),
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
     * Each year with what has been put in, covered, borrowed and deferred
     * so far. What the household covered counts as put in.
     *
     * @param  list<array<string, mixed>>  $years
     * @return list<array<string, mixed>>
     */
    private function withRunningTotals(array $years): array
    {
        $totals = ['contributed_total' => 0.0, 'covered_total' => 0.0, 'borrowed_total' => 0.0, 'tax_deferred_total' => 0.0];

        return array_map(function (array $year) use (&$totals): array {
            $totals['contributed_total'] += $year['contributed'] + $year['covered'];
            $totals['covered_total'] += $year['covered'];
            $totals['borrowed_total'] += $year['borrowed'];
            $totals['tax_deferred_total'] += $year['tax_deferred'];

            return [...$year, ...array_map(fn (float $total): float => round($total, 2), $totals)];
        }, $years);
    }
}
