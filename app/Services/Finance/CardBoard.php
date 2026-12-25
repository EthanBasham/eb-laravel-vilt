<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\CardCredit;
use App\Models\Finance\CardReward;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\User;

/**
 * A credit card's part of its holding page: its bonus categories, the
 * expenses charged to it and the cashback they earn, its own fees, its next
 * statements and what autopay takes for them, and when to buy and when to pay.
 *
 * Also what every card earns between them, for Income & expenses, and the
 * Card rewards page: each card, and the best one for each expense.
 */
class CardBoard
{
    public function __construct(
        private Fleet $fleet,
        private CardRewards $rewards,
        private CardStatements $statements,
        private CardActivity $activity,
        private CardComparison $comparison,
        private CardOffers $offers,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user, Holding $card): array
    {
        $profile = Profile::for($user);
        $flows = $this->fleet->flows($user);
        $leaves = $this->fleet->flowLeaves($flows);
        $cards = $this->cards($user);
        $card->load(['cardRewards', 'cardCredits', 'cardOffers', 'rewardsAccount', 'paymentAccount']);

        $rewards = $this->rewards->forCard($card, $leaves);
        $statements = $this->statements->upcoming($card, $leaves, $profile);
        $chargedIds = collect($rewards['rows'])->pluck('id');
        $payments = $this->paymentsByFlow($user);
        $fees = $flows->filter(fn (Flow $flow): bool => $flow->is_card_fee && $flow->holding_id === $card->id && ! $flow->is_past)->values();
        $monthlyFees = (float) $fees->sum->current_monthly_amount;
        $annualCredits = (float) $card->cardCredits->sum->annual_amount;
        $isLinked = $this->activity->isLinked($card);

        return [
            'rewards' => $card->cardRewards->map(fn (CardReward $reward): array => [
                ...$reward->props,
                'charges_count' => collect($rewards['rows'])->where('card_reward_id', $reward->id)->count(),
            ])->values()->all(),
            ...$rewards,
            // What the card itself costs, the credits that offset it, and what its cashback comes to after both.
            'fees' => $fees->map(fn (Flow $fee): array => [...$fee->props, 'next_on' => $this->nextLandingOf($fee, $profile)])->all(),
            'annual_fees' => round($monthlyFees * 12, 2),
            'credits' => $card->cardCredits->map(fn (CardCredit $credit): array => $credit->props)->all(),
            'annual_credits' => round($annualCredits, 2),
            'net_annual_cashback' => round($rewards['annual_cashback'] - $monthlyFees * 12 + $annualCredits, 2),
            'comparison' => $this->comparison->for($card, $rewards, $monthlyFees * 12, $annualCredits, $leaves, $cards),
            'offers' => $this->offers->running($card, $leaves, $profile, $rewards['monthly_spend'], $isLinked),
            'apr' => $card->aprOn(today()),
            // This statement so far, from the bank. Null on a card not matched to one.
            'activity' => $isLinked
                ? $this->activity->statement($card, $leaves, $profile, $chargedIds->all(), Carbon::parse($statements[0]['opens_on']), Carbon::parse($statements[0]['closes_on']))
                : null,
            'statements' => $statements,
            'insights' => $this->statements->insights($card, $statements, $rewards['monthly_spend']),
            // Expenses that would earn more here than where they are now, or
            // in another category when they are already on this card. First,
            // those the bank shows are charged here already.
            'suggestions' => collect($this->rewards->suggestions($leaves, $cards))
                ->where('best_card_id', $card->id)
                ->reject(fn (array $suggestion): bool => $chargedIds->contains($suggestion['flow_id']) && $suggestion['best_reward_name'] === null)
                ->map(fn (array $suggestion): array => [
                    ...$suggestion,
                    'is_on_card' => $chargedIds->contains($suggestion['flow_id']),
                    'evidence' => $this->evidenceFor($card, $payments->get($suggestion['flow_id'], collect())),
                ])
                ->sortByDesc(fn (array $suggestion): bool => ! $suggestion['is_on_card'] && ($suggestion['evidence']['is_all_here'] ?? false))
                ->values()->all(),
            // Those said to be unable to go on a card, to bring back.
            'excluded_suggestions' => collect($this->rewards->suggestions($leaves, $cards, excluded: true))
                ->where('best_card_id', $card->id)
                ->map(fn (array $suggestion): array => ['flow_id' => $suggestion['flow_id'], 'name' => $suggestion['name']])
                ->values()->all(),
            // Charges with no autopay pile up as debt.
            'is_carrying' => ! $card->is_autopaid && $card->contribution < $rewards['monthly_spend'] + $monthlyFees,
        ];
    }

