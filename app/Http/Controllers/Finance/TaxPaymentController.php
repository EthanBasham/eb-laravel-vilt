<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveTaxPaymentRequest;
use App\Models\Finance\TaxPayment;

/**
 * Estimated tax payments, recorded on the Taxes page.
 */
class TaxPaymentController extends Controller
{
    public function store(SaveTaxPaymentRequest $request): RedirectResponse
    {
        TaxPayment::query()->create([...$request->validated(), 'user_id' => $request->user()->id]);

        return back(fallback: route('finance.taxes'))->with('success', 'Payment recorded.');
    }

    public function update(SaveTaxPaymentRequest $request, TaxPayment $payment): RedirectResponse
    {
        abort_unless($payment->isOwnedBy($request->user()), 404);

        $payment->update($request->validated());

        return back(fallback: route('finance.taxes'))->with('success', 'Payment updated.');
    }

    public function destroy(Request $request, TaxPayment $payment): RedirectResponse
    {
        abort_unless($payment->isOwnedBy($request->user()), 404);

        $payment->delete();

        return back(fallback: route('finance.taxes'))->with('success', 'Payment removed.');
    }
}
