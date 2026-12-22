<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\Actual;
use App\Models\Finance\Flow;
use App\Models\Finance\Profile;
use App\Models\User;

/**
 * An expense's page: its history of terms (each price, frequency or stretch
 * it ran for, with what changed from the one before and any break between),
 * and every month recorded against any of them on Month at a Glance, planned
 * beside actual, so its average cost and any change in what it really
 * charges can be seen. The terms are flows of their own; see Flow::terms().
 */
class ExpenseBoard
{
    /** How far back the summary's averages look, in months, this one included. */
    private const WINDOW = 12;

    public function __construct(
        private Fleet $fleet,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user, Flow $expense): array
    {
        $flows = $this->fleet->flows($user);
        $leaves = $this->fleet->flowLeaves($flows);
        $inflationRate = Profile::for($user)->inflation_rate;
        $terms = $leaves->where('series_key', $expense->series_key)
            ->sortBy([fn (Flow $a, Flow $b): int => [$a->starts_on?->toDateString() ?? '', $a->id] <=> [$b->starts_on?->toDateString() ?? '', $b->id]])
            ->values();

        $terms->each->recordExactActuals($inflationRate);

        $actuals = Actual::query()->onlyOwnedBy($user)->whereIn('flow_id', $terms->pluck('id'))->orderBy('month')->get();
        $shownId = $terms->pluck('id')->diff($this->fleet->hiddenTermIds($terms))->first();
        $current = $terms->firstWhere('id', $shownId);
        $months = $this->months($terms, $actuals, $inflationRate);

        return [
            'expense' => $current->props,
            'status' => $this->status($current),
            'terms' => $terms->map(fn (Flow $term, int $index): array => [
                ...$term->props,
                ...$this->changeFrom($terms->get($index - 1), $term),
                'recorded' => round((float) $actuals->where('flow_id', $term->id)->sum('amount'), 2),
                'recorded_count' => $actuals->where('flow_id', $term->id)->count(),
            ])->reverse()->values()->all(),
            'years' => $months->groupBy(fn (array $month): string => substr($month['month'], 0, 4))
                ->map(fn (Collection $months, string $year): array => [
                    'year' => (int) $year,
                    'planned' => round((float) $months->sum('planned'), 2),
                    'actual' => $months->whereNotNull('actual')->isEmpty() ? null : round((float) $months->sum('actual'), 2),
                    'months' => $months->reverse()->values()->all(),
                ])->sortKeysDesc()->values()->all(),
            'summary' => $this->summary($terms, $actuals),
            // Other expenses that could be put in its history: none of their
            // dates may fall in one of its terms'.
            'candidates' => $leaves->where('direction', 'expense')
                ->reject(fn (Flow $flow): bool => $flow->series_key === $expense->series_key || $flow->is_escrow)
                ->reject(fn (Flow $flow): bool => $terms->contains(fn (Flow $term): bool => $term->overlaps($flow)))
                ->sortBy([fn (Flow $a, Flow $b): int => [strcasecmp($a->name, $current->name) !== 0, $a->name] <=> [strcasecmp($b->name, $current->name) !== 0, $b->name]])
                ->map(fn (Flow $flow): array => [
                    'id' => $flow->id,
                    'name' => $flow->name,
                    'amount' => $flow->amount,
                    'frequency_label' => $flow->props['frequency_label'],
                    'starts_on' => $flow->starts_on?->toDateString(),
                    'ends_on' => $flow->ends_on?->toDateString(),
                ])->values()->all(),
            // What it can belong to, for editing a term here.
            'holdings' => $this->fleet->flowOwners($user),
        ];
    }

    /**
     * Whether it is running today, stopped (and since when), or yet to
     * start, by the term the listings show.
     *
     * @return array{state: string, on: string|null}
     */
    private function status(Flow $current): array
    {
        return match (true) {
            $current->starts_on?->isAfter(today()) ?? false => ['state' => 'upcoming', 'on' => $current->starts_on->toDateString()],
            $current->is_past => ['state' => 'stopped', 'on' => $current->ends_on?->toDateString() ?? $current->starts_on?->toDateString()],
            default => ['state' => 'running', 'on' => $current->ends_on?->toDateString()],
        };
    }

