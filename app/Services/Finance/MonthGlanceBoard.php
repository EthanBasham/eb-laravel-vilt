<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use App\Models\Finance\Actual;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\BalanceUpdate;
use App\Models\Finance\BalanceUpdateLine;
use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\LoanRecord;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\Profile;
use App\Models\Finance\TaxPayment;
use App\Models\Finance\TransactionMatchLine;
use App\Models\Finance\Transfer;
use App\Models\User;

/**
 * Month at a Glance: one month's income and expenses, planned against what
 * was recorded; a calendar of when each lands; the chosen accounts' cash on
 * hand day by day; and the month's balance updates.
 *
 * Planned is what lands in the month (Flow::occurrencesIn), as on Year at a
 * Glance — an annual bill in its month, not a twelfth of it every month. A
 * flotilla's loan payments are expenses here too, as on Income & expenses,
 * but nothing can be recorded against them. An unplanned one-time income is
 * listed when it lands but plans nothing: it counts only as what came in.
 *
 * A loan's payment is the one it had that month (Holding::paymentIn()), so a
 * refinance changes it from the new loan's first payment, and a loan
 * refinanced in the month is listed with what it did. It lands on the loan's
 * payment day, or is spread over the month when it has none.
 *
 * Cash on hand walks an account a day at a time from a known balance — the
 * latest dated one by the month's end (a balance update's, or the account's
 * own balance_on), so the current month starts from the newest — through what
 * lands in it:
 *
 *  - flows paid into or out of it, an income with a paycheck by what is
 *    left after its taxes and deductions; money with no day is spread over
 *    its month;
 *  - cash taken out of a refinance, on the day it closed;
 *  - a credit card on autopay's statements, paid whole on their due dates
 *    from the account it is paid from, and its cashback paid into its
 *    rewards account on the day each statement closes (CardStatements) —
 *    the expenses charged to it leave no account of their own;
 *  - estimated tax payments, when the profile says this account pays them:
 *    what was recorded on the day it was paid, and what is still due on its
 *    due date;
 *  - transfers, which have no day, on the month's last day: a fixed amount
 *    either way, a sweep out of it down to what it keeps, a top-up into it.
 *    Walking back from a balance, only fixed amounts can be undone.
 *
 * Growth and monthly contributions are left out: for a checking account
 * they are nothing, and a cash chart is what this is for.
 */
