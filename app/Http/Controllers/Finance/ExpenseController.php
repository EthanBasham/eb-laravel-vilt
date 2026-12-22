<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\Finance\Flow;
use App\Services\Finance\ExpenseBoard;
use Inertia\Inertia;
use Inertia\Response;

/**
 * An expense's own page: its history of terms and what was recorded for it
 * month by month. The terms are saved through FlowController like any flow,
 * and the history itself through ExpenseTermController.
 */
class ExpenseController extends Controller
{
    public function show(Request $request, Flow $flow, ExpenseBoard $board): Response
    {
        abort_unless($flow->isOwnedBy($request->user()), 404);
        abort_unless($flow->direction === 'expense' && ! $flow->is_itemized && ! $flow->is_escrow, 404);

        return Inertia::render('Expense', $board->for($request->user(), $flow));
    }
}
