<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\BalanceUpdate;
use App\Models\Finance\BalanceUpdateLine;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\PlaidAccount;
use App\Models\Finance\Profile;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * The Fleet page: every asset and liability, the properties, and a summary
 * of the balance sheet they make — how it has moved since the last balance
 * update, how long the cash would last, what the debt takes of income, and
 * how fast net worth is growing a month — and its parts over a few months
 * either side of today.
 */
class FleetBoard
{
    /** How many months the trend looks back, and ahead. */
    private const TREND_MONTHS = 6;

    public function __construct(
        private Fleet $fleet,
        private FleetProjector $projector,
        private TaxCalculator $tax,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        $profile = Profile::for($user);
        $holdings = $this->fleet->holdings($user, $profile);
        $flows = $this->fleet->flows($user);
        // A flotilla's holdings are listed with it, not on their own.
        $standalone = $holdings->whereNull('flotilla_id');
        $totals = $this->fleet->totals($holdings);
        $breakdown = $this->fleet->netWorthBreakdown($holdings);
        $cashflow = $this->fleet->cashflow($flows, $holdings, $this->tax->monthlyRunRateTax($this->fleet->flowLeaves($flows), $profile));
        $leaves = $this->fleet->leaves($holdings);
        $flotillas = $this->fleet->flotillas($user, $holdings, $flows);

        return [
            'assets' => $standalone->where('side', 'asset')->map->props->values(),
            'liabilities' => $standalone->where('side', 'liability')->map->props->values(),
            'flotillas' => $flotillas->map->props->values(),
            'bank_links' => $this->bankLinks($user, $leaves),
            'totals' => $totals,
            // What the asset and liability tables list, a flotilla's holdings aside.
            'listed' => $this->fleet->totals($standalone),
            'breakdown' => $breakdown,
            'credit' => $this->fleet->credit($holdings),
            'trend' => $this->trend($user, $leaves, $breakdown),
            'summary' => [
                ...$this->sinceLastUpdate($user, $totals),
                'runway' => $this->runway($breakdown['liquid'], $cashflow['expenses']),
                'debt' => $this->debt($leaves->where('side', 'liability'), $cashflow['income'] - (float) $flotillas->sum->vacancy_loss),
                'momentum' => $this->momentum($leaves, $flows, $cashflow['net'], $profile),
            ],
        ];
    }

    /**
     * The bank accounts matched through Plaid, named, by the holding listed
     * for them: an account inside another counts for the outer one.
     *
     * @param  Collection<int, Holding>  $leaves
     * @return array<int, list<string>>
     */
    private function bankLinks(User $user, Collection $leaves): array
    {
        $listedIds = $leaves->mapWithKeys(fn (Holding $holding): array => [$holding->id => $holding->parent_id ?? $holding->id]);

        return PlaidAccount::query()->onlyOwnedBy($user)->whereIn('holding_id', $listedIds->keys())->with('item')->orderBy('id')->get()
            ->groupBy(fn (PlaidAccount $account): int => $listedIds[$account->holding_id])
            ->map(fn (Collection $accounts): array => $accounts->map->source->values()->all())
            ->all();
    }

    /**
     * When balances were last updated, and how each total has moved since
     * the last update before this month — measured from before this month,
     * as the overview does, so an update made today does not leave the
     * change at nothing.
     *
     * @param  array{assets: float, liabilities: float, net_worth: float}  $totals
     * @return array{updated_on: ?string, since: array{taken_on: string, assets: float, liabilities: float, net_worth: float}|null}
     */
    private function sinceLastUpdate(User $user, array $totals): array
    {
        $updates = BalanceUpdate::query()->onlyOwnedBy($user);
        $latest = (clone $updates)->latest('taken_at')->first();
        $baseline = $updates->where('taken_at', '<', now()->startOfMonth())->latest('taken_at')->first();

        return [
            'updated_on' => $latest?->taken_at->toDateString(),
            'since' => $baseline ? [
                'taken_on' => $baseline->taken_at->toDateString(),
                'assets' => round($totals['assets'] - $baseline->assets, 2),
                'liabilities' => round($totals['liabilities'] - $baseline->liabilities, 2),
                'net_worth' => round($totals['net_worth'] - $baseline->net_worth, 2),
            ] : null,
        ];
    }

