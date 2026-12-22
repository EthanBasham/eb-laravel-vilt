<?php

namespace App\Console\Commands\Finance;

use Illuminate\Console\Command;
use App\Models\Finance\PlaidItem;
use App\Models\User;
use App\Services\Finance\PlaidConnections;
use App\Services\Finance\PlaidItemTransfer;
use RuntimeException;

/**
 * Reads what finance:plaid-export wrote on the install that manages the bank
 * connections, then refreshes each bank. Run again after connecting another
 * bank there: those already here keep their matches and reviews.
 */
class ImportPlaidItems extends Command
{
    protected $signature = 'finance:plaid-import
        {file=php://stdin : Where to read the export from}
        {--user= : The id of the user here to give every bank to, instead of matching by email}';

    protected $description = 'Share the banks connected on another install, from finance:plaid-export';

    public function handle(PlaidItemTransfer $transfer, PlaidConnections $connections): int
    {
        $owner = $this->option('user') === null ? null : User::query()->find($this->option('user'));

        if ($this->option('user') !== null && $owner === null) {
            $this->error("No user with id {$this->option('user')}.");

            return self::FAILURE;
        }

        $export = json_decode((string) @file_get_contents($this->argument('file')), true);

        try {
            $items = $transfer->import(is_array($export) ? $export : [], $owner);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $failed = $items->reject(fn (PlaidItem $item): bool => $connections->refresh($item))
            ->each(fn (PlaidItem $item) => $this->warn("{$item->institution_name}: imported, but not refreshed ({$item->error_code})."));

        $this->info("Imported {$items->count()}, refreshed ".($items->count() - $failed->count()).'.');

        return $failed->isEmpty() ? self::SUCCESS : self::FAILURE;
    }
}
