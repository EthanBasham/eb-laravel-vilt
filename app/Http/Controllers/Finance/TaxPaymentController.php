<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveTaxPaymentRequest;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\TaxPayment;
use App\Services\Finance\TransactionGuesser;
use App\Services\Finance\TransactionReview;

/**
 * Estimated tax payments, recorded on the Taxes page.
 */
class TaxPaymentController extends Controller
{
    public function store(SaveTaxPaymentRequest $request, TransactionGuesser $guesser): RedirectResponse
    {
        TaxPayment::query()->create([...$request->validated(), 'user_id' => $request->user()->id]);
        // A bank charge may be this payment.
        $guesser->guess($request->user(), BankTransaction::query()->onlyOwnedBy($request->user())->where('status', 'unreviewed')->where('is_user_choice', false)->whereNull('flow_id')->get());

        return back(fallback: route('finance.taxes'))->with('success', 'Payment recorded.');
    }

    public function update(SaveTaxPaymentRequest $request, TaxPayment $payment): RedirectResponse
    {
        abort_unless($payment->isOwnedBy($request->user()), 404);

        $payment->update($request->validated());

        return back(fallback: route('finance.taxes'))->with('success', 'Payment updated.');
    }

    public function destroy(Request $request, TaxPayment $payment, TransactionReview $review): RedirectResponse
    {
        abort_unless($payment->isOwnedBy($request->user()), 404);

        // The bank charge it was, if any, is to be decided about again.
        $charges = BankTransaction::query()->where('tax_payment_id', $payment->id)->get();
        $payment->delete();
        $review->undo($request->user(), $charges->each->refresh());

        return back(fallback: route('finance.taxes'))->with('success', 'Payment removed.');
    }
}
