<?php

namespace App\Console\Commands;

use App\Services\OrderPaymentExpiryService;
use Illuminate\Console\Command;

class ExpireUnpaidOrdersCommand extends Command
{
    protected $signature = 'stockflow:expire-unpaid-orders
        {--limit=50 : Maximum number of expired unpaid orders to process in one run}';

    protected $description = 'Automatically cancel unpaid Pending orders past their 24-hour payment deadline and restore inventory.';

    public function handle(OrderPaymentExpiryService $expiryService): int
    {
        $rawLimit = $this->option('limit');
        if (! is_numeric($rawLimit) || (int) $rawLimit < 1 || (string) (int) $rawLimit !== trim((string) $rawLimit)) {
            $this->error('The --limit option must be a positive integer.');

            return self::FAILURE;
        }

        $summary = $expiryService->expireBatch((int) $rawLimit);

        $this->info(sprintf(
            'Order payment expiry complete: scanned=%d expired=%d skipped=%d deferred_to_recovery=%d failed=%d',
            $summary['scanned'],
            $summary['expired'],
            $summary['skipped'],
            $summary['deferred_to_recovery'],
            $summary['failed'],
        ));

        return self::SUCCESS;
    }
}
