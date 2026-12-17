<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveActualRequest;
use App\Models\Finance\Actual;
use App\Models\Finance\Flow;

/**
 * What a flow actually came to in a month, recorded from Month at a Glance.
 */
class ActualController extends Controller
{
    public function update(SaveActualRequest $request, Flow $flow): RedirectResponse
    {
        abort_unless($flow->isOwnedBy($request->user()), 404);
        // An escrow is paid with its loan, which records no actuals.
        abort_if($flow->is_escrow, 404);

        $amount = $request->validated('amount');

        Actual::record($flow, $request->month(), $amount === null ? null : (float) $amount);

        return back(fallback: route('finance.glance.month', ['year' => $request->month()->year, 'month' => $request->month()->month]));
    }
}
