<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\CorrectBalanceUpdateRequest;
use App\Http\Requests\Finance\UpdateBalancesRequest;
use App\Models\Finance\BalanceUpdate;
use App\Services\Finance\BalanceHistoryBoard;
use App\Services\Finance\BalanceRecorder;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Balance updates: their history, and the quick balance update, run from
 * Month at a Glance. Each run sets the
 * balances and is kept as a balance update; one for a month gone by is
 * kept at that month's end and leaves today's balances alone. Correcting
 * one changes its figures; only the live one (BalanceRecorder::liveUpdate)
 * passes them on to today's balances. Removing one leaves the balances as
 * they are; it only drops the record.
 */
class BalanceUpdateController extends Controller
{
    /** Every update kept, by month; `?month=` opens one to its own updates. */
    public function index(Request $request, BalanceHistoryBoard $board): Response
    {
        $filters = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $month = $filters['month'] ?? null;

        // Closures, so opening a month (only: ['month', 'updates']) doesn't read them all again.
        return Inertia::render('BalanceHistory', [
            'months' => fn (): array => $board->months($request->user()),
            'month' => $month,
            'updates' => fn (): array => $month === null ? [] : $board->updatesIn($request->user(), Carbon::createFromFormat('!Y-m', $month)),
        ]);
    }

    public function store(UpdateBalancesRequest $request, BalanceRecorder $recorder): RedirectResponse
    {
        $count = $recorder->record($request->user(), $request->balances(), takenAt: $request->takenAt())['changed'];

        return back(fallback: route('finance.glance'))->with('success', $count === 1 ? '1 balance updated.' : "{$count} balances updated.");
    }

    public function update(CorrectBalanceUpdateRequest $request, BalanceUpdate $balanceUpdate, BalanceRecorder $recorder): RedirectResponse
    {
        abort_unless($balanceUpdate->isOwnedBy($request->user()), 404);

        $count = $recorder->correct($balanceUpdate, $request->balances());

        return back(fallback: route('finance.glance'))->with('success', $count === 1 ? '1 figure corrected.' : "{$count} figures corrected.");
    }

    public function destroy(Request $request, BalanceUpdate $balanceUpdate): RedirectResponse
    {
        abort_unless($balanceUpdate->isOwnedBy($request->user()), 404);

        $balanceUpdate->delete();

        return back(fallback: route('finance.glance'))->with('success', 'Balance update removed.');
    }
}
