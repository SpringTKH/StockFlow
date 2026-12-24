<?php

namespace App\Console\Commands;

use App\Services\PaymentFinalizationRecoveryService;
use Illuminate\Console\Command;

class RecoverPaymentFinalizationsCommand extends Command
{
    protected $signature = 'stockflow:recover-payment-finalizations
        {--limit=50 : Maximum number of orders to process in one run}';

    protected $description = 'Finalize payment attempts that committed Phase 1 success_confirmed_at before their payment deadline.';

    public function handle(PaymentFinalizationRecoveryService $recoveryService): int
    {
        $rawLimit = $this->option('limit');
        if (! is_numeric($rawLimit) || (int) $rawLimit < 1 || (string) (int) $rawLimit !== trim((string) $rawLimit)) {
            $this->error('The --limit option must be a positive integer.');

            return self::FAILURE;
        }

        $summary = $recoveryService->recoverBatch((int) $rawLimit);

        $this->info(sprintf(
            'Payment finalization recovery complete: scanned=%d finalized=%d skipped=%d failed=%d',
            $summary['scanned'],
            $summary['finalized'],
            $summary['skipped'],
            $summary['failed'],
        ));

        return self::SUCCESS;
    }
}
