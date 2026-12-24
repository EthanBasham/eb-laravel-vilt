<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\Holding;
use App\Models\Finance\OutlookHolding;
use App\Models\Finance\Profile;
use App\Models\Finance\Scenario;

/**
 * The scenarios that happen to a property already owned: selling it, and
 * renting out a home. Part of ScenarioEvents, whose result they change.
 *
 * Both take effect on the first of their month. A sale is at what the plan
 * has the property worth by then (yearEnds()), less selling costs and
 * whatever is still owed on it; what is left goes in with the year's income.
 * Its rent, costs and loan payments stop. The gain is taxed over what was
 * paid less the depreciation taken: that much of it as recapture, the rest as
 * a long-term gain, less the home sale exclusion if it was lived in. A loss
 * on the sale takes nothing off the tax.
 *
 * A home rented out keeps the costs and loan it has, which become the
 * rental's: with its interest and depreciation they are set against the rent
 * by OutlookBoard::yearly(), as an owned rental's are.
 */
class PropertyEvents
{
    /**
     * @param  array<string, mixed>  $result  ScenarioEvents::apply()'s, so far.
     * @param  array<string, mixed>  $plan
     * @param  Collection<int, Holding>  $holdings  Everything owned and owed.
     * @param  Collection<int, OutlookHolding>  $settings  The outlook's, by holding.
     */
    public function apply(array &$result, Scenario $scenario, array $plan, Profile $profile, Collection $holdings, Collection $settings): void
    {
        $asset = $holdings->firstWhere('id', $scenario->holding_id);

        // Deleted since, sold by an earlier scenario, or after the plan ends.
        if ($asset === null || isset($result['sold'][$asset->id]) || ! in_array($scenario->starts_on->year, $plan['years'], true)) {
            return;
        }

        $loans = $holdings->filter(fn (Holding $holding): bool => ! $holding->is_asset && $holding->property_key === $asset->property_key)->values();

        match ($scenario->kind) {
            'sell' => $this->sell($result, $scenario, $plan, $profile, $asset, $loans, $settings),
            'rent_out' => $this->rentOut($result, $scenario, $plan, $profile, $asset, $loans, $settings),
        };
    }

