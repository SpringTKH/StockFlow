<?php

namespace App\Services;

use App\Http\Requests\OrderShowRequest;
use App\Models\Order;
use App\Support\OrderStatusTransitionCalculator;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class OrderStatusTransitionService
{
    private const TRANSACTION_ATTEMPTS = 3;

    public function __construct(
        private readonly OrderStatusTransitionCalculator $calculator,
    ) {}

    /**
     * Advance an Order's status atomically inside a single database transaction
     * (configured with up to {@see self::TRANSACTION_ATTEMPTS} deadlock retries).
     *
     * Lock ordering:
     * 1. Target `orders` row (`FOR UPDATE`) only — no Inventory, Product, or
     *    InventoryTransaction locks are acquired during status transitions.
     *
     * Callback contract for `$afterUpdated`:
     * - Executes inside the same database transaction as the Order update, before commit.
     * - May execute more than once if Laravel retries the transaction after an eligible deadlock.
     * - Must perform only transaction-safe, rollback-capable operations and allow exceptions to propagate.
     *
     * @param  (Closure(Order): void)|null  $afterUpdated
     */
    public function transition(
        string $orderId,
        string $targetStatus,
        ?Closure $afterUpdated = null,
    ): Order {
        if (! OrderShowRequest::isValidOrderId($orderId)) {
            throw new InvalidArgumentException('The orderId must be a valid positive unsigned BIGINT identifier.');
        }

        return DB::transaction(function () use ($orderId, $targetStatus, $afterUpdated): Order {
            $order = Order::query()
                ->whereRaw('orders.id = CAST(? AS UNSIGNED)', [$orderId])
                ->lockForUpdate()
                ->first();

            if ($order === null) {
                throw $this->orderNotFound($orderId);
            }

            $calculation = $this->calculator->calculate(
                currentStatus: (string) $order->order_status,
                targetStatus: $targetStatus,
                paymentStatus: (string) $order->payment_status,
            );

            $order->order_status = $calculation->targetStatus;
            $order->updated_at = Carbon::instance(CarbonImmutable::now('UTC'));
            $order->save();

            if ($afterUpdated !== null) {
                $afterUpdated($order);
            }

            return $order;
        }, self::TRANSACTION_ATTEMPTS);
    }

    private function orderNotFound(string $orderId): ModelNotFoundException
    {
        $exception = new ModelNotFoundException;
        $exception->setModel(Order::class, [$orderId]);

        return $exception;
    }
}
