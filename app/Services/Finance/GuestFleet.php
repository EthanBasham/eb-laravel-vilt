<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use App\Models\User;

/**
 * Copies one user's fleet over another's — the owner's onto the guest
 * account — with every amount scaled and nothing left that names anybody.
 *
 * Names become generic ("Roth IRA", "W-2 salary", "Outlook 2"), and
 * institutions, notes and descriptions are dropped. Rates, ages, dates and
 * settings come across as they are, so the guest's tools reach the same
 * conclusions at a bigger size.
 *
 * Rows are copied column for column, so a column added later is copied
 * unchanged. That is right for a rate or a flag and wrong for money or free
 * text: a new amount or wording column has to be handled in its table's method
 * below, or the guest shows the owner's own figure or words.
 */
class GuestFleet
{
    private float $scale = 1.0;

    /**
     * Generic names handed out so far, by scope, so a second "Real estate"
     * becomes "Real estate 2".
     *
     * @var array<string, array<string, int>>
     */
    private array $named = [];

    public function __construct(private SampleFleet $sample) {}

    /**
     * Replaces everything the guest has in the sub-project with a copy of the
     * source's.
     */
    public function copy(User $source, User $guest, float $scale): void
    {
        $this->scale = $scale;
        $this->named = [];

        DB::transaction(function () use ($source, $guest): void {
            $this->sample->clear($guest);

            $this->copyProfile($source, $guest);

            $armadas = $this->copyArmadas($source, $guest);
            $flotillas = $this->copyFlotillas($source, $guest, $armadas);
            $holdings = $this->copyHoldings($source, $guest, $armadas, $flotillas);
            $this->copyProfileAccounts($source, $guest, $holdings);
            $this->copyPositions($holdings);
            $cardRewards = $this->copyCardRewards($source, $guest, $holdings);
            $this->copyCardExtras($source, $guest, $holdings);
            $flows = $this->copyFlows($source, $guest, $holdings, $armadas, $cardRewards);
            $this->copyActuals($source, $guest, $flows);
            $this->copyPaycheckLines($source, $guest, $flows, $holdings);
            $this->copyIncomeShifts($source, $guest, $flows);
            $this->copyIncomeDeferrals($source, $guest, $flows);
            $this->copyIncomeAdjustments($source, $guest, $flows);
            $this->copyTransfers($source, $guest, $holdings);
            $this->copyLoanRecords($source, $guest, $holdings);

            $outlooks = $this->copyOutlooks($source, $guest);
            $this->copyOutlookAdjustments($outlooks, $flows, $holdings);

            $claims = $this->copySocialSecurityStrategies($source, $guest);
            $this->copySocialSecurityEarnings($source, $guest);
            $withdrawals = $this->copyWithdrawalStrategies($source, $guest, $outlooks, $claims);
            $this->copyRealEstatePlan($source, $guest, $flotillas, $holdings, $outlooks);
            $realEstate = $this->copyRealEstateStrategies($source, $guest);
            $strategies = $this->copyConversionStrategies($source, $guest);
            $this->copyConversionReport($source, $guest, $strategies, $outlooks);
            $this->copyOperationPlans($source, $guest, $outlooks, $claims, $withdrawals, $strategies, $this->copySavingsStrategies($source, $guest, $holdings), $realEstate, $this->copyScenarios($source, $guest, $flows, $holdings));
            $this->copyMonteCarloRun($source, $guest);
            $this->copyBalanceUpdates($source, $guest, $holdings);
            $this->copyTaxPayments($source, $guest);
        });
    }

    private function copyProfile(User $source, User $guest): void
    {
        foreach ($this->rowsOf('fin_profiles', 'user_id', [$source->id]) as $row) {
            $this->insert('fin_profiles', [
                ...$row,
                'user_id' => $guest->id,
                'ss_monthly_benefit' => $this->money($row['ss_monthly_benefit']),
                'spouse_ss_monthly_benefit' => $this->money($row['spouse_ss_monthly_benefit']),
                // Holdings come later; copyProfileAccounts() points these at the guest's.
                'glance_account_ids' => null,
                'tax_payment_account_id' => null,
            ]);
        }
    }

