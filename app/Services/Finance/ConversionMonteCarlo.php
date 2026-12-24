<?php

namespace App\Services\Finance;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use App\Jobs\Finance\RunConversionMonteCarlo;
use App\Models\Finance\ConversionReportEntry;
use App\Models\Finance\MonteCarloRun;
use App\Models\User;

/**
 * The Roth report's columns — each a conversion strategy on an outlook —
 * run through many random markets instead of one steady one: how often each
 * lasts, and the spread of what it leaves.
 *
 * Each market is a path of yearly returns and yearly inflation. A column's
 * growth and inflation rates (RetirementEngine::growthRate()/inflationRate():
 * its outlook's, or the holdings' and the profile's) are the averages; the
 * user's two volatility settings are the standard deviations either side,
 * drawn from a normal distribution — the plain "average plus volatility"
 * model, which ignores fat tails and the way bad years cluster.
 *
 * Every strategy runs through the *same* markets: the random draws are made
 * once, as standard scores, and each column scales them by its own rates.
 * So a difference between two strategies is the strategy, not the luck of
 * the draw — which is what makes "beats no conversion in 68% of markets"
 * mean something. The draws are seeded, so the same settings give the same
 * answer every time the page is opened.
 *
 * A run small enough for a page load (config `finance.monte_carlo.page_limit`
 * simulations) is worked out when the page asks; a bigger one goes to a
 * queued job, and its results are kept with a hash of what they were run on.
 */
class ConversionMonteCarlo
{
    /** The figures of a run's summary that describe() reports on. */
    private const REPORTED = ['short_at_age', 'inheritable', 'inheritable_stepped_up', 'leftover_tax', 'heir_tax', 'lifetime_tax', 'irmaa', 'converted'];

    /**
     * Raised whenever describe() returns something new, so background
     * results kept from before read as out of date rather than as missing
     * figures. 2: the stepped-up figures (2026-12-10).
     */
    private const RESULTS_VERSION = 2;

    public function __construct(
        private ConversionBoard $board,
        private RetirementEngine $engine,
    ) {}

    /**
     * What the page shows: the settings, whether the runs happen now or in
     * the background, and the results — live, stored, or none yet.
     *
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        $settings = MonteCarloRun::for($user);
        $context = $this->board->context($user);
        $simulations = $settings->runs * $context['entries']->count();
        $limit = (int) config('finance.monte_carlo.page_limit');

        $state = [
            'settings' => $settings->only(['runs', 'return_volatility', 'inflation_volatility', 'seed']),
            'simulations' => $simulations,
            'page_limit' => $limit,
            'in_background' => $simulations > $limit,
        ];

        if ($simulations === 0) {
            return [...$state, 'status' => 'off', 'is_current' => false, 'results' => null];
        }

        if ($simulations <= $limit) {
            return [...$state, 'status' => 'live', 'is_current' => true, 'results' => $this->run($context, $settings)];
        }

        // Stored results are shown even when they no longer match, so the
        // page has something while a new run is under way; `is_current`
        // says whether they still describe the strategies.
        return [
            ...$state,
            'status' => $settings->status,
            'is_current' => $settings->results !== null && $settings->inputs_hash === $this->hash($context, $settings),
            'results' => $settings->results,
            'ran_at' => $settings->ran_at?->toIso8601String(),
            'error' => $settings->error,
        ];
    }

    /**
     * Whether these settings are too big for a page load, and so need a
     * background run to have any results at all.
     */
    public function needsBackground(User $user, MonteCarloRun $settings): bool
    {
        return $settings->runs * ConversionReportEntry::query()->onlyOwnedBy($user)->count() > (int) config('finance.monte_carlo.page_limit');
    }

    /**
     * Hands a run to the queue. A run already waiting is not doubled up:
     * the job is unique per user, and works from the settings and strategies
     * as they are when it starts.
     */
    public function queue(MonteCarloRun $settings): void
    {
        $settings->fill(['status' => 'queued', 'error' => null])->save();

        RunConversionMonteCarlo::dispatch($settings->user_id);
    }

