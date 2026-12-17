<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveLoanRecordRequest;
use App\Models\Finance\Holding;
use App\Models\Finance\LoanRecord;

/**
 * A debt's loan records: the original, which comes and goes with the debt,
 * and each refinance, added here.
 */
class LoanRecordController extends Controller
{
    public function store(SaveLoanRecordRequest $request, Holding $holding): RedirectResponse
    {
        abort_unless($holding->isOwnedBy($request->user()), 404);
        abort_unless($holding->has_loan_records, 404);

        LoanRecord::refinance($holding, $request->recordAttributes(), $request->validated('balance'), $request->validated('escrow'));

        return back(fallback: route('finance.fleet.show', $holding))->with('success', "Refinance of {$holding->name} recorded.");
    }

    public function update(SaveLoanRecordRequest $request, LoanRecord $loanRecord): RedirectResponse
    {
        abort_unless($loanRecord->isOwnedBy($request->user()), 404);

        if ($loanRecord->previous() === null) {
            $loanRecord->update($request->recordAttributes());

            return back(fallback: route('finance.fleet.show', $loanRecord->holding_id))->with('success', 'Original loan updated.');
        }

        LoanRecord::refinance($loanRecord->holding, $request->recordAttributes(), $request->validated('balance'), $request->validated('escrow'), $loanRecord);

        return back(fallback: route('finance.fleet.show', $loanRecord->holding_id))->with('success', 'Refinance updated.');
    }

    /**
     * Removes a refinance, which puts the loan before it back.
     */
    public function destroy(Request $request, LoanRecord $loanRecord): RedirectResponse
    {
        abort_unless($loanRecord->isOwnedBy($request->user()), 404);
        abort_if($loanRecord->previous() === null, 404);

        $loanRecord->undo();

        return back(fallback: route('finance.fleet.show', $loanRecord->holding_id))->with('success', 'Refinance removed.');
    }
}
