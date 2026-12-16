<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SavePaycheckLineRequest;
use App\Models\Finance\Flow;
use App\Models\Finance\PaycheckLine;
use App\Services\Finance\PaycheckBoard;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A job's paycheck: its deductions, taxes withheld and benefits.
 */
class PaycheckController extends Controller
{
    public function show(Request $request, Flow $flow, PaycheckBoard $board): Response
    {
        abort_unless($flow->isOwnedBy($request->user()) && $flow->has_paycheck, 404);

        return Inertia::render('Paycheck', $board->for($request->user(), $flow));
    }

    public function store(SavePaycheckLineRequest $request, Flow $flow): RedirectResponse
    {
        abort_unless($flow->isOwnedBy($request->user()) && $flow->has_paycheck, 404);

        $line = PaycheckLine::saveFor($flow, $request->lineAttributes());

        return back(fallback: route('finance.paychecks.show', $flow))->with('success', "{$line->label} added.");
    }

    public function update(SavePaycheckLineRequest $request, PaycheckLine $line): RedirectResponse
    {
        abort_unless($line->isOwnedBy($request->user()), 404);

        $line->revise($request->lineAttributes());

        return back(fallback: route('finance.paychecks.show', $line->flow_id))->with('success', "{$line->label} updated.");
    }

    public function destroy(Request $request, PaycheckLine $line): RedirectResponse
    {
        abort_unless($line->isOwnedBy($request->user()), 404);

        $line->remove();

        return back(fallback: route('finance.paychecks.show', $line->flow_id))->with('success', "{$line->label} removed.");
    }
}
