<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\BalanceUpdate;
use App\Models\Finance\FollowedPlan;
use App\Models\Finance\Holding;
use App\Models\Finance\OperationPlan;
use App\Models\User;

/**
 * How the household is doing against the Operation Plan it follows: each
 * month's last balance update, and today's balances, set against what the plan
 * expected on that day when it was followed (FollowedPlan).
 *
 * An engine run counts the year it starts in as a whole one, whatever the
 * date. Someone who follows a plan in November has not a year's saving to
 * come by New Year, so what the part gone would have added is taken off, with
 * its growth, from every year. What has a date is not spread so: a scenario or
 * a one-time amount still to come is all to come, and one gone by all gone.
 */
class PlanTracker
{
    /** How many months past today the page looks ahead. */
    private const AHEAD = 12;

    public function __construct(
        private Fleet $fleet,
        private OperationPlanBoard $plans,
    ) {}

    /** Follows a plan from now, in place of whichever was followed before. */
    public function follow(User $user, OperationPlan $plan): FollowedPlan
    {
        $forecast = $this->plans->forecast($user, $plan);
        $now = now();
        $left = $now->diffInSeconds($now->copy()->endOfYear()) / $now->copy()->startOfYear()->diffInSeconds($now->copy()->endOfYear());
        $prices = 1 + $forecast['inflation_rate'] / 100;
        $growth = 1 + $forecast['growth_rate'] / 100;

        $path = function (string $figure, float $opening) use ($forecast, $left, $prices, $growth): array {
            $expected = [];
            $even = $forecast['even'][$figure] * $prices;
            $gone = ($even - $opening) * (1 - $left) + $forecast['behind'][$figure] * $prices - $even;

            foreach ($forecast['rows'] as $step => $row) {
                // Out of today's dollars: a year's end is in the prices of the next.
                $ending = $row[$figure] * $prices ** ($step + 1);
                $expected[$row['year']] = round($ending - $gone * $growth ** $step, 2);
            }

            return $expected;
        };

        return FollowedPlan::query()->updateOrCreate(['user_id' => $user->id], [
            'operation_plan_id' => $plan->id,
            'name' => $plan->name,
            'followed_at' => $now,
            'opening_money' => $forecast['opening_money'],
            'opening_net_worth' => $forecast['opening_net_worth'],
            'money' => array_map(fn (float $amount): float => max(0.0, $amount), $path('money', $forecast['opening_money'])),
            'net_worth' => $path('net_worth', $forecast['opening_net_worth']),
            'spread' => array_map(fn (array $row, array $markets): array => $row['money'] > 0
                ? [round($markets['p10'] / $row['money'], 4), round($markets['p90'] / $row['money'], 4)]
                : [1.0, 1.0], $forecast['rows'], $forecast['balances']),
        ]);
    }

    /**
     * What the page shows, or null with no plan followed.
     *
     * @return array<string, mixed>|null
     */
    public function for(User $user): ?array
    {
        $followed = FollowedPlan::query()->onlyOwnedBy($user)->with('operationPlan')->first();

        if ($followed === null) {
            return null;
        }

        $months = $this->months($user, $followed);

        return [
            'plan_id' => $followed->operation_plan_id,
            'name' => $followed->name,
            'followed_on' => $followed->followed_at->toDateString(),
            'is_edited' => $followed->is_edited,
            // Newest first, today's at the top.
            'months' => $months->reverse()->values(),
            'path' => $this->path($followed, $months),
        ];
    }

    /**
     * Each month since with a balance update, the last of it, and today.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function months(User $user, FollowedPlan $followed): Collection
    {
        $holdings = $this->fleet->holdings($user);
        $isMoney = Holding::query()->onlyOwnedBy($user)->with('parent')->get()->filter(OperationPlanBoard::isMoney(...))->pluck('id')->flip();

        $kept = BalanceUpdate::query()->onlyOwnedBy($user)->where('taken_at', '>=', $followed->followed_at)->where('taken_at', '<', now()->startOfMonth())
            ->inDefaultOrder()->with('lines')->get()
            ->keyBy(fn (BalanceUpdate $update): string => $update->taken_at->format('Y-m'))
            ->map(function (BalanceUpdate $update) use ($followed, $isMoney): ?array {
                $assets = $update->lines->where('side', 'asset');

                // An account since deleted may have been money or not, so
                // that month's money cannot be told.
                return $this->measured($followed, $update->taken_at, $update->net_worth, $assets->contains('holding_id', null) || $assets->isEmpty()
                    ? null
                    : (float) $assets->filter(fn ($line): bool => $isMoney->has($line->holding_id))->sum('balance'));
            });

        return $kept->values()->push([
            ...$this->measured($followed, now(), $this->fleet->totals($holdings)['net_worth'], (float) $this->fleet->leaves($holdings)->filter(OperationPlanBoard::isMoney(...))->sum->value) ?? [],
            'is_today' => true,
        ])->filter(fn (?array $month): bool => isset($month['on']))->values();
    }

    /**
     * What was had at a moment beside what was expected, or null past the
     * plan's end.
     *
     * @return array<string, mixed>|null
     */
    private function measured(FollowedPlan $followed, Carbon $at, float $netWorth, ?float $money): ?array
    {
        $expected = $followed->expectedAt($at, 'net_worth');

        if ($expected === null) {
            return null;
        }

        $against = fn (float $expected, float $actual): array => ['expected' => round($expected), 'actual' => round($actual), 'gap' => round($actual - $expected)];
        $markets = $followed->marketsAt($at);

        return [
            'on' => $at->toDateString(),
            'x' => self::monthOf($at),
            'is_today' => false,
            'net_worth' => $against($expected, $netWorth),
            'money' => $money === null ? null : [
                ...$against($followed->expectedAt($at, 'money'), $money),
                // Within what good and bad markets alone would explain: a dollar's rounding aside.
                'is_usual' => $markets === null ? null : $money >= $markets['low'] - 1 && $money <= $markets['high'] + 1,
            ],
        ];
    }

    /**
     * The money expected, with its spread, from the day the plan was followed
     * to a year from now: each month's end, and each day measured.
     *
     * @param  Collection<int, array<string, mixed>>  $months
     * @return list<array{x: float, p10: float, p50: float, p90: float}>
     */
    private function path(FollowedPlan $followed, Collection $months): array
    {
        $start = $followed->followed_at->copy();
        $ends = collect(range(0, (int) $start->copy()->startOfMonth()->diffInMonths(now()->startOfMonth()) + self::AHEAD))
            ->map(fn (int $month): Carbon => $start->copy()->startOfMonth()->addMonths($month)->endOfMonth());

        return $ends->push($start)
            ->concat($months->map(fn (array $month): Carbon => $month['is_today'] ? now() : Carbon::parse($month['on'])->endOfDay()))
            ->unique(fn (Carbon $at): string => (string) self::monthOf($at))
            ->sortBy->getTimestamp()
            ->map(function (Carbon $at) use ($followed): ?array {
                $at = $at->max($followed->followed_at);
                $markets = $followed->marketsAt($at);

                return $markets === null ? null : ['x' => self::monthOf($at), 'p10' => round($markets['low']), 'p50' => round($followed->expectedAt($at, 'money')), 'p90' => round($markets['high'])];
            })
            ->filter()->values()->all();
    }

    /** A day as months since year nought, for a chart: a whole number is a month's end. */
    private static function monthOf(Carbon $at): float
    {
        return round($at->year * 12 + $at->month - 1 + $at->day / $at->daysInMonth, 3);
    }
}
