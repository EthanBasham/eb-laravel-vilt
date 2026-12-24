<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\CardReward;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;

/**
 * Whether a credit card is worth keeping: what it pays back after its fees
 * and credits, against what the same spending would earn on the user's next
 * best card.
 *
 * Moved to another card, each expense earns the best that card has for its
 * category, within what its own spending leaves of a cap. The other card's
 * fees and credits are left out: they are the same either way. A card whose
 * cashback was never filled in is named, not compared as if it paid none.
 */
class CardComparison
{
    public function __construct(
        private CardRewards $rewards,
    ) {}

    /**
     * Null when there is nothing to judge it by.
     *
     * @param  array<string, mixed>  $earned  CardRewards::forCard() for the card.
     * @param  Collection<int, Flow>  $leaves  Fleet::flowLeaves().
     * @param  Collection<int, Holding>  $cards  Every card, with its bonus categories.
     * @return array<string, mixed>|null
     */
    public function for(Holding $card, array $earned, float $annualFees, float $annualCredits, Collection $leaves, Collection $cards): ?array
    {
        if ($earned['rows'] === [] && $annualFees <= 0 && $annualCredits <= 0) {
            return null;
        }

        $moved = $leaves->whereIn('id', collect($earned['rows'])->pluck('id'));
        [$unrated, $rated] = $cards->reject->is($card)->partition(fn (Holding $other): bool => $other->cashback_rate === null && $other->cardRewards->isEmpty());
        $best = $rated
            ->map(fn (Holding $other): array => ['card' => $other, 'earns' => $this->earnedOn($other, $moved, $leaves)])
            ->sortByDesc(fn (array $option): float => array_sum($option['earns']))->first();

        $net = $earned['annual_cashback'] - $annualFees + $annualCredits;
        $elsewhere = $best === null ? 0.0 : array_sum($best['earns']);

        return [
            'other_name' => $best['card']->name ?? null,
            'unrated' => $unrated->map(fn (Holding $other): array => ['id' => $other->id, 'name' => $other->name])->values()->all(),
            'net' => round($net, 2),
            'elsewhere' => round($elsewhere, 2),
            'ahead' => round($net - $elsewhere, 2),
            'rows' => array_map(fn (array $row): array => [
                'id' => $row['id'],
                'name' => $row['name'],
                'here' => $row['annual_cashback'],
                'elsewhere' => round($best['earns'][$row['id']] ?? 0.0, 2),
            ], $earned['rows']),
        ];
    }

    /**
     * What expenses would earn a year on a card, by expense id.
     *
     * @param  Collection<int, Flow>  $moved
     * @param  Collection<int, Flow>  $leaves
     * @return array<int, float>
     */
    private function earnedOn(Holding $card, Collection $moved, Collection $leaves): array
    {
        $used = collect($this->rewards->forCard($card, $leaves)['caps'])->pluck('annual_spend', 'id');
        $base = (float) $card->cashback_rate;
        $earns = [];

        $byReward = $moved->groupBy(fn (Flow $flow): int => $this->rewards->bestFor($flow, collect([$card]))['reward']->id ?? 0);

        foreach ($byReward as $rewardId => $flows) {
            $reward = $card->cardRewards->firstWhere('id', $rewardId);
            $within = $this->shareWithinCap($reward, (float) $flows->sum->current_monthly_amount * 12, (float) ($used[$rewardId] ?? 0.0));

            foreach ($flows as $flow) {
                $rate = $reward === null ? $base : $reward->rate * $within + $base * (1 - $within);
                $earns[$flow->id] = $flow->current_monthly_amount * 12 * $rate / 100;
            }
        }

        return $earns;
    }

    /** The share of more spending that a category's cap has room for. */
    private function shareWithinCap(?CardReward $reward, float $spend, float $used): float
    {
        if ($reward?->annual_cap === null || $spend <= 0) {
            return 1.0;
        }

        return min(1.0, max(0.0, $reward->annual_cap - $used) / $spend);
    }
}
