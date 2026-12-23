<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\AskMerchantRequest;
use App\Http\Requests\Finance\CountInMonthRequest;
use App\Http\Requests\Finance\DecideTransactionsRequest;
use App\Http\Requests\Finance\MatchDepositsRequest;
use App\Http\Requests\Finance\RecordPriceRequest;
use App\Http\Requests\Finance\ReviewTransactionsRequest;
use App\Http\Requests\Finance\SaveTransactionExpenseRequest;
use App\Http\Requests\Finance\SplitTransactionsRequest;
use App\Models\Finance\BankTransaction;
use App\Services\Finance\TransactionReview;
use App\Services\Finance\TransactionsBoard;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The bank transactions Plaid brings in, and the user's review of them.
 */
class BankTransactionController extends Controller
{
    public function index(Request $request, TransactionsBoard $board): Response
    {
        $filters = $request->validate([
            'tab' => ['nullable', Rule::in(TransactionsBoard::TABS)],
            'month' => ['nullable', 'date_format:Y-m'],
        ]);

        return Inertia::render('Transactions', $board->for(
            $request->user(),
            $filters['tab'] ?? 'review',
            isset($filters['month']) ? Carbon::createFromFormat('!Y-m', $filters['month']) : null,
        ));
    }

    /** Approves transactions as what the user decided each to be. */
    public function decide(DecideTransactionsRequest $request, TransactionReview $review): RedirectResponse
    {
        $decisions = $request->decisions();
        $review->decide($request->user(), $decisions);

        return back()->with('success', count($decisions).' '.(count($decisions) === 1 ? 'transaction' : 'transactions').' approved.');
    }

    /** Confirms deposits together against the incomes they paid. */
    public function match(MatchDepositsRequest $request, TransactionReview $review): RedirectResponse
    {
        $deposits = $request->deposits();
        $review->match($request->user(), $deposits, $request->incomes());

        return back()->with('success', $deposits->count().' '.($deposits->count() === 1 ? 'deposit' : 'deposits').' confirmed.');
    }

    /** Approves charges split between expenses. */
    public function split(SplitTransactionsRequest $request, TransactionReview $review): RedirectResponse
    {
        $lines = $request->lines();
        $review->split($request->user(), $request->charges(), $lines);

        return back()->with('success', 'Split between '.count($lines).' expenses.');
    }

    /** Makes a one-time expense of a charge, and approves it against it. */
    public function expense(SaveTransactionExpenseRequest $request, BankTransaction $transaction, TransactionReview $review): RedirectResponse
    {
        abort_unless($transaction->isOwnedBy($request->user()), 404);

        $expense = $review->makeExpense($request->user(), $transaction, $request->validated());

        return back()->with('success', "{$expense->name} added, and the charge approved against it.");
    }

    /** Records what a bill now costs, from a charge that came to something else. */
    public function price(RecordPriceRequest $request, BankTransaction $transaction, TransactionReview $review): RedirectResponse
    {
        abort_unless($transaction->isOwnedBy($request->user()), 404);

        $term = $review->recordPrice($request->user(), $transaction, $request->flow());

        return back()->with('success', "{$term->name} is \$".number_format($term->amount, 2).' from '.$term->starts_on->format('M j, Y').', and the charge approved. Its history is on its own page.');
    }

    /** Counts a charge in another month than it was charged in. */
    public function month(CountInMonthRequest $request, BankTransaction $transaction, TransactionReview $review): RedirectResponse
    {
        abort_unless($transaction->isOwnedBy($request->user()), 404);

        $review->countIn($request->user(), $transaction, $request->month());

        return back()->with('success', "{$transaction->merchant} counts in ".$request->month()->format('F Y').'.');
    }

    /** Has the user decide each of a merchant's charges, or stops asking. */
    public function ask(AskMerchantRequest $request, BankTransaction $transaction, TransactionReview $review): RedirectResponse
    {
        abort_unless($transaction->isOwnedBy($request->user()), 404);

        $asks = $request->boolean('asks');
        $review->ask($request->user(), $transaction->merchant_key, $asks);

        return back()->with('success', $asks ? "You'll be asked about every {$transaction->merchant} charge." : "{$transaction->merchant} charges are guessed again.");
    }

    public function review(ReviewTransactionsRequest $request, TransactionReview $review): RedirectResponse
    {
        $transactions = $request->transactions();
        $count = $transactions->count();
        $noun = $count === 1 ? 'transaction' : 'transactions';

        if ($request->validated('action') === 'approve') {
            $picks = $request->picks();
            $skipped = $review->approve($request->user(), $transactions->whereNotIn('id', array_keys($picks)), $request->flow());

            foreach ($request->flows()->whereIn('id', $picks) as $flow) {
                $review->approve($request->user(), $transactions->whereIn('id', array_keys($picks, $flow->id)), $flow);
            }

            return back()->with($skipped === $count ? 'error' : 'success', match (true) {
                $skipped === $count => 'Pick what '.($count === 1 ? 'it was' : 'they were').' for first.',
                $skipped > 0 => ($count - $skipped)." approved. {$skipped} still need an expense picked.",
                default => "{$count} {$noun} approved.",
            });
        }

        if ($request->validated('action') === 'undo') {
            $hasTaxPayment = $transactions->contains('status', 'tax_payment');
            $review->undo($request->user(), $transactions);

            return back()->with('success', "{$count} {$noun} back up for review.".($hasTaxPayment ? ' The tax payment is still recorded on the Taxes page: remove it there if it was not one.' : ''));
        }

        $status = $request->validated('action') === 'transfer' ? 'transfer' : 'ignored';
        $review->set($request->user(), $transactions, $status, $request->counterHolding(), $request->has('holding_id'));

        return back()->with('success', "{$count} {$noun} ".($status === 'transfer' ? 'marked as transfers.' : 'ignored.'));
    }
}