class MonthGlanceBoard
{
    public function __construct(
        private Fleet $fleet,
        private TaxBoard $taxes,
        private CardStatements $statements,
        private BalanceRecorder $recorder,
        private LoanPayments $loanPayments,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user, Carbon $month): array
    {
        $month = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();
        $profile = Profile::for($user);
        $flows = $this->fleet->flows($user);
        $leaves = $this->fleet->flowLeaves($flows);
        $holdings = $this->fleet->holdings($user);
        $flotillas = $this->fleet->flotillas($user, $holdings, $flows);
        $inflationRate = $profile->inflation_rate;
        $retirementYear = $profile->retirement_year;

        $leaves->each->recordExactActuals($inflationRate);

        $actuals = Actual::query()->onlyOwnedBy($user)->whereDate('month', $month)->pluck('amount', 'flow_id');
        $landings = $leaves->mapWithKeys(fn (Flow $flow): array => [$flow->id => $flow->occurrencesIn($month, $inflationRate, $retirementYear)]);
        $bank = $this->bankTransactions($user, $month);

        // An escrow is in its loan's row.
        $rows = $leaves->reject->is_escrow->map(function (Flow $flow) use ($landings, $actuals, $bank): array {
            $landed = round(array_sum(array_column($landings[$flow->id], 'amount')), 2);
            // An unplanned income was never counted on: it is only what came in.
            $planned = $flow->is_unplanned ? 0.0 : $landed;
            $actual = $actuals->has($flow->id) ? (float) $actuals[$flow->id] : null;
            // Bank charges guessed to it and not yet approved: counted, but marked apart.
            $unreviewed = $flow->is_income ? null : $bank['unreviewed'][$flow->id] ?? null;
            $counted = $actual === null && $unreviewed === null ? null : ($actual ?? 0.0) + ($unreviewed ?? 0.0);
            // The household expense it is an item of, or that it is when it has no items.
            $household = collect([$flow->parent, $flow])->filter()->first(fn (Flow $flow): bool => $flow->direction === 'expense' && $flow->is_itemized && ! $flow->is_bucket);

            return [
                'id' => $flow->id,
                'name' => $flow->name,
                'direction' => $flow->direction,
                'category_label' => $flow->category_label,
                'holding_name' => $flow->holding?->name,
                'is_essential' => $flow->is_essential,
                'household' => $household === null ? null : ['id' => $household->id, 'name' => $household->name],
                'planned' => $planned,
                'landed' => $landed,
                'is_unplanned' => $flow->is_unplanned,
                'actual' => $actual,
                'unreviewed' => $unreviewed,
                // How many approved bank transactions make up the actual, which can then only change on Transactions.
                'transaction_count' => $bank['approved'][$flow->id] ?? 0,
                // Positive is good news either way: more in, or less out.
                'variance' => $counted === null ? null : round($flow->is_income ? $counted - $planned : $planned - $counted, 2),
                'landings' => array_values(array_filter($landings[$flow->id], fn (array $landing): bool => $landing['on'] !== null)),
                // What lands on no day of its own, spread over the month.
                'spread' => round(array_sum(array_column(array_filter($landings[$flow->id], fn (array $landing): bool => $landing['on'] === null), 'amount')), 2),
                'flow' => $flow->props,
            ];
        })->filter(fn (array $row): bool => $row['landed'] != 0.0 || $row['actual'] !== null || $row['unreviewed'] !== null)->values();

        // Charges nobody has placed yet still count against the month.
        if ($bank['unassigned'] !== null) {
            $rows->push([
                'id' => 'unassigned',
                'name' => 'Not placed yet',
                'direction' => 'expense',
                'category_label' => 'Bank charges to review',
                'holding_name' => null,
                'is_essential' => false,
                'household' => null,
                'planned' => 0.0,
                'landed' => 0.0,
                'is_unplanned' => false,
                'actual' => null,
                'unreviewed' => $bank['unassigned'],
                'transaction_count' => 0,
                'variance' => round(-$bank['unassigned'], 2),
                'landings' => [],
                'spread' => 0.0,
                'flow' => null,
                'is_unassigned' => true,
            ]);
        }

        // A flotilla's loans are one row, and every other loan one of its own.
        // Nothing is recorded against them: one checked against the bank is
        // what the bank shows was paid, and any other counts as paid as planned
        // once the month's spending is being recorded.
        $loans = $holdings->where('side', 'liability');
        $isRecordingExpenses = $rows->where('direction', 'expense')->contains(fn (array $row): bool => $row['actual'] !== null || $row['unreviewed'] !== null);
        $paid = $this->loanPayments->between($user, $loans, $month, $month);
        $loanRows = $flotillas->map(fn (Flotilla $flotilla): array => ['id' => "loans-{$flotilla->id}", 'loans' => $loans->where('flotilla_id', $flotilla->id), 'name' => "{$flotilla->name} loan payments", 'landings' => collect($flotilla->loanLandingsIn($month, $inflationRate))])
            ->concat($loans->whereNull('flotilla_id')->map(fn (Holding $loan): array => ['id' => "loan-{$loan->id}", 'loans' => collect([$loan]), 'name' => "{$loan->name} payment", 'landings' => collect([$loan->landingIn($month, $inflationRate)])->where('amount', '>', 0)]))
            ->map(fn (array $row): array => [...$row, ...$this->loansPaid($row['loans'], $paid, $month, $isRecordingExpenses, $inflationRate)])
            ->filter(fn (array $row): bool => $row['landings']->isNotEmpty() || $row['transaction_count'] > 0)
            ->map(fn (array $loans): array => [
                'id' => $loans['id'],
                'name' => $loans['name'],
                'direction' => 'expense',
                'category_label' => 'Loan payments',
                'holding_name' => null,
                'is_essential' => true,
                'household' => null,
                'planned' => round((float) $loans['landings']->sum('amount'), 2),
                'escrow' => round((float) $loans['landings']->sum('escrow'), 2),
                'actual' => $loans['actual'],
                'unreviewed' => $loans['unreviewed'],
                'transaction_count' => $loans['transaction_count'],
                'variance' => $loans['actual'] === null && $loans['unreviewed'] === null ? null : round((float) $loans['landings']->sum('amount') - ($loans['actual'] ?? 0.0) - ($loans['unreviewed'] ?? 0.0), 2),
                // Paid once the bank shows it, rather than taken as planned.
                'is_checked' => $loans['is_checked'],
                'landings' => $loans['landings']->whereNotNull('on')->values()->all(),
                // A loan with no payment day is spread over the month.
                'spread' => round((float) $loans['landings']->whereNull('on')->sum('amount'), 2),
                'flow' => null,
                // Paid on the loans, not recorded here.
                'is_loan' => true,
            ])->values();

        $refinances = LoanRecord::query()->onlyOwnedBy($user)->whereBetween('closed_on', [$month->toDateString(), $end->toDateString()])->inDefaultOrder()->with(['holding.loanRecords', 'account'])->get()
            ->filter(fn (LoanRecord $record): bool => $record->previous() !== null);

        $income = $rows->where('direction', 'income');
        $expenses = $rows->where('direction', 'expense')->concat($loanRows);
        $plannedIncome = (float) $income->sum('planned');
        $plannedExpenses = (float) $expenses->sum('planned');
        $recordedIncome = $income->whereNotNull('actual');
        $recordedExpenses = $expenses->whereNotNull('actual');
        $household = $expenses->whereNotNull('household');
        $recordedHousehold = $household->whereNotNull('actual');

        // Accounts money can land in: not a house, a car or a business.
        $leafAccounts = $this->fleet->leaves($holdings)->where('side', 'asset')
            ->reject(fn (Holding $holding): bool => ! $holding->holds_cash)->values();
        $selected = collect($profile->glance_account_ids ?? [])->intersect($leafAccounts->pluck('id'))->values();
        // With nothing chosen yet, the checking accounts and cash.
        $selected = $selected->isEmpty() ? $leafAccounts->whereIn('type', ['checking', 'cash'])->pluck('id')->values() : $selected;

        $cash = $leafAccounts->whereIn('id', $selected)->map(fn (Holding $account): array => $this->cashOnHand($user, $account, $month, $leaves, $loans, $profile))->values();

        $updates = BalanceUpdate::query()->onlyOwnedBy($user)->whereBetween('taken_at', [$month, $end])->inDefaultOrder()->with('lines')->get();
        // The update today's balances came from: correcting it sets them too.
        $live = $this->recorder->liveUpdate($user);

        // A month gone by is updated as it stood at its end, so its form
        // starts from the balances recorded by then rather than today's.
        $asOf = $end->isPast() ? $this->recorder->balancesAsOf($user, $end) : [];
        $asItStood = fn (Holding $holding): array => array_key_exists($holding->id, $asOf)
            ? [...$holding->props, 'balance' => $asOf[$holding->id], 'value' => $asOf[$holding->id]]
            : $holding->props;

        return [
            'month' => $month->format('Y-m'),
            'year' => $month->year,
            'label' => $month->format('F Y'),
            'is_current' => $month->isSameMonth(now()),
            'today' => today()->toDateString(),
            'income' => $income->values()->all(),
            // Household items last, together under each household expense.
            'expenses' => $expenses->sortBy([
                fn (array $a, array $b): int => ($a['household'] !== null) <=> ($b['household'] !== null),
                fn (array $a, array $b): int => [$a['household']['name'] ?? '', $a['household']['id'] ?? 0] <=> [$b['household']['name'] ?? '', $b['household']['id'] ?? 0],
                ['is_essential', 'desc'], ['planned', 'desc'], ['name', 'asc'],
            ])->values()->all(),
            'totals' => [
                'planned_income' => round($plannedIncome, 2),
                'planned_expenses' => round($plannedExpenses, 2),
                'planned_net' => round($plannedIncome - $plannedExpenses, 2),
                'actual_income' => $recordedIncome->isEmpty() ? null : round((float) $recordedIncome->sum('actual'), 2),
                'actual_expenses' => $recordedExpenses->isEmpty() ? null : round((float) $recordedExpenses->sum('actual'), 2),
                'planned_household' => $household->isEmpty() ? null : round((float) $household->sum('planned'), 2),
                'actual_household' => $recordedHousehold->isEmpty() ? null : round((float) $recordedHousehold->sum('actual'), 2),
                // Bank charges counted but not yet approved, on top of actual_expenses.
                'unreviewed_expenses' => $expenses->whereNotNull('unreviewed')->isEmpty() ? null : round((float) $expenses->sum('unreviewed'), 2),
                'tracked' => $rows->whereNotNull('actual')->count(),
                'rows' => $rows->count(),
            ],
            'calendar' => $this->calendar($month, $rows->concat($loanRows)),
            // Loans refinanced this month: borrowed, so not income, but cash
            // taken out lands in its account.
            'refinances' => $refinances->map(fn (LoanRecord $refinance): array => [
                ...$refinance->props,
                'loan_name' => $refinance->holding->name,
                'old_payment' => $refinance->previous()->payment,
            ])->values()->all(),
            'cash' => [
                'accounts' => $cash->all(),
                'choices' => $leafAccounts->map(fn (Holding $account): array => ['id' => $account->id, 'name' => $account->full_name, 'type_label' => $account->type_label])->values()->all(),
                'selected' => $selected->all(),
                'tax_payment_account_id' => $profile->tax_payment_account_id,
            ],
            // The month's updates, latest last: the latest is the month's net worth.
            'balance_updates' => $updates->map(fn (BalanceUpdate $update): array => [
                ...$update->props,
                'is_used' => $update->is($updates->last()),
                'is_live' => $update->is($live),
                'lines' => $update->lines->map(fn (BalanceUpdateLine $line): array => $line->only(['id', 'name', 'side', 'balance', 'is_changed']))->values()->all(),
            ])->reverse()->values()->all(),
            'balance_sides' => $this->balanceSides($holdings, $asItStood),
            // What Plaid has for this month's form, by holding id.
            'plaid_fills' => $month->isSameMonth(now()) ? $this->plaidFills($user, $holdings) : [],
            'accounts_inside' => $holdings->filter->is_compound
                ->mapWithKeys(fn (Holding $holding): array => [$holding->id => $holding->children->sortByDesc->value->map($asItStood)->values()]),
            // What the flow form offers as "belongs to".
            'holdings' => $this->fleet->flowOwners($user),
        ];
    }

