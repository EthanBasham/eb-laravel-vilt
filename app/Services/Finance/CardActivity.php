<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\Profile;
use App\Models\Finance\TransactionMatchLine;

/**
 * What the bank says was charged to a credit card, for a card matched to an
 * account at a connected bank.
 *
 * Posted charges by the day they were made, refunds taken off, whatever
 * month they count in: a statement has days, not months. A charge still up
 * for review counts for the expense it is guessed to be for, as on At a
 * Glance. Payments to the card and charges marked ignored are not spending.
 */
class CardActivity
{
    public function __construct(
        private CardRewards $rewards,
        private CardStatements $statements,
    ) {}

    public function isLinked(Holding $card): bool
    {
        return PlaidAccount::query()->where('user_id', $card->user_id)->where('holding_id', $card->id)->exists();
    }

    /**
     * The charges made between two days, both counted, newest first.
     *
     * @return Collection<int, BankTransaction>
     */
    public function chargesBetween(Holding $card, Carbon $from, Carbon $to): Collection
    {
        return BankTransaction::query()->where('user_id', $card->user_id)
            ->whereRelation('account', 'holding_id', $card->id)
            ->whereNull('removed_at')->where('is_pending', false)->whereIn('status', ['unreviewed', 'approved', 'tax_payment'])
            ->where('on', '>=', $from->toDateString())->where('on', '<', $to->copy()->addDay()->toDateString())
            ->with('transactionMatch.lines')->inDefaultOrder()->get()->toBase()
            ->reject(fn (BankTransaction $charge): bool => $charge->status === 'unreviewed' && in_array($charge->guessed_as, ['transfer', 'income'], true))
            ->values();
    }

    /**
     * A statement so far, against what was planned to be charged in its
     * days: each listed expense, what else is planned on the card (its fees,
     * one-time expenses), and charges for nothing planned on it. An expense's
     * terms count as one. `monthly` is what each is planned to be a month,
     * beside `planned`, its share of that in the statement's days.
     *
     * @param  Collection<int, Flow>  $leaves  Fleet::flowLeaves().
     * @param  list<int>  $listedIds  The expenses the page lists: CardRewards::forCard()'s rows.
     * @return array<string, mixed>
     */
    public function statement(Holding $card, Collection $leaves, Profile $profile, array $listedIds, Carbon $from, Carbon $to): array
    {
        $byId = $leaves->keyBy('id');
        $spent = [];
        $lastOn = [];
        $unplanned = [];
        $onCard = $this->rewards->chargesOn($card, $leaves)->groupBy->series_key;

        foreach ($this->chargesBetween($card, $from, $to) as $charge) {
            foreach ($this->partsOf($charge) as [$flowId, $amount]) {
                $flow = $flowId === null ? null : $byId->get($flowId);

                if ($flow !== null && $onCard->has($flow->series_key)) {
                    $spent[$flow->series_key] = ($spent[$flow->series_key] ?? 0.0) + $amount;
                    $lastOn[$flow->series_key] ??= $charge->on->toDateString();

                    continue;
                }

                $unplanned[] = [
                    'id' => $charge->id,
                    'merchant' => $charge->merchant,
                    'on' => $charge->on->toDateString(),
                    'amount' => round($amount, 2),
                    // The expense it is for, one not paid with this card.
                    'flow_name' => $flow?->full_name,
                    'can_add' => $flow === null && $charge->is_open_charge,
                ];
            }
        }

        $expenses = [];
        $others = [];

        foreach ($onCard as $key => $terms) {
            $planned = $this->statements->plannedBetween($terms, $from, $to, $profile);
            $listed = $terms->first(fn (Flow $term): bool => in_array($term->id, $listedIds, true));
            $figures = ['monthly' => $this->monthlyPlanOf($terms), 'planned' => round($planned, 2), 'spent' => round($spent[$key] ?? 0.0, 2), 'last_on' => $lastOn[$key] ?? null];

            if ($listed !== null) {
                $expenses[$listed->id] = $figures;
            } elseif ($figures['planned'] > 0 || $figures['last_on'] !== null) {
                $term = $terms->last();
                $others[] = ['id' => $term->id, 'name' => $term->name, 'kind' => $term->is_card_fee ? 'Fee' : ($term->frequency === 'once' ? 'One-time' : 'Ended'), ...$figures];
            }
        }

        $all = collect($expenses)->concat($others);

        return [
            'opens_on' => $from->toDateString(),
            'closes_on' => $to->toDateString(),
            'days_left' => (int) max(0, today()->diffInDays($to)),
            'monthly' => round((float) $all->sum('monthly'), 2),
            'planned' => round((float) $all->sum('planned'), 2),
            'spent' => round((float) $all->sum('spent') + (float) collect($unplanned)->sum('amount'), 2),
            'expenses' => (object) $expenses,
            'others' => $others,
            'unplanned' => $unplanned,
            'unplanned_total' => round((float) collect($unplanned)->sum('amount'), 2),
        ];
    }

    /**
     * What an expense is planned to be a month, by its terms still running:
     * a yearly one's twelfth. Null for one with no month's plan, being
     * one-time or over.
     *
     * @param  Collection<int, Flow>  $terms
     */
    private function monthlyPlanOf(Collection $terms): ?float
    {
        $running = $terms->reject(fn (Flow $term): bool => $term->frequency === 'once' || $term->is_past);

        return $running->isEmpty() ? null : round((float) $running->sum->current_monthly_amount, 2);
    }

    /**
     * What a charge was for, and how much of it for each: one expense, or
     * its share of each line of a split.
     *
     * @return list<array{0: int|null, 1: float}>
     */
    private function partsOf(BankTransaction $charge): array
    {
        $lines = $charge->flow_id === null ? $charge->transactionMatch?->lines : null;
        $total = (float) $lines?->sum('amount');

        if ($lines === null || abs($total) < 0.005) {
            return [[$charge->flow_id, $charge->amount]];
        }

        return $lines->map(fn (TransactionMatchLine $line): array => [$line->flow_id, $line->amount * $charge->amount / $total])->values()->all();
    }
}
