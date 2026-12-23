<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Holding;
use App\Models\Finance\Outlook;
use App\Models\Finance\Profile;
use App\Models\User;

/**
 * The account projectors — IRAs, 401(k)s and 403(b)s, 457(b)s, HSAs, one
 * tool each (config `finance.account_projectors`): each account of the
 * tool's kind in the fleet grown forward on the contributions chosen for
 * it, against what the IRS is projected to allow. The tools differ only in
 * which accounts they take and which limits those share.
 *
 * Contributions are set per account, as a flat amount rising by a
 * percentage a year or as a share of its limit, between a first and last
 * year: no first year is this one, no last year runs to the end of the plan.
 *
 * Each account grows at its own expected rate. Under an outlook it grows at
 * the rate the outlook gives it, or failing that, if it follows the market,
 * the outlook's market return, and the outlook's inflation is what today's dollars take out (the
 * profile's when there is no outlook).
 *
 * A year's opening balance grows the whole year and its contribution half
 * of it (balance × g + contribution × √g), as in the retirement tools.
 *
 * A limit is shared by a limit group: one person's accounts of the kind
 * (an IRA's, a 401(k)'s, a self-only HSA's), or for family HSA coverage the
 * whole household's, with a catch-up for each owner old enough. A year where
 * a group's accounts together take more than it allows is flagged, not cut.
 *
 * Rebalancing, when asked for, sends each group's contributions for a year
 * to its smaller accounts first, raising them toward the larger, until they
 * sit within REBALANCE_TOLERANCE of each other; from then on each takes
 * what it was set to. The year's total is never changed, only where it
 * goes, and never across groups: each has its own limit.
 */
class AccountProjectorBoard
{
    /** How far apart, as a share of the largest, accounts may sit and still count as balanced. */
    public const REBALANCE_TOLERANCE = 0.02;

    /** How many of the milestones ahead to show. */
    private const MILESTONES_SHOWN = 7;

    /** Round balances worth knowing the arrival year of. */
    private const MILESTONES = [25_000, 50_000, 100_000, 250_000, 500_000, 750_000, 1_000_000, 1_500_000, 2_000_000, 3_000_000, 5_000_000, 10_000_000];

    /** Years between lookaheads. */
    private const LOOKAHEAD_STEP = 10;

    public function __construct(
        private Fleet $fleet,
        private ContributionLimits $limits,
    ) {}

    /**
     * The tools the fleet has accounts for, in the order config lists them.
     * A 401(k) tool is named for the plans actually held — "401(k)",
     * "403(b)", or both.
     *
     * @return list<array{key: string, label: string}>
     */
    public function toolsFor(User $user): array
    {
        $holdings = $this->fleet->holdings($user);

        return collect(config('finance.account_projectors'))
            ->map(fn (array $tool, string $key): array => ['key' => $key, 'accounts' => $this->accountsIn($holdings, $tool)])
            ->filter(fn (array $tool): bool => $tool['accounts']->isNotEmpty())
            ->map(fn (array $tool): array => ['key' => $tool['key'], 'label' => $this->label($tool['key'], $tool['accounts'])])
            ->values()
            ->all();
    }

    /** Whether the fleet holds an account the tool projects, and so whether it applies. */
    public function appliesTo(User $user, string $tool): bool
    {
        return in_array($tool, array_column($this->toolsFor($user), 'key'), true);
    }

