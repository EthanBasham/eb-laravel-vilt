<?php

namespace App\Services\Finance;

use Illuminate\Support\Collection;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\PaycheckLine;
use App\Models\Finance\Profile;
use App\Models\User;

/**
 * Household expenses: where a "Household expenses" flow is set up and
 * itemised, beside how the household spends what it has to spend.
 *
 * "What it has to spend" is income less the month's income tax and less
 * what the rental properties cost: a property that earns rent is set apart,
 * its costs and its loans' payments coming off the top, so only its
 * net reaches the household. What is left is shared between needs, wants and
 * savings by the 50 / 30 / 20 guideline:
 *
 * - needs and wants are every other expense by its mark, a paycheck
 *   deduction that is spent (a premium, an FSA) as a need, and the payments
 *   of every other loan (a home's, a car's) as needs;
 * - a paycheck deduction paid into an account (401(k), HSA) is saving, and
 *   stays in what is left to save.
 *
 * Every figure is what a flow comes to a month today, as Income & expenses
 * counts it.
 */
class HouseholdBoard
{
    public function __construct(
        private Fleet $fleet,
        private TaxCalculator $tax,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        $flows = $this->fleet->flows($user);
        $loans = $this->fleet->holdings($user)->where('side', 'liability');

        // A property is a rental when something on it earns rent.
        $rentals = $flows->filter->is_rental->pluck('property_key')->unique();
        $isRental = fn (?string $propertyKey): bool => $propertyKey !== null && $rentals->contains($propertyKey);
        [$rentalLoans, $otherLoans] = $loans->partition(fn (Holding $loan): bool => $isRental($loan->property_key));

        $income = (float) $flows->where('direction', 'income')->sum->current_monthly_amount;
        $taxes = $this->tax->monthlyRunRateTax($this->fleet->flowLeaves($flows), Profile::for($user));

        // An escrow is in its loan's payment.
        $expenses = $this->fleet->flowLeaves($flows)->where('direction', 'expense')->reject->is_escrow;
        [$rentalCosts, $spending] = $expenses->partition(fn (Flow $flow): bool => $isRental($flow->property_key));
        $properties = (float) $rentalCosts->sum->current_monthly_amount + (float) $rentalLoans->sum->payment;
        $hiddenTerms = $this->fleet->hiddenTermIds($this->fleet->flowLeaves($flows));

        $deductions = $flows->where('direction', 'income')->filter->has_paycheck
            // Each line works out its month from its job, which is already in hand.
            ->flatMap(fn (Flow $flow): Collection => $flow->paycheckLines->each->setRelation('flow', $flow))
            ->filter(fn (PaycheckLine $line): bool => $line->section === 'deduction');
        [$paidIntoAccounts, $spentDeductions] = $deductions->partition(fn (PaycheckLine $line): bool => (bool) config("finance.paycheck_line_types.{$line->type}.account"));
        $payrollSpending = (float) $spentDeductions->sum->current_monthly_amount;
        $loanPayments = (float) $otherLoans->sum->payment;

        $needs = (float) $spending->where('is_essential', true)->sum->current_monthly_amount + $payrollSpending + $loanPayments;
        $wants = (float) $spending->where('is_essential', false)->sum->current_monthly_amount;
        $base = $income - $taxes - $properties;
        $left = $base - $needs - $wants;

        // A share of nothing, or of less, means nothing: the page shows dollars alone.
        $share = fn (float $amount): ?float => $base > 0 ? round($amount / $base * 100, 1) : null;

        $categories = $spending->groupBy('category_label')
            ->map(fn (Collection $group, string $label): array => ['label' => $label, 'value' => round((float) $group->sum->current_monthly_amount, 2)])
            ->values()
            ->push(['label' => 'Paycheck deductions', 'value' => round($payrollSpending, 2)])
            ->push(['label' => 'Loan payments', 'value' => round($loanPayments, 2)]);

        return [
            /*
             * Each household expense with its items — every one, running now
             * or not, since this is where they are edited — needs first, then
             * wants, the largest of each first. Without items it stands at the
             * one estimate it was given. An item with a history is listed
             * once, by the term running today (Fleet::hiddenTermIds), and
             * the rest are on its own page.
             */
            'households' => $flows->filter(fn (Flow $flow): bool => $flow->is_itemized && ! $flow->is_bucket)->map(fn (Flow $flow): array => [
                ...$flow->props,
                'is_itemised' => $flow->is_compound,
                'items' => $flow->children->whereNotIn('id', $hiddenTerms)
                    ->sortBy([['is_essential', 'desc'], ['current_monthly_amount', 'desc'], ['name', 'asc']])
                    ->map->props->values()->all(),
            ])->values()->all(),
            // What the shares are shares of, and how it is reached.
            'base' => [
                'income' => round($income, 2),
                'taxes' => round($taxes, 2),
                'properties' => round($properties, 2),
                'amount' => round($base, 2),
            ],
            'split' => [
                ['key' => 'needs', 'label' => 'Needs', 'amount' => round($needs, 2), 'share' => $share($needs), 'target' => 50],
                ['key' => 'wants', 'label' => 'Wants', 'amount' => round($wants, 2), 'share' => $share($wants), 'target' => 30],
                ['key' => 'savings', 'label' => 'Left to save', 'amount' => round($left, 2), 'share' => $share($left), 'target' => 20],
            ],
            // Saved through payroll before the money lands: part of what is left to save.
            'payroll_savings' => round((float) $paidIntoAccounts->sum->current_monthly_amount, 2),
            // What needs and wants go on, so the chart adds up to the two of them.
            'categories' => $categories->filter(fn (array $category): bool => $category['value'] > 0)->sortByDesc('value')->values()->all(),
        ];
    }
}