    /**
     * What was paid on some loans in a month: what the bank shows for those
     * checked against it, and for the others what was planned, once the
     * month's spending is being recorded.
     *
     * @param  Collection<int, Holding>  $loans
     * @param  array<string, array{actual: float|null, unreviewed: float|null, count: int}>  $paid  LoanPayments::between().
     * @return array{actual: float|null, unreviewed: float|null, transaction_count: int, is_checked: bool}
     */
    private function loansPaid(Collection $loans, array $paid, Carbon $month, bool $isRecordingExpenses, ?float $inflationRate): array
    {
        $rows = $loans->toBase()->map(fn (Holding $loan): array => $paid["{$loan->id}@{$month->format('Y-m')}"]
            ?? ['actual' => $isRecordingExpenses ? $loan->landingIn($month, $inflationRate)['amount'] : null, 'unreviewed' => null, 'count' => 0, 'is_planned' => true]);
        $sum = fn (string $key): ?float => $rows->whereNotNull($key)->isEmpty() ? null : round((float) $rows->sum($key), 2);

        return ['actual' => $sum('actual'), 'unreviewed' => $sum('unreviewed'), 'transaction_count' => $rows->sum('count'), 'is_checked' => $rows->doesntContain('is_planned', true)];
    }

    /**
     * The month's bank charges as they bear on its expenses: unreviewed ones
     * guessed to an expense, by flow id; unreviewed ones not placed at all
     * (money out only, as money in with no guess is a deposit); and how many
     * approved ones make up each expense's actual.
     *
     * @return array{unreviewed: array<int, float>, unassigned: float|null, approved: array<int, int>}
     */
    private function bankTransactions(User $user, Carbon $month): array
    {
        $transactions = BankTransaction::query()->onlyOwnedBy($user)->onlyCounted()->onlyIn($month)
            ->where(fn ($query) => $query->where('guessed_as', 'expense')->orWhere(fn ($query) => $query->whereNull('guessed_as')->where('amount', '>', 0)))
            ->get(['flow_id', 'status', 'amount', 'guessed_as']);

        // Each part of a charge split between expenses counts as one of its expense's.
        $parts = TransactionMatchLine::query()->whereRelation('transactionMatch', 'user_id', $user->id)->onlyApprovedIn($month)->pluck('flow_id');
        $unreviewed = $transactions->where('status', 'unreviewed');
        $unassigned = $unreviewed->whereNull('flow_id');

        return [
            'unreviewed' => $unreviewed->whereNotNull('flow_id')->groupBy('flow_id')->map(fn (Collection $group): float => round((float) $group->sum('amount'), 2))->all(),
            'unassigned' => $unassigned->isEmpty() ? null : round((float) $unassigned->sum('amount'), 2),
            'approved' => $transactions->where('status', 'approved')->whereNotNull('flow_id')->pluck('flow_id')->merge($parts)->countBy()->all(),
        ];
    }

