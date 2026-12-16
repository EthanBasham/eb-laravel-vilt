<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\UpdateBalancesRequest;
use App\Models\Finance\BalanceUpdate;
use App\Services\Finance\BalanceRecorder;

/**
 * The quick balance update, run from Month at a Glance: each run sets the
 * balances and is kept as a balance update. Removing one leaves the
 * balances as they are; it only drops the record.
 */
class BalanceUpdateController extends Controller
{
    public function store(UpdateBalancesRequest $request, BalanceRecorder $recorder): RedirectResponse
    {
        $count = $recorder->record($request->user(), $request->balances())['changed'];

        return back(fallback: route('finance.glance'))->with('success', $count === 1 ? '1 balance updated.' : "{$count} balances updated.");
    }

    public function destroy(Request $request, BalanceUpdate $balanceUpdate): RedirectResponse
    {
        abort_unless($balanceUpdate->isOwnedBy($request->user()), 404);

        $balanceUpdate->delete();

        return back(fallback: route('finance.glance'))->with('success', 'Balance update removed.');
    }
}
