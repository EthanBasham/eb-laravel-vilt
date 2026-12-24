<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\ConversionStrategy;
use App\Models\Finance\Holding;
use App\Models\Finance\Outlook;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\Profile;
use App\Models\Finance\WithdrawalStrategy;
use App\Models\User;
use Closure;

/**
 * The one simulation behind every retirement tool: the household's accounts
 * year by year to the end of the plan, with its income, spending, tax, IRMAA
 * and RMDs, drawn down by a withdrawal strategy and, if there is one,
 * converted to Roth by a conversion strategy.
 *
 * ConversionBoard and WithdrawalBoard each run it with the other's strategy
 * left out, so the two tabs cannot disagree. Conversions are optional: a run
 * without a strategy for them makes none.
 *
 * A year goes: income, expenses and loan payments from the projection; the
 * RMD; the conversion; the tax and IRMAA; and then what is short is drawn in
 * the withdrawal strategy's order, or what is spare is saved.
 *
 * The model, and so its limits:
 *
 *  - Three buckets: tax-deferred (traditional), tax-free (Roth, HSA) and
 *    taxable (the investable accounts that are neither), each growing at
 *    what its own holdings expect under the outlook. An outlook's pinned
 *    balances are of single accounts and are not read here.
 *    A Monte Carlo market moves all three by the same points each year.
 *  - Each year's income and expenses come from the projection
 *    (OutlookBoard), before tax, with what is paid on each loan until it is
 *    paid off. The RMD, any conversion and any traditional
 *    withdrawal are added as ordinary income, and the year is taxed whole by
 *    TaxCalculator::flowTaxFor() on tables raised by the outlook's
 *    inflation rate.
 *  - Social Security is not taxed at a fixed share, as the projection's
 *    flows carry it, but by the provisional-income test, year by year, on
 *    everything else the year is taxed on — the RMD, the conversion, any
 *    withdrawal and realised gains included (since 2026-12-10). In the
 *    test's bands a dollar converted makes 50 or 85 cents more of the
 *    benefit taxable, and the strategies that fill a bracket or an IRMAA
 *    tier count that, so they stop at the line rather than past it. The
 *    thresholds are never indexed, so rising prices tax more of it in time.
 *  - A conversion's tax paid "from outside" is paid from the year's own
 *    surplus — income less expenses, other tax, IRMAA and, while working,
 *    the year's contributions — and the conversion is capped at what that
 *    surplus can pay the tax on, so savings are not drawn down for it. Paid
 *    "from savings", taxable savings make up what the surplus cannot, and
 *    the cap is what the two can pay together. A strategy may instead have some or all of
 *    the tax withheld from the converted money, which is not capped: then
 *    that much less reaches the Roth, and any part paid from outside is
 *    found like any other cost.
 *  - Every year, working or retired, expenses plus tax plus IRMAA — and,
 *    while working, the fleet's monthly contributions, which go into their
 *    accounts — are met from income and the RMD first, then the
 *    accounts in the withdrawal strategy's order, and a surplus is saved to the
 *    taxable bucket. So the projection has to list every expense: whatever
 *    it leaves out is counted as saved. The part of a contribution an
 *    employer pays costs income nothing, and paycheck deductions that reach
 *    no account (premiums, an FSA) are expenses (since 2026-12-23).
 *  - Before 59½, counted until the year of turning 60, what owes a penalty
 *    is taken only once what does not is gone, whatever the strategy's
 *    order (since 2026-12-23). Money from traditional, and conversion tax
 *    withheld from the converted money, owes 10%, but for a 457(b) and the
 *    plan of a job left at 55 or later. A Roth gives back what was
 *    paid in, then conversions, each free of the 10% after five years, then
 *    growth, taxed and penalised. HSA money comes last before 65, taxed and
 *    at 20%, since spending on medical costs is not told apart; from 65 it
 *    is taken as spent on them, tax-free. Left out: 72(t) payments, the
 *    age of the Roth itself, and that a plan is often closed to someone
 *    still in the job. See earlyAccess() and rothLayers().
 *  - IRMAA is charged from 65 (from the birthday month in that year), per
 *    person (two on a joint return), on the income of two years before
 *    against that year's tiers, which rise with inflation. Income
 *    for that purpose is taxed income plus the RMD, conversion and withdrawal:
 *    the untaxed part of Social Security is not added back. A strategy that
 *    stays inside an IRMAA tier does so for the conversion alone: a traditional
 *    withdrawal made later that year to cover spending can still cross it.
 *  - No qualified charitable distribution is made. Each year from 70½ only
 *    carries the limit on one (`qcd_limit`), raised with inflation, to be
 *    read beside its RMD.
 *  - Heirs are taken to draw an inherited traditional balance in ten equal
 *    parts on top of their own income, as a single filer on the federal
 *    tables. No growth inside those ten years, no state tax. A charity pays
 *    nothing.
 *  - Money moves at mid-year. The balance a year opens with grows the
 *    whole year; what is saved, contributed, drawn or paid in tax during it
 *    grows half a year, as money arriving and leaving month by month
 *    averages out to (since 2026-12-09; it used to grow the whole year, which
 *    overstated what a year's surplus earns). The RMD and the conversion
 *    itself are made at the start, so what is converted grows the whole year
 *    in the Roth; tax withheld from it leaves at mid-year, like tax paid
 *    from outside, so neither way of paying is favoured. A bucket drained in
 *    a year that falls is floored at nothing.
 *  - The taxable bucket is taxed as it would be (since 2026-12-09; before,
 *    none of it was until the end). Its yield — interest and qualified
 *    dividends, by what it holds (Holding::income_yield) — is paid out of
 *    the balance the year opens with, which so grows by its price alone,
 *    and is that year's income: taxed, counted in MAGI and the brackets,
 *    and spent or saved back with the rest. What is sold from it realises
 *    its share of gain, taxed that year as a capital gain. Only the gain
 *    still unsold at the end is left, taxed once with the heirs' tax
 *    (`leftover_tax`).
 *
 * Every figure returned is in the dollars of the year it belongs to, as the
 * projection it builds on is — so the brackets and IRMAA tiers a year is
 * charted against rise year by year, and each row carries its own
 * (`bracket_lines`, `irmaa_lines`) — or, asked for, in today's.
 */
class RetirementEngine
{
    /** Medicare, and so IRMAA, begins here. */
    public const MEDICARE_AGE = 65;

    /** A year's premium is set by the income of this many years before. */
    private const IRMAA_LOOKBACK = 2;

    /**
     * How far short of an IRMAA cliff the IRMAA-aware strategy stops, in
     * today's dollars. Filling to the dollar left a year sitting exactly on
     * the line, where rounding two years later could tip it into the tier
     * above — and a tier is a cliff, so a dollar over costs the whole step.
     */
    private const IRMAA_MARGIN = 100;

    /** The years an heir has to empty an inherited account. */
    private const INHERITED_YEARS = 10;

    /** The usual pre-RMD window, for a strategy that does not name its own. */
    private const WINDOW = [65, 72];

    /** The first age, counted as the year turned, free of the early-withdrawal penalty (59½). */
    public const PENALTY_FREE_AGE = 60;

    /** The additional tax on an early withdrawal from a traditional account. */
    private const EARLY_PENALTY = 0.10;

    /** The additional tax on HSA money spent on anything but medical costs before 65. */
    private const HSA_PENALTY = 0.20;

    /** How long money converted to Roth waits before it can be taken early without a penalty. */
    private const CONVERSION_YEARS = 5;

    /** Leaving a job in the year of turning this or later opens its plan without a penalty. */
    private const SEPARATION_AGE = 55;

    /** No year loses more than this, however unlucky a market. */
    public const WORST_RETURN = -95.0;

    /** The most depreciation recaptured on a sale is taxed at, federally. */
    private const RECAPTURE_RATE = 0.25;
    public function __construct(
        private Fleet $fleet,
        private TaxCalculator $tax,
        private SocialSecurityBoard $socialSecurity,
    ) {}

