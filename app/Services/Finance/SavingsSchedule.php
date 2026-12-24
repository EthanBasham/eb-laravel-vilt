<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\SavingsStep;
use App\Models\Finance\SavingsStrategy;

/**
 * What a savings strategy pays into the accounts each working year, in the
 * terms RetirementEngine::run() reads, and what it does to the tax on pay.
 * Nothing is saved.
 *
 * Amounts are the same dollars every year, as an account's own contribution
 * is. A year a step covers part of is shared by the month between it and
 * what the account takes today.
 *
 * An employer's part of a step is what the step says. Left blank, a match
 * shrinks as the household's part does and never grows past today's, the
 * match's own formula not being recorded; anything else an employer pays in
 * stays as it is.
 *
 * Money paid in before tax through a paycheck line moves that line's
 * deduction with it. Where there is no such line, only what a strategy adds
 * to a traditional work plan or an HSA is deducted: today's was never
 * counted as untaxed. A traditional IRA is given no deduction.
 */
class SavingsSchedule
{
    /** Paycheck lines paid in before tax, by the tax they skip: keys of Flow::pretax_shares. */
    private const PRETAX_LINES = ['traditional_401k' => 'income', 'hsa' => 'both'];

    public function __construct(private ContributionLimits $limits) {}

    /**
     * @param  array<string, mixed>  $world  RetirementEngine::world().
     * @param  Collection<int, array<string, mixed>>  $rows  From OutlookBoard::plan(). Left as they are.
     * @param  array<int, float>  $payShares  By year, the share of pay a plan's scenarios leave. 1 where missing.
     * @return array{rows: Collection<int, array<string, mixed>>, years: array<int, array{contributions: array<string, float>, employer_contributions: float, access_yearly: array<string, float>}>}
     */
    public function apply(array $world, Collection $rows, SavingsStrategy $strategy, array $payShares = []): array
    {
        $years = [];
        $paid = [];

        foreach ($this->workingYears($world) as $year) {
            $paid[$year] = $this->paidIn($world, $strategy, $year);
            $figures = [
                'contributions' => array_map(fn (): float => 0.0, $world['contributions']),
                'employer_contributions' => 0.0,
                'access_yearly' => array_map(fn (): float => 0.0, $world['access']['yearly']),
            ];

            foreach ($world['accounts'] as $id => $account) {
                $total = $paid[$year][$id]['own'] + $paid[$year][$id]['employer'];
                $figures['contributions'][$account['bucket']] += $total;
                $figures['employer_contributions'] += $paid[$year][$id]['employer'];

                if ($account['part'] !== null) {
                    $figures['access_yearly'][$account['part']] += $total;
                }
            }

            $years[$year] = $figures;
        }

        return ['rows' => $this->withDeductions($world, $rows, $strategy, $paid, $payShares), 'years' => $years];
    }

    /**
     * What each account takes in the last year of work, by its id. Empty
     * with none left.
     *
     * @param  array<string, mixed>  $world
     * @return array<int, float>
     */
    public function paidAtTheEnd(array $world, SavingsStrategy $strategy): array
    {
        $years = $this->workingYears($world);

        return $years === [] ? [] : array_map(array_sum(...), $this->paidIn($world, $strategy, max($years)));
    }

    /**
     * The first year each kind of account is given more than the IRS lets
     * the household pay in, where a step is what does it. Only what is
     * surely over: a couple is allowed two people's, and an HSA a family's.
     *
     * @param  array<string, mixed>  $world
     * @return list<array{accounts: string, year: int, amount: float, limit: float}>
     */
    public function overLimit(array $world, SavingsStrategy $strategy): array
    {
        $over = [];

        foreach (config('finance.account_projectors') as $kind) {
            $accounts = array_filter($world['accounts'], fn (array $account): bool => $account['type'] === $kind['type']
                && ($kind['plans'] === null || in_array($account['plan_type'], $kind['plans'], true)));
            $limits = is_array($kind['limits']) ? $kind['limits']['family'] : $kind['limits'];

            foreach ($this->workingYears($world) as $year) {
                $steps = $strategy->steps->filter(fn (SavingsStep $step): bool => isset($accounts[$step->holding_id]) && $step->monthsIn($year) > 0);

                if ($steps->isEmpty()) {
                    continue;
                }

                $paid = array_intersect_key($this->paidIn($world, $strategy, $year), $accounts);
                // An employer's money counts against an HSA's limit alone.
                $amount = array_sum(array_column($paid, 'own')) + ($kind['type'] === 'hsa' ? array_sum(array_column($paid, 'employer')) : 0.0);
                $limit = $this->limits->for($limits, $year, [$year - $world['ages']['birth_year']])['total'] * ($kind['type'] === 'hsa' ? 1 : $world['persons']);

                if ($amount > $limit + 1) {
                    $over[] = ['accounts' => $kind['accounts'], 'year' => $year, 'amount' => round($amount), 'limit' => round($limit)];

                    break;
                }
            }
        }

        return $over;
    }