    /**
     * How a term differs from the one before it: its cost a year (so a move
     * from monthly to annual shows what it saves), whether its frequency
     * changed, and the break between them, in whole months.
     *
     * @return array{change_percent: float|null, yearly_change: float|null, frequency_changed: bool, break_months: int|null}
     */
    private function changeFrom(?Flow $previous, Flow $term): array
    {
        if ($previous === null || $term->frequency === 'once' || $previous->frequency === 'once' || $previous->annual_amount <= 0) {
            return ['change_percent' => null, 'yearly_change' => null, 'frequency_changed' => false, 'break_months' => null];
        }

        $break = $previous->ends_on && $term->starts_on ? (int) $previous->ends_on->copy()->addDay()->diffInMonths($term->starts_on) : null;

        return [
            'change_percent' => round(($term->annual_amount / $previous->annual_amount - 1) * 100, 2),
            'yearly_change' => round($term->annual_amount - $previous->annual_amount, 2),
            'frequency_changed' => $term->frequency !== $previous->frequency,
            'break_months' => $break ?: null,
        ];
    }

    /**
     * Every month from the first with a figure recorded through this one,
     * each with what its terms planned and what was recorded, and how that
     * differs from the month recorded before it — a price that crept up
     * shows there first. Months that planned nothing and recorded nothing
     * are left out.
     *
     * @param  Collection<int, Flow>  $terms
     * @param  Collection<int, Actual>  $actuals
     * @return Collection<int, array<string, mixed>>
     */
    private function months(Collection $terms, Collection $actuals, float $inflationRate): Collection
    {
        if ($actuals->isEmpty()) {
            return collect();
        }

        $byMonth = $actuals->groupBy(fn (Actual $actual): string => $actual->month->format('Y-m'));
        $last = max(now()->startOfMonth(), $actuals->last()->month->copy()->startOfMonth());
        $previous = null;
        $months = collect();

        for ($month = $actuals->first()->month->copy()->startOfMonth(); $month <= $last; $month->addMonth()) {
            $key = $month->format('Y-m');
            $recorded = $byMonth->get($key);
            $planned = round((float) $terms->sum(fn (Flow $term): float => $term->landedIn($month, $inflationRate)), 2);
            $actual = $recorded === null ? null : round((float) $recorded->sum('amount'), 2);

            if ($planned == 0.0 && $actual === null) {
                continue;
            }

            $months->push([
                'month' => $key,
                'planned' => $planned,
                'actual' => $actual,
                // Positive is good news: less went out than planned.
                'variance' => $actual === null ? null : round($planned - $actual, 2),
                'change' => $actual === null || $previous === null ? null : round($actual - $previous, 2),
                'term_id' => $recorded?->first()->flow_id ?? $terms->first(fn (Flow $term): bool => $term->landedIn($month, $inflationRate) != 0.0)?->id,
            ]);

            $previous = $actual ?? $previous;
        }

        return $months;
    }

    /**
     * What it has really cost: over the last twelve months, the total, the
     * average for a month it was running in (so a membership paid yearly is
     * spread over the months it covers), and the average charge recorded;
     * and everything recorded since the first figure.
     *
     * @param  Collection<int, Flow>  $terms
     * @param  Collection<int, Actual>  $actuals
     * @return array<string, mixed>
     */
    private function summary(Collection $terms, Collection $actuals): array
    {
        $from = now()->startOfMonth()->subMonths(self::WINDOW - 1);
        $recent = $actuals->filter(fn (Actual $actual): bool => $actual->month->gte($from));
        $running = collect(range(0, self::WINDOW - 1))
            ->map(fn (int $offset): Carbon => $from->copy()->addMonths($offset))
            ->filter(fn (Carbon $month): bool => $terms->contains(fn (Flow $term): bool => ! ($term->starts_on?->gt($month->copy()->endOfMonth()) ?? false) && ! ($term->ends_on?->lt($month) ?? false)))
            ->count();
        $total = (float) $recent->sum('amount');

        return [
            'window' => self::WINDOW,
            'recent_total' => round($total, 2),
            'recent_count' => $recent->count(),
            'running_months' => $running,
            'monthly_average' => $recent->isEmpty() || $running === 0 ? null : round($total / $running, 2),
            'average_charge' => $recent->isEmpty() ? null : round($total / $recent->count(), 2),
            'recorded_total' => round((float) $actuals->sum('amount'), 2),
            'recorded_count' => $actuals->count(),
            'since' => $actuals->first()?->month->format('Y-m'),
        ];
    }
}