    /**
     * The household as every retirement tool reads it: the profile, the ages
     * that matter, the three buckets with what each holds, takes in and grows
     * at, and the tax tables — under an outlook, at its inflation and market
     * return and with what it says of single accounts' rates and contributions.
     * A retirement age given is tried in place of the profile's.
     *
     * @return array<string, mixed>
     */
    public function world(User $user, ?Outlook $outlook = null, ?int $retirementAge = null): array
    {
        $profile = Profile::for($user)->under($outlook, $retirementAge);
        $settings = $outlook?->outlookHoldings->keyBy('holding_id') ?? collect();
        $rateOf = fn (Holding $holding): float => $settings->get($holding->id)?->annual_rate ?? $holding->expected_rate;
        $contributionOf = fn (Holding $holding): float => $settings->get($holding->id)?->monthly_contribution ?? $holding->monthly_contribution;
        // Leaves, so the accounts inside a compound retirement account are
        // each counted, under the tax treatment they inherit from it.
        $investable = $this->fleet->leaves($this->fleet->holdings($user, $profile))->filter->is_investable;
        $invested = (float) $investable->sum->value;
        $federal = $this->tax->forProfile($profile);
        $status = $profile->filing_status;

        $bucket = fn (string $treatment): Collection => $investable->where('tax_treatment', $treatment);
        $growthRate = $invested > 0
            ? round($investable->sum(fn (Holding $holding): float => $holding->value * $rateOf($holding)) / $invested, 1)
            : (float) config('finance.defaults.market_return');

        // Each bucket grows at what its own holdings expect, so money moved
        // from traditional to Roth grows as Roth money does. An empty bucket
        // takes the fleet's rate, for whatever a conversion puts in it.
        $bucketRate = function (string $treatment) use ($bucket, $rateOf, $growthRate): float {
            $holdings = $bucket($treatment);
            $value = (float) $holdings->sum->value;

            if ($value > 0) {
                return round($holdings->sum(fn (Holding $holding): float => $holding->value * $rateOf($holding)) / $value, 2);
            }

            return $growthRate;
        };

        // What the taxable bucket pays out a year, by how it is taxed,
        // weighted as its rate is. Empty, it takes the fleet's mix, as its
        // rate does: whatever is saved into it is taken to be invested so.
        $taxableHoldings = $bucket('taxable')->sum->value > 0 ? $bucket('taxable') : $investable;
        $taxableValue = (float) $taxableHoldings->sum->value;
        $access = $this->earlyAccess($investable, $contributionOf, $profile);
        $employer = $this->employerContributions($investable, $contributionOf);
        $yield = fn (string $kind): float => $taxableValue > 0
            ? round($taxableHoldings->sum(fn (Holding $holding): float => $holding->value * $holding->income_yield[$kind]) / $taxableValue, 2)
            : Holding::yieldFrom(config('finance.holding_types.brokerage.yield'), $growthRate)[$kind];

        return [
            'profile' => $profile,
            'status' => $status,
            'ages' => [
                'now' => $profile->age,
                'last' => max($profile->age, $profile->life_expectancy),
                'retirement' => $profile->retirement_age,
                'rmd_start' => $profile->rmd_start_age,
                'qcd_start' => $profile->qcd_start_age,
                'birth_year' => $profile->birth_year,
                'birth_month' => $profile->birth_date?->month,
            ],
            'balances' => [
                'deferred' => (float) $bucket('deferred')->sum->value,
                'free' => (float) $bucket('free')->sum->value,
                'taxable' => (float) $bucket('taxable')->sum->value,
            ],
            'contributions' => [
                'deferred' => 12 * (float) $bucket('deferred')->sum($contributionOf),
                'free' => 12 * (float) $bucket('free')->sum($contributionOf),
                'taxable' => 12 * (float) $bucket('taxable')->sum($contributionOf),
            ],
            // The part of the contributions an employer pays, which no income
            // of the household's has to cover.
            'employer_contributions' => 12 * array_sum(array_column($employer, 'total')),
            // Each account's own part of all that, a month: what a savings
            // strategy changes (SavingsSchedule).
            'accounts' => $investable->mapWithKeys(fn (Holding $holding): array => [$holding->id => [
                'name' => $holding->full_name,
                'type' => ($holding->parent ?? $holding)->type,
                'plan_type' => ($holding->parent ?? $holding)->plan_type,
                'bucket' => $holding->tax_treatment,
                'part' => $access['parts'][$holding->id] ?? null,
                'own' => $contributionOf($holding) - $employer[$holding->id]['total'],
                'employer' => $employer[$holding->id]['total'],
                'match' => $employer[$holding->id]['match'],
                'value' => $holding->value,
                // The account it is part of, if it is inside one.
                'whole_id' => $holding->parent_id ?? $holding->id,
            ]])->all(),
            'growth_rate' => $growthRate,
            'growth_rates' => [
                'deferred' => $bucketRate('deferred'),
                'free' => $bucketRate('free'),
                'taxable' => $bucketRate('taxable'),
            ],
            // Percentages of the taxable bucket paid out a year, and taxed
            // that year: interest as ordinary income, qualified dividends as
            // capital gains. Part of its growth rate, not on top of it.
            'taxable_yields' => ['interest' => $yield('interest'), 'dividends' => $yield('dividends')],
            'federal' => $federal,
            'tax_on' => $this->tax->flowTaxFor($profile),
            'divisors' => config('finance.rmd.divisors'),
            // The most a year's charitable distributions may come to, in
            // today's dollars. Shown beside each year; nothing is given.
            'qcd_limit' => $profile->qcd_limit_in_force,
            'irmaa' => config("finance.irmaa.tiers.{$status}") ?? config('finance.irmaa.tiers.single'),
            // The provisional incomes above which half, then 85%, of Social
            // Security is taxed. Never indexed: read in each year's dollars.
            'social_security_thresholds' => config("finance.social_security.taxation.{$status}") ?? config('finance.social_security.taxation.single'),
            'persons' => $status === 'married_joint' ? 2 : 1,
            'access' => $access,
        ];
    }

    /**
     * What part of the accounts can be taken before 59½ without a penalty,
     * and what a year's contributions add to each part.
     *
     *  - Roth: what was paid in, once it can be reached. A Roth 401(k)'s is
     *    counted from retirement, taken to be rolled into an IRA then. Where
     *    what was paid in is not known, none of it is, and the account is
     *    named in `unknown`.
     *  - Traditional, from retirement on: a 457(b), at any age; and, for
     *    someone who retires in the year of turning 55 or later, the 401(k)
     *    or 403(b) of the job they leave. That is taken to be the ones being
     *    paid into or, for someone retired already, all of them.
     *  - An HSA is neither: it is kept for medical costs until 65.
     *
     * @param  Collection<int, Holding>  $accounts  The investable leaves.
     * @param  Closure(Holding): float  $contributionOf  A month's contribution to one.
     * @return array{roth_basis: float, roth_plan_basis: float, hsa: float, traditional_open: float, yearly: array{roth_basis: float, roth_plan_basis: float, hsa: float, traditional_open: float}, unknown: list<string>, parts: array<int, string>} `parts` is which of them each account is.
     */
    private function earlyAccess(Collection $accounts, Closure $contributionOf, Profile $profile): array
    {
        $none = ['roth_basis' => 0.0, 'roth_plan_basis' => 0.0, 'hsa' => 0.0, 'traditional_open' => 0.0];
        $access = [...$none, 'yearly' => $none, 'unknown' => [], 'parts' => []];
        $isRetired = $profile->age >= $profile->retirement_age;

        foreach ($accounts->groupBy(fn (Holding $account): int => $account->parent_id ?? $account->id) as $parts) {
            $account = $parts->first()->parent ?? $parts->first();
            $value = (float) $parts->sum->value;
            $yearly = 12 * (float) $parts->sum($contributionOf);
            $isWorkPlan = in_array($account->plan_type, ['401k', '403b'], true);

            $part = match (true) {
                $account->type === 'hsa' => 'hsa',
                $account->tax_treatment === 'free' => $isWorkPlan || $account->plan_type === '457b' ? 'roth_plan_basis' : 'roth_basis',
                $account->tax_treatment !== 'deferred' => null,
                $account->plan_type === '457b' => 'traditional_open',
                $isWorkPlan && $profile->retirement_age >= self::SEPARATION_AGE && ($isRetired || $yearly > 0) => 'traditional_open',
                default => null,
            };

            if ($part === null) {
                continue;
            }

            $isRoth = in_array($part, ['roth_basis', 'roth_plan_basis'], true);

            if ($isRoth && $account->contributed === null && $value > 0) {
                $access['unknown'][] = $account->name;
            }

            $access[$part] += $isRoth ? min($value, $account->contributed ?? 0.0) : $value;
            $access['yearly'][$part] += $yearly;
            $access['parts'] += array_fill_keys($parts->pluck('id')->all(), $part);
        }

        return $access;
    }

    /**
     * The world with the work plans that open on leaving a job at 55 or later
     * decided again, by what is paid in as work ends rather than today: a
     * savings strategy may start or stop paying into one. See earlyAccess().
     *
     * @param  array<string, mixed>  $world
     * @param  array<int, float>  $paid  What each account takes in the last working year, by its id.
     * @return array<string, mixed>
     */
    public function openedBy(array $world, array $paid): array
    {
        $ages = $world['ages'];

        if ($ages['now'] >= $ages['retirement'] || $ages['retirement'] < self::SEPARATION_AGE) {
            return $world;
        }

        $plans = collect($world['accounts'])->filter(fn (array $account): bool => $account['bucket'] === 'deferred' && in_array($account['plan_type'], ['401k', '403b'], true));

        foreach ($plans->groupBy('whole_id', preserveKeys: true) as $accounts) {
            $isOpen = $accounts->keys()->sum(fn (int $id): float => $paid[$id] ?? 0.0) > 0;

            foreach ($accounts as $id => $account) {
                $wasOpen = $account['part'] === 'traditional_open';
                $world['accounts'][$id]['part'] = $isOpen ? 'traditional_open' : null;
                $world['access']['traditional_open'] += $account['value'] * ((int) $isOpen - (int) $wasOpen);
            }
        }

        return $world;
    }

    /**
     * A Roth bucket's money in the order it comes out, with whether each part
     * is taxed as income and the penalty it owes at this age: what was paid
     * in, then conversions, oldest first, each clear of its penalty after
     * five years, then growth. An HSA comes last until 65, when the
     * bucket is all one and free. Whatever a year's draw takes beyond these
     * is that year's own conversion.
     *
     * @param  array<string, mixed>  $access
     * @return array<string, array{amount: float, is_taxed: bool, penalty: float, locked: bool}>
     */
    private function rothLayers(array $access, float $roth, int $year, int $age): array
    {
        if ($age >= self::MEDICARE_AGE) {
            return ['all' => ['amount' => $roth, 'is_taxed' => false, 'penalty' => 0.0, 'locked' => false]];
        }

        $hsa = min($roth, $access['hsa']);
        $left = $roth - $hsa;
        $layers = [];

        $add = function (string $key, float $amount, bool $isTaxed = false, float $penalty = 0.0, bool $isLocked = false) use (&$layers, &$left): void {
            $amount = max(0.0, min($left, $amount));
            $left -= $amount;
            $layers[$key] = ['amount' => $amount, 'is_taxed' => $isTaxed, 'penalty' => $penalty, 'locked' => $isLocked];
        };

        if ($age >= self::PENALTY_FREE_AGE) {
            $add('all', $left);
        } else {
            $add('roth_basis', $access['roth_basis']);

            foreach ($access['conversions'] as $converted => $amount) {
                $add("conversion-{$converted}", $amount, penalty: $converted <= $year - self::CONVERSION_YEARS ? 0.0 : self::EARLY_PENALTY);
            }

            $add('growth', $left - $access['roth_plan_basis'], isTaxed: true, penalty: self::EARLY_PENALTY);
            // Still in the job's plan: not taxed, but out of reach until all else is gone.
            $add('roth_plan_basis', $left, isLocked: true);
        }

        $layers['hsa'] = ['amount' => $hsa, 'is_taxed' => true, 'penalty' => self::HSA_PENALTY, 'locked' => true];

        return $layers;
    }

