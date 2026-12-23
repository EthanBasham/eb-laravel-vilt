<?php

namespace App\Services\Finance;

use App\Models\Finance\ConversionReportEntry;
use App\Models\User;

/**
 * The Roth report's year-by-year figures as a CSV, to set beside another
 * model's: one line per column of the report per year, in the same order
 * the page shows them, worked out exactly as the page works them out.
 *
 * Long rather than wide — a column per figure, a line per strategy-year — so
 * a spreadsheet can filter or pivot it by strategy without unpicking headers.
 */
class ConversionReportCsv
{
    /**
     * The figures, in order: the heading each is given, and the row's key.
     *
     * @var array<string, string>
     */
    private const FIGURES = [
        'Income' => 'income',
        'Expenses' => 'expenses',
        'Social Security' => 'social_security',
        'Social Security taxed' => 'social_security_taxed',
        'Savings income' => 'savings_income',
        'RMD' => 'rmd',
        'Conversion' => 'conversion',
        'Withdrawal from traditional' => 'withdrawal',
        'Realised gain' => 'realised_gain',
        'Taxable income' => 'taxable_income',
        'Taxable income without conversion' => 'taxable_income_before',
        'Marginal rate %' => 'marginal_rate',
        'MAGI' => 'magi',
        'IRMAA tier' => 'irmaa_tier',
        'IRMAA' => 'irmaa',
        'Tax' => 'tax',
        'Conversion tax' => 'conversion_tax',
        'Conversion tax withheld' => 'conversion_tax_withheld',
        'Early-withdrawal penalty' => 'penalty',
        'Traditional' => 'traditional',
        'Roth' => 'roth',
        'Taxable savings' => 'taxable',
        'Total balance' => 'total_balance',
    ];

    public function __construct(private ConversionBoard $board) {}

    /**
     * The whole file. Balances are at the end of each year.
     *
     * @param  bool  $inTodaysDollars  As the page's switch: today's prices, or each year's own.
     */
    public function for(User $user, bool $inTodaysDollars): string
    {
        ['worlds' => $worlds, 'entries' => $entries, 'years' => $years] = $this->board->context($user);

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, ['Column', 'Strategy', 'Outlook', 'Dollars', 'Inflation %', 'Growth %', 'Year', 'Age', ...array_keys(self::FIGURES)], escape: '');

        foreach ($entries as $entry) {
            /** @var ConversionReportEntry $entry */
            $run = $this->board->simulate($entry->strategy, $worlds[$entry->id], $years[$entry->id], inTodaysDollars: $inTodaysDollars, outlook: $entry->outlook);

            foreach ($run['rows'] as $row) {
                fputcsv($handle, [
                    $this->text($entry->label),
                    $this->text($entry->strategy->label),
                    $this->text($entry->outlook?->name ?? 'As entered'),
                    $inTodaysDollars ? "Today's" : "Each year's",
                    $run['assumptions']['inflation_rate'],
                    $run['assumptions']['growth_rate'],
                    $row['year'],
                    $row['age'],
                    ...array_map(fn (string $key): int|float => $row[$key], self::FIGURES),
                ], escape: '');
            }
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * A name the user typed, made safe to open in a spreadsheet: one that
     * starts like a formula is quoted out of being one.
     */
    private function text(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'{$value}" : $value;
    }
}
