<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveCardRewardRequest;
use App\Models\Finance\CardReward;
use App\Models\Finance\Holding;

/**
 * A credit card's bonus categories. Removing one leaves the expenses that
 * earned it on the card's base rate (the foreign key nulls).
 */
class CardRewardController extends Controller
{
    public function store(SaveCardRewardRequest $request, Holding $holding): RedirectResponse
    {
        abort_unless($holding->isOwnedBy($request->user()), 404);
        abort_unless($holding->has_rewards, 404);

        $reward = $holding->cardRewards()->create([...$request->rewardAttributes(), 'user_id' => $request->user()->id]);

        return back(fallback: route('finance.fleet.show', $holding))->with('success', "{$reward->name} added.");
    }

    public function update(SaveCardRewardRequest $request, CardReward $cardReward): RedirectResponse
    {
        abort_unless($cardReward->isOwnedBy($request->user()), 404);

        $cardReward->update($request->rewardAttributes());

        return back(fallback: route('finance.fleet.show', $cardReward->holding_id))->with('success', "{$cardReward->name} updated.");
    }

    public function destroy(Request $request, CardReward $cardReward): RedirectResponse
    {
        abort_unless($cardReward->isOwnedBy($request->user()), 404);

        $cardReward->delete();

        return back(fallback: route('finance.fleet.show', $cardReward->holding_id))->with('success', "{$cardReward->name} removed. Its expenses earn the card's base rate.");
    }
}