    /**
     * What taking an amount from a Roth bucket's layers adds to income and
     * owes in penalties, and what it takes from each.
     *
     * @param  array<string, array{amount: float, is_taxed: bool, penalty: float, locked: bool}>  $layers
     * @return array{taxed: float, penalty: float, used: array<string, float>}
     */
    private function fromLayers(float $amount, array $layers): array
    {
        $taxed = 0.0;
        $penalty = 0.0;
        $used = [];

        foreach ($layers as $key => $layer) {
            $taken = min($amount, $layer['amount']);
            $amount -= $taken;
            $used[$key] = $taken;
            $taxed += $layer['is_taxed'] ? $taken : 0.0;
            $penalty += $taken * $layer['penalty'];
        }

        // Beyond them all: money converted this same year.
        if (isset($layers['growth'])) {
            $penalty += $amount * self::EARLY_PENALTY;
        }

        return ['taxed' => $taxed, 'penalty' => $penalty, 'used' => $used];
    }

    /**
     * What can be taken early once a year is done. What was paid in or
     * converted stays the dollars it was; an HSA and penalty-free
     * traditional money grow with the bucket each is part of.
     *
     * @param  array<string, mixed>  $access
     * @param  array<string, float>  $used  From fromLayers().
     * @param  array{year: int, converted: float, from_open: float, traditional: float, contributed: float, growth: array<string, float>, half_growth: array<string, float>}  $moved
     * @return array<string, mixed>
     */
    private function accessAfter(array $access, array $used, array $moved): array
    {
        $paidIn = array_map(fn (float $yearly): float => $yearly * $moved['contributed'], $access['yearly']);

        foreach (['roth_basis', 'roth_plan_basis'] as $part) {
            $access[$part] += $paidIn[$part] - ($used[$part] ?? 0.0);
        }

        foreach (array_keys($access['conversions']) as $year) {
            $access['conversions'][$year] -= $used["conversion-{$year}"] ?? 0.0;
        }

        if ($moved['converted'] > 0) {
            $access['conversions'][$moved['year']] = $moved['converted'];
        }

        $access['hsa'] = max(0.0, $access['hsa'] * $moved['growth']['free'] + ($paidIn['hsa'] - ($used['hsa'] ?? 0.0)) * $moved['half_growth']['free']);
        // A conversion takes what owes a penalty first.
        $open = min($access['traditional_open'], $moved['traditional']);
        $access['traditional_open'] = max(0.0, $open * $moved['growth']['deferred'] + ($paidIn['traditional_open'] - $moved['from_open']) * $moved['half_growth']['deferred']);

        return $access;
    }

    /**
     * What employers pay into each of these accounts a month, by its id — a
     * 401(k) match, an HSA contribution — and how much of it is a match.
     * Never more than the account's own contribution, which it is part of.
     *
     * @param  Collection<int, Holding>  $accounts
     * @param  Closure(Holding): float  $contributionOf  What an account takes a month.
     * @return array<int, array{total: float, match: float}>
     */
    private function employerContributions(Collection $accounts, Closure $contributionOf): array
    {
        $lines = PaycheckLine::query()->whereIn('account_id', $accounts->pluck('id'))->with('flow')->get()
            ->where('section', 'benefit')
            ->groupBy('account_id');

        return $accounts->mapWithKeys(function (Holding $account) use ($contributionOf, $lines): array {
            $paid = $lines->get($account->id, collect());
            $total = min($contributionOf($account), (float) $paid->sum->current_monthly_amount);

            return [$account->id => ['total' => $total, 'match' => min($total, (float) $paid->where('type', 'employer_match')->sum->current_monthly_amount)]];
        })->all();
    }

