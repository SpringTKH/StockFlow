<?php

namespace App\Services;

use App\Exceptions\InvalidSalesDeductionException;
use App\Exceptions\SalesDeductionAlreadyRestoredException;
use App\Exceptions\StockCapacityExceededException;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Support\OrderStatusTransitionCalculator;
use App\Support\PaymentAggregateStatusResolver;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

final class OrderPaymentExpiryService
{
    public const DEFAULT_BATCH_LIMIT = 50;

    public const EXPIRY_CANCELLATION_REASON = 'Order automatically cancelled due to 24-hour payment window expiry.';

    private const TRANSACTION_ATTEMPTS = 3;

    public function __construct(
        private readonly InventoryCancellationRestorationService $restorationService,
        private readonly PaymentAggregateStatusResolver $resolver,
    ) {}

    /**
     * Find Pending unpaid Orders whose 24-hour payment window has elapsed (per MySQL UTC_TIMESTAMP(6))
     * and expire each Order in an independent atomic transaction.
     *
     * @param  (Closure(list<InventoryTransaction>): void)|null  $afterRestored
     * @return array{scanned: int, expired: int, skipped: int, deferred_to_recovery: int, failed: int}
     */
    public function expireBatch(
        int $limit = self::DEFAULT_BATCH_LIMIT,
        ?Closure $afterRestored = null,
    ): array {
        $boundedLimit = max(1, $limit);

        $orderIds = DB::table('orders')
            ->where('order_status', OrderStatusTransitionCalculator::STATUS_PENDING)
            ->where('payment_status', '!=', PaymentAggregateStatusResolver::ORDER_PAYMENT_PAID)
            ->whereRaw('UTC_TIMESTAMP(6) >= DATE_ADD(created_at, INTERVAL 24 HOUR)')
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit($boundedLimit)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        $summary = [
            'scanned' => count($orderIds),
            'expired' => 0,
            'skipped' => 0,
            'deferred_to_recovery' => 0,
            'failed' => 0,
        ];

        foreach ($orderIds as $orderId) {
            try {
                $outcome = $this->expireOrder($orderId, $afterRestored);
                if ($outcome === 'expired') {
                    $summary['expired']++;
                } elseif ($outcome === 'deferred_to_recovery') {
                    $summary['deferred_to_recovery']++;
                } else {
                    $summary['skipped']++;
                }
            } catch (InvalidSalesDeductionException|SalesDeductionAlreadyRestoredException|StockCapacityExceededException|LogicException $exception) {
                $summary['failed']++;
                Log::critical('Order payment expiry failed due to inventory restoration or state invariant failure.', [
                    'order_id' => $orderId,
                    'exception_class' => $exception::class,
                    'message' => $exception->getMessage(),
                ]);
            } catch (Throwable $exception) {
                $summary['failed']++;
                Log::error('Order payment expiry failed for order; will retry on next scheduled run.', [
                    'order_id' => $orderId,
                    'exception_class' => $exception::class,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return $summary;
    }

    /**
     * Atomically evaluate and expire a single Order if eligible.
     *
     * Unified lock order (BR-06):
     * T1 orders [FOR UPDATE] -> T2 payment_attempts (ASC) [FOR UPDATE]
     * -> T3 inventory_transactions (ASC) [FOR UPDATE] -> T6 products (ASC) [FOR UPDATE]
     * -> T9 inventories (ASC) [FOR UPDATE].
     *
     * @param  (Closure(list<InventoryTransaction>): void)|null  $afterRestored
     * @return 'expired'|'skipped'|'deferred_to_recovery'
     */
    public function expireOrder(string $orderId, ?Closure $afterRestored = null): string
    {
        return DB::transaction(function () use ($orderId, $afterRestored): string {
            /** @var Order|null $order */
            $order = Order::query()
                ->whereRaw('orders.id = CAST(? AS UNSIGNED)', [$orderId])
                ->lockForUpdate()
                ->first();

            if ($order === null) {
                return 'skipped';
            }

            if ((string) $order->order_status !== OrderStatusTransitionCalculator::STATUS_PENDING) {
                return 'skipped';
            }

            if ((string) $order->payment_status === PaymentAggregateStatusResolver::ORDER_PAYMENT_PAID) {
                return 'skipped';
            }

            // T2: Lock all Payment Attempts for this Order in ascending ID order.
            $lockedAttempts = PaymentAttempt::query()
                ->whereRaw('payment_attempts.order_id = CAST(? AS UNSIGNED)', [$orderId])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($lockedAttempts as $attempt) {
                if ((string) $attempt->attempt_status === PaymentAttempt::STATUS_PAID) {
                    $order->payment_status = PaymentAggregateStatusResolver::ORDER_PAYMENT_PAID;
                    $order->updated_at = Carbon::instance($this->resolver->mysqlUtcNow());
                    $order->save();

                    return 'skipped';
                }
            }

            $nowUtc = $this->resolver->mysqlUtcNow();
            if (! $this->resolver->isExpiredAt($order, $nowUtc)) {
                return 'skipped';
            }

            // BR-09 strict arbitration: success_confirmed_at < payment_deadline wins over Expiry.
            // Equality (=) or later (>) does NOT prevent Expiry.
            foreach ($lockedAttempts as $attempt) {
                if ($this->resolver->hasQualifyingSuccessConfirmation($attempt, $order)) {
                    return 'deferred_to_recovery';
                }
            }

            // Expiry wins: mark all still-Pending attempts Failed with `order_expired`,
            // recompute aggregate payment_status, restore inventory, and cancel Order atomically.
            foreach ($lockedAttempts as $attempt) {
                if ((string) $attempt->attempt_status === PaymentAttempt::STATUS_PENDING) {
                    $attempt->attempt_status = PaymentAttempt::STATUS_FAILED;
                    $attempt->failure_reason = PaymentAttempt::FAILURE_ORDER_EXPIRED;
                    $attempt->save();
                }
            }

            $order->payment_status = $this->resolver->resolveFromAttempts($lockedAttempts);

            // T3 -> T6 -> T9 via existing InventoryCancellationRestorationService.
            $this->restorationService->restoreForOrder(
                $order,
                self::EXPIRY_CANCELLATION_REASON,
                $afterRestored,
            );

            $order->order_status = OrderStatusTransitionCalculator::STATUS_CANCELLED;
            $order->cancelled_by = null;
            $order->cancellation_reason = self::EXPIRY_CANCELLATION_REASON;
            $order->updated_at = Carbon::instance($nowUtc);
            $order->save();

            return 'expired';
        }, self::TRANSACTION_ATTEMPTS);
    }
}
