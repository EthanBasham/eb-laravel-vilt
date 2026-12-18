<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Holding;
use App\Models\Finance\Transfer;

/**
 * Walks the fleet forward a month at a time, keeping what a holding *earned*
 * apart from what was *moved* into or out of it.
 *
 * FleetProjector grows each balance on its own; this adds the money that
 * passes between them. Each month, in this order:
 *
 *  1. Every holding grows: an asset at its rate, a liability by its interest.
 *  2. An asset takes its monthly contribution (until retirement), and a
 *     liability its payment (until nothing is owed).
 *  3. Flows that name an account land: an income is paid in after tax, an
 *     expense is paid out. An account cannot go below nothing, so what it
 *     could not pay is counted as `unfunded` rather than taken. An expense
 *     charged to a credit card is added to the card instead (`charges`),
 *     and its cashback comes off the card again (`rewards`), or is paid into
 *     the card's rewards account.
 *  4. The transfers run, in their order.
 *
 * A year-end pinned by an outlook then replaces whatever the year came to,
 * and the next year carries on from it.
 *
 * Simplifications, on purpose:
 *  - A year's flow lands in twelve equal parts, whenever in the year it falls.
 *  - Tax comes off a routed income at the year's average rate on taxed income
 *    (`$taxRates`), because tax is a property of the year's incomes together
 *    and has no exact share to hang on one of them.
 *  - Contributions still arrive from outside the model, as they do in
 *    FleetProjector, and so does the payment of a loan that names no account.
 *    To have a contribution come out of an account instead, set it to zero
 *    and add a fixed transfer. A loan paid from an account
 *    (`payment_account_id`) takes its payment out of it until it is paid off;
 *    its escrow is a routed expense, which goes on.
 *  - A card on autopay (Holding::is_autopaid) pays, each month, the whole
 *    balance it opened the month with — last month's statement — out of
 *    its payment account, and so charges no interest. Its charges are
 *    paid a month after they land, as a statement is.
 *  - The first twelve months are counted as this calendar year, whatever
 *    today's date, to match the flows' own year-by-year figures.
 */
