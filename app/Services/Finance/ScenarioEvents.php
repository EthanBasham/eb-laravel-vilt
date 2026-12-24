<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Holding;
use App\Models\Finance\Outlook;
use App\Models\Finance\Profile;
use App\Models\Finance\Scenario;

/**
 * What a plan's scenarios do to it: the projection's rows (OutlookBoard::plan())
 * with the scenarios' own added and those they stop cut short, and what they
 * leave owned and owed. Nothing is saved, and no other tool sees any of it.
 *
 * Amounts are entered in today's dollars and rise with the profile's
 * inflation, a year at a time as flows do, to the year they fall in. A loan is
 * for the price of its year, level from then on, its first payment due the
 * month after. What was bought grows at the scenario's own rate from the month
 * it was bought. Interest on it is not deducted from income.
 *
 * Pay stops, or changes, only for the years before retirement; what is a
 * share of that pay goes with it, and so does the same share of the year's
 * account contributions, the employer's included, there being no paycheck to
 * take them from.
 *
 * What happens to a property already owned is PropertyEvents'.
 *
 * A scenario whose month has gone by does nothing.
 */
class ScenarioEvents
{
    public function __construct(private PropertyEvents $properties) {}

    /**
     * @param  Collection<int, array<string, mixed>>  $rows  From OutlookBoard::plan(). Left as they are.
     * @param  Collection<int, Scenario>  $scenarios
     * @param  Profile  $profile  The one projected with, under its outlook and retirement age.
     * @param  Collection<int, Holding>  $holdings  Everything owned and owed, for what happens to a property.
     * @return array{
     *     rows: Collection<int, array<string, mixed>>,
     *     costs: array<int, float>,
     *     windfalls: array<int, array<string, float>>,
     *     contribution_shares: array<int, float>,
     *     property: array<int, float>,
     *     debts: array<int, float>,
     *     covered_by_rent: array<int, float>,
     *     properties: list<array<string, mixed>>,
     * } All but the rows by year. `costs` is what they add to the year's
     *   expenses, less what they save; `windfalls` is by tax treatment, '' for none;
     *   `covered_by_rent` is what of a change in `costs` is only rent lost with
     *   them (or come in with them, below nothing); `properties` is what was
     *   sold or rented out, for the page, in today's dollars.
     */
    public function apply(Collection $rows, Collection $scenarios, Profile $profile, Collection $holdings, ?Outlook $outlook = null): array
    {
        $years = array_column($rows->first()['series'] ?? [], 'year') ?: range(now()->year, max(now()->year, $profile->birth_year + $profile->life_expectancy));
        $zeros = array_fill_keys($years, 0.0);
        $plan = ['years' => $years, 'birth_year' => $profile->birth_year, 'retirement_year' => $profile->retirement_year, 'inflation' => 1 + $profile->inflation_rate / 100];
        $result = ['rows' => $rows->collect(), 'costs' => $zeros, 'windfalls' => [], 'contribution_shares' => [], 'property' => $zeros, 'debts' => $zeros, 'covered_by_rent' => $zeros, 'properties' => []];
        $settings = $outlook?->outlookHoldings->keyBy('holding_id') ?? collect();
        $pay = $this->payByYear($rows);

        foreach ($scenarios->reject->is_past as $scenario) {
            $this->replaceExpense($result, $scenario);
            $this->stopPay($result, $scenario, $plan);
            $this->addCosts($result, $scenario, $plan);
            $this->addPurchase($result, $scenario, $plan);
            $this->addWindfall($result, $scenario, $plan);

            if (in_array($scenario->kind, ['sell', 'rent_out'], true)) {
                $this->properties->apply($result, $scenario, $plan, $profile, $holdings, $settings);
            }
        }

        foreach ($this->payByYear($result['rows']) as $year => $left) {
            $result['contribution_shares'][$year] = $pay[$year] > 0 ? $left / $pay[$year] : 1.0;
        }

        return $result;
    }