    /**
     * The profile's choices of account, once the guest has its own copies.
     *
     * @param  array<int, int>  $holdings
     */
    private function copyProfileAccounts(User $source, User $guest, array $holdings): void
    {
        foreach ($this->rowsOf('fin_profiles', 'user_id', [$source->id]) as $row) {
            $accounts = collect((array) json_decode($row['glance_account_ids'] ?? '[]', true))
                ->map(fn (mixed $id): ?int => $holdings[$id] ?? null)->filter()->values()->all();

            DB::table('fin_profiles')->where('user_id', $guest->id)->update([
                'glance_account_ids' => $accounts ? json_encode($accounts) : null,
                'tax_payment_account_id' => $this->mapped($holdings, $row['tax_payment_account_id']),
            ]);
        }
    }

    /**
     * @return array<int, int> New id by old.
     */
    private function copyArmadas(User $source, User $guest): array
    {
        $ids = [];

        foreach ($this->rowsOf('fin_armadas', 'user_id', [$source->id]) as $row) {
            $ids[$row['id']] = $this->insert('fin_armadas', [
                ...$row,
                'user_id' => $guest->id,
                'name' => $this->numbered('armadas', 'Armada', always: true),
                'description' => null,
            ]);
        }

        return $ids;
    }

    /**
     * @param  array<int, int>  $armadas
     * @return array<int, int> New id by old.
     */
    private function copyFlotillas(User $source, User $guest, array $armadas): array
    {
        $ids = [];

        foreach ($this->rowsOf('fin_flotillas', 'user_id', [$source->id]) as $row) {
            $ids[$row['id']] = $this->insert('fin_flotillas', [
                ...$row,
                'user_id' => $guest->id,
                'armada_id' => $this->mapped($armadas, $row['armada_id']),
                'name' => $this->numbered('flotillas', config("finance.flotilla_kinds.{$row['kind']}.label") ?? 'Flotilla', always: true),
                'purchase_price' => $this->money($row['purchase_price']),
                'down_payment' => $this->money($row['down_payment']),
                'closing_costs' => $this->money($row['closing_costs']),
                'improvements' => $this->money($row['improvements']),
                'notes' => null,
            ]);
        }

        return $ids;
    }

    /**
     * Inserted with no parent and nothing securing them, then pointed at
     * their copies once every holding has one: either can refer to a holding
     * later in the list.
     *
     * @param  array<int, int>  $armadas
     * @param  array<int, int>  $flotillas
     * @return array<int, int> New id by old.
     */
    private function copyHoldings(User $source, User $guest, array $armadas, array $flotillas): array
    {
        $rows = $this->rowsOf('fin_holdings', 'user_id', [$source->id]);
        $ids = [];

        foreach ($rows as $row) {
            $ids[$row['id']] = $this->insert('fin_holdings', [
                ...$row,
                'user_id' => $guest->id,
                'parent_id' => null,
                'secured_by_id' => null,
                'payment_account_id' => null,
                'rewards_account_id' => null,
                'armada_id' => $this->mapped($armadas, $row['armada_id']),
                'flotilla_id' => $this->mapped($flotillas, $row['flotilla_id']),
                'name' => $this->numbered('holdings', $this->holdingLabel($row)),
                'institution' => null,
                'notes' => null,
                'balance' => $this->money($row['balance']),
                'contributed' => $this->money($row['contributed']),
                'credit_limit' => $this->money($row['credit_limit']),
                'monthly_contribution' => $this->money($row['monthly_contribution']),
            ]);
        }

        foreach ($rows as $row) {
            if ($row['parent_id'] !== null || $row['secured_by_id'] !== null || $row['payment_account_id'] !== null || $row['rewards_account_id'] !== null) {
                DB::table('fin_holdings')->where('id', $ids[$row['id']])->update([
                    'parent_id' => $this->mapped($ids, $row['parent_id']),
                    'secured_by_id' => $this->mapped($ids, $row['secured_by_id']),
                    'payment_account_id' => $this->mapped($ids, $row['payment_account_id']),
                    'rewards_account_id' => $this->mapped($ids, $row['rewards_account_id']),
                ]);
            }
        }

        return $ids;
    }

