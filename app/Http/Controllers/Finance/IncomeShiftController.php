<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveIncomeShiftRequest;
use App\Models\Finance\IncomeShift;

/**
 * Pay taxed in another year than it arrives, recorded on the Taxes page.
 */
class IncomeShiftController extends Controller
{
    public function store(SaveIncomeShiftRequest $request): RedirectResponse
    {
        IncomeShift::query()->create([...$request->validated(), 'user_id' => $request->user()->id]);

        return back(fallback: route('finance.taxes'))->with('success', 'Income shift recorded.');
    }

    public function update(SaveIncomeShiftRequest $request, IncomeShift $shift): RedirectResponse
    {
        abort_unless($shift->isOwnedBy($request->user()), 404);

        $shift->update($request->validated());

        return back(fallback: route('finance.taxes'))->with('success', 'Income shift updated.');
    }

    public function destroy(Request $request, IncomeShift $shift): RedirectResponse
    {
        abort_unless($shift->isOwnedBy($request->user()), 404);

        $shift->delete();

        return back(fallback: route('finance.taxes'))->with('success', 'Income shift removed.');
    }
}
