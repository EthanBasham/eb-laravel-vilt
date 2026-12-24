<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use App\Models\Finance\Holding;
use App\Models\User;

/**
 * A loan's page: where its next payment goes, how far it is paid down, what
 * paying more would save, and what the bank shows was paid against what was
 * due. Any debt but a credit card, whose page is CardBoard's.
 */
class LoanBoard
{
    /** How many months of payments to look back over, this one included. */
    private const MONTHS = 6;

    /** What paying more is worked out for until another amount is asked for. */
    private const EXTRA = 100.0;

    public function __construct(
        private LoanPayments $payments,
    ) {}

    /** Whether a holding has this page. */
    public function appliesTo(Holding $holding): bool
    {
        return ! $holding->is_asset && ! $holding->has_rewards;
    }

    /**
     * @param  array<string, mixed>  $input  `extra`, the amount more to pay a month.
     * @return array<string, mixed>
     */
    public function for(User $user, Holding $loan, array $input): array
    {
        $extra = ToolInput::numbers($input, ['extra' => [self::EXTRA, 0, 1_000_000]])['extra'];

        return [
            'next_payment' => $this->nextPayment($loan),
            'progress' => $this->progress($loan),
            'extra' => $this->withExtra($loan, $extra),
            'payments' => $this->paid($user, $loan),
        ];
    }

    /**
     * The next payment and its parts. `unpaid_interest` is what a payment too
     * small to cover its interest leaves to be added to the loan.
     *
     * @return array{on: string|null, month: string, total: float, interest: float, principal: float, escrow: float, unpaid_interest: float}|null
     */
    private function nextPayment(Holding $loan): ?array
    {
        if ($loan->value <= 0 || $loan->contribution <= 0) {
            return null;
        }

        $month = $loan->nextPaymentMonth();
        $charged = $loan->value * $loan->annual_rate / 100 / 12;
        $payment = min($loan->contribution, $loan->value + $charged);
        $interest = min($charged, $payment);
        $escrow = $loan->escrowIn($month);

        return [
            'on' => $loan->payment_day ? $month->copy()->day(min($loan->payment_day, $month->daysInMonth))->toDateString() : null,
            'month' => $month->toDateString(),
            'total' => round($payment + $escrow, 2),
            'interest' => round($interest, 2),
            'principal' => round($payment - $interest, 2),
            'escrow' => round($escrow, 2),
            'unpaid_interest' => round($charged - $interest, 2),
        ];
    }

    /**
     * How much of what was borrowed is paid off, of the loan as it stands
     * since any refinance. Null when that is not recorded, or more is owed
     * than was borrowed.
     *
     * @return array{borrowed: float, paid: float, percent: float, payments_made: int|null, term_months: int|null, is_refinanced: bool}|null
     */
    private function progress(Holding $loan): ?array
    {
        $record = $loan->currentLoan();

        if (! $record?->amount || $record->amount < $loan->value) {
            return null;
        }

        $paid = $record->amount - $loan->value;
        $first = $record->first_payment_month;

        return [
            'borrowed' => round($record->amount, 2),
            'paid' => round($paid, 2),
            'percent' => round($paid / $record->amount * 100, 1),
            'payments_made' => $first === null ? null : (int) $first->diffInMonths($loan->nextPaymentMonth()),
            'term_months' => $record->term_months,
            'is_refinanced' => $loan->loanRecords->count() > 1,
        ];
    }

    /**
     * When it is paid off with an amount more each month, against today's
     * payment. The savings are null when today's payment never clears it.
     *
     * @return array{amount: float, on: string|null, months_sooner: int|null, interest_saved: float|null}|null
     */
    private function withExtra(Holding $loan, float $extra): ?array
    {
        $today = $loan->payoff;
        $faster = $loan->payoffPaying($loan->contribution + $extra);

        if ($today === null || $faster === null) {
            return null;
        }

        $isCompared = $today['on'] !== null && $faster['on'] !== null;

        return [
            'amount' => $extra,
            'on' => $faster['on'],
            'months_sooner' => $isCompared ? $today['payments'] - $faster['payments'] : null,
            'interest_saved' => $isCompared ? round($today['interest'] - $faster['interest'], 2) : null,
        ];
    }

    /**
     * What the bank shows was paid in each recent month, newest first, with
     * what was due then. Null for a loan not checked against the bank.
     *
     * @return list<array{month: string, due_on: string|null, due: float, paid: float|null, is_unreviewed: bool, is_pending: bool, is_to_come: bool}>|null
     */
    private function paid(User $user, Holding $loan): ?array
    {
        $checked = $this->payments->between($user, collect([$loan]), now()->startOfMonth()->subMonths(self::MONTHS - 1), now());

        if ($checked === []) {
            return null;
        }

        return collect($checked)->map(function (array $payment, string $key) use ($loan): array {
            $month = Carbon::createFromFormat('!Y-m', explode('@', $key)[1]);
            $due = $loan->landingIn($month);
            $isFound = $payment['actual'] !== null || $payment['unreviewed'] !== null;

            return [
                'month' => $month->toDateString(),
                'due_on' => $due['on'],
                'due' => round($due['amount'], 2),
                'paid' => $isFound ? round(($payment['actual'] ?? 0.0) + ($payment['unreviewed'] ?? 0.0), 2) : null,
                'is_unreviewed' => $payment['unreviewed'] !== null,
                // Seen, but its amount waits until it posts.
                'is_pending' => ! $isFound && $payment['count'] > 0,
                'is_to_come' => $payment['count'] === 0 && ($due['on'] ?? $month->copy()->endOfMonth()->toDateString()) >= today()->toDateString(),
            ];
        })->sortByDesc('month')->values()->all();
    }
}
