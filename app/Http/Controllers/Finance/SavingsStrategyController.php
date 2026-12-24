<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveSavingsStrategyRequest;
use App\Models\Finance\SavingsStrategy;

/**
 * Savings strategies. They are listed on the Operation Plans page, so there
 * is no page here.
 */
class SavingsStrategyController extends Controller
{
    public function store(SaveSavingsStrategyRequest $request): RedirectResponse
    {
        $strategy = SavingsStrategy::saveFor($request->user(), $request->validated('name'), $request->steps());

        return back(fallback: route('finance.plans'))->with('success', "{$strategy->name} added. Edit a plan to use it.");
    }

    public function update(SaveSavingsStrategyRequest $request, SavingsStrategy $strategy): RedirectResponse
    {
        abort_unless($strategy->isOwnedBy($request->user()), 404);

        $strategy->revise($request->validated('name'), $request->steps());

        return back(fallback: route('finance.plans'))->with('success', "{$strategy->name} updated.");
    }

    public function duplicate(Request $request, SavingsStrategy $strategy): RedirectResponse
    {
        abort_unless($strategy->isOwnedBy($request->user()), 404);

        if (! SavingsStrategy::hasRoomFor($request->user())) {
            return back(fallback: route('finance.plans'))->with('error', 'You have as many savings strategies as can be kept. Remove one first.');
        }

        $copy = $strategy->duplicate();

        return back(fallback: route('finance.plans'))->with('success', "{$copy->name} made from {$strategy->name}.");
    }

    public function destroy(Request $request, SavingsStrategy $strategy): RedirectResponse
    {
        abort_unless($strategy->isOwnedBy($request->user()), 404);

        $strategy->delete();

        return back(fallback: route('finance.plans'))->with('success', "{$strategy->name} removed.");
    }
}
