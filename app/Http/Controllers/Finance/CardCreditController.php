<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveCardCreditRequest;
use App\Models\Finance\CardCredit;
use App\Models\Finance\Holding;

/**
 * A credit card's statement credits.
 */
class CardCreditController extends Controller
{
    public function store(SaveCardCreditRequest $request, Holding $holding): RedirectResponse
    {
        abort_unless($holding->isOwnedBy($request->user()), 404);
        abort_unless($holding->has_rewards, 404);

        $cardCredit = $holding->cardCredits()->create([...$request->validated(), 'user_id' => $request->user()->id]);

        return back(fallback: route('finance.fleet.show', $holding))->with('success', "{$cardCredit->name} added.");
    }

    public function update(SaveCardCreditRequest $request, CardCredit $cardCredit): RedirectResponse
    {
        abort_unless($cardCredit->isOwnedBy($request->user()), 404);

        $cardCredit->update($request->validated());

        return back(fallback: route('finance.fleet.show', $cardCredit->holding_id))->with('success', "{$cardCredit->name} updated.");
    }

    public function destroy(Request $request, CardCredit $cardCredit): RedirectResponse
    {
        abort_unless($cardCredit->isOwnedBy($request->user()), 404);

        $cardCredit->delete();

        return back(fallback: route('finance.fleet.show', $cardCredit->holding_id))->with('success', "{$cardCredit->name} removed.");
    }
}