    /**
     * @param  string  $tool  A key of `finance.account_projectors`.
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function for(User $user, string $tool, array $input): array
    {
        $config = config("finance.account_projectors.{$tool}");
        $profile = Profile::for($user);
        $accounts = $this->accountsIn($this->fleet->holdings($user), $config)->keyBy('id');
        $thisYear = now()->year;
        $lastYear = max($thisYear, $profile->birth_year + $profile->life_expectancy);
        $years = range($thisYear, $lastYear);
        $hasSpouse = $profile->spouse_birth_date !== null;

        // An HSA's limit follows its coverage; every other kind has one.
        $coverage = null;

        if (is_array($config['limits'])) {
            $coverage = in_array($input['coverage'] ?? null, ['self', 'family'], true) ? $input['coverage'] : ($hasSpouse ? 'family' : 'self');
        }

        $kind = $coverage === null ? $config['limits'] : $config['limits'][$coverage];

        $outlook = is_numeric($input['outlook'] ?? null)
            ? Outlook::query()->onlyOwnedBy($user)->find((int) $input['outlook'])
            : null;
        $holdingRates = $outlook
            ? $outlook->outlookHoldings()->whereNotNull('annual_rate')->pluck('annual_rate', 'holding_id')->map(fn (mixed $rate): float => (float) $rate)->all()
            : [];
        $inflationRate = $profile->under($outlook)->inflation_rate;
        // The same accounts read under the outlook, for what they grow at.
        $assumed = $outlook ? $this->accountsIn($this->fleet->holdings($user, $profile->under($outlook)), $config)->keyBy('id') : $accounts;
        // The profile's choice for every projector (ProjectorController).
        $inTodaysDollars = ($input['dollars'] ?? null) === 'today';
        $rebalance = in_array($input['rebalance'] ?? null, ['1', 1, true], true);

        $settings = $accounts->map(fn (Holding $account): array => $this->settings($account, (array) ($input['accounts'][$account->id] ?? []), $thisYear, $lastYear, $hasSpouse, round(100 / $accounts->count(), 2)))->all();
        $rates = $accounts->map(fn (Holding $account): float => $this->rate($assumed[$account->id], $holdingRates))->all();
        $birthYears = ['self' => $profile->birth_year, 'spouse' => $profile->spouse_birth_date?->year ?? $profile->birth_year];

        // Which limit each account counts against: its owner's, or under
        // family coverage the household's. A group's catch-ups are those of
        // the owners of its accounts.
        $groupOf = array_map(fn (array $setting): string => $coverage === 'family' ? 'household' : $setting['owner'], $settings);
        $members = [];

        foreach ($settings as $id => $setting) {
            $members[$groupOf[$id]][$setting['owner']] = $birthYears[$setting['owner']];
        }

        $limitFor = fn (string $group, int $year): array => $this->limits->for($kind, $year, array_values(array_map(fn (int $born): int => $year - $born, $members[$group])));

        $runs = $this->simulate($accounts, $settings, $groupOf, $limitFor, $rates, $years, $birthYears, $rebalance);

        // What each group's accounts take together, against the one limit they share.
        $groups = array_keys($members);
        $overLimit = [];

        foreach ($years as $index => $year) {
            foreach ($groups as $group) {
                $taken = collect($runs)->filter(fn (array $run, int $id): bool => $groupOf[$id] === $group)->sum(fn (array $run): float => $run[$index]['contribution']);
                $overLimit[$group][$index] = $taken > $limitFor($group, $year)['total'] + 0.005;
            }
        }

        $shown = fn (array $rows, float $start): array => $inTodaysDollars ? $this->inTodaysDollars($rows, $start, $inflationRate, $thisYear) : $rows;

        $views = ['all' => $shown($this->combined($runs, $years, $groups, $limitFor, $birthYears, $overLimit), (float) $accounts->sum('value'))];

        foreach ($accounts as $id => $account) {
            $group = $groupOf[$id];
            $rows = array_map(fn (array $row, int $index): array => [...$row, 'over_limit' => $overLimit[$group][$index]], $runs[$id], array_keys($runs[$id]));
            $views[$id] = $shown($rows, $account->value);
        }

        $limitsConfig = config("finance.contribution_limits.{$kind}");

        return [
            'tool' => $this->naming($tool, $accounts),
            'options' => [
                'outlook' => $outlook?->id,
                'rebalance' => $rebalance ? 1 : 0,
                'coverage' => $coverage,
                'accounts' => $settings,
            ],
            'horizon' => ['from' => $thisYear, 'to' => $lastYear],
            'has_spouse' => $hasSpouse,
            'inflation_rate' => $inflationRate,
            'rebalance_tolerance' => self::REBALANCE_TOLERANCE * 100,
            'outlooks' => Outlook::query()->onlyOwnedBy($user)->inDefaultOrder()->get()->map->only(['id', 'name', 'inflation_rate', 'market_return_rate'])->values(),
            'accounts' => $accounts->map(fn (Holding $account, int $id): array => [
                'id' => $id,
                'name' => $account->name,
                'type_label' => $account->type_label,
                'balance' => round($account->value, 2),
                'own_rate' => round($account->expected_rate, 3),
                'rate' => round($rates[$id], 3),
            ])->values(),
            'views' => $views,
            'lookaheads' => array_map(fn (array $rows): array => $this->lookaheads($rows, $thisYear), $views),
            'milestones' => collect($views)->map(fn (array $rows, int|string $key): array => $this->milestones($rows, $key === 'all' ? (float) $accounts->sum('value') : $accounts[$key]->value))->all(),
            'catch_up_age' => (int) $limitsConfig['catch_up_age'],
            'super_catch_up_ages' => $limitsConfig['super_catch_up_ages'] ?? null,
            'latest_known_year' => $this->limits->latestKnownYear($kind),
        ];
    }

    /**
     * The fleet's accounts a tool projects, traditional and Roth, as they
     * are listed: one holding accounts of its own is one account, worth
     * their sum.
     *
     * @param  Collection<int, Holding>  $holdings  The fleet's top-level holdings.
     * @param  array{type: string, plans: ?list<string>}  $tool
     * @return Collection<int, Holding>
     */
    private function accountsIn(Collection $holdings, array $tool): Collection
    {
        return $holdings
            ->filter(fn (Holding $holding): bool => $holding->type === $tool['type'] && ($tool['plans'] === null || in_array($holding->plan_type, $tool['plans'], true)))
            ->values();
    }

