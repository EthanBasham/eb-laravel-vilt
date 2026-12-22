<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\MatchDepositsRequest;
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

    public function review(ReviewTransactionsRequest $request, TransactionReview $review): RedirectResponse
    {
        $transactions = $request->transactions();
        $count = $transactions->count();
        $noun = $count === 1 ? 'transaction' : 'transactions';

        if ($request->validated('action') === 'approve') {
            $skipped = $review->approve($request->user(), $transactions, $request->flow());

            return back()->with($skipped === $count ? 'error' : 'success', match (true) {
                $skipped === $count => 'Pick what '.($count === 1 ? 'it was' : 'they were').' for first.',
                $skipped > 0 => ($count - $skipped)." approved. {$skipped} still need an expense picked.",
                default => "{$count} {$noun} approved.",
            });
        }

        if ($request->validated('action') === 'undo') {
            $review->undo($request->user(), $transactions);

            return back()->with('success', "{$count} {$noun} back up for review.");
        }

        $status = $request->validated('action') === 'transfer' ? 'transfer' : 'ignored';
        $review->set($request->user(), $transactions, $status);

        return back()->with('success', "{$count} {$noun} ".($status === 'transfer' ? 'marked as transfers.' : 'ignored.'));
    }
}
