<?php

namespace App\Services\Finance;

use App\Models\User;

/**
 * An account projector's year-by-year figures as a CSV: a line per account
 * per year, then the accounts together when there is more than one, worked
 * out exactly as the page works them out from the same inputs — today's
 * dollars and rebalancing included.
 *
 * Long rather than wide, as the Roth report's is, so a spreadsheet can
 * filter or pivot it by account.
 */
class AccountProjectionCsv
{
    public function __construct(private AccountProjectorBoard $board) {}

    /**
     * The whole file. Balances are at the end of each year.
     *
     * @param  string  $tool  A key of `finance.account_projectors`.
     * @param  array<string, mixed>  $input  The page's query string, with the profile's `dollars`.
     */
    public function for(User $user, string $tool, array $input): string
    {
        $board = $this->board->for($user, $tool, $input);
        $outlook = collect($board['outlooks'])->firstWhere('id', $board['options']['outlook'])['name'] ?? 'As entered';
        $dollars = ($input['dollars'] ?? null) === 'today' ? "Today's" : "Each year's";

        $views = collect($board['accounts'])->map(fn (array $account): array => ['name' => $account['name'], 'rows' => $board['views'][$account['id']]]);

        if ($views->count() > 1) {
            $views->push(['name' => "All {$board['tool']['accounts']}", 'rows' => $board['views']['all']]);
        }

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, [ucfirst($board['tool']['account']), 'Outlook', 'Dollars', 'Year', 'Age', 'Current limit', 'Projected increase', 'Catch-up', 'Limit', 'Contribution', 'Share of limit %', 'Over limit', 'Year-end balance', 'Contributed so far', 'Gain that year'], escape: '');

        foreach ($views as $view) {
            foreach ($view['rows'] as $row) {
                fputcsv($handle, [
                    $this->text($view['name']),
                    $this->text($outlook),
                    $dollars,
                    $row['year'],
                    $row['age'],
                    $row['limit']['current'],
                    $row['limit']['increase'],
                    $row['limit']['catch_up'],
                    $row['limit']['total'],
                    $row['contribution'],
                    $row['limit_share'],
                    $row['over_limit'] ? 'Yes' : 'No',
                    $row['balance'],
                    $row['contributed'],
                    $row['gain'],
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