    /**
     * Hands a run to the queue only when the settings are too big for a page
     * load; a smaller one is worked out by the page itself. Says which.
     */
    public function queueIfNeeded(User $user, MonteCarloRun $settings): bool
    {
        if (! $this->needsBackground($user, $settings)) {
            return false;
        }

        $this->queue($settings);

        return true;
    }

    /**
     * The queued job's work: run everything and keep the results, stamped
     * with what they were run on.
     */
    public function runInBackground(User $user): void
    {
        $settings = MonteCarloRun::for($user);
        $settings->fill(['status' => 'running'])->save();

        $context = $this->board->context($user);

        $settings->fill([
            'status' => 'done',
            'results' => $this->run($context, $settings),
            'inputs_hash' => $this->hash($context, $settings),
            'ran_at' => now(),
            'error' => null,
        ])->save();
    }

    /**
     * Every column of the report through the same markets, keyed by entry id.
     *
     * "Beats no conversion" is measured against the first column on the same
     * outlook whose strategy does not convert, if there is one: against
     * another outlook's it would measure the outlook, not the strategy.
     *
     * @param  array{world: array<string, mixed>, worlds: array<int, array<string, mixed>>, entries: Collection<int, ConversionReportEntry>, years: array<int, array<int, array<string, mixed>>>}  $context
     * @return array{runs: int, strategies: array<int, array<string, mixed>>}
     */
    public function run(array $context, MonteCarloRun $settings): array
    {
        ['world' => $world, 'entries' => $entries, 'years' => $years] = $context;

        $worlds = $context['worlds'];
        $steps = $world['ages']['last'] - $world['ages']['now'] + 1;
        $draws = RandomMarkets::draws($settings->runs, $steps, $settings->seed);

        $outcomes = [];

        foreach ($entries as $entry) {
            $inflation = $this->engine->inflationRate($worlds[$entry->id]);

            foreach ($draws as $run => $draw) {
                $path = RandomMarkets::path($draw, $settings, $inflation);

                // In today's dollars: each market has its own inflation, so
                // only one year's prices let them be ranked against each other.
                ['rows' => $rows, 'summary' => $summary] = $this->board->simulate($entry->strategy, $worlds[$entry->id], $years[$entry->id], $path, inTodaysDollars: true, outlook: $entry->outlook);

                // Only the figures describe() reads: a full summary for every
                // run of every column is hundreds of megabytes at the most
                // the settings allow.
                $outcomes[$entry->id][$run] = [
                    'summary' => Arr::only($summary, self::REPORTED),
                    'balances' => array_column($rows, 'total_balance'),
                ];
            }
        }

        $ages = range($world['ages']['now'], $world['ages']['last']);

        return [
            'runs' => $settings->runs,
            'strategies' => $entries->mapWithKeys(function (ConversionReportEntry $entry) use ($entries, $outcomes, $ages): array {
                $baseline = $entries->first(fn (ConversionReportEntry $other): bool => $other->strategy->kind === 'none' && $other->outlook_id === $entry->outlook_id);

                return [$entry->id => $this->describe($outcomes[$entry->id], $baseline === null || $baseline->is($entry) ? null : $outcomes[$baseline->id], $ages)];
            })->all(),
        ];
    }

