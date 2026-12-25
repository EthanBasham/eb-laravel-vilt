<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\ChargeToCardRequest;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Services\Finance\CardRewards;
use App\Services\Finance\Fleet;

/**
 * Charges an expense to a credit card from the card's own page or Card
 * rewards, at the best rate the card has for it. Anything else about the expense is its form's.
 */
class CardChargeController extends Controller
{
    public function store(ChargeToCardRequest $request, Holding $holding, CardRewards $rewards, Fleet $fleet): RedirectResponse
    {
        abort_unless($holding->isOwnedBy($request->user()), 404);
        abort_unless($holding->has_rewards, 404);

        $flow = Flow::query()->findOrFail($request->validated('flow_id'));
        $leaves = $fleet->flowLeaves($fleet->flows($request->user()));
        $reward = $rewards->bestFor($flow, collect([$holding]), $rewards->categorySpend($leaves))['reward'] ?? null;
        $flow->chargeTo($holding, $reward);

        $earning = $reward === null ? '' : ", earning {$reward->name}";

        return back(fallback: route('finance.fleet.show', $holding))->with('success', "{$flow->name} is paid from {$holding->name}{$earning}.");
    }
}
