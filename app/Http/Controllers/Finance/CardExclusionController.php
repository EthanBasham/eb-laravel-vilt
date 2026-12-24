<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\Finance\Flow;

/**
 * Marks an expense as one that can't go on a credit card, so that no card
 * suggests it, and takes the mark off again.
 */
class CardExclusionController extends Controller
{
    public function store(Request $request, Flow $flow): RedirectResponse
    {
        abort_unless($flow->isOwnedBy($request->user()), 404);
        abort_unless($flow->direction === 'expense', 404);

        $flow->keepOffCards();

        return back(fallback: route('finance.fleet'))->with('success', "{$flow->name} won't be suggested for a card.");
    }

    public function destroy(Request $request, Flow $flow): RedirectResponse
    {
        abort_unless($flow->isOwnedBy($request->user()), 404);

        $flow->keepOffCards(false);

        return back(fallback: route('finance.fleet'))->with('success', "{$flow->name} can be suggested for a card again.");
    }
}
