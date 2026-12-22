<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\ContinueExpenseRequest;
use App\Http\Requests\Finance\JoinExpenseTermsRequest;
use App\Http\Requests\Finance\StopExpenseRequest;
use App\Models\Finance\Flow;
use App\Models\Finance\Profile;
use App\Services\Finance\TransactionReview;

/**
 * An expense's history of terms, kept on its own page: a new term (a new
 * price, another frequency, a restart), stopping it, putting other expenses
 * into its history and taking a term back out. Each term is edited or
 * removed through FlowController like any flow.
 */
class ExpenseTermController extends Controller
{
    public function store(ContinueExpenseRequest $request, Flow $expense, TransactionReview $review): RedirectResponse
    {
        abort_unless($expense->isOwnedBy($request->user()), 404);
        abort_unless($expense->direction === 'expense' && ! $expense->is_itemized && ! $expense->is_escrow, 404);

        $previousAmount = $request->validated('previous_amount');
        $previous = $request->latestTerm();
        $term = $previous->continueWith(
            $request->flowAttributes(),
            $previousAmount === null ? null : (float) $previousAmount,
            Profile::for($request->user())->inflation_rate,
        );
        $review->followTerm($request->user(), $previous, $term);

        return to_route('finance.expenses.show', $term)->with('success', "{$term->name} from ".$term->starts_on->format('M j, Y').' recorded.');
    }

    public function stop(StopExpenseRequest $request, Flow $expense): RedirectResponse
    {
        abort_unless($expense->isOwnedBy($request->user()), 404);
        abort_unless($expense->direction === 'expense' && ! $expense->is_itemized && ! $expense->is_escrow, 404);

        $latest = $request->latestTerm();
        $latest->stopOn($request->date('ends_on'), Profile::for($request->user())->inflation_rate);

        return back(fallback: route('finance.expenses.show', $latest))->with('success', "{$latest->name} stops ".$request->date('ends_on')->format('M j, Y').'.');
    }

    public function join(JoinExpenseTermsRequest $request, Flow $expense): RedirectResponse
    {
        abort_unless($expense->isOwnedBy($request->user()), 404);
        abort_unless($expense->direction === 'expense' && ! $expense->is_itemized && ! $expense->is_escrow, 404);

        $expense->joinTerms(Flow::query()->whereKey($request->validated('flow_ids'))->get());

        return back(fallback: route('finance.expenses.show', $expense))->with('success', "Added to {$expense->name}'s history.");
    }

    public function destroy(Request $request, Flow $flow): RedirectResponse
    {
        abort_unless($flow->isOwnedBy($request->user()), 404);

        $flow->leaveSeries();

        return back(fallback: route('finance.expenses.show', $flow))->with('success', "{$flow->name} now stands on its own.");
    }
}
