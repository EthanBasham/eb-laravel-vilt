<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use App\Models\Finance\Holding;
use App\Models\Finance\Refinance;

/**
 * What has changed about a loan, newest first: its refinances, with the
 * terms each replaced and brought in, and the changes of escrow that did not
 * come with one.
 */
class LoanHistory
{
    /**
     * @return list<array<string, mixed>>
     */
    public function for(Holding $loan): array
    {
        $refinances = $loan->refinances->values();

        $entries = $refinances->map(fn (Refinance $refinance, int $position): array => [
            ...$refinance->props,
            'kind' => 'refinance',
            'on' => $refinance->closed_on->toDateString(),
            'loan_name' => $loan->name,
            // The next one's old terms, or the loan's own today.
            'new_rate' => $refinances[$position + 1]->old_rate ?? $loan->annual_rate,
            'new_payment' => round($loan->paymentIn($refinance->first_payment_month), 2),
            'old_escrow' => round($loan->escrowIn($refinance->closing_month), 2),
            'new_escrow' => round($loan->escrowIn($refinance->first_payment_month), 2),
            'is_latest' => $position === $refinances->count() - 1,
        ]);

        // The escrow stopping and starting with a refinance is told with it.
        $toldWithRefinances = $refinances->flatMap(fn (Refinance $refinance): array => $refinance->escrowMonths());

        $escrow = collect($loan->escrowEntries())
            ->reject(fn (array $entry): bool => $entry['from'] === null || $toldWithRefinances->contains($entry['from']))
            ->map(function (array $entry) use ($loan): array {
                $from = Carbon::parse("{$entry['from']}-01");

                return [
                    'kind' => 'escrow',
                    'on' => $from->toDateString(),
                    'holding_id' => $loan->id,
                    'loan_name' => $loan->name,
                    'old_escrow' => round($loan->escrowIn($from->copy()->subMonth()), 2),
                    'new_escrow' => round($entry['amount'], 2),
                    'payment' => round($loan->paymentIn($from) + $entry['amount'], 2),
                ];
            });

        return $entries->concat($escrow)->sortByDesc('on')->values()->all();
    }
}
