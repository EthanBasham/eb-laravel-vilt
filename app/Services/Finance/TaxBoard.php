<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Flow;
use App\Models\Finance\IncomeShift;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\Profile;
use App\Models\Finance\TaxPayment;
use App\Models\User;

/**
 * Taxes: this year's estimate, worked through from what the incomes bring in
 * over the calendar year as they land — one-time amounts included, and an
 * income only for the months it runs — set against what is being withheld
 * from paychecks; and the years ahead, as the incomes are projected.
 *
 * The estimate is TaxCalculator::flowTaxFor()'s, the same every other page
 * uses, so the figures here explain theirs. What is paid comes from the
 * tax lines of each W-2 wage's paycheck (PaycheckLine), at today's run rate
 * (a one-time bonus's as it stands, in the year it is paid),
 * and from the estimated payments recorded for the year (TaxPayment), as
 * they were actually paid.
 *
 * Paid and estimated are set side by side in three groups, which is how
 * the money actually moves: federal (income tax and capital gains, plus
 * self-employment tax, which is paid with them), Social Security and
 * Medicare withheld from wages, and state and local.
 */
class TaxBoard
{
    /** How many years ahead the projection runs. */
    public const YEARS_AHEAD = 10;

    public function __construct(
        private Fleet $fleet,
        private TaxCalculator $tax,
        private OutlookBoard $outlooks,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        $flows = $this->fleet->flows($user);
        $profile = Profile::for($user);
        $incomes = $flows->where('direction', 'income');

        [
            'amounts' => $amounts, 'kinds' => $kinds, 'rental_deductions' => $rentalDeductions, 'rental_loss' => $rentalLoss, 'suspended_losses' => $suspendedLosses, 'shifted' => $shifted,
            'estimate' => $estimate, 'estimated' => $estimated, 'withheld' => $withheld, 'payments' => $payments,
        ] = $this->standing($user, $flows, $profile);

        $year = now()->year;
        $landed = $incomes->mapWithKeys(fn (Flow $flow): array => [$flow->id => $flow->landedInYear($year, $profile->inflation_rate)]);
        $gross = (float) $landed->sum();
        $wagePayroll = $estimate['wage_payroll'];
        $taxations = config('finance.flow_taxations');
        $ordinary = (float) collect($amounts)->filter(fn (float $amount, string $taxation): bool => ($taxations[$taxation]['schedule'] ?? null) === 'ordinary')->sum();
        $beforeTax = (float) $incomes->sum(fn (Flow $flow): float => array_sum($flow->pretax_shares) * $landed[$flow->id]);
        $deduction = $this->tax->forProfile($profile)->deduction($profile->filing_status, 1.0, $profile->age);
        // A bucket of one-time incomes has no treatment of its own: it is
        // taxed as its items are, when they all agree.
        $taxationOf = function (Flow $flow): ?string {
            $itemTaxations = $flow->children->pluck('taxation')->filter()->unique();

            return $flow->taxation ?? ($itemTaxations->count() === 1 ? $itemTaxations->first() : null);
        };

        $paidByHand = ['federal' => 0.0, 'payroll' => 0.0, 'state_local' => 0.0];

        foreach ($payments->where('tax_year', now()->year) as $payment) {
            $paidByHand[$payment->tax] += $payment->amount;
        }

        $paid = [];

        foreach ($withheld as $group => $amount) {
            $paid[$group] = $amount + $paidByHand[$group];
        }

        return [
            'year' => $year,
            'filing_status' => config("finance.tax.filing_statuses.{$profile->filing_status}", $profile->filing_status),
            'state' => $profile->state,
            'income' => [
                'gross' => round($gross, 2),
                'by_treatment' => collect($amounts)->except(TaxCalculator::PAYROLL_ONLY)
                    ->map(fn (float $amount, string $taxation): array => ['label' => $taxations[$taxation]['label'] ?? $taxation, 'amount' => round($amount, 2)])
                    ->filter(fn (array $row): bool => $row['amount'] > 0)->values(),
                // Incomes with no tax treatment, and the untaxed part of the rest.
                'untaxed' => round($gross - array_sum(collect($amounts)->except(TaxCalculator::PAYROLL_ONLY)->all()) - $beforeTax - $rentalDeductions - $rentalLoss + $shifted, 2),
                // Taxed pay moved in from other years, less what moved out.
                'shifted' => round($shifted, 2),
                // A rental's expenses and mortgage interest, off its rent.
                'rental_deductions' => round($rentalDeductions, 2),
                // A rental loss off other income, as the profile's treatment
                // allows, and what is left to carry into next year.
                'rental_loss' => round($rentalLoss, 2),
                'suspended_losses' => round($suspendedLosses, 2),
                'rental_losses' => config("finance.real_estate.loss_treatments.{$profile->rental_losses}.label"),
                'before_tax_deductions' => round($beforeTax, 2),
                // Half the self-employment tax, off income before the deduction.
                'se_deduction' => round($estimate['se_deduction'], 2),
                'standard_deduction' => round($deduction, 2),
                'qbi_deduction' => round($estimate['qbi_deduction'], 2),
                'taxable_ordinary' => round($estimate['taxable_ordinary'], 2),
            ],
            'estimate' => [
                'income' => round($estimate['income'], 2),
                'capital_gains' => round($estimate['capital_gains'], 2),
                'wage_payroll' => round($wagePayroll, 2),
                'self_employment' => round($estimate['self_employment'], 2),
                'state_local' => round($estimate['state_local'], 2),
                'total' => round($estimate['total'], 2),
                'effective_rate' => $gross > 0 ? round($estimate['total'] / $gross * 100, 1) : 0.0,
                'marginal_rate' => $this->tax->forProfile($profile)->marginalRate($ordinary - $estimate['se_deduction'] - $estimate['qbi_deduction'], $profile->filing_status, 1.0, $profile->age),
            ],
            'comparison' => collect([
                'federal' => 'Federal income tax',
                'payroll' => 'Social Security & Medicare',
                'state_local' => 'State & local',
            ])->map(fn (string $label, string $group): array => [
                'key' => $group,
                'label' => $label,
                'estimated' => round($estimated[$group], 2),
                'paid' => round($paid[$group], 2),
                'withheld' => round($withheld[$group], 2),
                'paid_by_hand' => round($paidByHand[$group], 2),
                // Above nothing, more is paid than owed: a refund.
                'difference' => round($paid[$group] - $estimated[$group], 2),
            ])->values(),
            'jobs' => $incomes->filter(fn (Flow $flow): bool => $flow->paycheckLines->isNotEmpty() || in_array($taxationOf($flow), ['w2', 'self_employed'], true))
                ->map(fn (Flow $flow): array => [
                    'id' => $flow->id,
                    'name' => $flow->name,
                    'has_paycheck' => $flow->has_paycheck,
                    'is_one_time' => $flow->frequency === 'once',
                    'taxation_label' => $taxations[$taxationOf($flow)]['label'] ?? 'Not taxed',
                    'gross' => round($landed[$flow->id], 2),
                    'paid' => round(array_sum($this->paid($this->fleet->flowLeaves(collect([$flow])))), 2),
                    'before_tax' => round(array_sum($flow->pretax_shares) * $landed[$flow->id], 2),
                ])->values(),
            'projection' => $this->projection($flows, $profile, $gross, $estimate),
            // This year's and last year's, the last for January's payment.
            'payments' => $payments->sortByDesc(fn (TaxPayment $payment): string => $payment->paid_on->toDateString())->map->props->values(),
            'schedule' => $this->quarters($payments->where('tax_year', now()->year), $estimated, $withheld),
            'jurisdictions' => config('finance.tax_payment_jurisdictions'),
            'shifts' => IncomeShift::query()->onlyOwnedBy($user)->with('flow')->orderByDesc('from_year')->orderBy('id')->get()->map->props->values(),
            // What a shift can move: the taxed incomes.
            'taxed_incomes' => $this->fleet->flowLeaves($incomes)->whereNotNull('taxation')->map(fn (Flow $flow): array => ['id' => $flow->id, 'name' => $flow->name])->values(),
        ];
    }

