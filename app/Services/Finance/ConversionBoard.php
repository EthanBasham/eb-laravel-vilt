<?php

namespace App\Services\Finance;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use App\Models\Finance\ConversionReportEntry;
use App\Models\Finance\ConversionStrategy;
use App\Models\Finance\OperationPlan;
use App\Models\Finance\Outlook;
use App\Models\User;

/**
 * The Retirement Strategizer's conversion tab: strategies for moving
 * traditional money to Roth, run over the same lifetime so they can be set
 * side by side.
 *
 * Only the report's columns are run (`report`): each a strategy on one
 * outlook of income and expenses (ConversionReportEntry). Every strategy
 * is also listed as settings alone (`strategies`), so building many costs the
 * page nothing.
 *
 * A strategy chooses how to convert (ConversionStrategy::kind) and who
 * inherits. The outlook is the column's, and with it how fast prices, the
 * tax tables and the buckets grow (the profile's and the holdings' own with
 * none); everything else is the household's own.
 *
 * The figures, and the model's limits, are RetirementEngine's; the accounts
 * are drawn on in its ordinary order: taxable, then traditional, then Roth.
 *
 * Every figure is in the dollars of the year it belongs to, as the
 * projection it builds on is, or in today's (`$inTodaysDollars`). The page is
 * given both and switches between them; the Monte Carlo runs are always in
 * today's, since their markets each have their own inflation and can only be
 * set side by side in one year's prices.
 */
class ConversionBoard
{
    /** What the engine says of drawing the accounts down, which this tab does not show. */
    private const NOT_SHOWN = ['is_retired', 'from_taxable', 'from_traditional', 'from_roth', 'withdrawn', 'spendable', 'least_spendable', 'unmet', 'is_short', 'reserve', 'from_reserve', 'early_roth', 'paid_in', 'employer_paid_in'];

    public function __construct(
        private Fleet $fleet,
        private OutlookBoard $outlooks,
        private RetirementEngine $engine,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        ['world' => $world, 'worlds' => $worlds, 'entries' => $entries, 'years' => $years] = $this->context($user);
        $profile = $world['profile'];
        $status = $world['status'];
        $plans = OperationPlan::namesBy($user, 'conversion_strategy_id');

        return [
            // Roth accounts whose contributions are not known, for early draws.
            'unknown_roth' => $world['access']['unknown'],
            'profile' => [
                'age' => $profile->age,
                'has_birth_date' => $profile->birth_date !== null,
                'retirement_age' => $profile->retirement_age,
                'rmd_start_age' => $profile->rmd_start_age,
                'life_expectancy' => $world['ages']['last'],
                'inflation_rate' => $profile->inflation_rate,
                'filing_status' => config("finance.tax.filing_statuses.{$status}", $status),
                'persons' => $world['persons'],
            ],
            'balances' => $world['balances'],
            'growth_rate' => $world['growth_rate'],
            'tax_year' => (int) config('finance.tax.year'),
            'kinds' => config('finance.conversion_strategies'),
            'fill_rates' => config('finance.conversion_fill_rates'),
            'tax_payments' => config('finance.conversion_tax_payments'),
            'default_heir_income' => (float) config('finance.defaults.heir_income'),
            'default_conversion_amount' => (float) config('finance.defaults.conversion_amount'),
            // The ages each kind runs at when a strategy leaves them blank,
            // so the form can show them rather than an empty field.
            'defaults' => collect(config('finance.conversion_strategies'))
                ->map(fn (array $kind, string $key): ?array => $this->engine->window($key, null, null, $world['ages']))
                ->all(),
            'outlooks' => Outlook::query()->onlyOwnedBy($user)->inDefaultOrder()->get()->map->only(['id', 'name'])->values(),
            'brackets' => $this->engine->bracketLines($world),
            'irmaa_tiers' => $this->engine->irmaaLines($world),
            // The report's columns. Each has its strategy's settings, with
            // the column's own `id` and `label` over the strategy's: the
            // strategy is `strategy_id`.
            'report' => $entries->map(fn (ConversionReportEntry $entry): array => [
                ...$entry->strategy->props,
                ...$this->simulate($entry->strategy, $worlds[$entry->id], $years[$entry->id], outlook: $entry->outlook),
                // The same run in today's dollars, for the page's switch
                // between the two.
                'today' => Arr::only($this->simulate($entry->strategy, $worlds[$entry->id], $years[$entry->id], inTodaysDollars: true, outlook: $entry->outlook), ['rows', 'summary']),
                'id' => $entry->id,
                'label' => $entry->label,
                'strategy_id' => $entry->conversion_strategy_id,
                'strategy_label' => $entry->strategy->label,
                'outlook_id' => $entry->outlook_id,
            ])->values(),
            // Every strategy, in the report or not: settings only, nothing
            // worked out.
            'strategies' => ConversionStrategy::query()->onlyOwnedBy($user)->inDefaultOrder()->get()
                ->map(fn (ConversionStrategy $strategy): array => [
                    ...$strategy->props,
                    // The Operation Plans using it, for a removal to name.
                    'plans' => $plans[$strategy->id] ?? [],
                    // The outlooks it is reported on, null being the
                    // income and expenses as entered.
                    'outlooks' => $entries->where('conversion_strategy_id', $strategy->id)->pluck('outlook_id')->values(),
                ])
                ->values(),
            'comparison' => [
                'count' => $entries->count(),
                ...config('finance.conversion_comparison'),
            ],
        ];
    }