    /**
     * How many months the liquid money would cover today's spending: every
     * expense's run rate and every loan payment, before tax, since tax goes
     * with the income. Months is null with nothing spent.
     *
     * @return array{liquid: float, expenses: float, months: ?float}
     */
    private function runway(float $liquid, float $expenses): array
    {
        return [
            'liquid' => $liquid,
            'expenses' => $expenses,
            'months' => $expenses > 0 ? round(max(0.0, $liquid) / $expenses, 1) : null,
        ];
    }

    /**
     * The debt-to-income ratio: what is paid on the debts a month, escrow
     * and all, as a percentage of the month's income before tax, less the
     * rent its flotillas expect to lose to vacancy. The ratio is null
     * with no income; the whole of it with nothing owed.
     *
     * @param  Collection<int, Holding>  $debts
     * @return array{ratio: ?float, payments: float, income: float}|null
     */
    private function debt(Collection $debts, float $income): ?array
    {
        $owing = $debts->filter(fn (Holding $debt): bool => $debt->value > 0);

        if ($owing->isEmpty()) {
            return null;
        }

        $payments = (float) $owing->sum->payment;

        return [
            'ratio' => $income > 0 ? round($payments / $income * 100, 1) : null,
            'payments' => round($payments, 2),
            'income' => round($income, 2),
        ];
    }

    /**
     * What net worth gains a month, in two parts:
     *
     * - `controlled` — what you put in: each asset's monthly contribution
     *   plus the principal this month's loan payments pay down
     *   (Holding::monthly_principal), and what is left over (leftOver()),
     *   which is negative when more goes out than comes in;
     * - `growth` — what the assets earn on their own: a month of each one's
     *   expected rate, as FleetProjector grows it. An account that follows
     *   the market grows at the profile's market return (`market_rate`);
     *   every other asset at its own rate.
     *
     * Read off the leaves, so an account inside another counts once.
     *
     * @param  Collection<int, Holding>  $leaves
     * @param  Collection<int, Flow>  $flows
     * @param  float  $net  The month's income less tax, expenses and loan payments.
     * @return array{contributed: float, principal: float, left_over: float, controlled: float, growth: float, market_rate: float}
     */
    private function momentum(Collection $leaves, Collection $flows, float $net, Profile $profile): array
    {
        $assets = $leaves->where('side', 'asset');

        $contributed = (float) $assets->sum->monthly_contribution;
        $principal = (float) $leaves->sum->monthly_principal;
        $leftOver = $this->leftOver($flows, $net, $contributed);
        $growth = (float) $assets->sum(fn (Holding $asset): float => max(0.0, $asset->value) * Amortization::monthlyGrowth($asset->expected_rate));

        return [
            'contributed' => round($contributed, 2),
            'principal' => round($principal, 2),
            'left_over' => round($leftOver, 2),
            'controlled' => round($contributed + $principal + $leftOver, 2),
            'growth' => round($growth, 2),
            'market_rate' => (float) $profile->market_return_rate,
        ];
    }

    /**
     * What is left of a month's income at today's run rate once everything
     * is paid and saved: the net less what a paycheck spends before it
     * arrives (premiums, an FSA) and less what is paid into the accounts.
     * What an employer pays into them never was income, so it is not taken
     * off.
     *
     * @param  Collection<int, Flow>  $flows
     */
    private function leftOver(Collection $flows, float $net, float $contributed): float
    {
        $lines = $this->fleet->flowLeaves($flows)->where('direction', 'income')->filter->has_paycheck
            // Each line works out its month from its job, which is already in hand.
            ->flatMap(fn (Flow $flow): Collection => $flow->paycheckLines->each->setRelation('flow', $flow));
        $spent = (float) $lines->where('section', 'deduction')
            ->reject(fn (PaycheckLine $line): bool => (bool) config("finance.paycheck_line_types.{$line->type}.account"))
            ->sum->current_monthly_amount;
        $fromEmployer = (float) $lines->where('section', 'benefit')->whereNotNull('account_id')->sum->current_monthly_amount;

        return $net - $spent - ($contributed - $fromEmployer);
    }

