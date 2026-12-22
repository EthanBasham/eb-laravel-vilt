<?php

namespace App\Console\Commands\Finance;

use Illuminate\Console\Command;
use App\Services\Finance\PlaidItemTransfer;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

/**
 * Writes every connected bank, its access token decrypted, for
 * finance:plaid-import to read on another install. The tokens read real bank
 * accounts, so it refuses to print them to a terminal: pipe one command into
 * the other and they are never shown or saved to a file.
 */
class ExportPlaidItems extends Command
{
    protected $signature = 'finance:plaid-export';

    protected $description = 'Write the connected banks, with their access tokens, to pipe into finance:plaid-import';

    public function handle(PlaidItemTransfer $transfer): int
    {
        $output = $this->output->getOutput();

        if ($output instanceof StreamOutput && stream_isatty($output->getStream())) {
            $this->error('This writes live bank access tokens. Pipe it into finance:plaid-import instead of a terminal.');

            return self::FAILURE;
        }

        $this->output->write(json_encode($transfer->export(), JSON_THROW_ON_ERROR), true, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
