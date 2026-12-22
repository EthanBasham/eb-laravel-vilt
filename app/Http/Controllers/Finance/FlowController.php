<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveFlowRequest;
use App\Models\Finance\Flow;
use App\Models\Finance\Profile;
use App\Services\Finance\CashflowBoard;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Income streams and expenses.
 */
class FlowController extends Controller
{
    public function index(Request $request, CashflowBoard $board): Response
    {
        return Inertia::render('Cashflow', $board->for($request->user()));
    }

    public function store(SaveFlowRequest $request): RedirectResponse
    {
        $flow = Flow::query()->create([...$request->flowAttributes(), 'user_id' => $request->user()->id]);
        $inflationRate = Profile::for($request->user())->inflation_rate;
        $flow->recordExactActuals($inflationRate);

        if ($request->boolean('record_actual')) {
            $flow->recordOneOffActual($inflationRate);
        }

        $flow->recordUnplannedActual($inflationRate);

        return back(fallback: route('finance.cashflow'))->with('success', "{$flow->name} added.");
    }

    public function update(SaveFlowRequest $request, Flow $flow): RedirectResponse
    {
        abort_unless($flow->isOwnedBy($request->user()), 404);
        // An escrow is written from its loan.
        abort_if($flow->is_escrow, 404);

        $inflationRate = Profile::for($request->user())->inflation_rate;
        $flow->revise($request->flowAttributes(), $inflationRate);
        $flow->recordUnplannedActual($inflationRate);

        return back(fallback: route('finance.cashflow'))->with('success', "{$flow->name} updated.");
    }

    public function destroy(Request $request, Flow $flow): RedirectResponse
    {
        abort_unless($flow->isOwnedBy($request->user()), 404);
        abort_if($flow->is_escrow, 404);

        // A bucket's incomes stay, standing on their own again.
        if ($flow->is_bucket) {
            $flow->ungroup();
        }

        // Its items go with it, by cascade. Expenses that were a percentage
        // of it stay, as amounts of their own.
        $flow->freezeShares();
        // Its paycheck's lines go the long way, so the accounts they paid
        // into stop counting them.
        $flow->forgetPaycheck();
        // An expense's history goes on without it, from its next term.
        $otherTerm = $flow->terms()->reject(fn (Flow $term): bool => $term->is($flow))->last();
        $flow->leaveSeries();
        // Its own page goes with it: removed from there, back to the list,
        // or to the page of the history it was a term of.
        $ownPages = [route('finance.incomes.show', $flow), route('finance.buckets.show', $flow), route('finance.expenses.show', $flow)];
        $flow->delete();

        if (in_array(strtok(url()->previous(), '?'), $ownPages, true)) {
            return ($otherTerm ? to_route('finance.expenses.show', $otherTerm) : to_route('finance.cashflow'))->with('success', "{$flow->name} removed.");
        }

        return back(fallback: route('finance.cashflow'))->with('success', "{$flow->name} removed.");
    }
}
