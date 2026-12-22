<?php

namespace App\Services\Finance;

use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Models\Finance\PaycheckLine;
use App\Models\User;

/**
 * The page for one job's paycheck: the gross, what is taken from it before
 * and after tax, the taxes withheld, what is left to take home, and the
 * benefits paid on top that make up the rest of what the job is worth. For
 * one-time pay, a bonus, `annual` is the one payment.
 */
class PaycheckBoard
{
    public function __construct(private Fleet $fleet) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $user, Flow $flow): array
    {
        $flow->load(['paycheckLines.account', 'percentOf', 'children']);
        $lines = $flow->paycheckLines->each->setRelation('flow', $flow)->sortBy('id');

        $types = config('finance.paycheck_line_types');
        $isBeforeTax = fn (PaycheckLine $line): bool => $types[$line->type]['skips_income_tax'] ?? false;
        $deductions = $lines->where('section', 'deduction');
        $isOnce = $flow->frequency === 'once';
        $sum = fn ($lines): float => (float) ($isOnce ? $lines->sum->per_paycheck : $lines->sum->annual_amount);

        $gross = $isOnce ? $flow->amount : $flow->annual_amount;
        $beforeTax = $sum($deductions->filter($isBeforeTax));
        $afterTax = $sum($deductions->reject($isBeforeTax));
        $taxes = $sum($lines->where('section', 'tax'));
        $benefits = $sum($lines->where('section', 'benefit'));
        $paychecks = max(1, $flow->paychecks_a_year);

        $figures = fn (float $annual): array => ['annual' => round($annual, 2), 'per_paycheck' => round($annual / $paychecks, 2), 'monthly' => round($annual / 12, 2)];

        return [
            'flow' => $flow->props,
            'paychecks_a_year' => $flow->paychecks_a_year,
            'lines' => $lines->map->props->values(),
            'summary' => [
                'gross' => $figures($gross),
                'before_tax' => $figures($beforeTax),
                'taxes' => $figures($taxes),
                'after_tax' => $figures($afterTax),
                'take_home' => $figures($gross - $beforeTax - $taxes - $afterTax),
                'benefits' => $figures($benefits),
                // What the job is worth in all: the pay and what is paid on top.
                'total_compensation' => $figures($gross + $benefits),
            ],
            // What a line can be paid into: the user's 401(k)s, IRAs and
            // HSAs that carry a balance of their own.
            'accounts' => $this->fleet->leaves($this->fleet->holdings($user))
                ->filter(fn (Holding $holding): bool => in_array($holding->type, ['retirement', 'hsa'], true))
                ->map(fn (Holding $holding): array => ['id' => $holding->id, 'name' => $holding->full_name, 'type' => $holding->type, 'tax_type' => $holding->parent?->tax_type ?? $holding->tax_type])
                ->values(),
            'types' => $types,
            'sections' => config('finance.paycheck_sections'),
            'bases' => config('finance.paycheck_bases'),
        ];
    }
}
