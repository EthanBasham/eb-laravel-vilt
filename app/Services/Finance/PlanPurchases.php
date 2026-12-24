<?php

namespace App\Services\Finance;

use Closure;
use Illuminate\Support\Collection;
use App\Models\Finance\Profile;
use App\Models\Finance\RealEstatePlan;
use App\Models\Finance\RealEstateStrategy;
use Carbon\CarbonImmutable;

/**
 * An Operation Plan buying rentals with its own money, by one of the real
 * estate strategies: the property, loan and market are the Real Estate
 * Strategizer's (RealEstatePlan), inflation the plan's own, and the cash
 * whatever the plan has in its taxable accounts.
 *
 * Each January before retirement it buys, as long as what the taxable
 * accounts held at the end of the year before covers the cash a purchase
 * takes and still leaves the strategizer's reserve — so many months of every
 * rental's costs and payments — and the plan's cushion. Nothing else is drawn
 * on: not retirement accounts, nor the plan's checking and cash. The savings
 * sold are taxed on their gain that year.
 *
 * A rental is then projection rows (rent, costs, loan payments), as an owned
 * one's flows are, so its rent is lived on or saved and its tax is
 * OutlookBoard::yearly()'s: depreciation, interest, the passive loss
 * allowance and losses carried on, together with the rentals already owned.
 * Nothing is saved to the fleet, and nothing bought is sold.
 *
 * A strategy's borrowing against equity and its 1031 exchanges are left out.
 */
class PlanPurchases
{
    /** The most a plan buys, so that a very cheap property comes to an end. */
    private const MOST = 50;

    public function __construct(private RealEstatePortfolio $portfolio) {}

    /**
     * Buys year by year: a purchase changes only the years from its own on,
     * so each is settled before the next is looked for.
     *
     * @param  Collection<int, array<string, mixed>>  $rows  From OutlookBoard::plan(). Left as they are.
     * @param  Profile  $profile  The one projected with, under the plan's outlook and retirement age.
     * @param  array<int, float>  $carrying  What the rentals already owned cost each year, payments included.
     * @param  float  $cushion  Savings to keep, in today's dollars.
     * @param  Closure(array<string, mixed>): array<int, float>  $savings  What the taxable accounts hold at the end of each year, in its own dollars, with the purchases given.
     * @return array{rows: Collection<int, array<string, mixed>>, bought: list<array{year: int, price: float, cash: float, borrowed: float}>, cash: array<int, float>, rent: array<int, float>, costs: array<int, float>, property: array<int, float>, debts: array<int, float>, doors: array<int, int>, refused_in: int|null, first_needs: float|null, monthly_today: float} All but the rows by year.
     */
    public function apply(Collection $rows, RealEstateStrategy $strategy, RealEstatePlan $plan, Profile $profile, array $carrying, float $cushion, Closure $savings): array
    {
        $thisYear = now()->year;
        $lastYear = max($thisYear, $profile->birth_year + $profile->life_expectancy);
        $start = CarbonImmutable::now()->startOfMonth()->addMonth();
        $terms = [
            ...RealEstatePortfolio::terms($plan, $profile->inflation_rate, $start, max(1, ($lastYear + 1 - $start->year) * 12 + 1 - $start->month)),
            'buy' => ['financing' => $strategy->financing, 'down_percent' => $strategy->down_percent],
        ];
        $zeros = array_fill_keys(range($thisYear, $lastYear), 0.0);
        $result = ['rows' => $rows->collect(), 'bought' => [], 'cash' => [], 'rent' => $zeros, 'costs' => $zeros, 'property' => $zeros, 'debts' => $zeros, 'doors' => array_map(intval(...), $zeros), 'refused_in' => null, 'first_needs' => null];
        // What one would leave each month, bought now: before tax.
        $today = $this->portfolio->quote($terms, 0);
        $result['monthly_today'] = $today['noi'] - $today['payment'];
        $most = min(self::MOST, $strategy->max_properties ?? self::MOST);
        $held = null;

        for ($year = $thisYear + 1; $year < min($profile->retirement_year, $lastYear + 1) && count($result['bought']) < $most; $year++) {
            $quote = $this->portfolio->quote($terms, ($year - $start->year) * 12 + 1 - $start->month);
            $prices = (1 + $profile->inflation_rate / 100) ** ($year - $thisYear);

            while (count($result['bought']) < $most) {
                $needed = $quote['cash'] + $cushion * $prices + $terms['reserve_months'] * (($carrying[$year] ?? 0.0) / 12 + $result['costs'][$year] / 12 + $quote['carrying']);
                $result['first_needs'] ??= $needed / $prices;
                $held ??= $savings($result);

                if (($held[$year - 1] ?? 0.0) - ($result['cash'][$year] ?? 0.0) < $needed) {
                    break;
                }

                if (! $quote['is_lendable']) {
                    $result['refused_in'] ??= $year;

                    break;
                }

                $this->buy($result, $quote, $terms, $year, $profile);
            }

            // What was bought changes the years after.
            if (isset($result['cash'][$year])) {
                $held = null;
            }
        }

        return $result;
    }

    /**
     * Adds one rental, bought at the start of a year.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $quote  From RealEstatePortfolio::quote().
     * @param  array<string, mixed>  $terms
     */
    private function buy(array &$result, array $quote, array $terms, int $year, Profile $profile): void
    {
        $number = count($result['bought']) + 1;
        $unit = ($quote['make'])()['unit'];
        $years = array_keys($result['rent']);
        $figures = array_fill_keys(['rent', 'operating', 'payment', 'deductions'], []);

        for ($index = $quote['from']; $index < $terms['months']; $index++) {
            $month = $unit->step($terms['start']->addMonths($index), $index);
            $in = $month['year'];

            foreach (['rent', 'operating', 'payment'] as $kind) {
                $figures[$kind][$in] = ($figures[$kind][$in] ?? 0.0) + $month[$kind];
            }

            $figures['deductions'][$in] = ($figures['deductions'][$in] ?? 0.0) + $month['deductible_interest'] + $month['depreciation'];

            if ($month['month'] === "{$in}-12") {
                $result['property'][$in] += $month['value'];
                $result['debts'][$in] += $month['balance'];
                $result['doors'][$in]++;
            }
        }

        foreach ($figures['rent'] as $in => $rent) {
            $result['rent'][$in] += $rent;
            $result['costs'][$in] += $figures['operating'][$in] + $figures['payment'][$in];
        }

        $row = fn (string $direction, string $category, array $amounts): array => [
            'id' => "purchase-{$number}-{$category}",
            'name' => "Rental {$number}",
            'direction' => $direction,
            'category' => $category,
            'property' => "purchase-{$number}",
            'is_rental' => false,
            'taxation' => null,
            'taxable_share' => 0.0,
            'series' => array_map(fn (int $in): array => ['year' => $in, 'age' => $in - $profile->birth_year, 'amount' => $amounts[$in] ?? 0.0], $years),
        ];

        $result['rows']->push(
            [...$row('income', 'rental', $figures['rent']), 'is_rental' => true, 'taxation' => 'income_only', 'taxable_share' => 1.0, 'property_deductions' => $figures['deductions'], 'rental_losses' => $profile->rental_losses],
            $row('expense', 'housing', $figures['operating']),
            [...$row('expense', 'debt', $figures['payment']), 'is_loan' => true],
        );
        $result['bought'][] = ['year' => $year, 'price' => $quote['price'], 'cash' => $quote['cash'], 'borrowed' => $quote['borrowed']];
        $result['cash'][$year] = ($result['cash'][$year] ?? 0.0) + $quote['cash'];
    }
}
