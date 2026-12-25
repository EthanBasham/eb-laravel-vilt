<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\CardReward;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;

/**
 * What credit cards pay back on the expenses charged to them.
 *
 * Each charged expense earns its rate (Flow::cashback_percent): a rate of
 * its own, a bonus category's, or the card's base rate. A bonus category
 * with a cap earns its rate only on spending up to the cap in its period;
 * past it, the card's base rate. Spending is taken as spread evenly over the
 * year, so a $1,500 quarterly cap is a $6,000 yearly one, and when the
 * category's expenses together run past it, each earns the bonus on the
 * same share of itself.
 *
 * Amounts are today's run rate (Flow::current_monthly_amount), as on
 * Income & expenses. `shares()` gives each expense's rate after caps, as a
 * fraction, for anything that walks charges month by month: FleetLedger
 * and CardStatements.
 */
class CardRewards
{
    /**
     * Each card's charged expenses with what they earn, and the card's totals.
     * One-time charges and expenses that are over are neither listed nor
     * counted, even one that ended earlier this month. Nor are the card's own
     * fees, which earn nothing: CardBoard lists those.
     *
     * @param  Collection<int, Flow>  $leaves  Fleet::flowLeaves(): every flow carrying an amount of its own.
     * @return array{rows: list<array<string, mixed>>, monthly_spend: float, monthly_cashback: float, annual_spend: float, annual_cashback: float, effective_rate: float|null, caps: list<array<string, mixed>>}
     */
    public function forCard(Holding $card, Collection $leaves): array
    {
        $charges = $this->chargesOn($card, $leaves)->reject(fn (Flow $flow): bool => $flow->frequency === 'once' || $flow->is_past || $flow->holding_id === $card->id);
        $factors = $this->capFactors($card, $charges);

        $rows = $charges->map(function (Flow $flow) use ($card, $factors): array {
            $monthly = $flow->current_monthly_amount;
            $rate = $this->rateAfterCap($flow, $card, $factors);

            return [
                'id' => $flow->id,
                'parent_id' => $flow->parent_id,
                'name' => $flow->name,
                'parent_name' => $flow->parent?->name,
                'category' => $flow->category,
                'category_label' => $flow->category_label,
                'frequency_label' => config("finance.frequencies.{$flow->frequency}.label", $flow->frequency),
                'monthly_amount' => round($monthly, 2),
                'cashback_source' => $flow->cashback_source,
                'card_reward_id' => $flow->cashback_source === 'category' ? $flow->card_reward_id : null,
                'card_reward_name' => $flow->cashback_source === 'category' ? $flow->cardReward->name : null,
                'cashback_percent' => $flow->cashback_percent,
                // What it earns once a capped category's limit is counted.
                'effective_percent' => round($rate, 3),
                'is_capped' => $rate < $flow->cashback_percent - 0.0005,
                'monthly_cashback' => round($monthly * $rate / 100, 2),
                'annual_cashback' => round($monthly * 12 * $rate / 100, 2),
                'flow' => $flow->props,
            ];
        })->sortByDesc('monthly_cashback')->values();

        $monthlySpend = (float) $rows->sum('monthly_amount');
        $monthlyCashback = (float) $charges->sum(fn (Flow $flow): float => $flow->current_monthly_amount * $this->rateAfterCap($flow, $card, $factors) / 100);

        return [
            'rows' => $rows->all(),
            'monthly_spend' => round($monthlySpend, 2),
            'monthly_cashback' => round($monthlyCashback, 2),
            'annual_spend' => round($monthlySpend * 12, 2),
            'annual_cashback' => round($monthlyCashback * 12, 2),
            'effective_rate' => $monthlySpend > 0 ? round($monthlyCashback / $monthlySpend * 100, 2) : null,
            'caps' => $card->cardRewards->filter(fn (CardReward $reward): bool => $reward->annual_cap !== null)
                ->map(function (CardReward $reward) use ($charges): array {
                    $spend = (float) $charges->filter(fn (Flow $flow): bool => $flow->cashback_source === 'category' && $flow->card_reward_id === $reward->id)->sum->current_monthly_amount * 12;

                    return [
                        'id' => $reward->id,
                        'name' => $reward->name,
                        'annual_cap' => round($reward->annual_cap, 2),
                        'annual_spend' => round($spend, 2),
                        'used' => $reward->annual_cap > 0 ? round(min(100.0, $spend / $reward->annual_cap * 100), 1) : 100.0,
                        'is_over' => $spend > $reward->annual_cap,
                    ];
                })->values()->all(),
        ];
    }

