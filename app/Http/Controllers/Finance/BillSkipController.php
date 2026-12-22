<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SkipBillRequest;
use App\Models\Finance\BillSkip;
use App\Models\Finance\Flow;

/**
 * Bills the Transactions page is not to report as missing.
 */
class BillSkipController extends Controller
{
    public function store(SkipBillRequest $request): RedirectResponse
    {
        $flow = Flow::query()->findOrFail($request->validated('flow_id'));
        $month = $request->date('month', '!Y-m');

        BillSkip::query()->create(['user_id' => $request->user()->id, 'flow_id' => $flow->series_key, 'month' => $month]);

        return back()->with('success', $month === null ? "{$flow->name} won't be looked for again." : "{$flow->name} won't be looked for in {$month->format('F')}.");
    }

    /** Looks again for every bill that was never to be reported. */
    public function destroy(Request $request): RedirectResponse
    {
        BillSkip::query()->onlyOwnedBy($request->user())->whereNull('month')->delete();

        return back()->with('success', 'Every bill is looked for again.');
    }
}