    /**
     * A tool's tab label: its accounts' plural, or for a retirement plan
     * tool the labels of the plans held, so a fleet with only a 403(b) does
     * not see "401(k)".
     *
     * @param  Collection<int, Holding>  $accounts
     */
    private function label(string $tool, Collection $accounts): string
    {
        $config = config("finance.account_projectors.{$tool}");

        if ($config['plans'] === null || count($config['plans']) === 1) {
            return $config['accounts'];
        }

        return collect($config['plans'])
            ->filter(fn (string $plan): bool => $accounts->contains('plan_type', $plan))
            ->map(fn (string $plan): string => config("finance.retirement_plans.{$plan}.label"))
            ->join(' & ');
    }

    /**
     * What the page calls the tool and its accounts. A tool for several
     * plans is named for those held: "401(k) projector", "All 401(k) &
     * 403(b) plans".
     *
     * @param  Collection<int, Holding>  $accounts
     * @return array{key: string, label: string, title: string, account: string, accounts: string}
     */
    private function naming(string $tool, Collection $accounts): array
    {
        $config = config("finance.account_projectors.{$tool}");
        $label = $this->label($tool, $accounts);
        $isMultiPlan = $config['plans'] !== null && count($config['plans']) > 1;

        return [
            'key' => $tool,
            'label' => $label,
            'title' => ($isMultiPlan ? $label : $config['account']).' projector',
            'account' => $config['account'],
            'accounts' => $isMultiPlan ? "{$label} {$config['accounts']}" : $config['accounts'],
        ];
    }