    /**
     * The balances a connected bank has that are later news than a matched
     * holding's own and differ from it, to fill in the quick balance update
     * (which the user still saves): by holding id, the balance, the day
     * Plaid had it and where from.
     *
     * @param  Collection<int, Holding>  $holdings
     * @return array<int, array{balance: float, on: string, source: string}>
     */
    private function plaidFills(User $user, Collection $holdings): array
    {
        $leaves = $this->fleet->leaves($holdings)->keyBy('id');

        return PlaidAccount::query()->onlyOwnedBy($user)->whereNotNull('holding_id')->whereNotNull('current_balance')->with('item')->get()
            ->filter(fn (PlaidAccount $account): bool => $leaves->has($account->holding_id)
                && $account->isNewerThan($leaves[$account->holding_id])
                && abs($account->fill_balance - $leaves[$account->holding_id]->balance) >= 0.005)
            ->mapWithKeys(fn (PlaidAccount $account): array => [$account->holding_id => [
                'balance' => $account->fill_balance,
                'on' => $account->balance_at->toDateString(),
                'source' => $account->source,
            ]])
            ->all();
    }

    /**
     * Each day of the month with what lands on it, and the money with no day
     * spread evenly across them all.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array{days: list<array<string, mixed>>, spread: list<array<string, mixed>>}
     */
    private function calendar(Carbon $month, Collection $rows): array
    {
        $days = $month->daysInMonth;
        $spread = $rows->filter(fn (array $row): bool => $row['spread'] > 0)
            ->map(fn (array $row): array => ['name' => $row['name'], 'direction' => $row['direction'], 'amount' => $row['spread'], 'per_day' => round($row['spread'] / $days, 2)])
            ->values();
        $perDay = fn (string $direction): float => (float) $spread->where('direction', $direction)->sum('amount') / $days;

        return [
            'days' => collect(range(1, $days))->map(function (int $day) use ($month, $rows, $perDay): array {
                $date = $month->copy()->day($day)->toDateString();
                $landings = $rows->flatMap(fn (array $row): array => collect($row['landings'])
                    ->where('on', $date)
                    ->map(fn (array $landing): array => ['name' => $row['name'], 'direction' => $row['direction'], 'amount' => round($landing['amount'], 2)])
                    ->all())->values();
                $in = (float) $landings->where('direction', 'income')->sum('amount') + $perDay('income');
                $out = (float) $landings->where('direction', 'expense')->sum('amount') + $perDay('expense');

                return ['date' => $date, 'landings' => $landings->all(), 'income' => round($in, 2), 'expenses' => round($out, 2), 'net' => round($in - $out, 2)];
            })->all(),
            'spread' => $spread->all(),
        ];
    }