    /**
     * What these holdings come to between them at the end of each year, in
     * that year's dollars.
     *
     * @param  Collection<int, Holding>  $holdings
     * @param  list<int>  $years
     * @param  Collection<int, OutlookHolding>  $settings  The outlook's, by holding.
     * @return array<int, float>
     */
    public function yearEnds(Collection $holdings, array $years, Collection $settings): array
    {
        $totals = array_fill_keys($years, 0.0);

        foreach ($holdings as $holding) {
            $setting = $this->settingOf($holding, $settings);
            $value = $holding->value;
            $isHeld = $holding->type === 'credit_card' && ($setting['monthly_contribution'] ?? $holding->contribution) <= 0;
            $owed = $holding->is_asset || $isHeld ? [] : $holding->balancesByYear(max($years), $setting);
            $growth = $isHeld ? 1.0 : 1 + ($setting['annual_rate'] ?? $holding->expected_rate) / 100;

            foreach ($years as $year) {
                $value = $owed[$year] ?? (float) ($setting['overrides'][$year] ?? $value * $growth);
                $totals[$year] += $value;
            }
        }

        return $totals;
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $plan
     * @param  Collection<int, Holding>  $loans
     * @param  Collection<int, OutlookHolding>  $settings
     */
    private function sell(array &$result, Scenario $scenario, array $plan, Profile $profile, Holding $asset, Collection $loans, Collection $settings): void
    {
        $sold = $scenario->starts_on;
        $price = $this->valueAt($asset, $sold, $settings);
        $sellingCosts = $price * ($scenario->selling_percent ?? 0.0) / 100;
        $owed = (float) $loans->sum(fn (Holding $loan): float => $loan->balanceBefore($sold, $this->settingOf($loan, $settings)));
        $left = $price - $sellingCosts - $owed;
        $isRental = $result['rows']->contains(fn (array $row): bool => $row['is_rental'] && ($row['property'] ?? null) === $asset->property_key);

        $depreciated = $isRental ? $this->depreciatedBefore($sold, $asset, $result['rented_out'][$asset->id] ?? null) : 0.0;
        $gain = max(0.0, $price - $sellingCosts - ($this->costOf($scenario, $asset) - $depreciated));
        // The exclusion does not cover depreciation.
        $recapture = min($gain, $depreciated);
        $exclusions = config('finance.real_estate.home_sale_exclusion');
        $excluded = $scenario->is_own_home ? $exclusions[$profile->filing_status] ?? $exclusions['single'] : 0;
        $taxedGain = max(0.0, $gain - $recapture - $excluded);

        $this->endFlows($result, $scenario, $asset, $loans);

        foreach ($this->yearEnds(collect([$asset]), $plan['years'], $settings) as $year => $value) {
            $result['property'][$year] -= $year >= $sold->year ? $value : 0.0;
        }

        foreach ($this->yearEnds($loans, $plan['years'], $settings) as $year => $balance) {
            $result['debts'][$year] -= $year >= $sold->year ? $balance : 0.0;
        }

        // Owing more than it fetches is a cost, to be found.
        $row = ScenarioEvents::row($scenario, $left < 0 ? 'expense' : 'income', [$sold->year => abs($left)], $plan);
        $result['rows']->push([...$row, 'sale' => ['year' => $sold->year, 'recapture' => $recapture, 'gain' => $taxedGain, 'is_rental' => $isRental]]);

        if ($left < 0) {
            $result['costs'][$sold->year] -= $left;
        } else {
            $result['windfalls'][$sold->year][''] = ($result['windfalls'][$sold->year][''] ?? 0.0) + $left;
        }

        $result['sold'][$asset->id] = true;
        $prices = ScenarioEvents::prices($sold->year, $plan);
        $result['properties'][] = [
            'kind' => 'sell', 'name' => $asset->name, 'year' => $sold->year,
            'price' => $price / $prices, 'selling_costs' => $sellingCosts / $prices, 'owed' => $owed / $prices, 'left' => $left / $prices, 'taxed' => ($recapture + $taxedGain) / $prices,
        ];
    }

    /**
     * Its rent and costs, and the payments on its loans, from the month it is
     * sold. What the rent no longer covers is told apart from what is saved.
     *
     * @param  array<string, mixed>  $result
     * @param  Collection<int, Holding>  $loans
     */
    private function endFlows(array &$result, Scenario $scenario, Holding $asset, Collection $loans): void
    {
        $own = $result['rows']->filter(fn (array $row): bool => ($row['property'] ?? null) === $asset->property_key
            || (($row['is_loan'] ?? false) && $loans->contains('id', $row['holding_id'] ?? null)))->pluck('id')->flip();
        $change = ['income' => [], 'expense' => []];

        $result['rows'] = $result['rows']->map(function (array $row) use ($own, $scenario, &$change): array {
            // A manager's share of the rent goes with it, wherever it is listed.
            if (! $own->has($row['id']) && ! $own->has($row['percent_of_id'] ?? null)) {
                return $row;
            }

            $kept = fn (int $year): float => 1 - $scenario->monthsIn($year) / 12;

            if (isset($row['property_deductions'])) {
                foreach ($row['property_deductions'] as $year => $amount) {
                    $row['property_deductions'][$year] = $amount * $kept($year);
                }
            }

            return ScenarioEvents::scaled($row, function (int $year, float $amount) use ($row, $kept, &$change): float {
                $change[$row['direction']][$year] = ($change[$row['direction']][$year] ?? 0.0) + $amount * (1 - $kept($year));

                return $amount * $kept($year);
            });
        });

        foreach ($change['expense'] as $year => $saved) {
            $result['costs'][$year] -= $saved;
            $result['covered_by_rent'][$year] += min($saved, $change['income'][$year] ?? 0.0);
        }
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $plan
     * @param  Collection<int, Holding>  $loans
     * @param  Collection<int, OutlookHolding>  $settings
     */
    private function rentOut(array &$result, Scenario $scenario, array $plan, Profile $profile, Holding $asset, Collection $loans, Collection $settings): void
    {
        $key = $asset->property_key;

        $from = $scenario->starts_on;
        $lastYear = max($plan['years']);
        // Its first whole year, or the only part of one.
        $firstYear = min($lastYear, $from->month === 1 ? $from->year : $from->year + 1);
        $isRentOfIt = fn (array $row): bool => $row['is_rental'] && ($row['property'] ?? null) === $key;

        // Rented by then already, by the fleet or an earlier scenario. A rent
        // that has ended by then is no bar.
        if ($result['rows']->contains(fn (array $row): bool => $isRentOfIt($row) && collect($row['series'])->contains(fn (array $point): bool => $point['year'] >= $firstYear && $point['amount'] > 0))) {
            return;
        }

        $land = ($asset->flotilla?->land_percent ?? (float) config('finance.real_estate.land_percent')) / 100;
        // A home turned rental is depreciated on what it cost, or on what it
        // was worth when it was, if that was less.
        // What a time rented before took off it is not taken again.
        $taken = $result['rows']->contains($isRentOfIt) ? $this->depreciatedBefore($from, $asset, null) : 0.0;
        $schedule = ['basis' => max(0.0, min($this->costOf($scenario, $asset), $this->valueAt($asset, $from, $settings)) * (1 - $land) - $taken), 'from' => $from, 'taken' => $taken];

        // Nor is its interest: the rent that ended carries both to the end of the plan.
        $result['rows'] = $result['rows']->map(function (array $row) use ($isRentOfIt, $scenario): array {
            if ($isRentOfIt($row)) {
                foreach ($row['property_deductions'] ?? [] as $year => $amount) {
                    $row['property_deductions'][$year] = $amount * (1 - $scenario->monthsIn($year) / 12);
                }
            }

            return $row;
        });

        $kept = $result['rows']->filter(fn (array $row): bool => $row['direction'] === 'expense' && ($row['property'] ?? null) === $key);
        $rent = $costs = $deductions = [];

        foreach ($plan['years'] as $year) {
            $months = $scenario->monthsIn($year);
            $prices = ScenarioEvents::prices($year, $plan);
            $rent[$year] = ($scenario->monthly_rent ?? 0.0) * (1 - ($scenario->vacancy_percent ?? 0.0) / 100) * $months * $prices;
            $costs[$year] = ($scenario->monthly_cost ?? 0.0) * $months * $prices;
            $deductions[$year] = $this->depreciatedIn($year, $schedule);
        }

        foreach ($loans as $loan) {
            foreach ($loan->rentalLoanDeductionsByYear($lastYear) as $year => $interest) {
                $deductions[$year] = ($deductions[$year] ?? 0.0) + $interest * $scenario->monthsIn($year) / 12;
            }
        }

        // yearly() sets the whole year's costs against the rent: those of the
        // months it was lived in are taken back.
        foreach ($kept->filter(fn (array $row): bool => TaxCalculator::isRentalExpense($row['category'])) as $row) {
            foreach ($row['series'] as $point) {
                if ($point['year'] === $from->year) {
                    $deductions[$from->year] -= $point['amount'] * (1 - $scenario->monthsIn($from->year) / 12);
                }
            }
        }

        $property = ['property' => $key, 'category' => 'rental'];
        $result['rows']->push(
            [...ScenarioEvents::row($scenario, 'income', $rent, $plan, 'income_only'), ...$property, 'is_rental' => true, 'property_deductions' => $deductions, 'rental_losses' => $profile->rental_losses],
            [...ScenarioEvents::row($scenario, 'expense', $costs, $plan), 'property' => $key, 'category' => 'management'],
        );

        foreach ($costs as $year => $cost) {
            $result['costs'][$year] += $cost;
            $result['covered_by_rent'][$year] -= min($cost, $rent[$year]);
        }

        $result['rented_out'][$asset->id] = $schedule;

        $year = $firstYear;
        $paid = $costs[$year] + $result['rows']
            ->filter(fn (array $row): bool => ($row['is_loan'] ?? false) && $loans->contains('id', $row['holding_id'] ?? null))
            ->concat($kept)
            ->sum(fn (array $row): float => (float) (array_column($row['series'], 'amount', 'year')[$year] ?? 0.0));
        $prices = ScenarioEvents::prices($year, $plan);
        $result['properties'][] = [
            'kind' => 'rent_out', 'name' => $asset->name, 'year' => $from->year,
            'rent' => $rent[$year] / 12 / $prices, 'costs' => $paid / 12 / $prices, 'left' => ($rent[$year] - $paid) / 12 / $prices,
        ];
    }

    /**
     * What it cost, for tax: as the scenario says, else as its flotilla
     * records. With neither (the form asks for one, but a record can be
     * cleared), what it is worth today.
     */
    private function costOf(Scenario $scenario, Holding $asset): float
    {
        return $scenario->cost_basis ?? $asset->flotilla?->cost_basis ?? $asset->value;
    }

    /**
     * What it is worth on the first of a month: what it was at the end of the
     * year before, or today, grown by the months since.
     *
     * @param  Collection<int, OutlookHolding>  $settings
     */
    private function valueAt(Holding $asset, Carbon $month, Collection $settings): float
    {
        $rate = $this->settingOf($asset, $settings)['annual_rate'] ?? $asset->expected_rate;
        $isThisYear = $month->year === now()->year;
        $value = $isThisYear ? $asset->value : $this->yearEnds(collect([$asset]), range(now()->year, $month->year - 1), $settings)[$month->year - 1];

        return $value * (1 + $rate / 100) ** (($month->month - ($isThisYear ? now()->month : 1)) / 12);
    }

    /**
     * What has been taken off a rental's rent for depreciation by the time it
     * is sold.
     *
     * @param  array{basis: float, from: Carbon, taken: float}|null  $schedule  A home's, if a scenario rented it out; `taken` is from a time before that.
     */
    private function depreciatedBefore(Carbon $sold, Holding $asset, ?array $schedule): float
    {
        $basis = $schedule['basis'] ?? $asset->flotilla?->depreciable_basis;
        $from = $schedule['from'] ?? $asset->flotilla?->in_service_on;

        return $basis === null || $from === null
            ? 0.0
            : ($schedule['taken'] ?? 0.0) + RentalProjection::depreciatedThrough($basis, $from, (float) config('finance.real_estate.depreciation_years'), $sold->copy()->subMonth());
    }

    /**
     * @param  array{basis: float, from: Carbon}  $schedule
     */
    private function depreciatedIn(int $year, array $schedule): float
    {
        $through = fn (int $ending): float => RentalProjection::depreciatedThrough($schedule['basis'], $schedule['from'], (float) config('finance.real_estate.depreciation_years'), Carbon::create($ending, 12, 1));

        return $through($year) - $through($year - 1);
    }

    /**
     * @param  Collection<int, OutlookHolding>  $settings
     * @return array{annual_rate?: float|null, monthly_contribution?: float|null, overrides?: array<int|string, float|int>|null}
     */
    private function settingOf(Holding $holding, Collection $settings): array
    {
        return $settings->get($holding->id)?->only(['annual_rate', 'monthly_contribution', 'overrides']) ?? [];
    }
}