    /**
     * The expense a scenario puts an end to, whichever term of its history a
     * year is in: a rent, once the house is bought.
     *
     * @param  array<string, mixed>  $result
     */
    private function replaceExpense(array &$result, Scenario $scenario): void
    {
        $series = $scenario->replacesFlow?->series_key;

        if ($series === null) {
            return;
        }

        $result['rows'] = $result['rows']->map(function (array $row) use (&$result, $scenario, $series): array {
            if (($row['series_key'] ?? null) !== $series) {
                return $row;
            }

            return self::scaled($row, function (int $year, float $amount) use (&$result, $scenario): float {
                $left = $amount * (1 - $scenario->monthsIn($year) / 12);
                $result['costs'][$year] += $left - $amount;

                return $left;
            });
        });
    }

    /**
     * The pay a scenario stops for a while, and what it comes back at.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $plan
     */
    private function stopPay(array &$result, Scenario $scenario, array $plan): void
    {
        $series = $scenario->lostFlow?->series_key;

        if ($scenario->kind !== 'job' || ($series === null && ! $scenario->loses_all_pay)) {
            return;
        }

        $stopped = $result['rows']->filter(fn (array $row): bool => $this->isPay($row) && ($series === null || $row['series_key'] === $series))->pluck('id')->flip();
        $after = ($scenario->pay_after_percent ?? 100) / 100;
        $interim = array_fill_keys($plan['years'], 0.0);

        $share = function (int $year) use ($scenario, $plan, $after): float {
            if ($year >= $plan['retirement_year']) {
                return 1.0;
            }

            $out = $scenario->monthsIn($year, $scenario->months);

            return 1 - ($out + ($scenario->monthsIn($year) - $out) * (1 - $after)) / 12;
        };

        $result['rows'] = $result['rows']->map(fn (array $row): array => $stopped->has($row['id']) || $stopped->has($row['percent_of_id'] ?? null)
            ? self::scaled($row, fn (int $year, float $amount): float => $amount * $share($year))
            : $row);

        foreach ($plan['years'] as $year) {
            if ($year < $plan['retirement_year']) {
                $interim[$year] = ($scenario->interim_monthly_income ?? 0.0) * $scenario->monthsIn($year, $scenario->months) * self::prices($year, $plan);
            }
        }

        $result['rows']->push(self::row($scenario, 'income', $interim, $plan, 'income_only'));
    }

    /**
     * What it costs once, and by the month.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $plan
     */
    private function addCosts(array &$result, Scenario $scenario, array $plan): void
    {
        $costs = [];
        // A landlord's are the rental's own, set against its rent (PropertyEvents).
        $monthly = $scenario->kind === 'rent_out' ? 0.0 : $scenario->monthly_cost ?? 0.0;

        foreach ($plan['years'] as $year) {
            $once = $year === $scenario->starts_on->year ? $scenario->upfront_cost ?? 0.0 : 0.0;
            $costs[$year] = ($once + $monthly * $scenario->monthsIn($year, $scenario->months)) * self::prices($year, $plan);
        }

        $this->addExpense($result, $scenario, $costs, $plan);
    }