    /**
     * The household year by year, converting by one strategy and drawing the
     * accounts down by another.
     *
     * @param  array<string, mixed>  $world  world(): the profile, ages, opening balances, contributions and tax tables.
     * @param  array<int, array{year: int, age: int, income: float, expenses: float, taxed: array<string, float>}>  $years  The projection, keyed by year: OutlookBoard::yearly() with `socialSecurityWhole`.
     * @param  ConversionStrategy|null  $strategy  Null converts nothing.
     * @param  WithdrawalStrategy|null  $withdrawals  Null draws what each year needs, from taxable savings, then traditional, then Roth. Its outlook, retirement age and claim are not read: they are already in `$world` and `$years`.
     * @param  array{shocks: list<float>, inflation: list<float>}|null  $path  One market: for each year of the plan, in order, how many points the return lands above or below each bucket's average, and the inflation rate (percent). Null is a steady market at the average rates.
     * @param  bool  $inTodaysDollars  Deflate every figure to today's prices, rather than leave each in its own year's.
     * @return array{assumptions: array<string, mixed>, rows: list<array<string, mixed>>, summary: array<string, float|int|null>}
     */
    public function run(array $world, array $years, ?ConversionStrategy $strategy = null, ?WithdrawalStrategy $withdrawals = null, ?array $path = null, bool $inTodaysDollars = false): array
    {
        $strategy ??= new ConversionStrategy(['kind' => 'none', 'heir_income' => config('finance.defaults.heir_income')]);
        $withdrawals ??= new WithdrawalStrategy(['kind' => 'conventional']);

        ['status' => $status, 'ages' => $ages, 'federal' => $federal, 'tax_on' => $taxOn, 'divisors' => $divisors] = $world;

        $inflationRate = $this->inflationRate($world);
        $growthRates = $world['growth_rates'];
        $yields = $this->taxableYields($world, $growthRates['taxable']);
        // The part of the taxable bucket's return paid out each year.
        $payout = $yields['interest'] + $yields['dividends'];
        $window = $this->window($strategy->kind, $strategy->convert_from_age, $strategy->convert_until_age, $ages);
        $order = config("finance.withdrawal_strategies.{$withdrawals->kind}") ?? config('finance.withdrawal_strategies.conventional');
        // Read once: the cast decodes it afresh each time it is asked for.
        $overrides = $strategy->overrides ?? [];
        $taxations = config('finance.flow_taxations');
        $oldestDivisor = array_key_last($divisors);
        $bracketCeilings = array_column($this->bracketLines($world), 'value');
        $irmaaCeilings = array_column($this->irmaaLines($world), 'value');

        ['deferred' => $traditional, 'free' => $roth, 'taxable' => $taxable] = $world['balances'];

        // Cash kept back, if the caller has any: it is raised with prices
        // each year out of the year's money, and spent only when every
        // account is empty.
        $reserve = $world['reserve'] ?? 0.0;

        // What can be taken from the accounts early, kept up as they are
        // paid into, drawn on and converted.
        $access = [...$world['access'], 'conversions' => []];

        // What was paid into the taxable bucket, as against what it has
        // grown to: the difference is the gain a sale would be taxed on.
        // The opening balance is taken as all basis, since the fleet does
        // not record what was paid for it.
        $basis = $taxable;

        $rows = [];
        $magi = [];
        $openingMagi = null;
        $shortAtAge = null;

        // Prices now, against today's: 1 this year, then each year's
        // inflation compounded onto the last. `$steadyIndex` is where they
        // would be had every year's inflation been the average.
        $index = 1.0;
        $steadyIndex = 1.0;

        for ($age = $ages['now'], $step = 0; $age <= $ages['last']; $age++, $step++) {
            $year = $ages['birth_year'] + $age;
            $inflation = 1 + ($path['inflation'][$step] ?? $inflationRate) / 100;
            $shock = $path['shocks'][$step] ?? 0.0;
            $growth = array_map(fn (float $rate): float => 1 + max(self::WORST_RETURN, $rate + $shock) / 100, $growthRates);
            // Half a year's growth, for money that moves during the year.
            $halfGrowth = array_map(sqrt(...), $growth);
            // The taxable balance the year opens with pays its yield out as
            // cash, so it grows by its price alone.
            // Floored as a return is, after the payout: a crash year with a
            // high yield must not turn the price negative (√ of it is NAN).
            $priceGrowth = 1 + max(self::WORST_RETURN, $growthRates['taxable'] + $shock - $payout) / 100;
            $isRetired = $age >= $ages['retirement'];
            $isPenalised = $age < self::PENALTY_FREE_AGE;

            ['income' => $cashIncome, 'expenses' => $expenses, 'taxed' => $taxed] = $years[$year] ?? ['income' => 0.0, 'expenses' => 0.0, 'taxed' => []];

            // A property bought as the year opens is paid for by selling
            // taxable savings, whose gain is taxed this year. The caller
            // has seen that they cover it (PlanPurchases).
            $asked = $years[$year]['purchase'] ?? 0.0;
            $purchase = min($taxable, $asked);
            // In a market that fell first they may not: the rest is found
            // like any other cost.
            $unpaid = $asked - $purchase;

            if ($purchase > 0) {
                $taxed['capital_gains'] = ($taxed['capital_gains'] ?? 0.0) + max(0.0, $purchase * (1 - $basis / $taxable));
                $basis *= 1 - $purchase / $taxable;
                $taxable -= $purchase;
            }

            // What is paid in: a savings strategy's, if the caller has one.
            // Less of it in a year some of the pay it comes from is lost.
            $contributionShare = $years[$year]['contribution_share'] ?? 1.0;
            $contributions = array_map(fn (float $amount): float => $amount * $contributionShare, $years[$year]['contributions'] ?? $world['contributions']);
            $employerPaid = ($years[$year]['employer_contributions'] ?? $world['employer_contributions']) * $contributionShare;
            $access['yearly'] = $years[$year]['access_yearly'] ?? $world['access']['yearly'];

            // Premiums and the like, gone from a paycheck before it arrives.
            $expenses += $years[$year]['payroll_spending'] ?? 0.0;

            // The projection's expenses rise at the average inflation; a
            // market whose prices ran ahead of that, or behind it, moves
            // them with it. So does income that follows inflation — a COLA'd
            // pension, Social Security — but only that: the rest is left as
            // projected, so a run of high inflation costs something, as it
            // would. A loan's payment is the same whatever prices do.
            $drift = $index / $steadyIndex;
            $fixedExpenses = $years[$year]['fixed_expenses'] ?? 0.0;
            $expenses = ($expenses - $fixedExpenses) * $drift + $fixedExpenses + $unpaid;
            $cashIncome += ($years[$year]['indexed_income'] ?? 0.0) * ($drift - 1);

            foreach ($years[$year]['indexed_taxed'] ?? [] as $taxation => $amount) {
                $taxed[$taxation] += $amount * ($drift - 1);
            }

            // Social Security in full, before any of it is taxed.
            $benefit = ($years[$year]['social_security'] ?? 0.0) + ($years[$year]['indexed_social_security'] ?? 0.0) * ($drift - 1);

            // The year's interest and dividends on the taxable balance it
            // opened with: income like any other, taxed this year — interest
            // as ordinary income, qualified dividends as capital gains — and
            // what is left of it is spent or saved with the rest.
            $interest = $taxable * $yields['interest'] / 100;
            $dividends = $taxable * $yields['dividends'] / 100;
            $cashIncome += $interest + $dividends;
            $taxed['income_only'] = ($taxed['income_only'] ?? 0.0) + $interest;
            $taxed['capital_gains'] = ($taxed['capital_gains'] ?? 0.0) + $dividends;

            // The share of whatever is sold from taxable savings this year
            // that is gain, taxed as it is realised: what the balance has
            // grown to by mid-year, when it is sold, above what was paid in.
            $midTaxable = $taxable * sqrt($priceGrowth);
            $gainShare = $midTaxable > 0 ? max(0.0, 1 - $basis / $midTaxable) : 0.0;

            $gains = 0.0;
            $ordinary = 0.0;

            foreach ($taxed as $taxation => $amount) {
                // Taxed for payroll alone: no part of the year's income.
                if ($taxation === TaxCalculator::PAYROLL_ONLY) {
                    continue;
                }

                if (($taxations[$taxation]['schedule'] ?? null) === 'capital_gains') {
                    $gains += $amount;
                } else {
                    $ordinary += $amount;
                }
            }

            // How much of the benefit is taxed once `$extra` more ordinary
            // income and `$realised` more gain are added to the year's: every
            // dollar of either can make up to 85 cents more of it taxable.
            $taxedBenefit = fn (float $extra, float $realised): float => $this->taxedSocialSecurity($benefit, $ordinary + $gains + $extra + $realised, $world);

            // What a rule that takes a share of the accounts takes it of.
            $opening = $traditional + $roth + $taxable;

            // The RMD is worked on the balance the year opened with, which is
            // what `$traditional` still holds at this point in the loop.
            $rmd = 0.0;

            if ($age >= $ages['rmd_start'] && $traditional > 0) {
                $rmd = $traditional / $divisors[min($age, $oldestDivisor)];
            }

            // The two years before the plan are taken to have looked like
            // its first — RMD and all, or someone already drawing one would
            // open in a lower IRMAA tier than their income puts them in.
            $openingMagi ??= ($ordinary + $gains + $rmd + $taxedBenefit($rmd, 0.0)) / $index;

            $traditional -= $rmd;

            /*
             * This year's premium was set by the income of two years ago,
             * against this year's tiers — they rise with prices, so an income
             * is deflated by today's index, not by the one it was earned at.
             * Before the plan has two years behind it, by where it started.
             * The year Medicare begins is charged from the birthday month.
             */
            $irmaaTier = 0;
            $irmaa = 0.0;

            if ($age >= self::MEDICARE_AGE) {
                $lookback = isset($magi[$year - self::IRMAA_LOOKBACK]) ? $magi[$year - self::IRMAA_LOOKBACK] / $index : $openingMagi;
                $months = $age === self::MEDICARE_AGE && $ages['birth_month'] !== null ? 13 - $ages['birth_month'] : 12;
                $irmaaTier = $this->irmaaTier($lookback, $world['irmaa']);
                $irmaa = $this->irmaaSurcharge($irmaaTier, $world) * $index * $months / 12;
            }

            // The tiers this year's income will be read against, two years
            // on, as far as the column's inflation rate can tell.
            $irmaaIndex = $index * (1 + $inflationRate / 100) ** self::IRMAA_LOOKBACK;

            // Everything from the retirement accounts is ordinary income.
            // A gain realised by selling taxable savings is a capital gain.
            // Everything from traditional is retirement income, which a
            // state may exclude some of, as it may Social Security — whose
            // taxed part moves with the rest.
            $kinds = $years[$year]['kinds'] ?? ['social_security' => 0.0, 'retirement' => 0.0];
            // A property sold this year may have depreciation to recapture:
            // ordinary income, but at no more than 25% federally.
            $recapture = $years[$year]['recapture'] ?? 0.0;
            $taxOnYear = function (float $extra, float $realised, array $less = []) use ($taxOn, $taxed, $kinds, $taxedBenefit, $index, $age, $recapture): float {
                $fromBenefit = $taxedBenefit($extra, $realised);

                $tax = fn (float $leftOut): array => $taxOn([
                    ...$taxed,
                    'income_only' => ($taxed['income_only'] ?? 0.0) + $extra + $fromBenefit - ($less['income_only'] ?? 0.0) - $leftOut,
                    'capital_gains' => ($taxed['capital_gains'] ?? 0.0) + $realised - ($less['capital_gains'] ?? 0.0),
                ], $index, $age, [...$kinds, 'social_security' => $kinds['social_security'] + $fromBenefit, 'retirement' => $kinds['retirement'] + $extra]);
                $whole = $tax(0.0);

                // What is left out is the sale's own, recapture and all.
                return $recapture <= 0 || $less !== []
                    ? $whole['total']
                    : $whole['total'] - max(0.0, $whole['income'] - $tax($recapture)['income'] - self::RECAPTURE_RATE * $recapture);
            };

            // What can be taken without a penalty: at 59½, everything but an
            // HSA before 65. Until then see earlyAccess().
            if ($isRetired) {
                $access['roth_basis'] += $access['roth_plan_basis'];
                $access['roth_plan_basis'] = 0.0;
            }

            $layers = $this->rothLayers($access, $roth, $year, $age);
            $openRoth = array_sum(array_map(fn (array $layer): float => $layer['penalty'] > 0 || $layer['locked'] ? 0.0 : $layer['amount'], $layers));
            $lockedHsa = $layers['hsa']['amount'] ?? 0.0;
            $openTraditional = match (true) {
                ! $isPenalised => INF,
                $isRetired => $access['traditional_open'],
                default => 0.0,
            };
            // What the year opens with that owes no penalty.
            $accessible = $taxable + $openRoth + min($openTraditional, $traditional);

            // The 10% additional tax on money taken out of a traditional
            // account before 59½ — counted from the year of turning 60, to
            // be safe. RMDs and conversions themselves are exempt.
            $penaltyOn = fn (float $amount): float => $isPenalised ? $amount * self::EARLY_PENALTY : 0.0;

            // What keeps the reserve level with prices.
            $topUp = $reserve * max(0.0, $inflation - 1);

            // What a working year's income pays into the accounts, before
            // anything is spare. What an employer adds costs it nothing.
            $saving = $topUp + ($isRetired ? 0.0 : array_sum($contributions) - $employerPaid);

            // What a retired year is to take from the accounts, RMD
            // included, when the strategy sets it; null takes what the year
            // needs, as every working year does.
            $target = match ($isRetired ? $withdrawals->spending_rule : 'projection') {
                'percent' => $opening * ($withdrawals->spending_percent ?? 0.0) / 100,
                'fixed' => ($withdrawals->spending_amount ?? 0.0) * $index,
                default => null,
            };

            // A plan's costs beside living on — its scenarios', and health
            // insurance before Medicare — and what a windfall leaves after the tax
            // it adds. An amount set to be spent is for living on: these are
            // paid on top of it, or saved.
            $windfall = 0.0;

            if ($target !== null) {
                $received = $years[$year]['windfall'] ?? [];
                $taxedPart = array_filter($received, fn (string $taxation): bool => $taxation !== '', ARRAY_FILTER_USE_KEY);

                // What a sale is taxed on is not what it brings in.
                foreach ($years[$year]['sale_taxed'] ?? [] as $taxation => $amount) {
                    $taxedPart[$taxation] = ($taxedPart[$taxation] ?? 0.0) + $amount;
                }

                $windfall = array_sum($received) - ($taxedPart === [] ? 0.0 : $taxOnYear($rmd, 0.0) - $taxOnYear($rmd, 0.0, $taxedPart));
                $target += ($years[$year]['extra_costs'] ?? 0.0) + $unpaid - $windfall;
            }

            // How much traditional money still fits under the top of the
            // bracket a bracket-filling order draws up to, counting the
            // Social Security each dollar drawn makes taxable. Read before
            // anything is sold from taxable savings, whose gain is left out,
            // and before any conversion, which fills what room is left.
            $room = INF;

            if ($order['fills'] ?? false) {
                $taxedAlready = $taxedBenefit($rmd, 0.0);
                $rate = $withdrawals->fill_rate ?? $federal->marginalRate($ordinary + $rmd + $taxedAlready, $status, $index, $age);
                $top = $federal->grossCeiling($rate, $status, $index, $age);
                $room = $top === null ? INF : $this->fitUnder($traditional, $top - $ordinary - $rmd - $taxedAlready, $benefit, $ordinary + $gains + $rmd, $world);
            }

            /*
             * The year with a given withdrawal from traditional: what is
             * converted, the tax the conversion adds and how much of it is
             * withheld from the converted money, the year's tax, and what
             * still has to be found from savings (negative is a surplus, which
             * is saved).
             *
             * The conversion is worked out *after* the withdrawal, which is
             * income too: a strategy filling a bracket or an IRMAA tier has
             * to leave room for it, or the money drawn to pay the
             * conversion's own tax would push the year over the very line the
             * conversion stopped at.
             */
            // A year set by hand: what to convert, and how much of the tax
            // to take out of the converted money, either of which may be
            // left to the strategy. Entered in today's dollars.
            $pinned = $overrides[$year] ?? [];
            $pinnedConversion = isset($pinned['conversion']) ? (float) $pinned['conversion'] * $index : null;
            $pinnedWithheld = isset($pinned['withheld']) ? (float) $pinned['withheld'] * $index : null;

            $evaluate = function (float $fromTraditional, float $fromTaxable, float $fromRoth, bool $converting) use ($layers, $openTraditional, $pinnedConversion, $pinnedWithheld, $strategy, $window, $age, $traditional, $taxable, $ordinary, $rmd, $gains, $gainShare, $benefit, $world, $index, $irmaaIndex, $taxOnYear, $penaltyOn, $saving, $expenses, $irmaa, $cashIncome, $target, $topUp): array {
                // What the draws add to ordinary income — all of one from
                // traditional, and any Roth growth taken early — and the
                // penalty the two owe.
                ['taxed' => $rothTaxed, 'penalty' => $rothPenalty] = $this->fromLayers($fromRoth, $layers);
                $drawn = $fromTraditional + $rothTaxed;
                $drawPenalty = $penaltyOn(max(0.0, $fromTraditional - $openTraditional)) + $rothPenalty;

                // The gain realised by what is sold from taxable savings.
                $realised = $fromTaxable * $gainShare;
                $taxWith = fn (float $extra): float => $taxOnYear($extra, $realised);

                $conversion = match (true) {
                    ! $converting => 0.0,
                    // Whatever the window or the kind: as much of what was
                    // asked for as there is.
                    $pinnedConversion !== null => min(max(0.0, $traditional - $fromTraditional), $pinnedConversion),
                    default => $this->conversion($strategy, $window, $age, $traditional - $fromTraditional, $ordinary + $rmd + $drawn, $gains + $realised, $benefit, $world, $index, $irmaaIndex),
                };

                /*
                 * A conversion whose tax is paid from outside it is paid from
                 * the year's own surplus — what is left of the year's income
                 * once its expenses, its other tax, any IRMAA and, while
                 * working, the year's contributions are met — and so is no
                 * bigger than that surplus can pay the tax on. Savings are
                 * not drawn down to pay for it, and a year with nothing to
                 * spare converts nothing.
                 *
                 * Paid from savings instead (`savings`), the surplus goes
                 * first and taxable savings make up the rest, so the cap is
                 * what the two can pay between them. Selling the savings
                 * realises their gain, taxed like any other sale; that tax
                 * is not in the cap, so a year that empties them may draw a
                 * little from traditional to cover it. Traditional and Roth
                 * money are never what the cap counts on.
                 *
                 * An amount set by hand is converted regardless, its tax
                 * found like any other shortfall. Tax set by hand to come
                 * out of the conversion is that much the surplus need not
                 * pay.
                 */
                $capped = in_array($strategy->tax_payment, ['outside', 'savings'], true) && $pinnedConversion === null;
                $spare = $conversion > 0
                    ? $cashIncome + $rmd + $fromTraditional - $expenses - $taxWith($rmd + $drawn) - $drawPenalty - $irmaa - $saving
                    : 0.0;

                if ($conversion > 0 && $capped) {
                    $savings = $strategy->tax_payment === 'savings' ? $taxable : 0.0;
                    $conversion = $this->affordable($conversion, $spare + $savings + ($pinnedWithheld ?? 0.0), fn (float $amount): float => $taxWith($rmd + $drawn + $amount) - $taxWith($rmd + $drawn));
                }

                // The tax the conversion adds on top of everything else the
                // year owes, and the part taken out of the converted money
                // before it reaches the Roth. The whole conversion is income
                // either way; withholding only changes where the tax is found.
                $conversionTax = $conversion > 0 ? $taxWith($rmd + $drawn + $conversion) - $taxWith($rmd + $drawn) : 0.0;
                // No more is withheld by hand than the tax comes to.
                $withheld = min($conversion, $pinnedWithheld === null ? $this->withheld($strategy, $conversionTax, $index) : min($conversionTax, $pinnedWithheld));

                // Withheld money never reaches the Roth, so before 59½ it is
                // an early withdrawal like any other.
                $penalty = $drawPenalty + $penaltyOn($withheld);
                $tax = $taxWith($rmd + $conversion + $drawn) + $penalty;

                // What was withheld has already paid that much of the tax.
                $shortfall = $expenses + $tax + $irmaa + $saving - $cashIncome - $rmd - $withheld;

                // What the accounts are asked for: whatever the year is short
                // of or, under a spending rule, the amount it sets, with the
                // conversion's own tax found on top where the year's spare
                // income does not cover it.
                $wanted = $target === null
                    ? max(0.0, $shortfall)
                    : $topUp + max(0.0, $target - $rmd) + max(0.0, $conversionTax - $withheld - max(0.0, $spare));

                return compact('conversion', 'conversionTax', 'withheld', 'penalty', 'tax', 'shortfall', 'realised', 'wanted', 'rothTaxed');
            };

            /*
             * What has to be found from savings depends on the tax, and the
             * tax depends on how much of it is found from the traditional
             * bucket — and on how much is sold from taxable savings, whose
             * gain is taxed too. Settled by going round until both stop
             * moving; it converges quickly because each extra dollar withdrawn
             * adds less than a dollar of tax.
             */
            $settle = function (bool $converting) use ($evaluate, $traditional, $roth, $taxable, $order, $room, $openTraditional, $openRoth, $lockedHsa): array {
                $draw = ['taxable' => 0.0, 'deferred' => 0.0, 'free' => 0.0];
                $next = fn (array $year): array => $this->allocateEarly($year['wanted'], [
                    'taxable' => $taxable,
                    'deferred' => $traditional - $year['conversion'],
                    'free' => $roth + $year['conversion'] - $year['withheld'],
                ], ['deferred' => $openTraditional, 'free' => $openRoth], $lockedHsa, $order, $room);

                for ($pass = 0; $pass < 25; $pass++) {
                    $found = $next($evaluate($draw['deferred'], $draw['taxable'], $draw['free'], $converting));

                    if (abs($found['deferred'] - $draw['deferred']) < 0.5 && abs($found['taxable'] - $draw['taxable']) < 0.5 && abs($found['free'] - $draw['free']) < 0.5) {
                        break;
                    }

                    $draw = $found;
                }

                $year = $evaluate($draw['deferred'], $draw['taxable'], $draw['free'], $converting);

                return [$draw['deferred'], $year, $next($year)];
            };

            [$fromTraditional, ['conversion' => $conversion, 'conversionTax' => $conversionTax, 'withheld' => $withheld, 'penalty' => $penalty, 'tax' => $tax, 'shortfall' => $shortfall, 'realised' => $realised, 'wanted' => $wanted, 'rothTaxed' => $rothTaxed], $found] = $settle(true);

            // The same year had it not converted, for the charts' dashed line:
            // without the conversion there may be less to withdraw, and less
            // savings to sell, too.
            [$withdrawalWithout, ['realised' => $realisedWithout, 'rothTaxed' => $rothTaxedWithout]] = $conversion > 0 ? $settle(false) : [$fromTraditional, ['realised' => $realised, 'rothTaxed' => $rothTaxed]];

            $fromTaxable = $found['taxable'];
            $fromRoth = min($roth + $conversion - $withheld, max(0.0, $wanted - $fromTaxable - $fromTraditional));
            $early = $isPenalised ? max(0.0, $fromTraditional - $openTraditional) + max(0.0, $fromRoth - $openRoth) : 0.0;
            $unmet = max(0.0, $wanted - $fromTaxable - $fromTraditional - $fromRoth);
            $fromReserve = min($reserve + $topUp, $unmet);
            $reserve += $topUp - $fromReserve;
            $unmet -= $fromReserve;

            if ($unmet > 1 && $shortAtAge === null) {
                $shortAtAge = $age;
            }

            // A year with money to spare saves it, unless a rule says how
            // much is taken to be spent: then the spare is spent too, but for
            // what is left of a windfall.
            $saved = $target === null ? max(0.0, -$shortfall) : min(max(0.0, $windfall), max(0.0, $rmd - $target));
            $spendable = $target === null
                ? $expenses - $unmet
                : $cashIncome + $rmd + $fromTaxable + $fromTraditional + $fromRoth + $fromReserve + $withheld - $tax - $irmaa - $topUp - $saved;

            // Money taken out takes its share of the basis with it — its
            // share of the balance at mid-year, when it is taken; money
            // saved or contributed is basis in full.
            if ($taxable > 0) {
                $basis *= max(0.0, 1 - $fromTaxable / $midTaxable);
            }

            $basis += $saved;

            // What moves during the year, at mid-year: draws, any tax
            // withheld from the conversion, what is saved, and a working
            // year's contributions.
            $moved = [
                'deferred' => -$fromTraditional - $withheld,
                'free' => -$fromRoth,
                'taxable' => $saved - $fromTaxable,
            ];

            if (! $isRetired) {
                foreach ($contributions as $bucket => $contribution) {
                    $moved[$bucket] += $contribution;
                }

                $basis += $contributions['taxable'];
            }

            $access = $this->accessAfter($access, $this->fromLayers($fromRoth, $layers)['used'], [
                'year' => $year,
                'converted' => $conversion - $withheld,
                'from_open' => $isRetired ? min($access['traditional_open'], $fromTraditional) : 0.0,
                'traditional' => $traditional - $conversion,
                'contributed' => $isRetired ? 0.0 : $contributionShare,
                'growth' => $growth,
                'half_growth' => $halfGrowth,
            ]);

            // The conversion is made at the start of the year, so what
            // reaches the Roth grows the whole year there.
            $traditional = max(0.0, ($traditional - $conversion + $withheld) * $growth['deferred'] + $moved['deferred'] * $halfGrowth['deferred']);
            $roth = max(0.0, ($roth + $conversion - $withheld) * $growth['free'] + $moved['free'] * $halfGrowth['free']);
            // Money moved during the year is not paid a yield on in it: it
            // grows half a year's whole return, its small yield untaxed.
            $taxable = max(0.0, $taxable * $priceGrowth + $moved['taxable'] * $halfGrowth['taxable']);

            // The part of the benefit taxed, with the conversion and without.
            $benefitTaxed = $taxedBenefit($rmd + $conversion + $fromTraditional + $rothTaxed, $realised);
            $benefitTaxedWithout = $taxedBenefit($rmd + $withdrawalWithout + $rothTaxedWithout, $realisedWithout);

            $bracketIncome = $ordinary + $rmd + $conversion + $fromTraditional + $rothTaxed + $benefitTaxed;

            // The owner's income in the plan's last year, apart from any
            // conversion, in today's dollars: what the gains left in the
            // taxable bucket are taken to be realised on top of.
            $finalIncome = ['ordinary' => ($ordinary + $rmd + $fromTraditional + $rothTaxed + $taxedBenefit($rmd + $fromTraditional + $rothTaxed, $realised)) / $index, 'gains' => ($gains + $realised) / $index, 'age' => $age];
            $incomeBefore = $ordinary + $rmd + $withdrawalWithout + $rothTaxedWithout + $benefitTaxedWithout;
            $deduction = $federal->deduction($status, $index, $age);
            $magi[$year] = $bracketIncome + $gains + $realised;

            // In today's dollars, year-end balances are deflated by the
            // *next* year's index, since that is the price level they will
            // be spent at.
            $endIndex = $index * $inflation;

            // What each figure is divided by to be shown: nothing, unless
            // today's dollars were asked for.
            $level = $inTodaysDollars ? $index : 1.0;
            $irmaaLevel = $inTodaysDollars ? $irmaaIndex : 1.0;
            $endLevel = $inTodaysDollars ? $endIndex : 1.0;

            $rows[] = [
                'age' => $age,
                'year' => $year,
                'is_retired' => $isRetired,
                'income' => round($cashIncome / $level),
                'expenses' => round($expenses / $level),
                // Paid into the accounts: by the household, and by employers.
                'paid_in' => $isRetired ? 0.0 : round((array_sum($contributions) - $employerPaid) / $level),
                'employer_paid_in' => $isRetired ? 0.0 : round($employerPaid / $level),
                // Social Security in full, counted in `income`, and how much
                // of it the provisional-income test taxes this year.
                'social_security' => round($benefit / $level),
                'social_security_taxed' => round($benefitTaxed / $level),
                'rmd' => round($rmd / $level),
                // The year's limit on charitable distributions, raised with
                // prices as the brackets are; null before 70½. For reading
                // beside the RMD: the plan makes no such distribution.
                'qcd_limit' => $age >= $ages['qcd_start'] ? round($world['qcd_limit'] * $index / $level) : null,
                'conversion' => round($conversion / $level),
                // What was taken to spend or pay tax with, by where from, and
                // with the RMD (`withdrawn`); what that left to spend; and
                // what the year needed that nothing was left to pay.
                'withdrawal' => round($fromTraditional / $level),
                'from_taxable' => round($fromTaxable / $level),
                'from_roth' => round($fromRoth / $level),
                'from_reserve' => round($fromReserve / $level),
                // Of what was taken from the Roth, the growth or HSA money
                // taxed as income for being taken early.
                'early_roth' => round($rothTaxed / $level),
                // What the accounts could give without a penalty as the year
                // opened, and how much was taken beyond it before 59½.
                'accessible' => round($accessible / $level),
                'early' => round($early / $level),
                'withdrawn' => round(($rmd + $fromTaxable + $fromTraditional + $fromRoth) / $level),
                'spendable' => round($spendable / $level),
                'unmet' => $target === null ? round($unmet / $level) : 0.0,
                // Nothing left to pay what the year was to have, a spending
                // rule's amount included.
                'is_short' => $unmet > 1,
                // Interest and dividends paid by taxable savings, counted in
                // `income`, and the gain realised by selling them.
                'savings_income' => round(($interest + $dividends) / $level),
                'realised_gain' => round($realised / $level),
                // Ordinary income before the deduction, and taxable income
                // after it — what the brackets are read against — with and
                // without the conversion, so a chart can show what the
                // conversion did.
                'bracket_income' => round($bracketIncome / $level),
                'taxable_income' => round(max(0.0, $bracketIncome - $deduction) / $level),
                'taxable_income_before' => round(max(0.0, $incomeBefore - $deduction) / $level),
                // The bracket the year's last dollar is taxed in. Asked of a
                // dollar less, because marginalRate() gives the rate on the
                // *next* dollar, and a year filled exactly to the top of the
                // 35% bracket would otherwise read as 37%.
                'marginal_rate' => $federal->marginalRate(max(0.0, $bracketIncome - 1), $status, $index, $age),
                // What the IRMAA tiers are read against: the tiers of the
                // year whose premium it sets, two years on (`irmaa_lines`).
                // `irmaa` is the surcharge paid this year.
                'magi' => round($magi[$year] / $irmaaLevel),
                'magi_before' => round(($incomeBefore + $gains + $realisedWithout) / $irmaaLevel),
                'magi_tier' => $this->irmaaTier($magi[$year] / $irmaaIndex, $world['irmaa']),
                'irmaa_tier' => $irmaaTier,
                'irmaa' => round($irmaa / $level),
                'tax' => round($tax / $level),
                // Of that, what the conversion alone added, how much of it
                // came out of the converted money, and the early-withdrawal
                // penalty, if any.
                'conversion_tax' => round($conversionTax / $level),
                'conversion_tax_withheld' => round($withheld / $level),
                'penalty' => round($penalty / $level),
                'tax_and_irmaa' => round($tax / $level) + round($irmaa / $level),
                'traditional' => round($traditional / $endLevel),
                'roth' => round($roth / $endLevel),
                'taxable' => round($taxable / $endLevel),
                // The cash kept back, in none of the totals below.
                'reserve' => round($reserve / $endLevel),
                'retirement_balance' => round($traditional / $endLevel) + round($roth / $endLevel),
                'total_balance' => round($traditional / $endLevel) + round($roth / $endLevel) + round($taxable / $endLevel),
                // The same in today's dollars whatever the rest is in, to be
                // drawn over the Monte Carlo runs' spread.
                'total_balance_today' => round($traditional / $endIndex) + round($roth / $endIndex) + round($taxable / $endIndex),
                // Where each bracket and each IRMAA tier tops out this year,
                // in the order of bracketLines() and irmaaLines().
                'bracket_lines' => array_map(fn (float $ceiling): float => round($ceiling * $index / $level), $bracketCeilings),
                'irmaa_lines' => array_map(fn (float $ceiling): float => round($ceiling * $irmaaIndex / $irmaaLevel), $irmaaCeilings),
            ];

            $index = $endIndex;
            $steadyIndex *= 1 + $inflationRate / 100;
        }

        $last = $rows[array_key_last($rows)];
        $retired = array_values(array_filter($rows, fn (array $row): bool => $row['is_retired']));
        $lifetimeTax = array_sum(array_column($rows, 'tax'));
        $lifetimeIrmaa = array_sum(array_column($rows, 'irmaa'));
        // The two taxes still owed are worked out in today's dollars, on
        // today's tables, and then raised to the prices the plan ends at —
        // unless today's dollars are what was asked for.
        $endLevel = $inTodaysDollars ? 1.0 : $index;
        $heirTax = round($this->heirTax($strategy, round($traditional / $index)) * $endLevel);
        // The growth still sitting untaxed in the taxable bucket. A loss is
        // no gain, not a negative one.
        $gainToday = round(max(0.0, $taxable - $basis) / $index);
        $taxableGain = round($gainToday * $endLevel);
        $gainsTax = round(round($this->gainsTax($world, $gainToday, $finalIncome)) * $endLevel);
        $endingBalance = $last['traditional'] + $last['roth'] + $last['taxable'];

        return [
            // The settings as they were resolved, blanks filled in.
            'assumptions' => [
                'inflation_rate' => $inflationRate,
                'growth_rate' => $this->growthRate($world),
                'convert_from_age' => $window[0] ?? null,
                'convert_until_age' => $window[1] ?? null,
            ],
            'rows' => $rows,
            'summary' => [
                // Over the retired years alone.
                'withdrawn' => array_sum(array_column($retired, 'withdrawn')),
                'from_taxable' => array_sum(array_column($retired, 'from_taxable')),
                'from_traditional' => array_sum(array_column($retired, 'withdrawal')) + array_sum(array_column($retired, 'rmd')),
                'from_roth' => array_sum(array_column($retired, 'from_roth')),
                'spendable' => array_sum(array_column($retired, 'spendable')),
                // The leanest retired year: what a set withdrawal can drop to.
                'least_spendable' => $retired === [] ? null : min(array_column($retired, 'spendable')),
                'converted' => array_sum(array_column($rows, 'conversion')),
                'total_rmd' => array_sum(array_column($rows, 'rmd')),
                'lifetime_tax' => $lifetimeTax,
                'conversion_tax' => array_sum(array_column($rows, 'conversion_tax')),
                'conversion_tax_withheld' => array_sum(array_column($rows, 'conversion_tax_withheld')),
                'penalties' => array_sum(array_column($rows, 'penalty')),
                'irmaa' => $lifetimeIrmaa,
                'tax_and_irmaa' => $lifetimeTax + $lifetimeIrmaa,
                'irmaa_years' => count(array_filter($rows, fn (array $row): bool => $row['irmaa'] > 0)),
                'peak_marginal_rate' => max(array_column($rows, 'marginal_rate')),
                // The tax that outlives the plan: what whoever inherits the
                // traditional balance pays to draw it. Roth and taxable money
                // pass with none.
                'heir_tax' => $heirTax,
                'heir_tax_rate' => $last['traditional'] > 0 ? round($heirTax / $last['traditional'] * 100, 1) : 0.0,
                // Everything the government takes, now and later: IRMAA is
                // in it, since a conversion that raises it costs as surely
                // as one that raises the tax.
                'tax_with_heirs' => $lifetimeTax + $lifetimeIrmaa + $heirTax,
                'ending_traditional' => $last['traditional'],
                'ending_roth' => $last['roth'],
                'ending_taxable' => $last['taxable'],
                'ending_balance' => $last['traditional'] + $last['roth'] + $last['taxable'],
                'ending_after_heir_tax' => $last['traditional'] + $last['roth'] + $last['taxable'] - $heirTax,
                // The tax still owed on what is left: the heirs' income tax
                // on the traditional balance, and the owner's capital gains
                // tax on the gain still unsold in the taxable bucket. What is
                // left after both is what can be inherited if the owner draws
                // on the savings first (`inheritable`).
                //
                // Held until death instead, the savings pass with their basis
                // stepped up and the gain is never taxed; the traditional
                // balance gets no step-up, so its heirs' tax stands either way
                // (`inheritable_stepped_up`). The two bracket the answer: what
                // the plan sells along the way is already taxed in its year.
                'taxable_gain' => $taxableGain,
                'gains_tax' => $gainsTax,
                'leftover_tax' => $heirTax + $gainsTax,
                'inheritable' => $endingBalance - $heirTax - $gainsTax,
                'inheritable_stepped_up' => $endingBalance - $heirTax,
                'short_at_age' => $shortAtAge,
            ],
        ];
    }

