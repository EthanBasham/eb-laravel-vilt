<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveCardOfferRequest;
use App\Models\Finance\CardOffer;
use App\Models\Finance\Holding;

/**
 * A credit card's welcome bonus and intro APR.
 */
class CardOfferController extends Controller
{
    public function store(SaveCardOfferRequest $request, Holding $holding): RedirectResponse
    {
        abort_unless($holding->isOwnedBy($request->user()), 404);
        abort_unless($holding->has_rewards, 404);

        $cardOffer = $holding->cardOffers()->create([...$request->offerAttributes(), 'user_id' => $request->user()->id]);

        return back(fallback: route('finance.fleet.show', $holding))->with('success', 'Offer added.');
    }

    public function update(SaveCardOfferRequest $request, CardOffer $cardOffer): RedirectResponse
    {
        abort_unless($cardOffer->isOwnedBy($request->user()), 404);

        $cardOffer->update($request->offerAttributes());

        return back(fallback: route('finance.fleet.show', $cardOffer->holding_id))->with('success', 'Offer updated.');
    }

    public function destroy(Request $request, CardOffer $cardOffer): RedirectResponse
    {
        abort_unless($cardOffer->isOwnedBy($request->user()), 404);

        $cardOffer->delete();

        return back(fallback: route('finance.fleet.show', $cardOffer->holding_id))->with('success', 'Offer removed.');
    }
}
