<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Actual;
use App\Models\Finance\Flow;
use App\Models\User;

/**
 * An income bucket's page: its one-time incomes year by year, newest first,
 * each at what was recorded for it on Month at a Glance where something was,
 * else at its amount; what the year has brought in and has still to come;
 * and the standalone one-time incomes that could be moved in.
 */
class IncomeBucketBoard
{
    public function __construct(
        private Fleet $fleet,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user, Flow $bucket): array
    {
        $flows = $this->fleet->flows($user);
        $bucket = $flows->firstWhere('id', $bucket->id);
        $items = $bucket->children;
        $actuals = Actual::query()->onlyOwnedBy($user)->whereIn('flow_id', $items->pluck('id'))->get()->groupBy('flow_id');
        $today = today();
        $thisYear = $today->year;

        $rows = $items->map(function (Flow $item) use ($actuals, $today): array {
            $actual = $actuals->has($item->id) ? (float) $actuals[$item->id]->sum('amount') : null;

            return [
                ...$item->props,
                'on' => $item->starts_on?->toDateString(),
                'year' => $item->starts_on?->year ?? $today->year,
                'is_past' => $item->is_past,
                'actual' => $actual,
                // What it came to: what was recorded, or failing that the amount.
                'counted' => $actual ?? $item->amount,
            ];
        })->sortByDesc('on')->values();

        $thisYears = $rows->where('year', $thisYear);
        $received = $thisYears->where('is_past', true);

        return [
            'bucket' => $bucket->props,
            'years' => $rows->groupBy('year')->sortKeysDesc()->map(fn (Collection $year, int $number): array => [
                'year' => $number,
                'total' => round((float) $year->sum('counted'), 2),
                'count' => $year->count(),
                'items' => $year->values()->all(),
            ])->values()->all(),
            'summary' => [
                'year' => $thisYear,
                'year_total' => round((float) $thisYears->sum('counted'), 2),
                'received' => round((float) $received->sum('counted'), 2),
                'received_count' => $received->count(),
                'to_come' => round((float) $thisYears->where('is_past', false)->sum('counted'), 2),
                'to_come_count' => $thisYears->where('is_past', false)->count(),
                'average' => $rows->isEmpty() ? null : round((float) $rows->avg('counted'), 2),
                'count' => $rows->count(),
            ],
            // A new item starts as the last one was: same category and tax.
            'last_item' => $rows->first() ? collect($rows->first())->only(['category', 'taxation', 'taxed_portion', 'name', 'amount'])->all() : null,
            // One-time incomes standing on their own, which could be moved in.
            'candidates' => $flows->filter(fn (Flow $flow): bool => $flow->canJoinBucket($bucket))
                ->sortByDesc(fn (Flow $flow): string => $flow->starts_on?->toDateString() ?? '')
                ->map(fn (Flow $flow): array => [
                    'id' => $flow->id,
                    'name' => $flow->name,
                    'amount' => $flow->amount,
                    'on' => $flow->starts_on?->toDateString(),
                    'category_label' => $flow->category_label,
                ])->values()->all(),
        ];
    }
}