    /**
     * What each account takes over a year, by its id: the household's part
     * and an employer's.
     *
     * @param  array<string, mixed>  $world
     * @return array<int, array{own: float, employer: float}>
     */
    private function paidIn(array $world, SavingsStrategy $strategy, int $year): array
    {
        $steps = $strategy->steps->groupBy('holding_id');

        return array_map(function (int $id) use ($world, $steps, $year): array {
            $today = $world['accounts'][$id];
            $months = 12;
            $paid = ['own' => 0.0, 'employer' => 0.0];

            foreach ($steps->get($id, []) as $step) {
                $covered = $step->monthsIn($year);
                $months -= $covered;
                $kept = $today['own'] > 0 ? min(1.0, $step->monthly_amount / $today['own']) : 1.0;

                $paid['own'] += $covered * $step->monthly_amount;
                $paid['employer'] += $covered * ($step->employer_amount ?? $today['employer'] - $today['match'] * (1 - $kept));
            }

            return ['own' => $paid['own'] + $months * $today['own'], 'employer' => $paid['employer'] + $months * $today['employer']];
        }, array_combine(array_keys($world['accounts']), array_keys($world['accounts'])));
    }

    /**
     * The rows with `pretax_by_year` on the pay whose before-tax deductions
     * the strategy changes, in place of its `pretax` in those years.
     *
     * @param  array<string, mixed>  $world
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<int, array<int, array{own: float, employer: float}>>  $paid  By year, then account.
     * @param  array<int, float>  $payShares
     * @return Collection<int, array<string, mixed>>
     */
    private function withDeductions(array $world, Collection $rows, SavingsStrategy $strategy, array $paid, array $payShares): Collection
    {
        $wages = $rows->filter(fn (array $row): bool => $row['direction'] === 'income' && $row['taxation'] === 'w2' && ! $row['is_one_time']);
        $accounts = array_intersect_key($world['accounts'], array_flip($strategy->steps->pluck('holding_id')->all()));

        if ($wages->isEmpty() || $accounts === []) {
            return $rows;
        }

        $lines = PaycheckLine::query()->whereIn('account_id', array_keys($accounts))->whereIn('type', array_keys(self::PRETAX_LINES))->with('flow')->get()->groupBy('account_id');
        // Each year's pay, by row.
        $pay = $wages->map(fn (array $row): array => array_column($row['series'], 'amount', 'year'));
        $shares = [];

        foreach ($paid as $year => $byAccount) {
            foreach ($accounts as $id => $account) {
                $was = 12 * $account['own'];
                $now = $byAccount[$id]['own'];

                if ($was > 0 && $lines->has($id)) {
                    foreach ($lines[$id] as $line) {
                        if ($line->flow->annual_amount > 0) {
                            $shares[$line->flow_id][$year][self::PRETAX_LINES[$line->type]][] = $line->annual_amount / $line->flow->annual_amount * ($now / $was - 1);
                        }
                    }

                    continue;
                }

                $skips = match (true) {
                    $account['type'] === 'hsa' => 'both',
                    $account['bucket'] === 'deferred' && in_array($account['plan_type'], ['401k', '403b', '457b'], true) => 'income',
                    default => null,
                };
                $added = max(0.0, $now - $was) * ($payShares[$year] ?? 1.0);

                if ($skips === null || $added <= 0) {
                    continue;
                }

                // Out of the year's largest wage.
                $key = $pay->map(fn (array $amounts): float => $amounts[$year] ?? 0.0)->sortDesc()->keys()->first();
                $wage = $pay[$key][$year] ?? 0.0;

                if ($wage > 0) {
                    $shares[$rows[$key]['id']][$year][$skips][] = $added / $wage;
                }
            }
        }

        return $rows->map(function (array $row) use ($shares): array {
            foreach ($shares[$row['id']] ?? [] as $year => $changes) {
                foreach (['income', 'both'] as $kind) {
                    $row['pretax_by_year'][$year][$kind] = min(1.0, max(0.0, ($row['pretax'][$kind] ?? 0.0) + array_sum($changes[$kind] ?? [])));
                }
            }

            return $row;
        });
    }

    /**
     * @param  array<string, mixed>  $world
     * @return list<int>
     */
    private function workingYears(array $world): array
    {
        $ages = $world['ages'];
        $last = min($ages['last'], $ages['retirement'] - 1);

        return $ages['now'] > $last ? [] : range($ages['birth_year'] + $ages['now'], $ages['birth_year'] + $last);
    }
}