    /**
     * Where a year's need is drawn from when some of the accounts would owe a
     * penalty for it: what owes none first, in the strategy's order, then
     * what does, and an HSA only when nothing else is left. From 65 that is
     * the strategy's order and no more.
     *
     * @param  array{taxable: float, deferred: float, free: float}  $balances
     * @param  array{deferred: float, free: float}  $open  How much of each owes no penalty.
     * @param  float  $lockedHsa  How much of the free bucket is an HSA's.
     * @param  array<string, mixed>  $kind  Its entry in `finance.withdrawal_strategies`.
     * @param  float  $room  See allocate().
     * @return array{taxable: float, deferred: float, free: float, unmet: float}
     */
    private function allocateEarly(float $need, array $balances, array $open, float $lockedHsa, array $kind, float $room): array
    {
        $tiers = [
            [...$balances, 'deferred' => min($balances['deferred'], $open['deferred']), 'free' => min($balances['free'], $open['free'])],
            [...$balances, 'free' => max(0.0, $balances['free'] - $lockedHsa)],
            $balances,
        ];
        $draw = ['taxable' => 0.0, 'deferred' => 0.0, 'free' => 0.0, 'unmet' => $need];

        foreach ($tiers as $tier) {
            $left = array_map(fn (string $bucket): float => $tier[$bucket] - $draw[$bucket], ['taxable' => 'taxable', 'deferred' => 'deferred', 'free' => 'free']);
            $more = $this->allocate($draw['unmet'], $left, $kind, max(0.0, $room - $draw['deferred']));

            foreach (['taxable', 'deferred', 'free'] as $bucket) {
                $draw[$bucket] += $more[$bucket];
            }

            $draw['unmet'] = $more['unmet'];

            if ($draw['unmet'] <= 0) {
                break;
            }
        }

        return $draw;
    }

