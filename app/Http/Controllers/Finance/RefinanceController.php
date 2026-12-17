<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveRefinanceRequest;
use App\Models\Finance\Holding;
use App\Models\Finance\Refinance;

/**
 * A loan's refinances: its history of terms, recorded from the flotilla page.
 */
class RefinanceController extends Controller
{
    public function store(SaveRefinanceRequest $request, Holding $holding): RedirectResponse
    {
        abort_unless($holding->isOwnedBy($request->user()), 404);
        abort_unless($holding->side === 'liability', 404);

        Refinance::record($holding, $request->refinanceAttributes(), $request->validated('new_rate'), $request->validated('new_payment'), newEscrow: $request->validated('new_escrow'), newBalance: $request->validated('new_balance'));

        return back(fallback: route('finance.fleet.show', $holding))->with('success', "Refinance of {$holding->name} recorded.");
    }

    public function update(SaveRefinanceRequest $request, Refinance $refinance): RedirectResponse
    {
        abort_unless($refinance->isOwnedBy($request->user()), 404);

        Refinance::record($refinance->holding, $request->refinanceAttributes(), $request->validated('new_rate'), $request->validated('new_payment'), $refinance, $request->validated('new_escrow'), $request->validated('new_balance'));

        return back(fallback: route('finance.fleet.show', $refinance->holding_id))->with('success', 'Refinance updated.');
    }

    /**
     * Removes a refinance. The loan's latest takes its terms with it.
     */
    public function destroy(Request $request, Refinance $refinance): RedirectResponse
    {
        abort_unless($refinance->isOwnedBy($request->user()), 404);

        $refinance->undo();

        return back(fallback: route('finance.fleet.show', $refinance->holding_id))->with('success', 'Refinance removed.');
    }
}
