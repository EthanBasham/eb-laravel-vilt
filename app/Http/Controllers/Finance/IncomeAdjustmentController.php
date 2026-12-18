<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveIncomeAdjustmentRequest;
use App\Models\Finance\Flow;
use App\Models\Finance\IncomeAdjustment;

/**
 * Changes in what an income pays, recorded on the income's own page.
 */
class IncomeAdjustmentController extends Controller
{
    public function store(SaveIncomeAdjustmentRequest $request): RedirectResponse
    {
        $income = Flow::query()->findOrFail($request->integer('flow_id'));
        $adjustment = IncomeAdjustment::saveFor($income, $request->adjustmentAttributes());

        return back(fallback: route('finance.incomes.show', $adjustment->flow_id))->with('success', 'Change recorded.');
    }

    public function update(SaveIncomeAdjustmentRequest $request, IncomeAdjustment $adjustment): RedirectResponse
    {
        abort_unless($adjustment->isOwnedBy($request->user()), 404);
        abort_unless($adjustment->flow_id === $request->integer('flow_id'), 404);

        IncomeAdjustment::saveFor($adjustment->flow, $request->adjustmentAttributes(), $adjustment);

        return back(fallback: route('finance.incomes.show', $adjustment->flow_id))->with('success', 'Change updated.');
    }

    public function destroy(Request $request, IncomeAdjustment $adjustment): RedirectResponse
    {
        abort_unless($adjustment->isOwnedBy($request->user()), 404);

        $adjustment->delete();

        return back(fallback: route('finance.incomes.show', $adjustment->flow_id))->with('success', 'Change removed.');
    }
}
