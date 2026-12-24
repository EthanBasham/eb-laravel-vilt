<?php

namespace App\Services\Finance;

use App\Models\Finance\MonteCarloRun;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The random markets the Monte Carlo runs share, and how their outcomes are
 * summed up: the Roth report's strategies (ConversionMonteCarlo) and whole
 * Operation Plans (PlanMarkets).
 *
 * Yearly returns and inflation are drawn from a normal distribution around
 * the averages, by the user's own volatility settings and seed.
 */
class RandomMarkets
{
    /** Nor does deflation run deeper than this. */
    private const WORST_INFLATION = -5.0;

    /** The outcomes reported for each figure: a bad, a typical and a good one. */
    private const PERCENTILES = ['p10' => 10, 'p50' => 50, 'p90' => 90];

    /**
     * One draw as a market RetirementEngine::run() can take.
     *
     * @param  array{0: list<float>, 1: list<float>}  $draw  From draws().
     * @param  float  $inflation  The average inflation rate (percent).
     * @return array{shocks: list<float>, inflation: list<float>}
     */
    public static function path(array $draw, MonteCarloRun $settings, float $inflation): array
    {
        [$returnScores, $inflationScores] = $draw;

        return [
            // Points either side of each bucket's average return.
            'shocks' => array_map(fn (float $score): float => $settings->return_volatility * $score, $returnScores),
            'inflation' => array_map(fn (float $score): float => max(self::WORST_INFLATION, $inflation + $settings->inflation_volatility * $score), $inflationScores),
        ];
    }

    /**
     * @param  list<float>  $values
     * @return array{p10: float, p50: float, p90: float}
     */
    public static function percentiles(array $values): array
    {
        return array_map(fn (int $percentile): float => round(self::percentile($values, $percentile)), self::PERCENTILES);
    }

    /**
     * The value a percentage of the way along sorted values, interpolating
     * between the two either side.
     *
     * @param  list<float|int>  $sorted
     */
    public static function percentile(array $sorted, float $percentile): float
    {
        sort($sorted);
        $position = (count($sorted) - 1) * $percentile / 100;
        $below = (int) floor($position);
        $above = (int) ceil($position);

        return $sorted[$below] + ($sorted[$above] - $sorted[$below]) * ($position - $below);
    }

    /**
     * The random draws every strategy shares: for each run, a standard score
     * for each year's return and another for each year's inflation.
     *
     * Box–Muller turns two uniform draws into two independent normal ones.
     *
     * @return list<array{0: list<float>, 1: list<float>}>
     */
    public static function draws(int $runs, int $steps, int $seed): array
    {
        $random = new Randomizer(new Mt19937($seed));
        $normal = function () use ($random): float {
            $first = 1.0 - $random->nextFloat();

            return sqrt(-2 * log($first)) * cos(2 * M_PI * $random->nextFloat());
        };

        $draws = [];

        for ($run = 0; $run < $runs; $run++) {
            $returns = [];
            $inflation = [];

            for ($step = 0; $step < $steps; $step++) {
                $returns[] = $normal();
                $inflation[] = $normal();
            }

            $draws[] = [$returns, $inflation];
        }

        return $draws;
    }
}
