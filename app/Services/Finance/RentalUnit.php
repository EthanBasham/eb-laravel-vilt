<?php

namespace App\Services\Finance;

use Carbon\CarbonImmutable;

/**
 * One rental as it is carried forward a month at a time: its value grows,
 * its loans are paid down, and it brings in its rent and costs. The one
 * place a rental's month is worked out — RentalProjection runs one of
 * these, RealEstatePortfolio runs as many as a strategy buys.
 *
 * Its rent and costs are given as series indexed by the month of the run
 * (0 = the run's first month), already worked out; a month with no entry
 * brings in and costs nothing.
 */
class RentalUnit
{
    /** The kinds of cost a month is split into. */
    public const COST_KINDS = ['taxes_insurance', 'hoa', 'management', 'maintenance', 'other_costs'];

    private float $monthlyGrowth;

    /**
     * @param  list<array{balance: float, rate: float, payment: float, rental_share?: float}>  $loans
     * @param  array<int, float>  $rent  Gross rent by month of the run.
     * @param  array<string, array<int, float>>  $costs  Costs by kind, by month of the run.
     * @param  array<string, float>  $valuePercents  Costs by kind as a share of the value a year.
     * @param  array{basis: float, from: CarbonImmutable, years: float}|null  $depreciation
     * @param  list<array{basis: float, from: CarbonImmutable, years: float}>  $carriedDepreciation  Schedules taken over from a property exchanged for this one.
     */
    public function __construct(
        public float $value,
        float $appreciation,
        public array $loans,
        private array $rent,
        private float $vacancy,
        private array $costs = [],
        private array $valuePercents = [],
        public ?array $depreciation = null,
        public array $carriedDepreciation = [],
    ) {
        $this->monthlyGrowth = (1 + $appreciation / 100) ** (1 / 12);
    }

    /** What is owed on it, in all. */
    public function debt(): float
    {
        return (float) array_sum(array_column($this->loans, 'balance'));
    }

    /** What its loans still owed on take a month. */
    public function payments(): float
    {
        return (float) array_sum(array_map(fn (array $loan): float => $loan['balance'] > 0 ? $loan['payment'] : 0.0, $this->loans));
    }

    /**
     * Every depreciation schedule it is on: its own, and any carried over
     * by a 1031 exchange.
     *
     * @return list<array{basis: float, from: CarbonImmutable, years: float}>
     */
    public function depreciationSchedules(): array
    {
        return [...array_filter([$this->depreciation]), ...$this->carriedDepreciation];
    }

    /**
     * Carries it through one month: the value grows, each loan is charged
     * its interest and paid, and the rent and costs land. Returns the
     * month's figures, before tax.
     *
     * @return array<string, mixed>
     */
    public function step(CarbonImmutable $month, int $index): array
    {
        $openingValue = $this->value;
        $openingDebt = $this->debt();
        $this->value *= $this->monthlyGrowth;

        $payment = $interest = $deductibleInterest = 0.0;

        foreach ($this->loans as $key => $loan) {
            if ($loan['balance'] <= 0) {
                continue;
            }

            $charged = $loan['balance'] * $loan['rate'] / 100 / 12;
            $paid = min($loan['payment'], $loan['balance'] + $charged);
            $this->loans[$key]['balance'] = max(0.0, $loan['balance'] + $charged - $paid);
            $payment += $paid;
            $interest += $charged;
            $deductibleInterest += $charged * ($loan['rental_share'] ?? 1.0);
        }

        $debt = $this->debt();
        $rentGross = $this->rent[$index] ?? 0.0;
        $vacancy = $rentGross * $this->vacancy / 100;
        $costs = [];

        foreach (self::COST_KINDS as $kind) {
            $costs[$kind] = ($this->costs[$kind][$index] ?? 0.0) + $openingValue * ($this->valuePercents[$kind] ?? 0.0) / 100 / 12;
        }

        $operating = array_sum($costs);
        $rent = $rentGross - $vacancy;

        return [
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
            'appreciation' => $this->value - $openingValue,
            'equity_gain' => $openingDebt - $debt + $this->value - $openingValue,
            'depreciation' => $this->depreciationIn($month),
            'value' => $this->value,
            'balance' => $debt,
            'equity' => $this->value - $debt,
            'opening_equity' => $openingValue - $openingDebt,
        ];
    }

    /**
     * What it has been depreciated by, in all, by the end of `$month`,
     * including before an exchange: that is recaptured with the rest.
     */
    public function depreciatedThrough(CarbonImmutable $month): float
    {
        $total = 0.0;

        foreach ($this->depreciationSchedules() as $schedule) {
            $total += RentalProjection::depreciatedThrough($schedule['basis'], $schedule['from'], $schedule['years'], $month);
        }

        return $total;
    }

    /**
     * Straight line over the recovery period from the month it was placed in
     * service, half a month in that first month (the mid-month convention),
     * and never more than the basis in all.
     */
    private function depreciationIn(CarbonImmutable $month): float
    {
        return $this->depreciatedThrough($month) - $this->depreciatedThrough($month->subMonth());
    }
}
