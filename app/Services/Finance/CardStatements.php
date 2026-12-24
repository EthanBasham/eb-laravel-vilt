<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;

/**
 * A credit card's statements: when each closes, what it comes to, when it is
 * due and what is paid on it.
 *
 * A statement closes on the card's `statement_day` (a short month's last day
 * standing in for one it lacks; the month's last day with none set) and
 * covers the days since the one before. It is due on the first payment day
 * after it closes, or `card_default_grace_days` later when the card has no
 * payment day.
 *
 * What a statement comes to is worked out from the card's known balance:
 * its balance at the end of `balance_on`, or today's when it has no date.
 *
 *  - One closed by then is its charges alone, as planned; what was really
 *    owed then is not known.
 *  - One closed by then but not yet due is in the known balance. On autopay
 *    it is paid on its due date: the known balance less what was charged
 *    since it closed. Otherwise it is left to the next, which pays it.
 *  - The next to close starts from what of the known balance that leaves,
 *    and adds the charges landing after the known balance's day.
 *  - A later one is what the one before left unpaid, with a month's
 *    interest on it, plus its own charges.
 *
 * Its cashback comes off it as a statement credit, unless the card pays its
 * rewards into an account (`rewards_account_id`). Charges are the expenses
 * charged to the card landing in the statement's days (Flow::occurrencesIn);
 * money with no day of its own is spread over its month.
 *
 * On autopay (Holding::is_autopaid) each statement is paid in full on its
 * due date, from the card's payment account, and nothing is carried.
 * Otherwise the card's monthly payment is paid, at most what is owed, and
 * the rest carries over at the card's APR, or its intro rate while it has one.
 */
class CardStatements
{
    public function __construct(
        private CardRewards $rewards,
    ) {}

    /**
     * The statements that close from `$from` to `$to`, oldest first.
     *
     * @param  Collection<int, Flow>  $leaves  Fleet::flowLeaves().
     * @param  array<int, float>|null  $shares  CardRewards::shares(), when already worked out.
     * @return list<array<string, mixed>>
     */
    public function between(Holding $card, Collection $leaves, Profile $profile, Carbon $from, Carbon $to, ?array $shares = null): array
    {
        $card->loadMissing('cardOffers');
        $charges = $this->rewards->chargesOn($card, $leaves);
        $shares ??= $this->rewards->shares($charges, collect([$card->loadMissing('cardRewards')]));
        $today = today();
        // The card's balance is known as at the end of this day.
        $knownOn = ($card->balance_on ?? $today)->copy()->startOfDay();
        $known = $card->value;
        $statements = [];
        $carried = null;
        // What autopay pays out of the known balance on a statement closed but not yet due.
        $paidFromKnown = 0.0;

        // Walk from the last statement to close by the known balance, or the
        // range when it starts earlier, so the next knows what it was left.
        $close = $this->closeOnOrAfter($card, $from->copy()->min($knownOn));

        if ($close->gt($knownOn)) {
            $close = $this->closeBefore($card, $close);
        }

        $previous = $this->closeBefore($card, $close);

        while ($close->lte($to)) {
            $isClosed = $close->lte($knownOn);
            $isNext = ! $isClosed && $carried === null;
            // The next statement starts from the known balance, which already
            // has whatever was charged up to its day in it.
            $chargesFrom = $isNext ? $knownOn->copy()->addDay() : $previous->copy()->addDay();
            [$charged, $cashback] = $this->chargedBetween($charges, $shares, $chargesFrom, $close, $profile);
            $credit = $card->rewards_account_id === null ? $cashback : 0.0;

            $interest = 0.0;

            if ($isClosed) {
                $opening = 0.0;
            } elseif ($isNext) {
                $opening = max(0.0, $known - $paidFromKnown);
            } else {
                $opening = $carried;
                $interest = $card->is_autopaid ? 0.0 : $carried * $card->aprOn($close) / 100 / 12;
            }

            $balance = max(0.0, $opening + $interest + $charged - $credit);
            $due = $this->dueFor($card, $close);
            $isOwedInKnown = $isClosed && $due->gt($knownOn);

            if ($isOwedInKnown && $card->is_autopaid) {
                [$chargedSince, $cashbackSince] = $this->chargedBetween($charges, $shares, $close->copy()->addDay(), $knownOn, $profile);
                $balance = max(0.0, $known - ($chargedSince - ($card->rewards_account_id === null ? $cashbackSince : 0.0)));
                $paidFromKnown = $balance;
            }

            $payment = match (true) {
                // In the known balance, and the next statement pays it.
                $isOwedInKnown && ! $card->is_autopaid => 0.0,
                $card->is_autopaid => $balance,
                default => min($card->contribution, $balance),
            };

            if (! $isClosed) {
                $carried = $balance - $payment;
            }

            if ($close->gte($from)) {
                $statements[] = [
                    'opens_on' => $previous->copy()->addDay()->toDateString(),
                    'closes_on' => $close->toDateString(),
                    'due_on' => $due->toDateString(),
                    'grace_days' => (int) $close->diffInDays($due),
                    'is_past' => $close->lt($today),
                    'opening' => round($opening, 2),
                    'charges' => round($charged, 2),
                    'cashback' => round($cashback, 2),
                    'credit' => round($credit, 2),
                    'interest' => round($interest, 2),
                    'balance' => round($balance, 2),
                    'payment' => round($payment, 2),
                    'carried' => round($balance - $payment, 2),
                    'utilization' => $card->credit_limit ? round($balance / $card->credit_limit * 100, 1) : null,
                    'utilization_grade' => $this->grade($card->credit_limit ? $balance / $card->credit_limit * 100 : null),
                ];
            }

            $previous = $close;
            $close = $this->closeOnOrAfter($card, $close->copy()->addDay());
        }

        return $statements;
    }