    /**
     * @param  array<int, int>  $holdings
     */
    private function copyPositions(array $holdings): void
    {
        foreach ($this->rowsOf('fin_positions', 'holding_id', array_keys($holdings)) as $row) {
            $holdingId = $holdings[$row['holding_id']];

            $this->insert('fin_positions', [
                ...$row,
                'holding_id' => $holdingId,
                'name' => $this->numbered("positions.{$holdingId}", config("finance.position_classes.{$row['asset_class']}.label") ?? 'Position'),
                'symbol' => null,
                'value' => $this->money($row['value']),
            ]);
        }
    }

    /**
     * A card's bonus categories: named for the expense category they match,
     * else generically, rates kept, a cap scaled.
     *
     * @param  array<int, int>  $holdings
     * @return array<int, int> New id by old.
     */
    private function copyCardRewards(User $source, User $guest, array $holdings): array
    {
        $ids = [];

        foreach ($this->rowsOf('fin_card_rewards', 'user_id', [$source->id]) as $row) {
            $holdingId = $holdings[$row['holding_id']];

            $ids[$row['id']] = $this->insert('fin_card_rewards', [
                ...$row,
                'user_id' => $guest->id,
                'holding_id' => $holdingId,
                'name' => $this->numbered("card_rewards.{$holdingId}", config("finance.flow_categories.expense.{$row['flow_category']}.label") ?? 'Bonus category'),
                'cap_amount' => $this->money($row['cap_amount']),
            ]);
        }

        return $ids;
    }

    /**
     * A card's statement credits, generically named, and its offers: money
     * scaled, rates and dates kept.
     *
     * @param  array<int, int>  $holdings
     */
    private function copyCardExtras(User $source, User $guest, array $holdings): void
    {
        foreach ($this->rowsOf('fin_card_credits', 'user_id', [$source->id]) as $row) {
            $holdingId = $holdings[$row['holding_id']];

            $this->insert('fin_card_credits', [
                ...$row,
                'user_id' => $guest->id,
                'holding_id' => $holdingId,
                'name' => $this->numbered("card_credits.{$holdingId}", 'Statement credit'),
                'amount' => $this->money($row['amount']),
            ]);
        }

        foreach ($this->rowsOf('fin_card_offers', 'user_id', [$source->id]) as $row) {
            $this->insert('fin_card_offers', [
                ...$row,
                'user_id' => $guest->id,
                'holding_id' => $holdings[$row['holding_id']],
                'bonus' => $this->money($row['bonus']),
                'spend' => $this->money($row['spend']),
            ]);
        }
    }

    /**
     * Two passes, as for holdings: an item can be listed before the
     * household expense it belongs to, and a share before its income.
     *
     * @param  array<int, int>  $holdings
     * @param  array<int, int>  $armadas
     * @param  array<int, int>  $cardRewards
     * @return array<int, int> New id by old.
     */
    private function copyFlows(User $source, User $guest, array $holdings, array $armadas, array $cardRewards = []): array
    {
        $rows = $this->rowsOf('fin_flows', 'user_id', [$source->id]);
        $ids = [];

        foreach ($rows as $row) {
            $ids[$row['id']] = $this->insert('fin_flows', [
                ...$row,
                'user_id' => $guest->id,
                'parent_id' => null,
                'series_id' => null,
                'percent_of_id' => null,
                'holding_id' => $this->mapped($holdings, $row['holding_id']),
                'account_id' => $this->mapped($holdings, $row['account_id']),
                'card_id' => $this->mapped($holdings, $row['card_id']),
                'card_reward_id' => $this->mapped($cardRewards, $row['card_reward_id']),
                'armada_id' => $this->mapped($armadas, $row['armada_id']),
                'name' => $row['is_escrow'] ? 'Escrow' : $this->numbered('flows', config("finance.flow_categories.{$row['direction']}.{$row['category']}.label") ?? 'Flow'),
                'amount' => $this->money($row['amount']),
            ]);
        }

        foreach ($rows as $row) {
            if ($row['parent_id'] !== null || $row['series_id'] !== null || $row['percent_of_id'] !== null) {
                DB::table('fin_flows')->where('id', $ids[$row['id']])->update([
                    'parent_id' => $this->mapped($ids, $row['parent_id']),
                    'series_id' => $this->mapped($ids, $row['series_id']),
                    'percent_of_id' => $this->mapped($ids, $row['percent_of_id']),
                ]);
            }
        }

        return $ids;
    }

