<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\Finance\Flow;
use App\Services\Finance\IncomeBoard;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A recurring income's own page, where its deferrals are kept. The income
 * itself is saved through FlowController like any flow, and its deferrals
 * through IncomeDeferralController.
 */
class IncomeController extends Controller
{
    public function show(Request $request, Flow $flow, IncomeBoard $board): Response
    {
        abort_unless($flow->isOwnedBy($request->user()), 404);
        abort_unless($flow->is_income && $flow->frequency !== 'once' && ! $flow->is_bucket, 404);

        $year = min(2100, max(2000, $request->integer('year', now()->year)));

        return Inertia::render('Income', $board->for($request->user(), $flow, $year));
    }
}
