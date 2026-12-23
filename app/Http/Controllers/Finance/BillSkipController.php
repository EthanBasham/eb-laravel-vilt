<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SkipBillRequest;
use App\Models\Finance\BillSkip;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;

/**
 * Bills the Transactions page is not to report as missing.
 */
class BillSkipController extends Controller
{
    public function store(SkipBillRequest $request): RedirectResponse
    {
        $loan = Holding::query()->find($request->validated('holding_id'));
        $flow = $loan === null ? Flow::query()->findOrFail($request->validated('flow_id')) : null;
        $name = $loan->name ?? $flow->name;
        $month = $request->date('month', '!Y-m');

        BillSkip::query()->create(['user_id' => $request->user()->id, 'flow_id' => $flow?->series_key, 'holding_id' => $loan?->id, 'month' => $month]);

        return back()->with('success', $month === null ? "{$name} won't be looked for again." : "{$name} won't be looked for in {$month->format('F')}.");
    }

    /** Looks again for every bill that was never to be reported. */
    public function destroy(Request $request): RedirectResponse
    {
        BillSkip::query()->onlyOwnedBy($request->user())->whereNull('month')->delete();

        return back()->with('success', 'Every bill is looked for again.');
    }
}
