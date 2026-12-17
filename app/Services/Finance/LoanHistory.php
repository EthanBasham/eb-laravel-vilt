<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use App\Models\Finance\Holding;
use App\Models\Finance\Refinance;

/**
 * A loan from today back to the day it closed, newest first: its refinances,
 * with the terms each replaced and brought in, the changes of escrow that
 * did not come with one, and the loan as it was taken out. That one is
 * always there, for a type that has one, with nulls for what was not
 * recorded.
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
            'amount' => $refinance->new_amount,
            // The next one's old terms, or the loan's own today.
            'new_rate' => $refinances[$position + 1]->old_rate ?? $loan->annual_rate,
            'new_payment' => round($loan->paymentIn($refinance->first_payment_month), 2),
            'old_escrow' => round($loan->escrowIn($refinance->closing_month), 2),
            'new_escrow' => round($loan->escrowIn($refinance->first_payment_month), 2),
            'is_latest' => $position === $refinances->count() - 1,
        ]);

        // The escrow stopping and starting with a refinance is told with it,
        // and one paid from the first payment with the loan itself.
        $toldElsewhere = $refinances->flatMap(fn (Refinance $refinance): array => $refinance->escrowMonths())->push($loan->first_payment_on?->format('Y-m'));

        $escrow = collect($loan->escrowEntries())
            ->reject(fn (array $entry): bool => $entry['from'] === null || $toldElsewhere->contains($entry['from']))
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

        // Undated, the original loan sorts after everything, as it should.
        return $entries->concat($escrow)->sortByDesc('on')
            ->concat($loan->has_original_loan ? [$this->original($loan)] : [])->values()->all();
    }

    /**
     * The loan as it was taken out. Its rate and payment are what its first
     * refinance replaced, or today's if it has had none.
     *
     * @return array<string, mixed>
     */
    private function original(Holding $loan): array
    {
        $first = $loan->refinances->first();

        return [
            'kind' => 'original',
            'on' => $loan->closed_on?->toDateString(),
            'first_payment_on' => $loan->first_payment_on?->toDateString(),
            'holding_id' => $loan->id,
            'loan_name' => $loan->name,
            'amount' => $loan->original_amount,
            'term_months' => $loan->term_months,
            'rate' => $first->old_rate ?? $loan->annual_rate,
            'payment' => round($first->old_payment ?? $loan->contribution, 2),
            // What was paid with its first payment, where that is known.
            'escrow' => $loan->first_payment_on ? round($loan->escrowIn($loan->first_payment_on), 2) : 0.0,
        ];
    }
}