    /**
     * This year's estimated payments, as for() lists them under `schedule`,
     * without the rest of the page: Month at a Glance's cash on hand reads
     * only these, and the projection for() also works out is costly.
     *
     * @return list<array<string, mixed>>
     */
    public function schedule(User $user): array
    {
        ['estimated' => $estimated, 'withheld' => $withheld, 'payments' => $payments] = $this->standing($user, $this->fleet->flows($user), Profile::for($user));

        return $this->quarters($payments->where('tax_year', now()->year), $estimated, $withheld);
    }

    /**
     * This year's estimate and what is paid against it, which both for()
     * and schedule() start from: the incomes' taxable amounts, the tax on
     * them, that tax in the three groups the money moves in, what the
     * paychecks withhold, and the payments recorded this year and last.
     *
     * @param  Collection<int, Flow>  $flows
     * @return array{amounts: array<string, float>, kinds: array<string, mixed>, rental_deductions: float, rental_loss: float, suspended_losses: float, shifted: float, estimate: array<string, float>, estimated: array{federal: float, payroll: float, state_local: float}, withheld: array{federal: float, payroll: float, state_local: float}, payments: Collection<int, TaxPayment>}
     */
    private function standing(User $user, Collection $flows, Profile $profile): array
    {
        $incomes = $flows->where('direction', 'income');

        ['amounts' => $amounts, 'kinds' => $kinds, 'rental_deductions' => $rentalDeductions, 'rental_loss' => $rentalLoss, 'suspended_losses' => $suspendedLosses, 'shifted' => $shifted] = TaxCalculator::yearAmounts($this->fleet->flowLeaves($flows), now()->year, $profile->inflation_rate, $profile->rental_losses);
        $estimate = $this->tax->flowTaxFor($profile)($amounts, 1.0, $profile->age, $kinds);

        return [
            'amounts' => $amounts,
            'kinds' => $kinds,
            'rental_deductions' => $rentalDeductions,
            'rental_loss' => $rentalLoss,
            'suspended_losses' => $suspendedLosses,
            'shifted' => $shifted,
            'estimate' => $estimate,
            'estimated' => [
                'federal' => $estimate['income'] + $estimate['capital_gains'] + $estimate['self_employment'],
                'payroll' => $estimate['wage_payroll'],
                'state_local' => $estimate['state_local'],
            ],
            'withheld' => $this->paid($this->fleet->flowLeaves($incomes)),
            'payments' => TaxPayment::query()->onlyOwnedBy($user)->where('tax_year', '>=', now()->year - 1)->inDefaultOrder()->get(),
        ];
    }