    /**
     * The next `$count` statements to close, from today.
     *
     * @param  Collection<int, Flow>  $leaves
     * @return list<array<string, mixed>>
     */
    public function upcoming(Holding $card, Collection $leaves, Profile $profile, int $count = 6): array
    {
        $first = $this->closeOnOrAfter($card, today());
        $last = $first->copy();

        for ($i = 1; $i < $count; $i++) {
            $last = $this->closeOnOrAfter($card, $last->copy()->addDay());
        }

        return $this->between($card, $leaves, $profile, $first, $last);
    }

    /**
     * When a purchase is best made, and how much to pay ahead of a statement
     * to have it report a low share of the limit.
     *
     * Bought the day after a statement closes, a purchase waits a whole cycle
     * to be billed and then the grace period to be due; bought on the
     * closing day, only the grace period.
     *
     * @param  list<array<string, mixed>>  $statements  From upcoming().
     * @return array<string, mixed>
     */
    public function insights(Holding $card, array $statements, float $monthlySpend): array
    {
        $close = $this->closeOnOrAfter($card, today());
        $bestDay = $close->copy()->addDay();
        $nextClose = $this->closeOnOrAfter($card, $bestDay);
        $future = collect($statements)->reject->is_past;
        // A typical month: the statements after the next, which starts from
        // whatever is owed today.
        $typical = $future->count() > 1 ? (float) $future->slice(1)->avg('balance') : (float) $future->avg('balance');
        $limit = $card->credit_limit;

        $paydown = fn (float $threshold): ?float => $limit ? round(max(0.0, $typical - $limit * $threshold / 100), 2) : null;

        return [
            'statement_day' => $card->statement_day ?? null,
            'next_close' => $close->toDateString(),
            'next_due' => $this->dueFor($card, $close)->toDateString(),
            'grace_days' => (int) $close->diffInDays($this->dueFor($card, $close)),
            'best_purchase_on' => $bestDay->toDateString(),
            'best_float_days' => (int) $bestDay->diffInDays($this->dueFor($card, $nextClose)),
            'worst_float_days' => (int) $close->diffInDays($this->dueFor($card, $close)),
            'typical_statement' => round($typical, 2),
            'typical_utilization' => $limit ? round($typical / $limit * 100, 1) : null,
            'typical_grade' => $this->grade($limit ? $typical / $limit * 100 : null),
            // Paid before the statement closes, so less of the limit is reported.
            'paydown_for_good' => $paydown((float) config('finance.card_utilization.good')),
            'paydown_for_excellent' => $paydown((float) config('finance.card_utilization.excellent')),
            'good_threshold' => (float) config('finance.card_utilization.good'),
            'excellent_threshold' => (float) config('finance.card_utilization.excellent'),
            // What a month's charges cost if left on the card a month.
            'monthly_interest_if_carried' => round($monthlySpend * $card->aprOn(today()) / 100 / 12, 2),
            'interest_ahead' => round((float) $future->sum('interest'), 2),
        ];
    }

