<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\Profile;
use App\Models\User;
use Closure;

/**
 * Reads a user's fleet — their holdings and flows — the way every tool wants
 * it: loaded once, with the relations the accessors read already attached.
 *
 * Bound as a plain class, not a singleton, so nothing is remembered between
 * requests (or between the requests of one test).
 */
class Fleet
{
    /**
     * The fleet as it is listed: top-level holdings, each carrying the
     * accounts inside it. Totalling these counts every dollar once, because a
     * compound holding's value is its children's.
     *
     * Each child is handed its parent and an empty set of children up front.
     * The accessors read both, and without this every child would go back to
     * the database to learn that it has a parent and no children.
     *
     * Pass the user's profile when the caller has it already, or it is read
     * here.
     *
     * @return Collection<int, Holding>
     */
    public function holdings(User $user, ?Profile $profile = null): Collection
    {
        $holdings = Holding::query()->onlyOwnedBy($user)->onlyTopLevel()
            ->with(['positions', 'children' => fn ($query) => $query->withExists('paycheckLines as set_by_payroll'), 'children.positions'])
            ->withExists('paycheckLines as set_by_payroll')
            ->inDefaultOrder()->get();

        // Each loan's escrow and history, which what is paid on it in a month
        // reads, the account it is paid from, and a card's rewards.
        $holdings->where('side', 'liability')->loadMissing(['escrowFlows', 'loanRecords', 'paymentAccount.parent', 'rewardsAccount', 'cardRewards', 'cardOffers']);

        // One profile for the lot: a holding that follows the market reads
        // its market return.
        $profile ??= Profile::for($user);

        $holdings->each(function (Holding $holding) use ($profile): void {
            $holding->setRelation('parent', null)->setRelation('profile', $profile);

            $holding->children->each(fn (Holding $child) => $child
                ->setRelation('parent', $holding)
                ->setRelation('profile', $profile)
                ->setRelation('children', $holding->newCollection()));
        });

        // Largest first within each side, by what each is worth: the query
        // can only order by the balance column, which is nothing for a
        // holding valued by the accounts or positions inside it.
        return $holdings->sortBy([['side', 'asc'], fn (Holding $a, Holding $b): int => $b->value <=> $a->value])->values();
    }

    /**
     * The user's flotillas, each handed its holdings out of the listing
     * given — Fleet::holdings() — and each holding its flows out of the
     * flows given — Fleet::flows() — so nothing is loaded twice.
     *
     * @param  Collection<int, Holding>  $holdings
     * @param  Collection<int, Flow>  $flows
     * @return Collection<int, Flotilla>
     */
    public function flotillas(User $user, Collection $holdings, Collection $flows): Collection
    {
        $flowsByHolding = $flows->whereNotNull('holding_id')->groupBy('holding_id');
        $members = $holdings->whereNotNull('flotilla_id')->each(fn (Holding $holding) => $holding
            ->setRelation('flows', $holding->newCollection($flowsByHolding->get($holding->id)?->all() ?? [])));

        return Flotilla::query()->onlyOwnedBy($user)->inDefaultOrder()->get()
            ->each(fn (Flotilla $flotilla) => $flotilla->setRelation('holdings', $flotilla->newCollection($members->where('flotilla_id', $flotilla->id)->values()->all())));
    }

    /**
     * A loan's payment as a row among the expenses: shaped as a flow's props
     * are, as far as the table reads them, and marked `is_loan` so it links
     * to the loan instead of offering to edit it. Null with nothing paid.
     *
     * @return array<string, mixed>|null
     */
    public function loanLine(Holding $loan): ?array
    {
        if ($loan->payment <= 0) {
            return null;
        }

        return [
            'id' => "loan-{$loan->id}",
            'is_loan' => true,
            'holding_id' => $loan->id,
            'direction' => 'expense',
            'name' => "{$loan->name} payment",
            'category_label' => 'Loan payments',
            'account_name' => $loan->paymentAccount?->full_name,
            'escrow' => round($loan->escrow, 2),
            'principal_and_interest' => round($loan->principal_and_interest, 2),
            'schedule_label' => null,
            'frequency' => 'monthly',
            'monthly_amount' => round($loan->payment, 2),
            'current_monthly_amount' => round($loan->payment, 2),
            'is_running' => true,
        ];
    }

    /**
     * What a flow can belong to, as the flow form offers it, by name only so
     * the fleet is not loaded for it. A flotilla is one choice under its own
     * name, which hangs the flow off its asset; its asset and loans are not
     * offered apart, since which of them carries a flow makes no difference.
     *
     * @return Collection<int, array{id: int, name: string}>
     */
    public function flowOwners(User $user): Collection
    {
        $holdings = Holding::query()->onlyOwnedBy($user)->onlyTopLevel()->inDefaultOrder()->get([...Holding::NAMING_COLUMNS, 'side', 'flotilla_id']);
        $flotillas = Flotilla::query()->onlyOwnedBy($user)->pluck('name', 'id');

        return $holdings
            ->filter(fn (Holding $holding): bool => $holding->flotilla_id === null || $holding->is_asset)
            ->map(fn (Holding $holding): array => ['id' => $holding->id, 'name' => $flotillas[$holding->flotilla_id] ?? $holding->name])
            ->values();
    }