    /**
     * What it buys: the money down, the loan's payments, and at each year's
     * end what it is worth and what is still owed.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $plan
     */
    private function addPurchase(array &$result, Scenario $scenario, array $plan): void
    {
        $bought = $scenario->starts_on->year;

        if ($scenario->price === null || ! in_array($bought, $plan['years'], true)) {
            return;
        }

        $price = $scenario->price * self::prices($bought, $plan);
        $down = $price * min(100.0, $scenario->down_percent ?? 100.0) / 100;
        $balance = $price - $down;
        $growth = 1 + ($scenario->value_growth_rate ?? 0.0) / 100;
        $value = $price * $growth ** ($scenario->monthsIn($bought) / 12);
        $monthlyRate = ($scenario->loan_rate ?? 0.0) / 1200;
        $term = max(1, $scenario->loan_months ?? 1);
        $payment = $monthlyRate > 0 ? $balance * $monthlyRate / (1 - (1 + $monthlyRate) ** -$term) : $balance / $term;
        $outlay = array_fill_keys($plan['years'], 0.0);
        $payments = $outlay;
        $outlay[$bought] = $down;

        foreach ($plan['years'] as $year) {
            if ($year < $bought) {
                continue;
            }

            if ($year > $bought) {
                $value *= $growth;
            }

            // The first payment is due the month after it is bought.
            $due = $year === $bought ? $scenario->monthsIn($year) - 1 : 12;

            for ($month = 0; $month < $due && $balance > 0.005; $month++) {
                $owed = $balance * (1 + $monthlyRate);
                $paid = min($payment, $owed);
                $payments[$year] += $paid;
                $balance = $owed - $paid;
            }

            $result['property'][$year] += $value;
            $result['debts'][$year] += $balance;
        }

        $this->addExpense($result, $scenario, $outlay, $plan);
        $this->addExpense($result, $scenario, $payments, $plan, isLoan: true);
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $plan
     */
    private function addWindfall(array &$result, Scenario $scenario, array $plan): void
    {
        $year = $scenario->starts_on->year;

        if ($scenario->windfall_amount === null || ! in_array($year, $plan['years'], true)) {
            return;
        }

        $amount = $scenario->windfall_amount * self::prices($year, $plan);
        $taxation = $scenario->windfall_taxation;
        $result['windfalls'][$year][$taxation ?? ''] = ($result['windfalls'][$year][$taxation ?? ''] ?? 0.0) + $amount;
        $result['rows']->push(self::row($scenario, 'income', [$year => $amount], $plan, $taxation));
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<int, float>  $amounts  By year.
     * @param  array<string, mixed>  $plan
     */
    private function addExpense(array &$result, Scenario $scenario, array $amounts, array $plan, bool $isLoan = false): void
    {
        foreach ($amounts as $year => $amount) {
            $result['costs'][$year] += $amount;
        }

        $result['rows']->push([...self::row($scenario, 'expense', $amounts, $plan), 'is_loan' => $isLoan]);
    }

    /**
     * A row as OutlookBoard::yearly() reads them.
     *
     * @param  array<int, float>  $amounts  By year; a year left out is nothing.
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    public static function row(Scenario $scenario, string $direction, array $amounts, array $plan, ?string $taxation = null): array
    {
        return [
            'id' => "scenario-{$scenario->id}",
            'name' => $scenario->name,
            'direction' => $direction,
            'category' => 'scenario',
            'is_rental' => false,
            'taxation' => $taxation,
            'taxable_share' => $taxation === null ? 0.0 : 1.0,
            'series' => array_map(fn (int $year): array => ['year' => $year, 'age' => $year - $plan['birth_year'], 'amount' => $amounts[$year] ?? 0.0], $plan['years']),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  callable(int, float): float  $amountIn  The year's new amount, from the year and the old.
     * @return array<string, mixed>
     */
    public static function scaled(array $row, callable $amountIn): array
    {
        return [...$row, 'series' => array_map(fn (array $point): array => [...$point, 'amount' => $amountIn($point['year'], (float) $point['amount'])], $row['series'])];
    }

    /**
     * What today's prices have become by a year.
     *
     * @param  array<string, mixed>  $plan
     */
    public static function prices(int $year, array $plan): float
    {
        return $plan['inflation'] ** max(0, $year - now()->year);
    }

    /**
     * Whether a row is pay from working that comes in regularly.
     *
     * @param  array<string, mixed>  $row
     */
    private function isPay(array $row): bool
    {
        return $row['direction'] === 'income' && ! ($row['is_one_time'] ?? false) && config("finance.flow_categories.income.{$row['category']}.earned", false);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, float>
     */
    private function payByYear(Collection $rows): array
    {
        $pay = [];

        foreach ($rows->filter($this->isPay(...)) as $row) {
            foreach ($row['series'] as $point) {
                $pay[$point['year']] = ($pay[$point['year']] ?? 0.0) + $point['amount'];
            }
        }

        return $pay;
    }
}