    /**
     * Where an amount is taken from, by the strategy's order.
     *
     * @param  array{deferred: float, free: float, taxable: float}  $balances
     * @param  array<string, mixed>  $kind  A row of config `finance.withdrawal_strategies`.
     * @param  float  $room  The traditional money a bracket-filling order may take first; INF otherwise.
     * @return array{taxable: float, deferred: float, free: float, unmet: float}
     */
    private function allocate(float $need, array $balances, array $kind, float $room): array
    {
        $draw = ['taxable' => 0.0, 'deferred' => 0.0, 'free' => 0.0];

        if ($need <= 0) {
            return [...$draw, 'unmet' => 0.0];
        }

        $available = array_map(fn (float $balance): float => max(0.0, $balance), $balances);

        // A share of each, by what it holds. Nothing is left to take in
        // order afterwards except when the whole of it falls short.
        if ($kind['proportional'] ?? false) {
            $total = array_sum($available);

            foreach ($available as $bucket => $balance) {
                $draw[$bucket] = $total > 0 ? min($balance, $need * $balance / $total) : 0.0;
            }

            return [...$draw, 'unmet' => max(0.0, $need - array_sum($draw))];
        }

        // Traditional money up to the top of the bracket comes first.
        if ($kind['fills'] ?? false) {
            $draw['deferred'] = min($need, $available['deferred'], $room);
            $need -= $draw['deferred'];
        }

        foreach ($kind['order'] as $bucket) {
            $taken = min($need, $available[$bucket] - $draw[$bucket]);

            $draw[$bucket] += $taken;
            $need -= $taken;
        }

        return [...$draw, 'unmet' => max(0.0, $need)];
    }