    /**
     * @param  array<int, int>  $flows
     */
    private function copyActuals(User $source, User $guest, array $flows): void
    {
        foreach ($this->rowsOf('fin_actuals', 'user_id', [$source->id]) as $row) {
            $this->insert('fin_actuals', [
                ...$row,
                'user_id' => $guest->id,
                'flow_id' => $flows[$row['flow_id']],
                'amount' => $this->money($row['amount']),
            ]);
        }
    }

    /**
     * A percent stays a percent; every other amount is scaled.
     *
     * @param  array<int, int>  $flows
     * @param  array<int, int>  $holdings
     */
    private function copyPaycheckLines(User $source, User $guest, array $flows, array $holdings): void
    {
        foreach ($this->rowsOf('fin_paycheck_lines', 'user_id', [$source->id]) as $row) {
            $this->insert('fin_paycheck_lines', [
                ...$row,
                'user_id' => $guest->id,
                'flow_id' => $flows[$row['flow_id']],
                'account_id' => $this->mapped($holdings, $row['account_id']),
                'name' => null,
                'amount' => $row['basis'] === 'percent' ? $row['amount'] : $this->money($row['amount']),
            ]);
        }
    }

    /**
     * @param  array<int, int>  $flows
     */
    private function copyIncomeShifts(User $source, User $guest, array $flows): void
    {
        foreach ($this->rowsOf('fin_income_shifts', 'user_id', [$source->id]) as $row) {
            $this->insert('fin_income_shifts', [...$row, 'user_id' => $guest->id, 'flow_id' => $flows[$row['flow_id']], 'amount' => $this->money($row['amount']), 'notes' => null]);
        }
    }

    /**
     * @param  array<int, int>  $flows
     */
    private function copyIncomeDeferrals(User $source, User $guest, array $flows): void
    {
        foreach ($this->rowsOf('fin_income_deferrals', 'user_id', [$source->id]) as $row) {
            $this->insert('fin_income_deferrals', [...$row, 'user_id' => $guest->id, 'flow_id' => $flows[$row['flow_id']], 'notes' => null]);
        }
    }

    /**
     * Pay before and after scaled, so each change keeps its share.
     *
     * @param  array<int, int>  $flows
     */
    private function copyIncomeAdjustments(User $source, User $guest, array $flows): void
    {
        foreach ($this->rowsOf('fin_income_adjustments', 'user_id', [$source->id]) as $row) {
            $this->insert('fin_income_adjustments', [
                ...$row,
                'user_id' => $guest->id,
                'flow_id' => $flows[$row['flow_id']],
                'previous_amount' => $this->money($row['previous_amount']),
                'amount' => $this->money($row['amount']),
                'notes' => null,
            ]);
        }
    }

    private function copyTaxPayments(User $source, User $guest): void
    {
        foreach ($this->rowsOf('fin_tax_payments', 'user_id', [$source->id]) as $row) {
            $this->insert('fin_tax_payments', [...$row, 'user_id' => $guest->id, 'amount' => $this->money($row['amount']), 'notes' => null]);
        }
    }

    /**
     * @param  array<int, int>  $holdings
     */
    private function copyTransfers(User $source, User $guest, array $holdings): void
    {
        foreach ($this->rowsOf('fin_transfers', 'user_id', [$source->id]) as $row) {
            $this->insert('fin_transfers', [
                ...$row,
                'user_id' => $guest->id,
                'from_holding_id' => $holdings[$row['from_holding_id']],
                'to_holding_id' => $holdings[$row['to_holding_id']],
                'name' => $this->numbered('transfers', config("finance.transfer_kinds.{$row['kind']}.label") ?? 'Transfer'),
                'amount' => $this->money($row['amount']),
                'keep_balance' => $this->money($row['keep_balance']),
            ]);
        }
    }

