<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveIncomeDeferralRequest;
use App\Models\Finance\IncomeDeferral;

/**
 * Pay held back and paid later, recorded on the income's own page.
 */
class IncomeDeferralController extends Controller
{
    public function store(SaveIncomeDeferralRequest $request): RedirectResponse
    {
        $deferral = IncomeDeferral::query()->create([...$request->deferralAttributes(), 'user_id' => $request->user()->id]);

        return back(fallback: route('finance.incomes.show', $deferral->flow_id))->with('success', 'Deferral recorded.');
    }

    public function update(SaveIncomeDeferralRequest $request, IncomeDeferral $deferral): RedirectResponse
    {
        abort_unless($deferral->isOwnedBy($request->user()), 404);

        $deferral->update($request->deferralAttributes());

        return back(fallback: route('finance.incomes.show', $deferral->flow_id))->with('success', 'Deferral updated.');
    }

    public function destroy(Request $request, IncomeDeferral $deferral): RedirectResponse
    {
        abort_unless($deferral->isOwnedBy($request->user()), 404);

        $deferral->delete();

        return back(fallback: route('finance.incomes.show', $deferral->flow_id))->with('success', 'Deferral removed.');
    }
}