    /**
     * One strategy's runs, reduced to what the page shows.
     *
     * @param  list<array{summary: array<string, mixed>, balances: list<float>}>  $runs
     * @param  list<array{summary: array<string, mixed>, balances: list<float>}>|null  $baseline  The runs of not converting on the same outlook, market for market.
     * @param  list<int>  $ages
     * @return array<string, mixed>
     */
    private function describe(array $runs, ?array $baseline, array $ages): array
    {
        $figure = fn (string $key): array => RandomMarkets::percentiles(array_map(fn (array $run): float => (float) $run['summary'][$key], $runs));
        $lasts = count(array_filter($runs, fn (array $run): bool => $run['summary']['short_at_age'] === null));

        // Measured on what can be inherited, the report's own bottom line,
        // both ways the report gives it: with the savings' gains taxed as the
        // owner draws on them (`inheritable`), and held until death, their
        // basis stepped up (`inheritable_stepped_up`).
        $drawn = $this->againstBaseline($runs, $baseline, 'inheritable');
        $held = $this->againstBaseline($runs, $baseline, 'inheritable_stepped_up');

        $shortAges = array_filter(array_map(fn (array $run): ?int => $run['summary']['short_at_age'], $runs));

        return [
            'success_rate' => round($lasts / count($runs) * 100, 1),
            // The age the money runs out at in the typical market that runs
            // short, when any do.
            'typical_short_age' => $shortAges === [] ? null : (int) round(RandomMarkets::percentile(array_values($shortAges), 50)),
            'beats_baseline' => $drawn['beats'],
            // Null for not converting itself, and for a column whose
            // outlook has no no-conversion column to set it against.
            'versus_baseline' => $drawn['versus'],
            'beats_baseline_stepped_up' => $held['beats'],
            'versus_baseline_stepped_up' => $held['versus'],
            'inheritable' => $figure('inheritable'),
            'inheritable_stepped_up' => $figure('inheritable_stepped_up'),
            'leftover_tax' => $figure('leftover_tax'),
            // What is left to pay with the savings held until death: the
            // heirs' tax on traditional money alone.
            'heir_tax' => $figure('heir_tax'),
            'lifetime_tax' => $figure('lifetime_tax'),
            'irmaa' => $figure('irmaa'),
            'converted' => $figure('converted'),
            // Everything left in the three buckets each year: the fan chart.
            'balances' => array_map(fn (int $age, int $step): array => [
                'age' => $age,
                ...RandomMarkets::percentiles(array_column(array_column($runs, 'balances'), $step)),
            ], $ages, array_keys($ages)),
        ];
    }

    /**
     * How a strategy's runs compare with not converting's on one figure:
     * how often it finishes ahead, and by how much, market for market.
     * Nothing to compare when there is no baseline.
     *
     * @param  list<array{summary: array<string, mixed>, balances: list<float>}>  $runs
     * @param  list<array{summary: array<string, mixed>, balances: list<float>}>|null  $baseline
     * @return array{beats: float|null, versus: array<string, float|null>|null}
     */
    private function againstBaseline(array $runs, ?array $baseline, string $key): array
    {
        if ($baseline === null) {
            return ['beats' => null, 'versus' => null];
        }

        // Market for market, what the strategy leaves over not converting:
        // negative where it does worse. The same markets either side, so the
        // spread is the strategy's, not the luck's.
        $differences = array_map(fn (int $run): float => $runs[$run]['summary'][$key] - $baseline[$run]['summary'][$key], array_keys($runs));
        $wins = count(array_filter($differences, fn (float $difference): bool => $difference > 0));
        $losses = array_values(array_filter($differences, fn (float $difference): bool => $difference < 0));

        return [
            'beats' => round($wins / count($runs) * 100, 1),
            'versus' => [
                ...RandomMarkets::percentiles($differences),
                // How far behind it falls, on average, in the markets it
                // falls behind in — and the share of markets that is.
                'average_shortfall' => $losses === [] ? null : round(array_sum($losses) / count($losses)),
                'behind_rate' => round(count($losses) / count($runs) * 100, 1),
            ],
        ];
    }

    /**
     * A fingerprint of everything a run reads: the settings, the household,
     * the report's columns and their outlooks. Stored results whose
     * fingerprint no longer matches are out of date.
     *
     * @param  array{world: array<string, mixed>, worlds: array<int, array<string, mixed>>, entries: Collection<int, ConversionReportEntry>, years: array<int, array<int, array<string, mixed>>>}  $context
     */
    private function hash(array $context, MonteCarloRun $settings): string
    {
        ['world' => $world, 'entries' => $entries, 'years' => $years] = $context;

        return hash('sha256', json_encode([
            $settings->only(['runs', 'return_volatility', 'inflation_volatility', 'seed']),
            collect($world)->except(['profile', 'federal', 'tax_on'])->all(),
            array_map(fn (array $under): array => [...Arr::only($under, ['contributions', 'employer_contributions', 'growth_rates', 'taxable_yields']), $this->engine->inflationRate($under)], $context['worlds']),
            collect($world['profile']->getAttributes())->except(['id', 'created_at', 'updated_at'])->all(),
            $entries->map(fn (ConversionReportEntry $entry): array => [...$entry->strategy->props, 'entry' => $entry->id])->all(),
            $years,
            now()->year,
            self::RESULTS_VERSION,
        ]));
    }
}
