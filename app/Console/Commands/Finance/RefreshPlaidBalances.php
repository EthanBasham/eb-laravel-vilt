<?php

namespace App\Console\Commands\Finance;

use Illuminate\Console\Command;
use App\Models\Finance\PlaidItem;
use App\Services\Finance\PlaidConnections;

/**
 * Fetches the balances of every bank connected through Plaid, so the quick
 * balance update has the day's figures to fill in. Sets no holding's
 * balance. A bank that wants its user to sign in again is skipped: only
 * Link can mend it, so asking again would only fail again.
 */
class RefreshPlaidBalances extends Command
{
    protected $signature = 'finance:plaid-refresh';

    protected $description = 'Fetch the balances of every bank connected through Plaid';

    public function handle(PlaidConnections $connections): int
    {
        if (blank(config('services.plaid.client_id')) || blank(config('services.plaid.secret'))) {
            $this->warn('Plaid is not configured; nothing refreshed.');

            return self::SUCCESS;
        }

        $refreshed = 0;
        $failed = 0;

        PlaidItem::query()->where('status', '!=', 'login_required')->each(function (PlaidItem $item) use ($connections, &$refreshed, &$failed): void {
            if ($connections->refresh($item)) {
                $refreshed++;

                return;
            }

            $failed++;
            $this->warn("{$item->institution_name} (item {$item->id}): {$item->status}, {$item->error_code}");
        });

        $this->info("Refreshed {$refreshed}, failed {$failed}.");

        return self::SUCCESS;
    }
}
