<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveOutlookHoldingRequest;
use App\Models\Finance\Holding;
use App\Models\Finance\Outlook;

/**
 * What an outlook changes about its holdings. Like OutlookFlowController,
 * it flashes nothing: the chart moving is the confirmation.
 */
class OutlookHoldingController extends Controller
{
    /**
     * One holding's settings, written whole: see Outlook::adjustHolding().
     */
    public function update(SaveOutlookHoldingRequest $request, Outlook $outlook, Holding $holding): RedirectResponse
    {
        abort_unless($outlook->isOwnedBy($request->user()) && $holding->isOwnedBy($request->user()), 404);

        $outlook->adjustHolding($holding, $request->validated('annual_rate'), $request->validated('monthly_contribution'), $request->validated('overrides'));

        return back(fallback: route('finance.outlooks.show', $outlook));
    }
}