    /**
     * One account's form, read leniently as every tool's is. Left untouched,
     * an account keeps up the contribution the fleet gives it, or when the fleet
     * gives it none takes an even share of the limit with the other accounts
     * listed, so together they fill it.
     *
     * @param  array<string, mixed>  $input
     * @param  float  $evenShare  100% over the number of accounts listed.
     * @return array{mode: string, amount: float, increase: float, percent: float, from: ?int, to: ?int, owner: string}
     */
    private function settings(Holding $account, array $input, int $thisYear, int $lastYear, bool $hasSpouse, float $evenShare): array
    {
        $fromFleet = round($account->contribution * 12, 2);

        $numbers = ToolInput::numbers($input, [
            'amount' => [$fromFleet, 0, 1_000_000],
            'increase' => [0, -50, 50],
            'percent' => [$evenShare, 0, 100],
        ]);

        $year = fn (string $key): ?int => is_numeric($input[$key] ?? null) ? (int) min($lastYear, max($thisYear, (int) $input[$key])) : null;

        return [
            'mode' => in_array($input['mode'] ?? null, ['flat', 'limit'], true) ? $input['mode'] : ($fromFleet > 0 ? 'flat' : 'limit'),
            ...$numbers,
            'from' => $year('from'),
            'to' => $year('to'),
            'owner' => $hasSpouse && ($input['owner'] ?? null) === 'spouse' ? 'spouse' : 'self',
        ];
    }

    /**
     * The rate an account grows at: what the outlook says about it — or for
     * an account holding accounts of its own, about each of those, weighted
     * by value — and its own expected rate wherever it says nothing.
     *
     * @param  Holding  $account  As read under the outlook, so one that follows the market has its market return.
     * @param  array<int, float>  $holdingRates  The outlook's rates, by holding id; none without one.
     */
    private function rate(Holding $account, array $holdingRates): float
    {
        if (isset($holdingRates[$account->id])) {
            return $holdingRates[$account->id];
        }

        if ($account->is_compound && $account->value > 0) {
            return $account->children->sum(fn (Holding $child): float => $child->value * ($holdingRates[$child->id] ?? $child->expected_rate)) / $account->value;
        }

        return $account->expected_rate;
    }

    /**
     * Every account, year by year, together: a year's contributions are set
     * for all of them before any grows, so rebalancing can move them.
     *
     * @param  Collection<int, Holding>  $accounts  By id.
     * @param  array<int, array{mode: string, amount: float, increase: float, percent: float, from: ?int, to: ?int, owner: string}>  $settings
     * @param  array<int, string>  $groupOf  Each account's limit group, by id.
     * @param  callable(string, int): array{current: float, increase: float, catch_up: float, total: float}  $limitFor
     * @param  array<int, float>  $rates
     * @param  list<int>  $years
     * @param  array<string, int>  $birthYears
     * @return array<int, list<array{year: int, age: int, limit: array{current: float, increase: float, catch_up: float, total: float}, contribution: float, limit_share: float, balance: float, contributed: float, gain: float}>>
     */
    private function simulate(Collection $accounts, array $settings, array $groupOf, callable $limitFor, array $rates, array $years, array $birthYears, bool $rebalance): array
    {
        $balances = $accounts->map(fn (Holding $account): float => $account->value)->all();
        $contributed = array_fill_keys(array_keys($balances), 0.0);
        $runs = array_fill_keys(array_keys($balances), []);

        foreach ($years as $year) {
            $limits = [];
            $planned = [];

            foreach ($settings as $id => $setting) {
                $limits[$id] = $limitFor($groupOf[$id], $year);
                $planned[$id] = $this->planned($setting, $limits[$id], $year, $years[0]);
            }

            $contributions = $planned;

            if ($rebalance) {
                foreach (collect($groupOf)->groupBy(fn (string $group): string => $group, preserveKeys: true) as $owned) {
                    // Only the accounts still taking money this year can be topped up.
                    $open = $owned->keys()->filter(fn (int $id): bool => $this->isContributing($settings[$id], $year, $years[0]))->values()->all();

                    if (count($open) > 1 && ! $this->isBalanced(array_intersect_key($balances, array_flip($open)))) {
                        $contributions = array_replace($contributions, $this->fillSmallestFirst(
                            array_intersect_key($balances, array_flip($open)),
                            array_sum(array_intersect_key($planned, array_flip($owned->keys()->all()))),
                            array_intersect_key($planned, array_flip($open)),
                        ));
                    }
                }
            }

            foreach ($balances as $id => $opening) {
                $growth = 1 + $rates[$id] / 100;
                $contribution = round($contributions[$id], 2);
                $balances[$id] = $opening * $growth + $contribution * sqrt($growth);
                $contributed[$id] += $contribution;

                $runs[$id][] = [
                    'year' => $year,
                    'age' => $year - $birthYears[$settings[$id]['owner']],
                    'limit' => $limits[$id],
                    'contribution' => $contribution,
                    'limit_share' => $this->shareOf($contribution, $limits[$id]['total']),
                    'balance' => round($balances[$id], 2),
                    'contributed' => round($contributed[$id], 2),
                    'gain' => round($balances[$id] - $opening - $contribution, 2),
                ];
            }
        }

        return $runs;
    }