    /**
     * One account's balance at the end of each day of the month, walked from
     * the nearest balance known.
     *
     * @param  Collection<int, Flow>  $leaves
     * @param  Collection<int, Holding>  $loans
     * @return array<string, mixed>
     */
    private function cashOnHand(User $user, Holding $account, Carbon $month, Collection $leaves, Collection $loans, Profile $profile): array
    {
        $end = $month->copy()->endOfMonth()->startOfDay();
        [$anchorOn, $anchorBalance, $anchorLabel] = $this->anchor($user, $account, $month);

        $from = $anchorOn->lt($month) ? $anchorOn->copy() : $month->copy();
        $to = $anchorOn->gt($end) ? $anchorOn->copy() : $end->copy();
        $changes = $this->dailyChanges($user, $account, $from, $to, $leaves, $loans, $profile);
        $transfers = Transfer::query()->onlyOwnedBy($user)->onlyActive()->inDefaultOrder()
            ->where(fn ($query) => $query->where('from_holding_id', $account->id)->orWhere('to_holding_id', $account->id))->get();

        // The balance at the start of each day, from the anchor both ways.
        $opening = [$anchorOn->toDateString() => $anchorBalance];

        for ($day = $anchorOn->copy(); $day->lt($to); $day->addDay()) {
            $close = $opening[$day->toDateString()] + ($changes[$day->toDateString()] ?? 0.0);

            if ($day->isLastOfMonth()) {
                $close += $this->transfersAt($transfers, $account, $close, walkingBack: false);
            }

            $opening[$day->copy()->addDay()->toDateString()] = $close;
        }

        for ($day = $anchorOn->copy()->subDay(); $day->gte($from); $day->subDay()) {
            $next = $opening[$day->copy()->addDay()->toDateString()];
            $undo = $day->isLastOfMonth() ? $this->transfersAt($transfers, $account, $next, walkingBack: true) : 0.0;

            $opening[$day->toDateString()] = $next - $undo - ($changes[$day->toDateString()] ?? 0.0);
        }

        $series = collect(range(1, $month->daysInMonth))->map(function (int $dayOfMonth) use ($month, $opening, $changes, $transfers, $account): array {
            $day = $month->copy()->day($dayOfMonth);
            $close = $opening[$day->toDateString()] + ($changes[$day->toDateString()] ?? 0.0);

            if ($day->isLastOfMonth()) {
                $close += $this->transfersAt($transfers, $account, $close, walkingBack: false);
            }

            return ['date' => $day->toDateString(), 'balance' => round($close, 2)];
        });

        $low = $series->sortBy('balance')->first();
        $high = $series->sortByDesc('balance')->first();

        return [
            'id' => $account->id,
            'name' => $account->full_name,
            'from' => $anchorLabel,
            'opening' => round($opening[$month->toDateString()], 2),
            'closing' => $series->last()['balance'],
            'low' => $low,
            'high' => $high,
            'swing' => round($high['balance'] - $low['balance'], 2),
            'series' => $series->all(),
        ];
    }