    /**
     * The most of `$wanted` whose tax a budget can pay: all of it if the
     * budget covers that, nothing if there is no budget, and otherwise the
     * amount whose tax comes to the budget, to within a dollar.
     *
     * Tax rises with income in straight-line pieces, a bracket at a time, so
     * the search walks along the line between the last amount found
     * affordable and the last found too dear (regula falsi, with the Illinois
     * adjustment so neither end sticks). It lands within a few steps.
     *
     * @param  Closure(float): float  $taxOf  The tax a conversion of an amount adds.
     */
    private function affordable(float $wanted, float $budget, Closure $taxOf): float
    {
        if ($budget <= 0) {
            return 0.0;
        }

        $overAtWanted = $taxOf($wanted) - $budget;

        if ($overAtWanted <= 0) {
            return $wanted;
        }

        [$low, $overAtLow, $high, $overAtHigh] = [0.0, -$budget, $wanted, $overAtWanted];
        $lastMoved = null;

        for ($step = 0; $step < 40 && $high - $low > 1; $step++) {
            $guess = $high - $overAtHigh * ($high - $low) / ($overAtHigh - $overAtLow);
            $over = $taxOf($guess) - $budget;

            if (abs($over) < 0.5) {
                return $guess;
            }

            if ($over > 0) {
                [$high, $overAtHigh] = [$guess, $over];

                if ($lastMoved === 'high') {
                    $overAtLow /= 2;
                }

                $lastMoved = 'high';
            } else {
                [$low, $overAtLow] = [$guess, $over];

                if ($lastMoved === 'low') {
                    $overAtHigh /= 2;
                }

                $lastMoved = 'low';
            }
        }

        return $low;
    }

    /**
     * The inflation of the outlook a world was read under, or the profile's:
     * what the tax tables and IRMAA tiers rise by, and the average a Monte
     * Carlo market varies around.
     *
     * @param  array<string, mixed>  $world
     */
    public function inflationRate(array $world): float
    {
        return $world['profile']->inflation_rate;
    }

    /**
     * The accounts' blended growth rate: the one figure the page shows for
     * a column.
     *
     * @param  array<string, mixed>  $world
     */
    public function growthRate(array $world): float
    {
        return $world['growth_rate'];
    }

    /**
     * What the taxable bucket pays out a year, as percentages of it, by how
     * each part is taxed. Never more between them than the rate it grows at:
     * an outlook's rate set below its holdings' yields scales them down with it.
     *
     * @param  array<string, mixed>  $world
     * @return array{interest: float, dividends: float}
     */
    private function taxableYields(array $world, float $rate): array
    {
        $yields = $world['taxable_yields'] ?? ['interest' => 0.0, 'dividends' => 0.0];
        $payout = $yields['interest'] + $yields['dividends'];

        if ($payout > max(0.0, $rate)) {
            $scale = $payout > 0 ? max(0.0, $rate) / $payout : 0.0;

            return ['interest' => $yields['interest'] * $scale, 'dividends' => $yields['dividends'] * $scale];
        }

        return $yields;
    }

    /**
     * How much of a conversion's tax is taken out of the converted money,
     * by the strategy's `tax_payment`. The rest is found from outside it,
     * like any other tax.
     *
     * A flat amount is in today's dollars, so it is raised to the year's.
     * Money withheld before 59½ also owes the 10% penalty, which simulate()
     * adds to the year's tax.
     */
    private function withheld(ConversionStrategy $strategy, float $conversionTax, float $index): float
    {
        return match ($strategy->tax_payment) {
            'conversion' => $conversionTax,
            'percent' => $conversionTax * (1 - min(100.0, $strategy->tax_outside_amount ?? 100.0) / 100),
            'flat' => max(0.0, $conversionTax - ($strategy->tax_outside_amount ?? 0.0) * $index),
            default => 0.0,
        };
    }

    /**
     * The first and last age a kind of strategy converts at, with blanks
     * filled in and nothing before today. Null for a strategy that does not
     * convert.
     *
     * @param  array<string, int>  $ages
     * @return array{0: int, 1: int}|null
     */
    public function window(string $kind, ?int $from, ?int $until, array $ages): ?array
    {
        if ($kind === 'lump') {
            $at = max($ages['now'], $from ?? self::WINDOW[0]);

            return [$at, $at];
        }

        if ($kind === 'even' || $kind === 'fixed') {
            $first = max($ages['now'], $from ?? self::WINDOW[0]);

            return [$first, max($first, $until ?? self::WINDOW[1])];
        }

        if (config("finance.conversion_strategies.{$kind}.fills")) {
            $first = max($ages['now'], $from ?? $ages['now']);

            return [$first, max($first, $until ?? $ages['last'])];
        }

        return null;
    }