    /**
     * This year's four estimated payments: each one's due date, a quarter of
     * what the estimate leaves after withholding (federal, and state & local
     * apart), and what has been recorded against it.
     *
     * @param  Collection<int, TaxPayment>  $payments
     * @param  array{federal: float, payroll: float, state_local: float}  $estimated
     * @param  array{federal: float, payroll: float, state_local: float}  $withheld
     * @return list<array<string, mixed>>
     */
    private function quarters(Collection $payments, array $estimated, array $withheld): array
    {
        $year = now()->year;
        $quarterOf = fn (string $group): float => round(max(0.0, $estimated[$group] - $withheld[$group]) / 4, 2);

        return collect(config('finance.estimated_tax_due'))->map(function (array $due, int $quarter) use ($year, $payments, $quarterOf): array {
            $dueOn = now()->setDate($year + $due['year_offset'], $due['month'], $due['day'])->startOfDay();
            $paid = fn (string $group): float => round((float) $payments->where('quarter', $quarter)->filter(fn (TaxPayment $payment): bool => $payment->tax === $group)->sum('amount'), 2);

            return [
                'quarter' => $quarter,
                'due_on' => $dueOn->toDateString(),
                'is_past' => $dueOn->isPast(),
                'federal' => ['due' => $quarterOf('federal'), 'paid' => $paid('federal')],
                'state_local' => ['due' => $quarterOf('state_local'), 'paid' => $paid('state_local')],
            ];
        })->values()->all();
    }

    /**
     * What the paychecks' tax lines pay a year at today's run rate, and those
     * of one-time pay landing this year in full, by the estimate each is set
     * against.
     *
     * @param  Collection<int, Flow>  $incomes  From flowLeaves().
     * @return array{federal: float, payroll: float, state_local: float}
     */
    private function paid(Collection $incomes): array
    {
        $paid = ['federal' => 0.0, 'payroll' => 0.0, 'state_local' => 0.0];

        foreach ($incomes->filter->has_paycheck as $flow) {
            $isOnce = $flow->frequency === 'once';

            if ($isOnce && $flow->landedInYear(now()->year) <= 0) {
                continue;
            }

            foreach ($flow->paycheckLines->where('section', 'tax') as $line) {
                /** @var PaycheckLine $line */
                $line->setRelation('flow', $flow);
                $paid[config("finance.paycheck_line_types.{$line->type}.tax", 'federal')] += $isOnce ? $line->per_paycheck : $line->current_monthly_amount * 12;
            }
        }

        return $paid;
    }

    /**
     * The years ahead as the incomes are projected (no outlook): income,
     * each part of the tax, and the effective rate, on tables that rise
     * with the profile's inflation as totals() does.
     *
     * This year is the estimate above rather than the projection's own
     * figure, which prorates an income by the months it runs where the
     * estimate counts each payment as it lands, so the two agree.
     *
     * @param  Collection<int, Flow>  $flows
     * @param  array{income: float, capital_gains: float, payroll: float, state_local: float, total: float}  $estimate
     * @return list<array<string, float|int>>
     */
    private function projection(Collection $flows, Profile $profile, float $gross, array $estimate): array
    {
        $years = array_slice($this->outlooks->yearly($this->outlooks->rows($flows, collect(), $profile)), 0, self::YEARS_AHEAD, true);
        $taxOn = $this->tax->flowTaxFor($profile);
        $inflation = 1 + $profile->inflation_rate / 100;

        return array_values(array_map(function (array $year) use ($taxOn, $inflation, $gross, $estimate): array {
            if ($year['year'] === now()->year) {
                $year['income'] = $gross;
                $tax = $estimate;
            } else {
                $tax = $taxOn($year['taxed'], $inflation ** ($year['year'] - now()->year), $year['age'], $year['kinds']);
            }

            return [
                'year' => $year['year'],
                'age' => $year['age'],
                'income' => round($year['income'], 2),
                'federal' => round($tax['income'] + $tax['capital_gains'], 2),
                'payroll' => round($tax['payroll'], 2),
                'state_local' => round($tax['state_local'], 2),
                'total' => round($tax['total'], 2),
                'effective_rate' => $year['income'] > 0 ? round($tax['total'] / $year['income'] * 100, 1) : 0.0,
            ];
        }, $years));
    }
}