    /**
     * The share of each charged expense that comes back, after caps, as a
     * fraction (0.02 for 2%), keyed by flow id. Only expenses charged to a
     * card with something to pay back are listed.
     *
     * @param  Collection<int, Flow>  $leaves
     * @param  Collection<int, Holding>  $cards
     * @return array<int, float>
     */
    public function shares(Collection $leaves, Collection $cards): array
    {
        $shares = [];

        foreach ($cards as $card) {
            $charges = $this->chargesOn($card, $leaves);
            $factors = $this->capFactors($card, $charges);

            foreach ($charges as $flow) {
                $rate = $this->rateAfterCap($flow, $card, $factors);

                if ($rate > 0) {
                    $shares[$flow->id] = $rate / 100;
                }
            }
        }

        return $shares;
    }

    /**
     * Expenses that would earn more on another card, or in another of their
     * card's categories, or that are charged to no card at all though one
     * would pay them something: the best a card offers for their expense
     * category (a bonus category tied to it, else the card's base rate)
     * against what they earn now. Both rates count caps, as what this one
     * expense adds to each card: a bonus with its cap already used up pays
     * the base rate. Each is judged on its own, so several moved into the
     * room one cap has left gain less than their sum.
     * A card's own fee earns nothing anywhere, so it is never one.
     * Those marked as unable to go on a card, and on none, are left out, or
     * with `$excluded` are the only ones given.
     * Largest yearly gain first.
     *
     * @param  Collection<int, Flow>  $leaves
     * @param  Collection<int, Holding>  $cards
     * @return list<array<string, mixed>>
     */
    public function suggestions(Collection $leaves, Collection $cards, float $threshold = 0.25, bool $excluded = false): array
    {
        if ($cards->isEmpty()) {
            return [];
        }

        $categorySpend = $this->categorySpend($leaves);

        return $this->chargeable($leaves)
            ->filter(fn (Flow $flow): bool => ($flow->is_not_for_cards && $flow->charged_card_id === null) === $excluded)
            ->map(function (Flow $flow) use ($cards, $categorySpend): ?array {
                $best = $this->bestFor($flow, $cards, $categorySpend);
                $reward = $flow->cashback_source === 'category' ? $flow->cardReward : null;
                $now = $reward === null ? $flow->cashback_percent : $this->rateIn($reward, $flow->charged_card, $flow, $categorySpend);

                if ($best === null || $best['rate'] <= $now) {
                    return null;
                }

                return [
                    'flow_id' => $flow->id,
                    'name' => $flow->name,
                    'category_label' => $flow->category_label,
                    'is_essential' => $flow->is_essential,
                    'monthly_amount' => round($flow->current_monthly_amount, 2),
                    'card_name' => $flow->charged_card?->name,
                    'reward_name' => $reward?->name,
                    'percent' => round($now, 2),
                    'is_capped' => $reward !== null && $now < $reward->rate - 0.0005,
                    'best_card_id' => $best['card']->id,
                    'best_card_name' => $best['card']->name,
                    'best_reward_name' => $best['reward']?->name,
                    'best_percent' => round($best['rate'], 2),
                    'best_is_capped' => $best['reward'] !== null && $best['rate'] < $best['reward']->rate - 0.0005,
                    'annual_gain' => round($flow->current_monthly_amount * 12 * ($best['rate'] - $now) / 100, 2),
                ];
            })
            ->filter(fn (?array $suggestion): bool => $suggestion !== null && $threshold <= $suggestion['best_percent'] - $suggestion['percent'])
            ->sortByDesc('annual_gain')
            ->values()
            ->all();
    }

    /**
     * The expenses a card could be charged: running now, with an amount of
     * their own, and neither a loan's escrow nor a card's own fee.
     *
     * @param  Collection<int, Flow>  $leaves
     * @return Collection<int, Flow>
     */
    public function chargeable(Collection $leaves): Collection
    {
        return $leaves->filter(fn (Flow $flow): bool => $flow->direction === 'expense' && ! $flow->is_escrow && ! $flow->is_compound && ! $flow->is_card_fee && $flow->current_monthly_amount > 0)->values();
    }