class FleetLedger
{
    /**
     * @param  Collection<int, Holding>  $holdings  Leaves — Fleet::leaves().
     * @param  list<int>  $years  The calendar years to walk, in order.
     * @param  list<array{account_id: int|null, card_id?: int|null, cashback?: float, direction: string, taxable_share: float, deduction_share?: float, amounts: array<int, float>}>  $routed  Each flow that names an account or is charged to a card, with what it comes to in each year; `cashback` is the share of a charge paid back (0.02 for 2%); `deduction_share` is what an income's paycheck deductions take before it lands (Flow::deduction_share).
     * @param  Collection<int, Transfer>  $transfers  In the order they run.
     * @param  array<int, array{annual_rate?: float|null, monthly_contribution?: float|null, overrides?: array<int|string, float|int>|null}>  $settings  An outlook's say, keyed by holding id.
     * @param  array<int, float>  $taxRates  The share of a taxed income lost to tax in each year, 0–1.
     * @param  int|null  $retirementYear  Contributions to assets stop from this year.
     * @param  int  $fromMonth  The month of the first year the walk starts in. 1, the default, counts the whole of it, as the yearly tools do; the glance pages start at the current month, so the months line up with the calendar. A year's flows still land a twelfth a month.
     * @return array{opening: array{assets: float, liabilities: float, net_worth: float}, holdings: array<int, list<array<string, float|int|bool>>>, totals: list<array{year: int, assets: float, liabilities: float, net_worth: float, unfunded: float}>, months: array<string, array{assets: float, liabilities: float, net_worth: float}>}
     */
    public function run(Collection $holdings, array $years, array $routed = [], ?Collection $transfers = null, array $settings = [], array $taxRates = [], ?int $retirementYear = null, int $fromMonth = 1): array
    {
        $values = [];
        $isAsset = [];
        $growth = [];
        $monthly = [];
        $rows = [];
        // The account each loan is paid from, where one is named.
        $paidFrom = [];
        // The cards on autopay, and where cards pay their rewards.
        $autopaid = [];
        $rewardsTo = [];

        foreach ($holdings as $holding) {
            $rate = $settings[$holding->id]['annual_rate'] ?? $holding->expected_rate;

            $values[$holding->id] = $holding->value;
            $isAsset[$holding->id] = $holding->is_asset;
            // An asset compounds to its annual rate; a debt accrues a twelfth
            // of its APR a month, as a loan is quoted.
            $growth[$holding->id] = $holding->is_asset ? Amortization::monthlyGrowth($rate) : $rate / 100 / 12;
            $monthly[$holding->id] = $settings[$holding->id]['monthly_contribution'] ?? $holding->monthly_contribution;
            $rows[$holding->id] = [];

            if ($holding->payment_account_id !== null) {
                $paidFrom[$holding->id] = $holding->payment_account_id;
            }

            if ($holding->is_autopaid) {
                $autopaid[$holding->id] = true;
            }

            if ($holding->has_rewards && $holding->rewards_account_id !== null) {
                $rewardsTo[$holding->id] = $holding->rewards_account_id;
            }
        }

        $opening = $this->sides($values, $isAsset);
        $paidFrom = array_filter($paidFrom, fn (int $accountId): bool => $isAsset[$accountId] ?? false);
        $autopaid = array_filter($autopaid, fn (bool $is, int $cardId): bool => isset($paidFrom[$cardId]), ARRAY_FILTER_USE_BOTH);
        $rewardsTo = array_filter($rewardsTo, fn (int $accountId): bool => $isAsset[$accountId] ?? false);

        // Only what can actually run: a flow or a transfer pointing at a
        // holding that is not being walked is left out rather than guessed at.
        $routed = array_values(array_filter($routed, fn (array $flow): bool => ($flow['card_id'] ?? null) !== null
            ? $flow['direction'] === 'expense' && isset($isAsset[$flow['card_id']]) && ! $isAsset[$flow['card_id']]
            : $isAsset[$flow['account_id']] ?? false));
        $transfers = ($transfers ?? collect())->filter(fn (Transfer $transfer): bool => ($isAsset[$transfer->from_holding_id] ?? false)
            && isset($values[$transfer->to_holding_id])
            && $transfer->from_holding_id !== $transfer->to_holding_id)->values();

        $totals = [];
        // Each month's end, keyed "Y-m". A year-end pin lands on December's.
        $months = [];

        foreach ($years as $index => $year) {
            $isRetired = $retirementYear !== null && $year >= $retirementYear;
            $taxRate = min(1.0, max(0.0, $taxRates[$year] ?? 0.0));

            $current = [];

            foreach ($values as $id => $value) {
                $current[$id] = ['year' => $year, 'start' => $value, 'growth' => 0.0, 'contributions' => 0.0, 'deposits' => 0.0, 'withdrawals' => 0.0, 'charges' => 0.0, 'rewards' => 0.0, 'transfers_in' => 0.0, 'transfers_out' => 0.0, 'unfunded' => 0.0, 'adjustment' => 0.0, 'is_pinned' => false];
            }

            for ($month = $index === 0 ? $fromMonth : 1; $month <= 12; $month++) {
                $payments = [];

                foreach ($values as $id => $value) {
                    $earned = $value * $growth[$id];

                    if ($isAsset[$id]) {
                        // Growth can be a loss, but not below nothing.
                        $earned = max(-$value, $earned);
                        $added = $isRetired ? 0.0 : $monthly[$id];

                        $values[$id] = $value + $earned + $added;
                        $current[$id]['contributions'] += $added;
                    } elseif (isset($autopaid[$id])) {
                        // Last month's statement, paid whole before any
                        // interest is due on it.
                        $earned = 0.0;
                        $paid = $value;

                        $values[$id] = 0.0;
                        $current[$id]['contributions'] += $paid;
                        $payments[$paidFrom[$id]] = ($payments[$paidFrom[$id]] ?? 0.0) + $paid;
                    } else {
                        $paid = min($monthly[$id], $value + $earned);

                        $values[$id] = $value + $earned - $paid;
                        $current[$id]['contributions'] += $paid;

                        if (isset($paidFrom[$id])) {
                            $payments[$paidFrom[$id]] = ($payments[$paidFrom[$id]] ?? 0.0) + $paid;
                        }
                    }

                    $current[$id]['growth'] += $earned;
                }

                // As an expense routed to an account: what it cannot cover
                // is unfunded, and the loan is paid all the same.
                foreach ($payments as $id => $amount) {
                    $taken = min($amount, $values[$id]);

                    $values[$id] -= $taken;
                    $current[$id]['withdrawals'] += $taken;
                    $current[$id]['unfunded'] += $amount - $taken;
                }

                foreach ($routed as $flow) {
                    $amount = ($flow['amounts'][$year] ?? 0.0) / 12;
                    $id = $flow['account_id'];

                    if ($amount <= 0) {
                        continue;
                    }

                    if (($flow['card_id'] ?? null) !== null) {
                        $card = $flow['card_id'];
                        $reward = $amount * ($flow['cashback'] ?? 0.0);

                        $values[$card] += $amount;
                        $current[$card]['charges'] += $amount;

                        if ($reward <= 0) {
                            continue;
                        }

                        if (isset($rewardsTo[$card])) {
                            $values[$rewardsTo[$card]] += $reward;
                            $current[$rewardsTo[$card]]['deposits'] += $reward;
                        } else {
                            $values[$card] = max(0.0, $values[$card] - $reward);
                            $current[$card]['rewards'] += $reward;
                        }

                        continue;
                    }

                    if ($flow['direction'] === 'income') {
                        // Less its tax, and what its paycheck deductions
                        // took: those reach their account as its monthly
                        // contribution, or are spent.
                        $net = $amount * max(0.0, 1 - ($flow['deduction_share'] ?? 0.0) - $flow['taxable_share'] * $taxRate);

                        $values[$id] += $net;
                        $current[$id]['deposits'] += $net;

                        continue;
                    }

                    $taken = min($amount, $values[$id]);

                    $values[$id] -= $taken;
                    $current[$id]['withdrawals'] += $taken;
                    $current[$id]['unfunded'] += $amount - $taken;
                }

                foreach ($transfers as $transfer) {
                    $from = $transfer->from_holding_id;
                    $to = $transfer->to_holding_id;

                    $moved = min($values[$from], $this->wanted($transfer, $values[$from], $values[$to]));

                    // A debt takes no more than is owed.
                    if (! $isAsset[$to]) {
                        $moved = min($moved, $values[$to]);
                    }

                    if ($moved <= 0) {
                        continue;
                    }

                    $values[$from] -= $moved;
                    $values[$to] += $isAsset[$to] ? $moved : -$moved;
                    $current[$from]['transfers_out'] += $moved;
                    $current[$to]['transfers_in'] += $moved;
                }

                $months[sprintf('%d-%02d', $year, $month)] = $this->sides($values, $isAsset);
            }

            foreach ($values as $id => $value) {
                $pins = $settings[$id]['overrides'] ?? [];

                if (array_key_exists($year, $pins)) {
                    $pinned = max(0.0, (float) $pins[$year]);

                    $current[$id]['adjustment'] = $pinned - $value;
                    $current[$id]['is_pinned'] = true;
                    $values[$id] = $pinned;
                }

                $current[$id]['end'] = $values[$id];
                $rows[$id][] = $current[$id];
            }

            $totals[] = ['year' => $year, ...$this->sides($values, $isAsset), 'unfunded' => array_sum(array_column($current, 'unfunded'))];
            $months[sprintf('%d-12', $year)] = $this->sides($values, $isAsset);
        }

        return ['opening' => $opening, 'holdings' => $rows, 'totals' => $totals, 'months' => $months];
    }

    /**
     * What a transfer sets out to move this month, before the source's
     * balance and a debt's remaining balance limit it.
     */
    private function wanted(Transfer $transfer, float $fromValue, float $toValue): float
    {
        $wanted = match ($transfer->kind) {
            'sweep' => $fromValue - $transfer->keep_balance,
            'top_up' => $transfer->keep_balance - $toValue,
            'fixed' => $transfer->amount ?? 0.0,
            default => 0.0,
        };

        // For a sweep or a top-up the amount is a ceiling on the month.
        if ($transfer->kind !== 'fixed' && $transfer->amount !== null) {
            $wanted = min($wanted, $transfer->amount);
        }

        return max(0.0, $wanted);
    }

    /**
     * @param  array<int, float>  $values
     * @param  array<int, bool>  $isAsset
     * @return array{assets: float, liabilities: float, net_worth: float}
     */
    private function sides(array $values, array $isAsset): array
    {
        $assets = 0.0;
        $liabilities = 0.0;

        foreach ($values as $id => $value) {
            if ($isAsset[$id]) {
                $assets += $value;
            } else {
                $liabilities += $value;
            }
        }

        return ['assets' => $assets, 'liabilities' => $liabilities, 'net_worth' => $assets - $liabilities];
    }
}