    /**
     * The fleet as it is projected: every holding that carries a balance of
     * its own, so a compound holding is replaced by the accounts inside it.
     *
     * The projector grows each balance at its own rate with its own
     * contribution, which only means something for a leaf. Pass it these, and
     * pass the listing to anything that groups or totals.
     *
     * @param  Collection<int, Holding>  $holdings
     * @return Collection<int, Holding>
     */
    public function leaves(Collection $holdings): Collection
    {
        return $holdings->flatMap(fn (Holding $holding): Collection => $holding->is_compound ? $holding->children : collect([$holding]))->values();
    }

    /**
     * The flows as they are listed: top-level, each carrying the items inside
     * it. Totalling these counts every dollar once, because a compound flow
     * comes to its items' sum.
     *
     * As with holdings(), each item is handed its parent and an empty set of
     * items up front, so no accessor goes back to the database to ask.
     *
     * @return Collection<int, Flow>
     */
    public function flows(User $user): Collection
    {
        $flows = Flow::query()->onlyOwnedBy($user)->onlyTopLevel()
            ->with(['holding.parent', 'holding.positions', 'holding.children', 'account', 'card', 'cardReward', 'children.account', 'children.card', 'children.cardReward', 'children.incomeShifts', 'children.paycheckLines', 'paycheckLines', 'incomeShifts', 'incomeDeferrals', 'incomeAdjustments'])
            ->inDefaultOrder()->get();

        $flows->each(function (Flow $flow): void {
            $flow->setRelation('parent', null);

            // A raise recorded ahead of its day becomes the income's amount
            // once the day comes.
            $flow->applyDueAdjustments();

            $flow->children->each(fn (Flow $item) => $item
                ->setRelation('parent', $flow)
                ->setRelation('holding', null)
                ->setRelation('children', $flow->newCollection()));
        });

        // An expense that is a share of an income reads the income from the
        // same list, items and all, rather than loading it again.
        $byId = $flows->concat($flows->flatMap->children)->keyBy('id');

        foreach ($byId as $flow) {
            if ($flow->percent_of_id !== null) {
                $flow->setRelation('percentOf', $byId->get($flow->percent_of_id));
            }
        }

        return $flows;
    }

    /**
     * The flows as they are projected and budgeted: every flow that carries
     * an amount of its own, so a compound flow is replaced by its items.
     *
     * @param  Collection<int, Flow>  $flows
     * @return Collection<int, Flow>
     */
    public function flowLeaves(Collection $flows): Collection
    {
        return $flows->flatMap(fn (Flow $flow): Collection => $flow->is_compound ? $flow->children : collect([$flow]))->values();
    }

    /**
     * The terms of an expense's history a listing leaves out, by id: every
     * term but the one it shows — the one running today, else the next to
     * start, else the latest. The terms left out add nothing to a month
     * today anyway; they are listed on the expense's own page.
     *
     * @param  Collection<int, Flow>  $leaves  From flowLeaves().
     * @return Collection<int, int>
     */
    public function hiddenTermIds(Collection $leaves): Collection
    {
        $today = today()->toDateString();

        return $leaves->groupBy('series_key')->filter(fn (Collection $terms): bool => $terms->count() > 1)
            ->flatMap(function (Collection $terms) use ($today): Collection {
                $terms = $terms->sortBy(fn (Flow $term): string => $term->starts_on?->toDateString() ?? '');
                $shown = $terms->first(fn (Flow $term): bool => ($term->starts_on?->toDateString() ?? '') <= $today && ($term->ends_on?->toDateString() ?? '9999-12-31') >= $today)
                    ?? $terms->first(fn (Flow $term): bool => $term->starts_on?->toDateString() > $today)
                    ?? $terms->last();

                return $terms->reject(fn (Flow $term): bool => $term->is($shown))->pluck('id');
            })->values();
    }

    /**
     * @param  Collection<int, Holding>  $holdings
     * @return array{assets: float, liabilities: float, net_worth: float}
     */
    public function totals(Collection $holdings): array
    {
        $assets = (float) $holdings->where('side', 'asset')->sum->value;
        $liabilities = (float) $holdings->where('side', 'liability')->sum->value;

        return [
            'assets' => round($assets, 2),
            'liabilities' => round($liabilities, 2),
            'net_worth' => round($assets - $liabilities, 2),
        ];
    }

