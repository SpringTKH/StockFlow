<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PaymentAttempt;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PaymentFinalizationRecoveryService
{
    public const DEFAULT_BATCH_LIMIT = 50;

    public function __construct(
        private readonly PaymentSimulationService $paymentSimulationService,
    ) {}

    /**
     * Find confirmed-but-not-finalized Payment Attempts (success_confirmed_at < payment_deadline)
     * and finalize each Order in an independent idempotent transaction.
     *
     * Never erases a valid committed `success_confirmed_at` on failure or retry cap.
     *
     * @param  (Closure(Order, PaymentAttempt): void)|null  $phase2FailureHook
     * @return array{scanned: int, finalized: int, skipped: int, failed: int}
     */
    public function recoverBatch(
        int $limit = self::DEFAULT_BATCH_LIMIT,
        ?Closure $phase2FailureHook = null,
    ): array {
        $boundedLimit = max(1, $limit);

        $candidates = DB::table('payment_attempts')
            ->join('orders', 'orders.id', '=', 'payment_attempts.order_id')
            ->where('payment_attempts.attempt_status', PaymentAttempt::STATUS_PENDING)
            ->whereNotNull('payment_attempts.success_confirmed_at')
            ->whereRaw('payment_attempts.success_confirmed_at < DATE_ADD(orders.created_at, INTERVAL 24 HOUR)')
            ->orderBy('payment_attempts.id')
            ->limit($boundedLimit)
            ->get([
                'payment_attempts.id AS attempt_id',
                'payment_attempts.order_id AS order_id',
            ]);

        $summary = [
            'scanned' => 0,
            'finalized' => 0,
            'skipped' => 0,
            'failed' => 0,
        ];

        $processedOrderIds = [];

        foreach ($candidates as $candidate) {
            $orderId = (string) $candidate->order_id;
            $attemptId = (string) $candidate->attempt_id;

            if (isset($processedOrderIds[$orderId])) {
                continue;
            }
            $processedOrderIds[$orderId] = true;
            $summary['scanned']++;

            try {
                $result = $this->paymentSimulationService->finalizeConfirmedAttempt(
                    orderId: $orderId,
                    attemptId: $attemptId,
                    phase2FailureHook: $phase2FailureHook,
                );

                if ($result['already_finalized']) {
                    $summary['skipped']++;
                } else {
                    $summary['finalized']++;
                }
            } catch (Throwable $exception) {
                $summary['failed']++;

                if (PaymentSimulationService::isRecoverablePhase2Exception($exception)) {
                    Log::error('Payment finalization recovery encountered a recoverable failure; confirmation marker retained for next retry.', [
                        'order_id' => $orderId,
                        'payment_attempt_id' => $attemptId,
                        'exception_class' => $exception::class,
                        'message' => $exception->getMessage(),
                    ]);
                } else {
                    Log::critical('Non-recoverable payment finalization error detected during recovery; confirmation marker retained for operator investigation.', [
                        'order_id' => $orderId,
                        'payment_attempt_id' => $attemptId,
                        'exception_class' => $exception::class,
                        'message' => $exception->getMessage(),
                    ]);
                }
            }
        }

        return $summary;
    }
}