    /**
     * The balance a walk starts from, as [day, balance at its start, words].
     * Each balance update and the account's own dated balance is the balance
     * at the end of its day, whatever time it was taken: what landed that day
     * is already in it, so the walk starts from the next. The latest known by
     * the month's end is taken (the account's own on a tie: it is the one
     * kept up to date), failing that the first after; and with no date known
     * at all, the account's balance as today's.
     *
     * @return array{0: Carbon, 1: float, 2: string}
     */
    private function anchor(User $user, Holding $account, Carbon $month): array
    {
        $known = BalanceUpdateLine::query()->where('holding_id', $account->id)
            ->whereHas('balanceUpdate', fn ($query) => $query->onlyOwnedBy($user))
            ->with('balanceUpdate')->get()
            ->map(fn (BalanceUpdateLine $line): array => [$line->balanceUpdate->taken_at->copy()->startOfDay(), $line->balance, 'the balance update of']);

        if ($account->balance_on !== null) {
            $known->push([$account->balance_on->copy()->startOfDay(), $account->value, 'the balance as of']);
        }

        // Sorting is stable, so the account's own stays after an update on its day.
        $known = $known->sortBy(fn (array $balance): string => $balance[0]->toDateString())->values();
        $byEnd = $month->copy()->endOfMonth()->startOfDay();
        $chosen = $known->filter(fn (array $balance): bool => $balance[0]->lte($byEnd))->last() ?? $known->first();

        if ($chosen === null) {
            return [today(), $account->value, 'today\'s balance'];
        }

        [$on, $balance, $words] = $chosen;

        return [$on->copy()->addDay(), $balance, $words.' '.$on->format('M j, Y')];
    }