    /**
     * What an account is set to take in a year, before any rebalancing.
     *
     * @param  array{mode: string, amount: float, increase: float, percent: float, from: ?int, to: ?int, owner: string}  $setting
     * @param  array{current: float, increase: float, catch_up: float, total: float}  $limit
     */
    private function planned(array $setting, array $limit, int $year, int $thisYear): float
    {
        if (! $this->isContributing($setting, $year, $thisYear)) {
            return 0.0;
        }

        if ($setting['mode'] === 'limit') {
            return $limit['total'] * $setting['percent'] / 100;
        }

        return $setting['amount'] * (1 + $setting['increase'] / 100) ** ($year - ($setting['from'] ?? $thisYear));
    }

    /**
     * @param  array{mode: string, amount: float, increase: float, percent: float, from: ?int, to: ?int, owner: string}  $setting
     */
    private function isContributing(array $setting, int $year, int $thisYear): bool
    {
        return $year >= ($setting['from'] ?? $thisYear) && ($setting['to'] === null || $year <= $setting['to']);
    }

    /**
     * Whether balances sit within REBALANCE_TOLERANCE of each other, as a
     * share of the largest.
     *
     * @param  array<int, float>  $balances
     */
    private function isBalanced(array $balances): bool
    {
        $largest = max($balances);

        return $largest <= 0 || ($largest - min($balances)) <= $largest * self::REBALANCE_TOLERANCE;
    }

    /**
     * A year's contributions poured into the smallest balances first: the
     * smallest raised to the next, those two to the third, and so on. What
     * is left once all are level is shared as they were set to share it.
     *
     * @param  array<int, float>  $balances  By id.
     * @param  array<int, float>  $planned  What each was set to take, by id.
     * @return array<int, float> By id.
     */
    private function fillSmallestFirst(array $balances, float $total, array $planned): array
    {
        asort($balances);
        $ids = array_keys($balances);
        $level = $balances[$ids[0]];
        $left = $total;

        // Raise the lowest `$count` balances, already level, toward the
        // next. Once all are level, the rest goes as it was set to.
        for ($count = 1; $count < count($ids) && $left > 0; $count++) {
            $rise = min($balances[$ids[$count]] - $level, $left / $count);
            $level += $rise;
            $left -= $rise * $count;
        }

        $given = array_map(fn (float $balance): float => max(0.0, $level - $balance), $balances);
        $plannedTotal = array_sum($planned);

        foreach ($given as $id => $amount) {
            $share = $plannedTotal > 0 ? $planned[$id] / $plannedTotal : 1 / count($given);
            $given[$id] = $amount + max(0.0, $left) * $share;
        }

        return $given;
    }