    /**
     * What every card pays back between them, for Income & expenses. Null
     * with no card.
     *
     * @param  Collection<int, Flow>  $flows  Fleet::flows().
     * @return array{monthly_cashback: float, annual_cashback: float}|null
     */
    public function summary(User $user, Collection $flows): ?array
    {
        $cards = $this->cards($user);

        if ($cards->isEmpty()) {
            return null;
        }

        $leaves = $this->fleet->flowLeaves($flows);
        $cashback = (float) $cards->sum(fn (Holding $card): float => $this->rewards->forCard($card, $leaves)['monthly_cashback']);

        return [
            'monthly_cashback' => round($cashback, 2),
            'annual_cashback' => round($cashback * 12, 2),
        ];
    }

    /**
     * Card rewards: what each card earns, the expenses that would earn more
     * on another card or on any card, those best left where they are, and
     * those said to be unable to go on one.
     *
     * @return array<string, mixed>
     */
    public function overview(User $user): array
    {
        $leaves = $this->fleet->flowLeaves($this->fleet->flows($user));
        $cards = $this->cards($user);
        $byId = $cards->keyBy('id');
        $flows = $leaves->keyBy('id');
        $payments = $this->paymentsByFlow($user);
        $earned = $cards->mapWithKeys(fn (Holding $card): array => [$card->id => $this->rewards->forCard($card, $leaves)]);

        $suggestions = collect($this->rewards->suggestions($leaves, $cards))->map(fn (array $suggestion): array => [
            ...$suggestion,
            ...$this->placeOf($flows[$suggestion['flow_id']]),
            'is_on_card' => $flows[$suggestion['flow_id']]->charged_card_id === $suggestion['best_card_id'],
            'evidence' => $this->evidenceFor($byId[$suggestion['best_card_id']], $payments->get($suggestion['flow_id'], collect())),
        ]);
        $settled = $earned->flatMap(fn (array $rewards, int $cardId): array => array_map(fn (array $row): array => [
            ...collect($row)->only(['id', 'name', 'category_label', 'monthly_amount', 'card_reward_name', 'effective_percent', 'is_capped', 'annual_cashback'])->all(),
            ...$this->placeOf($flows[$row['id']]),
            'card_name' => $byId[$cardId]->name,
        ], $rewards['rows']))->whereNotIn('id', $suggestions->pluck('flow_id'));

        $monthlySpend = (float) $earned->sum('monthly_spend');
        $annualCashback = (float) $earned->sum('annual_cashback');
        $chargeable = $this->rewards->chargeable($leaves)->reject(fn (Flow $flow): bool => $flow->is_not_for_cards && $flow->charged_card_id === null);

        return [
            'summary' => [
                'annual_cashback' => round($annualCashback, 2),
                'effective_rate' => $monthlySpend > 0 ? round($annualCashback / ($monthlySpend * 12) * 100, 2) : null,
                'annual_gain' => round((float) $suggestions->sum('annual_gain'), 2),
                'uncharged' => round((float) $chargeable->whereNull('charged_card_id')->sum->current_monthly_amount, 2),
                'chargeable' => round((float) $chargeable->sum->current_monthly_amount, 2),
            ],
            'cards' => $cards->map(fn (Holding $card): array => [
                'id' => $card->id,
                'name' => $card->name,
                'cashback_rate' => $card->cashback_rate,
                'rewards' => $card->cardRewards->map(fn (CardReward $reward): array => ['id' => $reward->id, 'name' => $reward->name, 'rate' => $reward->rate])->values()->all(),
                'over_caps' => array_values(array_filter($earned[$card->id]['caps'], fn (array $cap): bool => $cap['is_over'])),
                ...collect($earned[$card->id])->only(['monthly_spend', 'annual_cashback', 'effective_rate'])->all(),
            ])->values()->all(),
            'moves' => $suggestions->whereNotNull('card_name')->values()->all(),
            'additions' => $suggestions->whereNull('card_name')->values()->all(),
            'settled' => $settled->sortByDesc('annual_cashback')->values()->all(),
            'excluded' => $this->rewards->chargeable($leaves)
                ->filter(fn (Flow $flow): bool => $flow->is_not_for_cards && $flow->charged_card_id === null)
                ->map(fn (Flow $flow): array => ['id' => $flow->id, 'name' => $flow->name, 'category_label' => $flow->category_label, 'monthly_amount' => round($flow->current_monthly_amount, 2), ...$this->placeOf($flow)])
                ->values()->all(),
        ];
    }