    /**
     * Net worth split by what kind of money it is, so the parts add up to it:
     *
     * - `retirement` — the Retirement group (retirement accounts and HSAs);
     * - `liquid` — the Cash group (checking, savings), and any asset whose
     *   type offers the liquid choice (other assets) with it ticked;
     * - `invested` — the Investments group (brokerage, crypto), and those
     *   assets with it unticked;
     * - `equity` — every remaining asset (property, vehicles, business)
     *   less the debts borrowed against them: any debt secured against an
     *   asset, and anything config groups as secured debt;
     * - `unsecured_debt` — the debts left over (cards, student and personal
     *   loans), which belong to no bucket and come off the total on their own.
     *
     * Read by config group, so a new type lands in a bucket by its group.
     *
     * @param  Collection<int, Holding>  $holdings
     * @return array{retirement: float, liquid: float, invested: float, equity: float, unsecured_debt: float}
     */
    public function netWorthBreakdown(Collection $holdings): array
    {
        return $this->breakdownOf($this->leaves($holdings), fn (Holding $leaf): float => $leaf->value);
    }

    /**
     * netWorthBreakdown() at any set of balances: the leaves given, each
     * valued by `$valueOf` — a balance update's figure, or a projected one.
     * A leaf goes in the bucket of the holding it sits in, so an account
     * inside a 401(k) is retirement money whatever its own type.
     *
     * @param  Collection<int, Holding>  $leaves
     * @param  Closure(Holding): float  $valueOf
     * @return array{retirement: float, liquid: float, invested: float, equity: float, unsecured_debt: float}
     */
    public function breakdownOf(Collection $leaves, Closure $valueOf): array
    {
        $sums = array_fill_keys(['retirement', 'liquid', 'invested', 'owned', 'secured_debt', 'unsecured_debt'], 0.0);

        foreach ($leaves as $leaf) {
            $sums[$this->bucketOf($leaf->parent ?? $leaf)] += $valueOf($leaf);
        }

        return [
            'retirement' => round($sums['retirement'], 2),
            'liquid' => round($sums['liquid'], 2),
            'invested' => round($sums['invested'], 2),
            'equity' => round($sums['owned'] - $sums['secured_debt'], 2),
            'unsecured_debt' => round($sums['unsecured_debt'], 2),
        ];
    }

    /**
     * Which part of net worth a top-level holding's money is, as
     * netWorthBreakdown() describes: `owned` and `secured_debt` together
     * make equity.
     */
    public function bucketOf(Holding $holding): string
    {
        if (! $holding->is_asset) {
            return $holding->secured_by_id !== null || $holding->group === 'Secured debt' ? 'secured_debt' : 'unsecured_debt';
        }

        $choosesLiquidity = (bool) config("finance.holding_types.{$holding->type}.has_liquidity_choice", false);

        return match (true) {
            $holding->group === 'Retirement' => 'retirement',
            $holding->group === 'Cash' || ($choosesLiquidity && $holding->is_liquid) => 'liquid',
            $holding->group === 'Investments' || $choosesLiquidity => 'invested',
            default => 'owned',
        };
    }

    /**
     * What is left to borrow across every debt with a limit recorded, the
     * limits it is out of, what is used of them, and that as a percentage
     * (null when the limits come to nothing); null when no debt has one. A
     * card in credit uses nothing, and does not offset another's balance.
     * Kept out of totals(), which a snapshot is written from column for column.
     *
     * @param  Collection<int, Holding>  $holdings
     * @return array{available: float, limit: float, used: float, utilization: ?float}|null
     */
    public function credit(Collection $holdings): ?array
    {
        $limited = $holdings->whereNotNull('credit_limit');

        if ($limited->isEmpty()) {
            return null;
        }

        $limit = (float) $limited->sum('credit_limit');
        $used = (float) $limited->sum(fn (Holding $debt): float => max(0.0, $debt->value));

        return [
            'available' => round((float) $limited->sum->available_credit, 2),
            'limit' => round($limit, 2),
            'used' => round($used, 2),
            'utilization' => $limit > 0 ? round($used / $limit * 100, 1) : null,
        ];
    }

    /**
     * The monthly run rate of everything coming in and going out right now —
     * flows that have not started, or have ended, are left out.
     *
     * `$monthlyTaxes` is the estimated tax on that income
     * (TaxCalculator::monthlyRunRateTax()). What is left, and the savings
     * rate, are after it.
     *
     * @param  Collection<int, Flow>  $flows
     * @return array{income: float, taxes: float, tax_rate: float, expenses: float, net: float, savings_rate: float}
     */
    public function cashflow(Collection $flows, Collection $holdings, float $monthlyTaxes = 0.0): array
    {
        $income = (float) $flows->where('direction', 'income')->sum->current_monthly_amount;
        // The loans' escrow is among the expenses; the rest of their payments is not.
        $expenses = (float) $flows->where('direction', 'expense')->sum->current_monthly_amount + (float) $holdings->sum->principal_and_interest;

        return [
            'income' => round($income, 2),
            'taxes' => round($monthlyTaxes, 2),
            'tax_rate' => $income > 0 ? round($monthlyTaxes / $income * 100, 1) : 0.0,
            'expenses' => round($expenses, 2),
            'net' => round($income - $monthlyTaxes - $expenses, 2),
            'savings_rate' => $income > 0 ? round(($income - $monthlyTaxes - $expenses) / $income * 100, 1) : 0.0,
        ];
    }
}