    /**
     * Every account together. The limit is the household's: each group's
     * once, however many accounts it holds.
     *
     * @param  array<int, list<array<string, mixed>>>  $runs
     * @param  list<int>  $years
     * @param  list<string>  $groups
     * @param  callable(string, int): array{current: float, increase: float, catch_up: float, total: float}  $limitFor
     * @param  array<string, int>  $birthYears
     * @param  array<string, array<int, bool>>  $overLimit
     * @return list<array<string, mixed>>
     */
    private function combined(array $runs, array $years, array $groups, callable $limitFor, array $birthYears, array $overLimit): array
    {
        return array_map(function (int $year, int $index) use ($runs, $groups, $limitFor, $birthYears, $overLimit): array {
            $limits = array_map(fn (string $group): array => $limitFor($group, $year), $groups);
            $sum = fn (string $key): float => round(array_sum(array_map(fn (array $run): float => $run[$index][$key], $runs)), 2);
            $total = array_sum(array_column($limits, 'total'));

            return [
                'year' => $year,
                'age' => $year - $birthYears['self'],
                'limit' => [
                    'current' => array_sum(array_column($limits, 'current')),
                    'increase' => array_sum(array_column($limits, 'increase')),
                    'catch_up' => array_sum(array_column($limits, 'catch_up')),
                    'total' => $total,
                ],
                'contribution' => $sum('contribution'),
                'limit_share' => $this->shareOf($sum('contribution'), $total),
                'balance' => $sum('balance'),
                'contributed' => $sum('contributed'),
                'gain' => $sum('gain'),
                'over_limit' => collect($groups)->contains(fn (string $group): bool => $overLimit[$group][$index]),
            ];
        }, $years, array_keys($years));
    }

    /**
     * The rows in today's dollars. A year-end balance is divided by the
     * price level at the end of its year, and money put in during the year
     * (and the limit it counts against) by the level halfway through, as it
     * goes in at mid-year. Contributed so far is then the sum of those, and
     * each year's gain what is left of the balance's change.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  float  $start  The balance today, already in today's dollars.
     * @return list<array<string, mixed>>
     */
    private function inTodaysDollars(array $rows, float $start, float $inflationRate, int $thisYear): array
    {
        $inflation = 1 + $inflationRate / 100;
        $previous = $start;
        $contributed = 0.0;

        return array_map(function (array $row) use ($inflation, $thisYear, &$previous, &$contributed): array {
            $years = $row['year'] - $thisYear;
            $atMidYear = $inflation ** ($years + 0.5);
            $balance = $row['balance'] / $inflation ** ($years + 1);
            $contribution = $row['contribution'] / $atMidYear;
            $contributed += $contribution;
            $gain = $balance - $previous - $contribution;
            $previous = $balance;

            return [
                ...$row,
                'limit' => array_map(fn (float $amount): float => round($amount / $atMidYear, 2), $row['limit']),
                'contribution' => round($contribution, 2),
                'balance' => round($balance, 2),
                'contributed' => round($contributed, 2),
                'gain' => round($gain, 2),
            ];
        }, $rows);
    }

    /**
     * Every tenth year from now: the balance, what was put in to get there,
     * and what it earned.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{year: int, age: int, balance: float, contributed: float, gains: float}>
     */
    private function lookaheads(array $rows, int $thisYear): array
    {
        $gains = 0.0;
        $lookaheads = [];

        foreach ($rows as $row) {
            $gains += $row['gain'];

            if (($row['year'] - $thisYear) % self::LOOKAHEAD_STEP === 0 && $row['year'] > $thisYear) {
                $lookaheads[] = ['year' => $row['year'], 'age' => $row['age'], 'balance' => $row['balance'], 'contributed' => $row['contributed'], 'gains' => round($gains, 2)];
            }
        }

        return $lookaheads;
    }

    /**
     * The first seven round balances above today's that the projection
     * reaches, and the year and age it first reaches each.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{amount: int, year: int, age: int}>
     */
    private function milestones(array $rows, float $start): array
    {
        return collect(self::MILESTONES)
            ->filter(fn (int $amount): bool => $amount > $start)
            ->map(function (int $amount) use ($rows): ?array {
                $row = collect($rows)->first(fn (array $row): bool => $row['balance'] >= $amount);

                return $row === null ? null : ['amount' => $amount, 'year' => $row['year'], 'age' => $row['age']];
            })
            ->filter()
            ->take(self::MILESTONES_SHOWN)
            ->values()
            ->all();
    }

    /** A contribution as a percentage of the limit it counts against. */
    private function shareOf(float $contribution, float $limit): float
    {
        return $limit > 0 ? round($contribution / $limit * 100, 1) : 0.0;
    }
}