    /**
     * What an expense is part of, and the account that pays it off a card.
     *
     * @return array{part_of: string|null, account_name: string|null}
     */
    private function placeOf(Flow $flow): array
    {
        return [
            'part_of' => $flow->parent?->name ?? $flow->holding?->name,
            'account_name' => $flow->account?->name ?? $flow->parent?->account?->name,
        ];
    }

    /**
     * The day a fee is next charged, from today and within a year of its
     * start; null when it lands on no day of its own.
     */
    private function nextLandingOf(Flow $fee, Profile $profile): ?string
    {
        $from = today()->max($fee->starts_on ?? today());
        $month = $from->copy()->startOfMonth();

        for ($i = 0; $i <= 12; $i++, $month->addMonth()) {
            $next = collect($fee->occurrencesIn($month, $profile->inflation_rate, $profile->retirement_year))
                ->pluck('on')->filter(fn (?string $on): bool => $on !== null && $on >= $from->toDateString())->min();

            if ($next !== null) {
                return $next;
            }
        }

        return null;
    }

    /**
     * The past year's approved charges by the expense they were for, newest
     * first. A split charge is under each of its expenses. Unreviewed ones
     * are left out: what they were for is only a guess.
     *
     * @return Collection<int, Collection<int, BankTransaction>>
     */
    private function paymentsByFlow(User $user): Collection
    {
        return BankTransaction::query()->onlyOwnedBy($user)
            ->where('status', 'approved')->whereNull('removed_at')->where('amount', '>', 0)->where('on', '>=', today()->subYear()->toDateString())
            ->with(['account.holding', 'transactionMatch.lines'])->inDefaultOrder()->get()->toBase()
            ->flatMap(fn (BankTransaction $charge): Collection => collect($charge->flow_id !== null ? [$charge->flow_id] : $charge->transactionMatch?->lines->pluck('flow_id'))
                ->unique()->map(fn (int $flowId): array => ['flow_id' => $flowId, 'charge' => $charge]))
            ->groupBy('flow_id')->map->pluck('charge');
    }

    /**
     * Where an expense's charges say it is paid from: how many were on this
     * card, and the one account they were all on, when there is just one.
     * Null with no charges to go by.
     *
     * @param  Collection<int, BankTransaction>  $charges
     * @return array{count: int, here: int, is_all_here: bool, last_on: string|null, paid_from: string|null}|null
     */
    private function evidenceFor(Holding $card, Collection $charges): ?array
    {
        if ($charges->isEmpty()) {
            return null;
        }

        $here = $charges->filter(fn (BankTransaction $charge): bool => $charge->account->holding_id === $card->id);

        return [
            'count' => $charges->count(),
            'here' => $here->count(),
            'is_all_here' => $here->count() === $charges->count(),
            'last_on' => $here->first()?->on->toDateString(),
            'paid_from' => $charges->unique('plaid_account_id')->count() === 1 ? $charges->first()->account->holding?->name : null,
        ];
    }

    /**
     * The user's credit cards with their bonus categories.
     *
     * @return Collection<int, Holding>
     */
    public function cards(User $user): Collection
    {
        $types = collect(config('finance.holding_types'))->filter(fn (array $type): bool => $type['has_rewards'] ?? false)->keys();

        return Holding::query()->onlyOwnedBy($user)->whereIn('type', $types)->with('cardRewards')->inDefaultOrder()->get();
    }
}