    /**
     * A loan's records: every amount scaled, rates kept, notes dropped.
     *
     * @param  array<int, int>  $holdings
     */
    private function copyLoanRecords(User $source, User $guest, array $holdings): void
    {
        foreach ($this->rowsOf('fin_loan_records', 'user_id', [$source->id]) as $row) {
            $this->insert('fin_loan_records', [
                ...$row,
                'user_id' => $guest->id,
                'holding_id' => $holdings[$row['holding_id']],
                'account_id' => $this->mapped($holdings, $row['account_id']),
                'amount' => $this->money($row['amount']),
                'payment' => $this->money($row['payment']),
                'payoff_amount' => $this->money($row['payoff_amount']),
                'cash_out' => $this->money($row['cash_out']),
                'loan_costs' => $this->money($row['loan_costs']),
                'notes' => null,
            ]);
        }
    }

    /**
     * @return array<int, int> New id by old.
     */
    private function copyOutlooks(User $source, User $guest): array
    {
        $ids = [];

        foreach ($this->rowsOf('fin_outlooks', 'user_id', [$source->id]) as $row) {
            $ids[$row['id']] = $this->insert('fin_outlooks', [
                ...$row,
                'user_id' => $guest->id,
                'name' => $this->numbered('outlooks', 'Outlook', always: true),
                'description' => null,
            ]);
        }

        return $ids;
    }

    /**
     * @param  array<int, int>  $outlooks
     * @param  array<int, int>  $flows
     * @param  array<int, int>  $holdings
     */
    private function copyOutlookAdjustments(array $outlooks, array $flows, array $holdings): void
    {
        foreach ($this->rowsOf('fin_outlook_flows', 'outlook_id', array_keys($outlooks)) as $row) {
            $this->insert('fin_outlook_flows', [
                ...$row,
                'outlook_id' => $outlooks[$row['outlook_id']],
                'flow_id' => $flows[$row['flow_id']],
                'overrides' => $this->moneyList($row['overrides']),
            ]);
        }

        foreach ($this->rowsOf('fin_outlook_holdings', 'outlook_id', array_keys($outlooks)) as $row) {
            $this->insert('fin_outlook_holdings', [
                ...$row,
                'outlook_id' => $outlooks[$row['outlook_id']],
                'holding_id' => $holdings[$row['holding_id']],
                'monthly_contribution' => $this->money($row['monthly_contribution']),
                'overrides' => $this->moneyList($row['overrides']),
            ]);
        }
    }

    /**
     * @return array<int, int> New id by old.
     */
    private function copySocialSecurityStrategies(User $source, User $guest): array
    {
        $ids = [];

        foreach ($this->rowsOf('fin_social_security_strategies', 'user_id', [$source->id]) as $row) {
            $ids[$row['id']] = $this->insert('fin_social_security_strategies', [
                ...$row,
                'user_id' => $guest->id,
                'name' => $this->numbered('social_security', 'Strategy', always: true),
            ]);
        }

        return $ids;
    }

    private function copySocialSecurityEarnings(User $source, User $guest): void
    {
        foreach ($this->rowsOf('fin_social_security_earnings', 'user_id', [$source->id]) as $row) {
            $this->insert('fin_social_security_earnings', [...$row, 'user_id' => $guest->id, 'amount' => $this->money($row['amount'])]);
        }
    }

    /**
     * @param  array<int, int>  $outlooks
     * @param  array<int, int>  $claims  Social Security strategies.
     * @return array<int, int> New id by old.
     */
    private function copyWithdrawalStrategies(User $source, User $guest, array $outlooks, array $claims): array
    {
        $ids = [];

        foreach ($this->rowsOf('fin_withdrawal_strategies', 'user_id', [$source->id]) as $row) {
            $ids[$row['id']] = $this->insert('fin_withdrawal_strategies', [
                ...$row,
                'user_id' => $guest->id,
                'outlook_id' => $this->mapped($outlooks, $row['outlook_id']),
                'social_security_strategy_id' => $this->mapped($claims, $row['social_security_strategy_id']),
                'name' => $this->numbered('withdrawals', config("finance.withdrawal_strategies.{$row['kind']}.label") ?? 'Strategy'),
                'spending_amount' => $this->money($row['spending_amount']),
            ]);
        }

        return $ids;
    }

