<?php

namespace App\Services\Finance;

use Illuminate\Support\Carbon;
use App\Models\Finance\Holding;
use App\Models\Finance\LoanRecord;

/**
 * A loan from today back to the day it closed, newest first: each of its
 * records, with the terms a refinance replaced, and the changes of escrow that
 * did not come with one.
 */
class LoanHistory
{
    /**
     * @return list<array<string, mixed>>
     */
    public function for(Holding $loan): array
    {
        $records = $loan->loanRecords->values();

        $loans = $records->map(function (LoanRecord $record, int $position) use ($loan, $records): array {
            $previous = $records[$position - 1] ?? null;

            return [
                ...$record->props,
                'kind' => $previous ? 'refinance' : 'original',
                'on' => $record->closed_on?->toDateString(),
                'loan_name' => $loan->name,
                'is_latest' => $position === $records->count() - 1,
                'escrow' => $record->first_payment_month ? round($loan->escrowIn($record->first_payment_month), 2) : 0.0,
                'old_rate' => $previous?->annual_rate,
                'old_payment' => $previous?->payment,
                'old_escrow' => $previous ? round($loan->escrowIn($record->closing_month), 2) : null,
            ];
        });

        // The escrow stopping and starting with a refinance is told with it,
        // and one paid from the first payment with the original.
        $toldWithLoans = $records->slice(1)->flatMap(fn (LoanRecord $record): array => $record->escrowMonths())->push($records->first()?->first_payment_on?->format('Y-m'));

        $escrow = collect($loan->escrowEntries())
            ->reject(fn (array $entry): bool => $entry['from'] === null || $toldWithLoans->contains($entry['from']))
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

        // The original comes last, dated or not.
        return $loans->slice(1)->concat($escrow)->sortByDesc('on')->concat($loans->take(1))->values()->all();
    }
}