    /**
     * What the strategy converts this year, from the traditional balance left
     * after the RMD.
     *
     * @param  array{0: int, 1: int}|null  $window
     * @param  float  $ordinaryIncome  The year's ordinary income before any conversion, the RMD included.
     * @param  float  $gains  The year's capital gains, which count towards IRMAA but not towards the ordinary brackets.
     * @param  array<string, mixed>  $world
     * @param  float  $irmaaIndex  The price level of the year whose premium this year's income sets.
     */
    private function conversion(ConversionStrategy $strategy, ?array $window, int $age, float $traditional, float $ordinaryIncome, float $gains, float $benefit, array $world, float $index, float $irmaaIndex): float
    {
        if ($window === null || $age < $window[0] || $age > $window[1] || $traditional <= 0) {
            return 0.0;
        }

        if ($strategy->kind === 'lump') {
            return $traditional;
        }

        // Equal parts of what is left: a fifth with five years to go, then a
        // quarter, and all of it in the last.
        if ($strategy->kind === 'even') {
            return $traditional / ($window[1] - $age + 1);
        }

        // The same amount each year, in today's dollars, until there is less
        // than that left, and then the rest.
        if ($strategy->kind === 'fixed') {
            return min($traditional, ($strategy->conversion_amount ?? 0.0) * $index);
        }

        // The Social Security the year's income already makes taxable,
        // which is ordinary income like the rest.
        $taxedBenefit = $this->taxedSocialSecurity($benefit, $ordinaryIncome + $gains, $world);

        // The bracket to fill: named outright, or read off this year's
        // income. The open top bracket has no top, so nothing is converted.
        $rate = $strategy->fill_rate ?? $world['federal']->marginalRate($ordinaryIncome + $taxedBenefit, $world['status'], $index, $age);
        $top = $world['federal']->grossCeiling($rate, $world['status'], $index, $age);

        // Room left in the bracket; none to speak of in the top one.
        $room = $top === null ? INF : $top - $ordinaryIncome - $taxedBenefit;

        /*
         * The IRMAA-aware kind also stops at the top of the IRMAA tier the
         * year's income is already in. Only once the income can cost
         * anything: a premium is set by the income of two years before, so
         * nothing earned before 63 ever reaches one. Income sitting in the
         * top tier has no ceiling to stay under and is left to the bracket.
         * The tiers are the ones of the premium year, two years on, and the
         * conversion stops IRMAA_MARGIN short of the line. Income already
         * inside that margin converts nothing.
         */
        if ($strategy->kind === 'fill_bracket_irmaa' && $age >= self::MEDICARE_AGE - self::IRMAA_LOOKBACK) {
            $income = $ordinaryIncome + $taxedBenefit + $gains;
            $ceiling = $world['irmaa'][$this->irmaaTier($income / $irmaaIndex, $world['irmaa'])][0];

            if ($ceiling !== null) {
                $room = min($room, ($ceiling - self::IRMAA_MARGIN) * $irmaaIndex - $income);
            }
        }

        if ($room === INF) {
            return 0.0;
        }

        // The room is income; a converted dollar may bring more than a
        // dollar of it, once the benefit it makes taxable is counted.
        return $this->fitUnder($traditional, $room, $benefit, $ordinaryIncome + $gains, $world);
    }

    /**
     * How much of a year's Social Security is taxable, by the
     * provisional-income test (SocialSecurityBoard::taxable()), given
     * everything else taxed that year: ordinary income and capital gains
     * alike, in the year's own dollars, as the test's thresholds are never
     * indexed.
     *
     * @param  array<string, mixed>  $world
     */
    private function taxedSocialSecurity(float $benefit, float $otherIncome, array $world): float
    {
        return $this->socialSecurity->taxable($benefit, $otherIncome, $world['social_security_thresholds']);
    }

    /**
     * The most of `$wanted` more ordinary income that fits into `$room` once
     * the Social Security it makes taxable is counted with it. In the
     * provisional-income test's bands a dollar brings $1.50 or $1.85 of
     * taxable income, so filling a bracket a dollar at a time would overshoot
     * its top. With no benefit, or one already taxed as far as it can be, it
     * is simply the room.
     *
     * @param  float  $otherIncome  Everything else taxed that year, as taxedSocialSecurity() takes it.
     * @param  array<string, mixed>  $world
     */
    private function fitUnder(float $wanted, float $room, float $benefit, float $otherIncome, array $world): float
    {
        $before = $this->taxedSocialSecurity($benefit, $otherIncome, $world);

        return $this->affordable(
            max(0.0, $wanted),
            $room,
            fn (float $amount): float => $amount + $this->taxedSocialSecurity($benefit, $otherIncome + $amount, $world) - $before,
        );
    }

    /**
     * The IRMAA tier an income lands in: 0 is the standard premium.
     *
     * @param  float  $magi  In today's dollars, as the tiers are.
     * @param  list<array{0: int|float|null, 1: int|float, 2: int|float}>  $tiers
     */
    private function irmaaTier(float $magi, array $tiers): int
    {
        foreach ($tiers as $tier => [$ceiling]) {
            if ($ceiling === null || $magi <= $ceiling) {
                return $tier;
            }
        }

        return array_key_last($tiers);
    }

    /**
     * What a tier costs the household in a year over the standard premium, in
     * today's dollars: the extra Part B and the Part D surcharge, each month,
     * for each person.
     *
     * @param  array<string, mixed>  $world
     */
    public function irmaaSurcharge(int $tier, array $world): float
    {
        [, $partB, $partD] = $world['irmaa'][$tier];

        return ($partB - $world['irmaa'][0][1] + $partD) * 12 * $world['persons'];
    }

    /**
     * The income tax whoever inherits the traditional balance pays on it, in
     * today's dollars. See the class comment for how it is drawn.
     */
    private function heirTax(ConversionStrategy $strategy, float $traditional): float
    {
        if ($strategy->heir_is_charity || $traditional <= 0) {
            return 0.0;
        }

        $income = $strategy->heir_income ?? 0.0;

        // The plain calculator, not the profile's: the heir has the built-in
        // deduction, not the deduction of the person they inherit from.
        return self::INHERITED_YEARS * ($this->tax->tax($income + $traditional / self::INHERITED_YEARS, 'single') - $this->tax->tax($income, 'single'));
    }

    /**
     * The long-term capital gains tax on the growth left in the taxable
     * bucket, in today's dollars, as the plan's owner would pay it.
     *
     * Realised in ten equal parts, on the owner's own filing status,
     * deduction and capital gains brackets, stacked on top of the income
     * they have in the last year of the plan (conversions apart) and any
     * gains already in it. Federal only, like the heirs' tax beside it.
     *
     * It is the owner's tax, not an heir's, on purpose (the user's call,
     * 2026-10-03): the figure is what the owner would pay to draw on the
     * money. Dividends and sales are taxed along the way since 2026-12-09,
     * so it is now the gain still unsold at the end and nothing else. The
     * stepped-up basis an heir would get is ignored, and who inherits makes
     * no difference to it. Don't "correct" it to zero: since 2026-12-10 the
     * stepped-up case is reported beside it (`inheritable_stepped_up`), not
     * instead of it.
     *
     * @param  array<string, mixed>  $world
     * @param  array{ordinary: float, gains: float, age: int}  $income  The owner's final-year income.
     */
    private function gainsTax(array $world, float $gain, array $income): float
    {
        if ($gain <= 0) {
            return 0.0;
        }

        $brackets = $this->tax->capitalGainsBrackets($world['profile']);
        $deduction = $world['federal']->deduction($world['status'], 1.0, $income['age']);

        // Gains fill whatever of the deduction ordinary income left unused,
        // then sit on top of it in the brackets.
        $taxableOrdinary = max(0.0, $income['ordinary'] - $deduction);
        $unusedDeduction = max(0.0, $deduction - $income['ordinary']);
        $before = $taxableOrdinary + max(0.0, $income['gains'] - $unusedDeduction);
        $after = $taxableOrdinary + max(0.0, $income['gains'] + $gain / self::INHERITED_YEARS - $unusedDeduction);

        return self::INHERITED_YEARS * ($this->tax->progressive($after, $brackets) - $this->tax->progressive($before, $brackets));
    }

    /**
     * The top of each federal bracket as a taxable income, in today's
     * dollars: the lines a year's taxable income is charted against. Taxable
     * income rather than gross, because the deduction grows at 65 and a
     * gross line would move with it.
     *
     * `label` is the bracket the line is the top of; `above` is the one
     * that begins there, which is what a chart should print on the line —
     * a year sitting over a line named for the bracket beneath it reads as
     * being in that bracket, one too low.
     *
     * @param  array<string, mixed>  $world
     * @return list<array{label: string, above: string, value: float}>
     */
    public function bracketLines(array $world): array
    {
        $lines = [];
        $brackets = $world['federal']->brackets($world['status']);

        foreach ($brackets as $position => [$rate, $ceiling]) {
            if ($ceiling !== null) {
                $lines[] = ['label' => "{$rate}%", 'above' => isset($brackets[$position + 1]) ? "{$brackets[$position + 1][0]}%" : '', 'value' => (float) $ceiling];
            }
        }

        return $lines;
    }

    /**
     * The top of each IRMAA tier, in today's dollars, with what the tier
     * above it costs a year.
     *
     * @param  array<string, mixed>  $world
     * @return list<array{label: string, above: string, value: float, surcharge_above: float}>
     */
    public function irmaaLines(array $world): array
    {
        $lines = [];

        foreach ($world['irmaa'] as $tier => [$ceiling]) {
            if ($ceiling !== null) {
                $lines[] = [
                    'label' => $tier === 0 ? 'No surcharge' : "Tier {$tier}",
                    // The tier that begins at this line, as bracketLines().
                    'above' => 'Tier '.($tier + 1),
                    'value' => (float) $ceiling,
                    'surcharge_above' => round($this->irmaaSurcharge($tier + 1, $world)),
                ];
            }
        }

        return $lines;
    }
}