    /**
     * The plans, pointed at the guest's outlooks and strategies. After them.
     *
     * @param  array<int, int>  $outlooks
     * @param  array<int, int>  $claims
     * @param  array<int, int>  $withdrawals
     * @param  array<int, int>  $conversions
     * @param  array<int, int>  $savings
     * @param  array<int, int>  $realEstate
     * @param  array<int, int>  $scenarios
     */
    private function copyOperationPlans(User $source, User $guest, array $outlooks, array $claims, array $withdrawals, array $conversions, array $savings, array $realEstate, array $scenarios): void
    {
        $ids = [];

        foreach ($this->rowsOf('fin_operation_plans', 'user_id', [$source->id]) as $row) {
            $ids[$row['id']] = $this->insert('fin_operation_plans', [
                ...$row,
                'user_id' => $guest->id,
                'name' => $this->numbered('plans', 'Plan', always: true),
                'health_premium' => $this->money($row['health_premium']),
                'outlook_id' => $this->mapped($outlooks, $row['outlook_id']),
                'social_security_strategy_id' => $this->mapped($claims, $row['social_security_strategy_id']),
                'withdrawal_strategy_id' => $this->mapped($withdrawals, $row['withdrawal_strategy_id']),
                'conversion_strategy_id' => $this->mapped($conversions, $row['conversion_strategy_id']),
                'savings_strategy_id' => $this->mapped($savings, $row['savings_strategy_id']),
                'real_estate_strategy_id' => $this->mapped($realEstate, $row['real_estate_strategy_id']),
                'purchase_cushion' => $this->money($row['purchase_cushion']),
            ]);
        }

        foreach ($this->rowsOf('fin_operation_plan_scenario', 'operation_plan_id', array_keys($ids)) as $row) {
            $this->insert('fin_operation_plan_scenario', ['operation_plan_id' => $ids[$row['operation_plan_id']], 'scenario_id' => $this->mapped($scenarios, $row['scenario_id'])]);
        }

        foreach ($this->rowsOf('fin_followed_plans', 'user_id', [$source->id]) as $row) {
            $plan = $this->mapped($ids, $row['operation_plan_id']);

            $this->insert('fin_followed_plans', [
                ...$row,
                'user_id' => $guest->id,
                'operation_plan_id' => $plan,
                'name' => $plan === null ? 'A plan' : DB::table('fin_operation_plans')->where('id', $plan)->value('name'),
                'opening_money' => $this->money($row['opening_money']),
                'opening_net_worth' => $this->money($row['opening_net_worth']),
                'money' => $this->moneyList($row['money']),
                'net_worth' => $this->moneyList($row['net_worth']),
            ]);
        }
    }

    /**
     * @param  array<int, int>  $holdings
     * @return array<int, int> New id by old.
     */
    private function copySavingsStrategies(User $source, User $guest, array $holdings): array
    {
        $ids = [];

        foreach ($this->rowsOf('fin_savings_strategies', 'user_id', [$source->id]) as $row) {
            $ids[$row['id']] = $this->insert('fin_savings_strategies', [...$row, 'user_id' => $guest->id, 'name' => $this->numbered('savings', 'Savings strategy', always: true)]);
        }

        foreach ($this->rowsOf('fin_savings_steps', 'savings_strategy_id', array_keys($ids)) as $row) {
            $this->insert('fin_savings_steps', [
                ...$row,
                'savings_strategy_id' => $ids[$row['savings_strategy_id']],
                'holding_id' => $this->mapped($holdings, $row['holding_id']),
                'monthly_amount' => $this->money($row['monthly_amount']),
                'employer_amount' => $this->money($row['employer_amount']),
            ]);
        }

        return $ids;
    }

    /**
     * @param  array<int, int>  $flows
     * @param  array<int, int>  $holdings
     * @return array<int, int> New id by old.
     */
    private function copyScenarios(User $source, User $guest, array $flows, array $holdings): array
    {
        $ids = [];

        foreach ($this->rowsOf('fin_scenarios', 'user_id', [$source->id]) as $row) {
            $ids[$row['id']] = $this->insert('fin_scenarios', [
                ...$row,
                'user_id' => $guest->id,
                'name' => $this->numbered('scenarios', 'Scenario', always: true),
                'price' => $this->money($row['price']),
                'upfront_cost' => $this->money($row['upfront_cost']),
                'monthly_cost' => $this->money($row['monthly_cost']),
                'interim_monthly_income' => $this->money($row['interim_monthly_income']),
                'windfall_amount' => $this->money($row['windfall_amount']),
                'replaces_flow_id' => $this->mapped($flows, $row['replaces_flow_id']),
                'lost_flow_id' => $this->mapped($flows, $row['lost_flow_id']),
                'holding_id' => $this->mapped($holdings, $row['holding_id']),
                'cost_basis' => $this->money($row['cost_basis']),
                'monthly_rent' => $this->money($row['monthly_rent']),
            ]);
        }

        return $ids;
    }