    /**
     * What expenses are planned to come to between two days, both counted.
     *
     * @param  Collection<int, Flow>  $charges
     */
    public function plannedBetween(Collection $charges, Carbon $from, Carbon $to, Profile $profile): float
    {
        return $this->chargedBetween($charges, [], $from, $to, $profile)[0];
    }

    /** The day a statement closes on in a month. */
    public function closeIn(Holding $card, Carbon $month): Carbon
    {
        $month = $month->copy()->startOfMonth();

        return $month->day(min($card->statement_day ?? $month->daysInMonth, $month->daysInMonth));
    }

    /**
     * When a statement closing on a day is due: the first payment day after
     * it, or the default grace period later with none.
     */
    public function dueFor(Holding $card, Carbon $close): Carbon
    {
        if ($card->payment_day === null) {
            return $close->copy()->addDays((int) config('finance.card_default_grace_days'));
        }

        $month = $close->copy()->startOfMonth();
        $due = $month->copy()->day(min($card->payment_day, $month->daysInMonth));

        if ($due->lte($close)) {
            $month->addMonth();
            $due = $month->copy()->day(min($card->payment_day, $month->daysInMonth));
        }

        return $due;
    }

    /** The first closing day on or after a date. */
    private function closeOnOrAfter(Holding $card, Carbon $date): Carbon
    {
        $close = $this->closeIn($card, $date);

        return $close->lt($date->copy()->startOfDay()) ? $this->closeIn($card, $date->copy()->startOfMonth()->addMonth()) : $close;
    }

    /** The closing day before a given one. */
    private function closeBefore(Holding $card, Carbon $close): Carbon
    {
        return $this->closeIn($card, $close->copy()->startOfMonth()->subMonth());
    }

    /**
     * What the charges come to between two days, both counted, and the
     * cashback they earn. Money landing on no day of its own counts for the
     * share of its month's days in the range.
     *
     * @param  Collection<int, Flow>  $charges
     * @param  array<int, float>  $shares
     * @return array{0: float, 1: float}
     */
    private function chargedBetween(Collection $charges, array $shares, Carbon $from, Carbon $to, Profile $profile): array
    {
        $charged = 0.0;
        $cashback = 0.0;

        if ($from->gt($to)) {
            return [0.0, 0.0];
        }

        for ($month = $from->copy()->startOfMonth(); $month->lte($to); $month->addMonth()) {
            $monthEnd = $month->copy()->endOfMonth()->startOfDay();
            $first = $from->copy()->max($month);
            $last = $to->copy()->min($monthEnd);
            $spreadShare = ($first->diffInDays($last) + 1) / $month->daysInMonth;

            foreach ($charges as $flow) {
                foreach ($flow->occurrencesIn($month, $profile->inflation_rate, $profile->retirement_year) as $landing) {
                    $amount = match (true) {
                        $landing['on'] === null => $landing['amount'] * $spreadShare,
                        Carbon::parse($landing['on'])->between($first, $last) => $landing['amount'],
                        default => 0.0,
                    };

                    $charged += $amount;
                    $cashback += $amount * ($shares[$flow->id] ?? 0.0);
                }
            }
        }

        return [$charged, $cashback];
    }

    /** How a share of the limit reads to the bureaus: excellent, good or high; null with no limit. */
    private function grade(?float $utilization): ?string
    {
        return match (true) {
            $utilization === null => null,
            $utilization < (float) config('finance.card_utilization.excellent') => 'excellent',
            $utilization < (float) config('finance.card_utilization.good') => 'good',
            default => 'high',
        };
    }
}