    /**
     * What lands in or leaves the account each day from one date to another,
     * keyed "Y-m-d". Money with no day is spread over its month.
     *
     * @param  Collection<int, Flow>  $leaves
     * @param  Collection<int, Holding>  $loans
     * @return array<string, float>
     */
    private function dailyChanges(User $user, Holding $account, Carbon $from, Carbon $to, Collection $leaves, Collection $loans, Profile $profile): array
    {
        $changes = [];
        $add = function (string $date, float $amount) use (&$changes): void {
            $changes[$date] = ($changes[$date] ?? 0.0) + $amount;
        };

        $land = function (Carbon $month, ?string $on, float $amount) use ($add): void {
            if ($on !== null) {
                $add($on, $amount);

                return;
            }

            foreach (range(1, $month->daysInMonth) as $day) {
                $add($month->copy()->day($day)->toDateString(), $amount / $month->daysInMonth);
            }
        };

        // An item with no account of its own is paid wherever its bucket or
        // household expense is, as in the projections.
        $routed = $leaves->filter(fn (Flow $flow): bool => $flow->routed_account_id === $account->id);
        $paidFromHere = $loans->where('payment_account_id', $account->id);

        for ($month = $from->copy()->startOfMonth(); $month->lte($to); $month->addMonth()) {
            foreach ($routed as $flow) {
                $sign = $flow->is_income ? $flow->take_home_share : -1.0;

                foreach ($flow->occurrencesIn($month, $profile->inflation_rate, $profile->retirement_year) as $landing) {
                    $land($month, $landing['on'], $sign * $landing['amount']);
                }
            }

            // The escrow is among the flows, paid from the same account.
            foreach ($paidFromHere as $loan) {
                $land($month, $loan->landingIn($month)['on'], -$loan->paymentIn($month));
            }
        }

        // A card's statements, paid on their due dates by autopay, and its
        // cashback paid in when each closes. A statement due in the range
        // may have closed a month or two before it.
        $cards = $loans->filter(fn (Holding $card): bool => ($card->is_autopaid && $card->payment_account_id === $account->id) || ($card->has_rewards && $card->rewards_account_id === $account->id));

        foreach ($cards as $card) {
            foreach ($this->statements->between($card, $leaves, $profile, $from->copy()->subMonths(2), $to) as $statement) {
                if ($card->is_autopaid && $card->payment_account_id === $account->id && $statement['payment'] > 0 && Carbon::parse($statement['due_on'])->between($from, $to)) {
                    $add($statement['due_on'], -$statement['payment']);
                }

                if ($card->rewards_account_id === $account->id && $statement['cashback'] > 0 && Carbon::parse($statement['closes_on'])->between($from, $to)) {
                    $add($statement['closes_on'], $statement['cashback']);
                }
            }
        }

        // Cash taken out of a refinance, on the day it closed.
        LoanRecord::query()->onlyOwnedBy($user)->where('account_id', $account->id)->where('cash_out', '>', 0)
            ->whereBetween('closed_on', [$from->toDateString(), $to->toDateString()])->get()
            ->each(fn (LoanRecord $refinance) => $add($refinance->closed_on->toDateString(), $refinance->cash_out));

        if ($profile->tax_payment_account_id === $account->id) {
            foreach ($this->taxPayments($user, $from, $to) as $date => $amount) {
                $add($date, -$amount);
            }
        }

        return $changes;
    }

