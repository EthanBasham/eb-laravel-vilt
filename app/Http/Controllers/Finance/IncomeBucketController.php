<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\GatherIncomeRequest;
use App\Models\Finance\Flow;
use App\Services\Finance\IncomeBucketBoard;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Income buckets: one-time incomes grouped under one name, one line on Income
 * & expenses. The bucket and its items are saved through FlowController like
 * any flow; moving existing incomes in happens here.
 */
class IncomeBucketController extends Controller
{
    public function show(Request $request, Flow $flow, IncomeBucketBoard $board): Response
    {
        abort_unless($flow->isOwnedBy($request->user()), 404);
        abort_unless($flow->is_bucket, 404);

        return Inertia::render('IncomeBucket', $board->for($request->user(), $flow));
    }

    public function gather(GatherIncomeRequest $request, Flow $flow): RedirectResponse
    {
        abort_unless($flow->isOwnedBy($request->user()), 404);
        abort_unless($flow->is_bucket, 404);

        $moved = $flow->gather(Flow::query()->whereKey($request->validated('flow_ids'))->get());

        return back(fallback: route('finance.buckets.show', $flow))->with('success', $moved === 1 ? "1 income moved into {$flow->name}." : "{$moved} incomes moved into {$flow->name}.");
    }
}