    /**
     * One strategy's conversions year by year on one outlook, in today's
     * dollars, saved or not: what the form's table of years set by hand is
     * filled from, so it can show what the settings being edited would do
     * before they are kept.
     *
     * @return list<array{year: int, age: int, conversion: float, conversion_tax: float, conversion_tax_withheld: float, traditional: float}>
     */
    public function preview(User $user, ConversionStrategy $strategy, ?Outlook $outlook = null): array
    {
        $world = $this->engine->world($user, $outlook);
        $years = $this->outlooks->yearly(
            $this->outlooks->plan($this->fleet->flows($user), $this->fleet->holdings($user), $outlook, $world['profile']),
            socialSecurityWhole: true,
        );

        return array_map(
            fn (array $row): array => Arr::only($row, ['year', 'age', 'conversion', 'conversion_tax', 'conversion_tax_withheld', 'traditional']),
            $this->simulate($strategy, $world, $years, inTodaysDollars: true, outlook: $outlook)['rows'],
        );
    }

    /**
     * Everything a run needs that no strategy changes, worked out once: the
     * household (`world`), the report's columns (`entries`), and the
     * outlook each is run on (`worlds` and `years`, keyed by entry id).
     *
     * Public for the Monte Carlo runs, which simulate each column many
     * times over the same context.
     *
     * @return array{world: array<string, mixed>, worlds: array<int, array<string, mixed>>, entries: Collection<int, ConversionReportEntry>, years: array<int, array<int, array<string, mixed>>>}
     */
    public function context(User $user): array
    {
        // The household as entered, for the page's own facts and tables.
        $world = $this->engine->world($user);
        $flows = $this->fleet->flows($user);
        $holdings = $this->fleet->holdings($user);

        // Only what is in the report: a strategy in none is never
        // simulated, which is what lets there be many of them.
        $entries = ConversionReportEntry::query()->onlyOwnedBy($user)->inDefaultOrder()->with(['strategy', 'outlook.outlookFlows', 'outlook.outlookHoldings'])->get();

        // Each outlook is worked out once, however many columns are run
        // on it. 0 is the flows as entered.
        $worlds = [$world];
        $outlooks = [];

        foreach ($entries as $entry) {
            $key = $entry->outlook_id ?? 0;
            $worlds[$key] ??= $this->engine->world($user, $entry->outlook);
            $outlooks[$key] ??= $this->outlooks->yearly(
                $this->outlooks->plan($flows, $holdings, $entry->outlook, $worlds[$key]['profile']),
                socialSecurityWhole: true,
            );
        }

        return [
            'world' => $world,
            'worlds' => $entries->mapWithKeys(fn (ConversionReportEntry $entry): array => [$entry->id => $worlds[$entry->outlook_id ?? 0]])->all(),
            'entries' => $entries,
            'years' => $entries->mapWithKeys(fn (ConversionReportEntry $entry): array => [$entry->id => $outlooks[$entry->outlook_id ?? 0]])->all(),
        ];
    }

    /**
     * One strategy, year by year, on one outlook.
     *
     * @param  array<string, mixed>  $world  RetirementEngine::world().
     * @param  array<int, array<string, mixed>>  $years  The projection, keyed by year.
     * @param  array{shocks: list<float>, inflation: list<float>}|null  $path  One market, as RetirementEngine::run() takes it.
     * @param  Outlook|null  $outlook  The outlook `$years` came from, for its name. Null is the flows as entered.
     * @return array{assumptions: array<string, mixed>, rows: list<array<string, float|int|null>>, summary: array<string, float|int|null>}
     */
    public function simulate(ConversionStrategy $strategy, array $world, array $years, ?array $path = null, bool $inTodaysDollars = false, ?Outlook $outlook = null): array
    {
        $run = $this->engine->run($world, $years, $strategy, path: $path, inTodaysDollars: $inTodaysDollars);

        return [
            'assumptions' => [...$run['assumptions'], 'outlook_name' => $outlook?->name],
            'rows' => array_map(fn (array $row): array => Arr::except($row, self::NOT_SHOWN), $run['rows']),
            'summary' => Arr::except($run['summary'], [...self::NOT_SHOWN, 'tax_and_irmaa']),
        ];
    }
}