    /**
     * The Real Estate Strategizer's plan: its amounts scaled, its rentals and
     * accounts pointed at the guest's copies. After the holdings and flotillas.
     *
     * @param  array<int, int>  $flotillas
     * @param  array<int, int>  $holdings
     */
    private function copyRealEstatePlan(User $source, User $guest, array $flotillas, array $holdings, array $outlooks): void
    {
        // A rental or account removed since the plan was saved is left out.
        $ids = fn (?string $json, array $map): ?string => $json === null
            ? null
            : json_encode(array_values(array_filter(array_map(fn (mixed $id): ?int => $map[(int) $id] ?? null, (array) json_decode($json, true)))));

        foreach ($this->rowsOf('fin_real_estate_plans', 'user_id', [$source->id]) as $row) {
            $this->insert('fin_real_estate_plans', [
                ...$row,
                'user_id' => $guest->id,
                'flotilla_ids' => $ids($row['flotilla_ids'], $flotillas),
                'account_ids' => $ids($row['account_ids'], $holdings),
                'outlook_id' => $this->mapped($outlooks, $row['outlook_id']),
                ...collect(['starting_cash', 'monthly_contribution', 'price', 'monthly_rent', 'property_tax', 'insurance', 'monthly_hoa'])
                    ->mapWithKeys(fn (string $column): array => [$column => $this->money($row[$column])])->all(),
            ]);
        }
    }

    /**
     * @return array<int, int> New id by old.
     */
    private function copyRealEstateStrategies(User $source, User $guest): array
    {
        $ids = [];

        foreach ($this->rowsOf('fin_real_estate_strategies', 'user_id', [$source->id]) as $row) {
            $ids[$row['id']] = $this->insert('fin_real_estate_strategies', [...$row, 'user_id' => $guest->id, 'name' => $this->numbered('real_estate', 'Strategy', always: true)]);
        }

        return $ids;
    }

    /**
     * @return array<int, int> New id by old.
     */
    private function copyConversionStrategies(User $source, User $guest): array
    {
        $ids = [];

        foreach ($this->rowsOf('fin_conversion_strategies', 'user_id', [$source->id]) as $row) {
            $ids[$row['id']] = $this->insert('fin_conversion_strategies', [
                ...$row,
                'user_id' => $guest->id,
                'name' => $this->numbered('conversions', config("finance.conversion_strategies.{$row['kind']}.label") ?? 'Strategy'),
                'heir_income' => $this->money($row['heir_income']),
                'tax_outside_amount' => $this->money($row['tax_outside_amount']),
                'conversion_amount' => $this->money($row['conversion_amount']),
                'overrides' => $this->conversionOverrides($row['overrides']),
            ]);
        }

        return $ids;
    }

    /**
     * @param  array<int, int>  $strategies
     * @param  array<int, int>  $outlooks
     */
    private function copyConversionReport(User $source, User $guest, array $strategies, array $outlooks): void
    {
        foreach ($this->rowsOf('fin_conversion_report_entries', 'user_id', [$source->id]) as $row) {
            $this->insert('fin_conversion_report_entries', [
                ...$row,
                'user_id' => $guest->id,
                'conversion_strategy_id' => $strategies[$row['conversion_strategy_id']],
                'outlook_id' => $this->mapped($outlooks, $row['outlook_id']),
            ]);
        }
    }

    /**
     * The settings only. Stored results are the source's own amounts, so the
     * card starts as never run and offers the run.
     */
    private function copyMonteCarloRun(User $source, User $guest): void
    {
        foreach ($this->rowsOf('fin_monte_carlo_runs', 'user_id', [$source->id]) as $row) {
            $this->insert('fin_monte_carlo_runs', [
                ...$row,
                'user_id' => $guest->id,
                'status' => 'idle',
                'inputs_hash' => null,
                'results' => null,
                'ran_at' => null,
                'error' => null,
            ]);
        }
    }