    /**
     * Estimated tax paid out between two dates, by day: what was recorded,
     * on the day it was paid, and from today on what the schedule still has
     * due on its due date.
     *
     * @return array<string, float>
     */
    private function taxPayments(User $user, Carbon $from, Carbon $to): array
    {
        $paid = TaxPayment::query()->onlyOwnedBy($user)->whereBetween('paid_on', [$from, $to])->get()
            ->groupBy(fn (TaxPayment $payment): string => $payment->paid_on->toDateString())
            ->map(fn (Collection $onDay): float => (float) $onDay->sum('amount'));

        // Nothing is still due in a walk that ends before today.
        $due = collect($to->lt(today()) ? [] : $this->taxes->schedule($user))
            ->filter(fn (array $payment): bool => Carbon::parse($payment['due_on'])->between($from->copy()->max(today()), $to))
            ->mapWithKeys(fn (array $payment): array => [$payment['due_on'] => max(0.0, $payment['federal']['due'] - $payment['federal']['paid'])
                + max(0.0, $payment['state_local']['due'] - $payment['state_local']['paid'])]);

        $days = $paid->all();

        foreach ($due as $date => $amount) {
            $days[$date] = ($days[$date] ?? 0.0) + $amount;
        }

        return $days;
    }

    /**
     * What the account's transfers move at a month's end: positive in,
     * negative out. Walking back from a known balance only a fixed amount
     * can be undone; a sweep or top-up depends on the balance it ran on.
     *
     * @param  Collection<int, Transfer>  $transfers
     */
    private function transfersAt(Collection $transfers, Holding $account, float $balance, bool $walkingBack): float
    {
        $moved = 0.0;

        foreach ($transfers as $transfer) {
            $isOut = $transfer->from_holding_id === $account->id;

            $amount = match (true) {
                $transfer->kind === 'fixed' => $transfer->amount ?? 0.0,
                $walkingBack => 0.0,
                $transfer->kind === 'sweep' && $isOut => max(0.0, $balance + $moved - $transfer->keep_balance),
                $transfer->kind === 'top_up' && ! $isOut => max(0.0, $transfer->keep_balance - ($balance + $moved)),
                default => 0.0,
            };

            if ($transfer->kind !== 'fixed' && $transfer->amount !== null) {
                $amount = min($amount, $transfer->amount);
            }

            $moved += $isOut ? -$amount : $amount;
        }

        return $moved;
    }

    /**
     * The quick balance update's sides: every top-level holding, a
     * flotilla's included, grouped as the Fleet page groups them.
     *
     * @param  Collection<int, Holding>  $holdings
     * @param  callable(Holding): array<string, mixed>  $propsOf  Each holding's props as the form starts from them.
     * @return list<array<string, mixed>>
     */
    private function balanceSides(Collection $holdings, callable $propsOf): array
    {
        return collect(['asset' => 'Assets', 'liability' => 'Liabilities'])->map(fn (string $title, string $side): array => [
            'key' => $side,
            'title' => $title,
            'empty' => $side === 'asset' ? 'No assets yet.' : 'No debts recorded.',
            'groups' => $holdings->where('side', $side)->groupBy(fn (Holding $holding): string => $holding->group)
                ->map(fn (Collection $group): array => $group->map($propsOf)->values()->all())->all(),
        ])->values()->all();
    }
}
