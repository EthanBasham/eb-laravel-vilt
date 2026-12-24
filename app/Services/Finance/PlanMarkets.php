<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\Cache;
use App\Models\Finance\MonteCarloRun;
use Closure;

/**
 * An Operation Plan put through many random markets rather than one steady
 * one: how often its money lasts, and the spread of what it leaves.
 *
 * Every plan runs through the same markets, so a difference between two is the
 * plans' and not the luck's. The swings and the seed are the ones set on the
 * retirement tab; how many markets is fixed (config
 * `finance.operation_plans.markets`), so that the page can wait for them.
 *
 * Only the accounts, prices and what follows prices move with a market.
 * Rent, pay and property stay as projected, and a plan that buys rentals
 * buys the same ones in each, with retirement money if its savings fell short.
 *
 * Results are cached by all that went into them, so editing one plan works out
 * that one again and no other, and nothing kept can be out of date.
 */
class PlanMarkets
{
    /** How far below its average every account returns in the crash tried: about a third lost. */
    private const CRASH = -40.0;

    /** Raised whenever the engine or what is reported here changes, so that nothing worked out before is shown. */
    private const RESULTS_VERSION = 2;

    /**
     * How often it lasts, as a percentage of the markets, and the age it runs
     * out at in the typical market it does not.
     *
     * @param  array{market: Closure(array{shocks: array<int, float>, inflation: array<int, float>}): array<string, mixed>, inputs: string}  $run  The plan run through a market, in today's dollars, and a fingerprint of the plan.
     * @param  array<string, mixed>  $world
     * @return array{success_rate: float, typical_short_age: int|null}
     */
    public function odds(array $run, array $world, MonteCarloRun $settings, float $inflation): array
    {
        return $this->kept('odds', $run['inputs'], $settings, fn (): array => $this->oddsOf(
            array_map(fn (array $path): ?int => $run['market']($path)['summary']['short_at_age'], $this->paths($world, $settings, $inflation))
        ));
    }

    /**
     * @param  Closure(): array<string, mixed>  $work
     * @return array<string, mixed>
     */
    private function kept(string $what, string $inputs, MonteCarloRun $settings, Closure $work): array
    {
        $key = hash('sha256', serialize([$inputs, $settings->only(['return_volatility', 'inflation_volatility', 'seed']), config('finance'), self::RESULTS_VERSION]));

        return Cache::remember("finance.plan-markets.{$what}.{$key}", now()->addDay(), $work);
    }

    /**
     * The odds with what is left: at the end, year by year, and to spend in
     * the leanest retired year; and what a crash as work ends would do.
     *
     * @param  array{market: Closure(array{shocks: array<int, float>, inflation: array<int, float>}): array<string, mixed>, inputs: string}  $run  As odds() takes it.
     * @param  array<string, mixed>  $world
     * @param  list<float>  $besideLiving  What each year spends that is not for living on, in today's dollars.
     * @return array<string, mixed>
     */
    public function spread(array $run, array $world, MonteCarloRun $settings, float $inflation, array $besideLiving): array
    {
        return $this->kept('spread', $run['inputs'], $settings, fn (): array => $this->spreadOf($run['market'], $world, $this->paths($world, $settings, $inflation), $besideLiving));
    }

    /**
     * @param  Closure(array{shocks: array<int, float>, inflation: array<int, float>}): array<string, mixed>  $market
     * @param  array<string, mixed>  $world
     * @param  list<array{shocks: list<float>, inflation: list<float>}>  $paths
     * @param  list<float>  $besideLiving
     * @return array<string, mixed>
     */
    private function spreadOf(Closure $market, array $world, array $paths, array $besideLiving): array
    {
        $ages = $world['ages'];
        $outcomes = array_map(function (array $path) use ($market, $besideLiving): array {
            ['rows' => $rows, 'summary' => $summary] = $market($path);
            $spent = [];

            foreach ($rows as $step => $row) {
                if ($row['is_retired']) {
                    $spent[] = max(0.0, $row['spendable'] - $besideLiving[$step]);
                }
            }

            return [
                'short_at_age' => $summary['short_at_age'],
                'money' => array_map(self::moneyIn(...), $rows),
                'leanest' => $spent === [] ? null : min($spent),
            ];
        }, $paths);
        $money = array_column($outcomes, 'money');

        return [
            'markets' => count($outcomes),
            ...$this->oddsOf(array_column($outcomes, 'short_at_age')),
            'ending' => RandomMarkets::percentiles(array_map(fn (array $years): float => $years[array_key_last($years)], $money)),
            'leanest' => $outcomes[0]['leanest'] === null ? null : RandomMarkets::percentiles(array_column($outcomes, 'leanest')),
            'balances' => array_map(fn (int $age, int $step): array => ['age' => $age, ...RandomMarkets::percentiles(array_column($money, $step))], range($ages['now'], $ages['last']), array_keys($money[0])),
            'crash' => $this->crash($market, $ages),
        ];
    }

    /**
     * Every account losing about a third in the year work ends, or next year
     * for someone retired already, and its ordinary return in every other.
     *
     * @param  array<string, mixed>  $ages
     * @return array{age: int, short_at_age: int|null, ending: float}|null
     */
    private function crash(Closure $market, array $ages): ?array
    {
        $age = max($ages['retirement'], $ages['now'] + 1);

        if ($age > $ages['last']) {
            return null;
        }

        ['rows' => $rows, 'summary' => $summary] = $market(['shocks' => [$age - $ages['now'] => self::CRASH], 'inflation' => []]);

        return ['age' => $age, 'short_at_age' => $summary['short_at_age'], 'ending' => self::moneyIn($rows[array_key_last($rows)])];
    }

    /** @param  array<string, mixed>  $row  The engine's. */
    private static function moneyIn(array $row): float
    {
        return $row['total_balance'] + $row['reserve'];
    }

    /**
     * @param  list<int|null>  $shortAges  A market each; null where it lasts.
     * @return array{success_rate: float, typical_short_age: int|null}
     */
    private function oddsOf(array $shortAges): array
    {
        $short = array_values(array_filter($shortAges));

        return [
            'success_rate' => round(100 * (count($shortAges) - count($short)) / count($shortAges)),
            'typical_short_age' => $short === [] ? null : (int) round(RandomMarkets::percentile($short, 50)),
        ];
    }

    /**
     * @param  array<string, mixed>  $world
     * @return list<array{shocks: list<float>, inflation: list<float>}>
     */
    private function paths(array $world, MonteCarloRun $settings, float $inflation): array
    {
        $draws = RandomMarkets::draws((int) config('finance.operation_plans.markets'), $world['ages']['last'] - $world['ages']['now'] + 1, $settings->seed);

        return array_map(fn (array $draw): array => RandomMarkets::path($draw, $settings, $inflation), $draws);
    }
}