    /**
     * The best rate any card gives an expense of its category, with the card
     * and the bonus category that give it (null for the base rate). Given
     * what each category is charged already (categorySpend()), a bonus is
     * worth what the room under its cap leaves of it; without, its full rate.
     *
     * @param  Collection<int, Holding>  $cards
     * @param  array<int, float>|null  $categorySpend
     * @return array{card: Holding, reward: CardReward|null, rate: float}|null
     */
    public function bestFor(Flow $flow, Collection $cards, ?array $categorySpend = null): ?array
    {
        $best = null;

        foreach ($cards as $card) {
            $options = collect([['card' => $card, 'reward' => null, 'rate' => (float) $card->cashback_rate]])
                ->concat($card->cardRewards->where('flow_category', $flow->category)
                    ->map(fn (CardReward $reward): array => ['card' => $card, 'reward' => $reward, 'rate' => $categorySpend === null ? $reward->rate : $this->rateIn($reward, $card, $flow, $categorySpend)]));

            foreach ($options as $option) {
                if ($best === null || $option['rate'] > $best['rate']) {
                    $best = $option;
                }
            }
        }

        return $best !== null && $best['rate'] > 0 ? $best : null;
    }

    /**
     * What is charged to each bonus category a year, by CardReward id.
     *
     * @param  Collection<int, Flow>  $leaves
     * @return array<int, float>
     */
    public function categorySpend(Collection $leaves): array
    {
        return $leaves->filter(fn (Flow $flow): bool => $flow->cashback_source === 'category' && ! $flow->is_escrow)
            ->groupBy('card_reward_id')
            ->map(fn (Collection $flows): float => (float) $flows->sum->current_monthly_amount * 12)
            ->all();
    }

    /**
     * The rate an expense earns in a bonus category once everything else
     * charged there has had its share of the cap: the bonus on what fits in
     * the room left and the card's base rate on the rest.
     *
     * @param  array<int, float>  $categorySpend
     */
    private function rateIn(CardReward $reward, Holding $card, Flow $flow, array $categorySpend): float
    {
        $spend = $flow->current_monthly_amount * 12;

        if ($reward->annual_cap === null || $spend <= 0) {
            return $reward->rate;
        }

        $isHere = $flow->cashback_source === 'category' && $flow->card_reward_id === $reward->id;
        $room = max(0.0, $reward->annual_cap - (($categorySpend[$reward->id] ?? 0.0) - ($isHere ? $spend : 0.0)));
        $within = min(1.0, $room / $spend);

        return $reward->rate * $within + (float) $card->cashback_rate * (1 - $within);
    }

    /**
     * The expenses charged to a card: leaves, so a household expense's items
     * each count, and a compound flow is never counted with them.
     *
     * @param  Collection<int, Flow>  $leaves
     * @return Collection<int, Flow>
     */
    public function chargesOn(Holding $card, Collection $leaves): Collection
    {
        return $leaves->filter(fn (Flow $flow): bool => $flow->charged_card_id === $card->id && ! $flow->is_escrow)->values();
    }

    /**
     * For each capped bonus category, the share of its spending that is
     * within the cap: 1 when it never reaches it. Keyed by CardReward id.
     *
     * @param  Collection<int, Flow>  $charges
     * @return array<int, float>
     */
    private function capFactors(Holding $card, Collection $charges): array
    {
        $factors = [];

        foreach ($card->cardRewards as $reward) {
            if ($reward->annual_cap === null) {
                continue;
            }

            $spend = (float) $charges->filter(fn (Flow $flow): bool => $flow->cashback_source === 'category' && $flow->card_reward_id === $reward->id)->sum->current_monthly_amount * 12;
            $factors[$reward->id] = $spend > $reward->annual_cap ? $reward->annual_cap / $spend : 1.0;
        }

        return $factors;
    }

    /**
     * An expense's rate once its category's cap is counted: the bonus on the
     * share within the cap and the card's base rate on the rest.
     *
     * @param  array<int, float>  $factors
     */
    private function rateAfterCap(Flow $flow, Holding $card, array $factors): float
    {
        $rate = $flow->cashback_percent;

        if ($flow->cashback_source !== 'category' || ! isset($factors[$flow->card_reward_id])) {
            return $rate;
        }

        $within = $factors[$flow->card_reward_id];

        return $rate * $within + (float) $card->cashback_rate * (1 - $within);
    }
}