    /**
     * Each balance update with its accounts' balances. A line is named as
     * the guest's copy of its account is, or "Account" for one since deleted.
     *
     * @param  array<int, int>  $holdings
     */
    private function copyBalanceUpdates(User $source, User $guest, array $holdings): void
    {
        $names = DB::table('fin_holdings')->whereIn('id', $holdings)->pluck('name', 'id');

        foreach ($this->rowsOf('fin_balance_updates', 'user_id', [$source->id]) as $row) {
            $id = $this->insert('fin_balance_updates', [
                ...$row,
                'user_id' => $guest->id,
                'assets' => $this->money($row['assets']),
                'liabilities' => $this->money($row['liabilities']),
                'net_worth' => $this->money($row['net_worth']),
                'projection' => $this->moneyList($row['projection']),
                'note' => null,
            ]);

            foreach ($this->rowsOf('fin_balance_update_lines', 'balance_update_id', [$row['id']]) as $line) {
                $holdingId = $line['holding_id'] === null ? null : ($holdings[$line['holding_id']] ?? null);

                $this->insert('fin_balance_update_lines', [
                    ...$line,
                    'balance_update_id' => $id,
                    'holding_id' => $holdingId,
                    'name' => $holdingId === null ? 'Account' : ($names[$holdingId] ?? 'Account'),
                    'balance' => $this->money($line['balance']),
                ]);
            }
        }
    }

    /**
     * What a holding is called on the guest's side: its type, or for a
     * retirement account its tax treatment and plan ("Roth IRA").
     *
     * @param  array<string, mixed>  $row
     */
    private function holdingLabel(array $row): string
    {
        if ($row['type'] === 'retirement') {
            $taxType = $row['tax_type'] ? config("finance.retirement_tax_types.{$row['tax_type']}.label") : null;
            $plan = $row['plan_type'] ? config("finance.retirement_plans.{$row['plan_type']}.label") : null;

            return trim(($taxType ?? '').' '.($plan ?? 'retirement account'));
        }

        return config("finance.holding_types.{$row['type']}.label") ?? 'Account';
    }

    /**
     * A generic name, unique within its scope: the label alone the first time
     * and numbered after, or numbered from the first with `$always`.
     */
    private function numbered(string $scope, string $label, bool $always = false): string
    {
        $count = $this->named[$scope][$label] = ($this->named[$scope][$label] ?? 0) + 1;

        if ($always || $count > 1) {
            return "{$label} {$count}";
        }

        return $label;
    }

    private function money(mixed $amount): ?float
    {
        if ($amount === null) {
            return null;
        }

        return round((float) $amount * $this->scale, 2);
    }

    /**
     * A JSON list or map of amounts — an outlook's pinned years, a balance
     * update's projection — with each one scaled.
     */
    private function moneyList(?string $json): ?string
    {
        if ($json === null) {
            return null;
        }

        return json_encode(array_map(fn (mixed $amount): ?float => $this->money($amount), (array) json_decode($json, true)));
    }

    /**
     * A conversion strategy's years set by hand: what to convert and what to
     * withhold, by year, either of which may be unset.
     */
    private function conversionOverrides(?string $json): ?string
    {
        if ($json === null) {
            return null;
        }

        return json_encode(array_map(
            fn (array $year): array => array_map(fn (mixed $amount): ?float => $this->money($amount), $year),
            (array) json_decode($json, true),
        ));
    }

    /**
     * @param  array<int, int>  $ids
     */
    private function mapped(array $ids, mixed $oldId): ?int
    {
        if ($oldId === null) {
            return null;
        }

        return $ids[$oldId];
    }

    /**
     * @param  list<int>  $values
     * @return list<array<string, mixed>>
     */
    private function rowsOf(string $table, string $column, array $values): array
    {
        return DB::table($table)->whereIn($column, $values)->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)
            ->all();
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function insert(string $table, array $row): int
    {
        unset($row['id']);

        return DB::table($table)->insertGetId($row);
    }
}