    /**
     * Net worth and its parts month by month: the last balance update in
     * each of the past few months (a month with none is left out), today,
     * and the same months ahead as FleetProjector walks the holdings
     * forward. `offset` is months from today.
     *
     * @param  Collection<int, Holding>  $leaves
     * @param  array{retirement: float, liquid: float, invested: float, equity: float, unsecured_debt: float}  $breakdown
     * @return list<array{month: string, offset: int, kind: string, taken_on: ?string, retirement: float, liquid: float, invested: float, equity: float, unsecured_debt: float, net_worth: float}>
     */
    private function trend(User $user, Collection $leaves, array $breakdown): array
    {
        $point = fn (CarbonInterface $month, int $offset, string $kind, array $parts, ?string $takenOn = null): array => [
            'month' => $month->format('Y-m'),
            'offset' => $offset,
            'kind' => $kind,
            'taken_on' => $takenOn,
            ...$parts,
            'net_worth' => round($parts['retirement'] + $parts['liquid'] + $parts['invested'] + $parts['equity'] - $parts['unsecured_debt'], 2),
        ];

        $thisMonth = now()->startOfMonth();
        $points = [];

        // The latest update in each past month is that month's actual.
        $updates = BalanceUpdate::query()->onlyOwnedBy($user)
            ->whereBetween('taken_at', [$thisMonth->copy()->subMonths(self::TREND_MONTHS), $thisMonth->copy()->subSecond()])
            ->with('lines')->inDefaultOrder()->get()
            ->groupBy(fn (BalanceUpdate $update): string => $update->taken_at->format('Y-m'))
            ->map->last();

        for ($offset = -self::TREND_MONTHS; $offset < 0; $offset++) {
            $month = $thisMonth->copy()->addMonths($offset);
            $update = $updates->get($month->format('Y-m'));

            if ($update) {
                $points[] = $point($month, $offset, 'recorded', $this->recordedBreakdown($update, $leaves), $update->taken_at->toDateString());
            }
        }

        $points[] = $point($thisMonth, 0, 'current', $breakdown, now()->toDateString());

        $projection = $this->projector->project($leaves, self::TREND_MONTHS)['holdings'];

        for ($offset = 1; $offset <= self::TREND_MONTHS; $offset++) {
            $parts = $this->fleet->breakdownOf($leaves, fn (Holding $leaf): float => $projection[$leaf->id][$offset]);
            $points[] = $point($thisMonth->copy()->addMonths($offset), $offset, 'projected', $parts);
        }

        return $points;
    }

    /**
     * A balance update's figures split as today's net worth is. Each line
     * goes in its holding's part; a line whose holding has since been
     * deleted (or now holds other accounts) can no longer say which, so an
     * asset counts as equity — the part for everything not otherwise
     * placed — and a debt as unsecured.
     *
     * @param  Collection<int, Holding>  $leaves
     * @return array{retirement: float, liquid: float, invested: float, equity: float, unsecured_debt: float}
     */
    private function recordedBreakdown(BalanceUpdate $update, Collection $leaves): array
    {
        $balances = $update->lines->pluck('balance', 'holding_id');
        $parts = $this->fleet->breakdownOf($leaves, fn (Holding $leaf): float => (float) ($balances[$leaf->id] ?? 0.0));
        $orphans = $update->lines->filter(fn (BalanceUpdateLine $line): bool => $line->holding_id === null || ! $leaves->contains('id', $line->holding_id));

        $parts['equity'] = round($parts['equity'] + (float) $orphans->where('side', 'asset')->sum('balance'), 2);
        $parts['unsecured_debt'] = round($parts['unsecured_debt'] + (float) $orphans->where('side', 'liability')->sum('balance'), 2);

        return $parts;
    }
}
