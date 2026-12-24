<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\CardOffer;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;

/**
 * How a credit card's running offers are going: how much of a welcome
 * bonus's spending is done and when the rest will be at the pace planned,
 * and what an intro APR will leave owing when it ends.
 */
class CardOffers
{
    public function __construct(
        private CardActivity $activity,
        private CardRewards $rewards,
        private CardStatements $statements,
    ) {}

    /**
     * The offers running today, the first to end first.
     *
     * @param  Collection<int, Flow>  $leaves  Fleet::flowLeaves().
     * @return list<array<string, mixed>>
     */
    public function running(Holding $card, Collection $leaves, Profile $profile, float $monthlySpend, bool $isLinked): array
    {
        return $card->cardOffers->filter->is_running->map(fn (CardOffer $offer): array => [
            ...$offer->props,
            'days_left' => (int) today()->diffInDays($offer->ends_on),
            'elapsed' => round($offer->starts_on->diffInDays(today()) / $offer->starts_on->diffInDays($offer->ends_on) * 100, 1),
            ...($offer->kind === 'welcome_bonus'
                ? $this->progress($offer, $card, $leaves, $profile, $monthlySpend, $isLinked)
                : ['left_owing' => $this->leftOwing($offer, $card, $leaves, $profile)]),
        ])->values()->all();
    }

    /**
     * What has been spent toward it: the bank's charges, or with no bank
     * what was planned. The card's own fees never count.
     *
     * @param  Collection<int, Flow>  $leaves
     * @return array{spent: float, remaining: float, used: float, is_estimate: bool, met_on: string|null, is_on_track: bool}
     */
    private function progress(CardOffer $offer, Holding $card, Collection $leaves, Profile $profile, float $monthlySpend, bool $isLinked): array
    {
        $charges = $this->rewards->chargesOn($card, $leaves);
        $feeIds = $charges->where('holding_id', $card->id)->pluck('id');

        $spent = max(0.0, $isLinked
            ? (float) $this->activity->chargesBetween($card, $offer->starts_on, today())->reject(fn (BankTransaction $charge): bool => $feeIds->contains($charge->flow_id))->sum('amount')
            : $this->statements->plannedBetween($charges->whereNotIn('id', $feeIds), $offer->starts_on, today(), $profile));

        $remaining = max(0.0, $offer->spend - $spent);
        $metOn = match (true) {
            $remaining <= 0.0 => today(),
            $monthlySpend > 0 && $remaining / $monthlySpend < 120 => today()->addDays((int) ceil($remaining / ($monthlySpend * 12 / 365))),
            default => null,
        };

        return [
            'spent' => round($spent, 2),
            'remaining' => round($remaining, 2),
            'used' => round(min(100.0, $spent / $offer->spend * 100), 1),
            'is_estimate' => ! $isLinked,
            'met_on' => $metOn?->toDateString(),
            'is_on_track' => $metOn !== null && $metOn->lte($offer->ends_on),
        ];
    }

    /**
     * What the last statement to close within it leaves unpaid, which then
     * takes the card's own APR.
     *
     * @param  Collection<int, Flow>  $leaves
     */
    private function leftOwing(CardOffer $offer, Holding $card, Collection $leaves, Profile $profile): float
    {
        if ($card->is_autopaid) {
            return 0.0;
        }

        $last = collect($this->statements->between($card, $leaves, $profile, today(), Carbon::instance($offer->ends_on)))->last();

        return round((float) ($last['carried'] ?? $card->value), 2);
    }
}
