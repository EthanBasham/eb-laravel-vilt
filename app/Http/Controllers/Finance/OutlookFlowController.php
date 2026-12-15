<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveOutlookFlowRequest;
use App\Http\Requests\Finance\SaveOutlookRatesRequest;
use App\Models\Finance\Flow;
use App\Models\Finance\Outlook;

/**
 * What an outlook changes about its flows.
 *
 * Neither action flashes a message: both are saved from a control that is
 * dragged or nudged many times over, and the chart moving is the confirmation.
 */
class OutlookFlowController extends Controller
{
    /**
     * One flow's settings, written whole: see Outlook::adjustFlow().
     */
    public function update(SaveOutlookFlowRequest $request, Outlook $outlook, Flow $flow): RedirectResponse
    {
        abort_unless($outlook->isOwnedBy($request->user()) && $flow->isOwnedBy($request->user()), 404);

        $outlook->adjustFlow($flow, $request->validated('annual_growth_rate'), $request->validated('overrides'), $request->validated('restarts') ?? []);

        return back(fallback: route('finance.outlooks.show', $outlook));
    }

    /**
     * One rate across every income, or every expense. Pinned years are left
     * where they are.
     */
    public function updateRates(SaveOutlookRatesRequest $request, Outlook $outlook): RedirectResponse
    {
        abort_unless($outlook->isOwnedBy($request->user()), 404);

        $outlook->setRateForDirection($request->validated('direction'), (float) $request->validated('annual_growth_rate'));

        return back(fallback: route('finance.outlooks.show', $outlook));
    }
}
