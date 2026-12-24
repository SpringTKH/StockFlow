<?php

namespace App\Services;

use App\Exceptions\OrderAlreadyCancelledException;
use App\Exceptions\OrderCancellationNotAllowedException;
use App\Exceptions\PaymentConfirmationInProgressException;
use App\Http\Requests\OrderShowRequest;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\User;
use App\Policies\OrderPolicy;
use App\Support\CancellationRestorationCalculator;
use App\Support\OrderStatusTransitionCalculator;
use App\Support\PaymentAggregateStatusResolver;
use App\Support\RoleAbilityMap;
use App\Support\RoleSetRules;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class OrderCancellationService
{
    private const TRANSACTION_ATTEMPTS = 3;

    private readonly PaymentAggregateStatusResolver $paymentStatusResolver;

    public function __construct(
        private readonly InventoryCancellationRestorationService $restorationService,
        private readonly RoleAbilityMap $roleAbilityMap,
        private readonly RoleSetRules $roleSetRules,
        private readonly OrderPolicy $orderPolicy,
        ?PaymentAggregateStatusResolver $paymentStatusResolver = null,
    ) {
        $this->paymentStatusResolver = $paymentStatusResolver ?? new PaymentAggregateStatusResolver;
    }

    /**
     * Cancel an eligible Order and atomically restore all associated Inventory Sales Deductions
     * inside a single database transaction (up to {@see self::TRANSACTION_ATTEMPTS} deadlock retries).
     *
     * Global lock ordering (BR-06):
     * 1. Target `orders` row (`FOR UPDATE`).
     * 2. Revalidate actor role grants, Customer ownership, and Order status eligibility.
     * 3. Target Order's `payment_attempts` rows (`ORDER BY id ASC FOR UPDATE`) — enforce BR-07 guards.
     * 4. Delegate to {@see InventoryCancellationRestorationService::restoreForOrder()} which locks
     *    `inventory_transactions` (Sales Deductions ASC) -> `products` (ASC) -> `inventories` (ASC).
     * 5. Update `orders.order_status`, `orders.cancelled_by`, `orders.cancellation_reason`, and `updated_at`.
     *
     * @param  (Closure(list<InventoryTransaction>): void)|null  $afterRestored
     */
    public function cancel(
        User $actor,
        string $orderId,
        string $cancellationReason,
        ?Closure $afterRestored = null,
    ): Order {
        $actorId = $actor->getAttributes()[$actor->getKeyName()] ?? $actor->getKey();
        if ($actorId === null || $actorId === '') {
            throw new InvalidArgumentException('Actor must be a persisted user.');
        }

        if (! OrderShowRequest::isValidOrderId($orderId)) {
            throw new InvalidArgumentException('The orderId must be a valid positive unsigned BIGINT identifier.');
        }

        $normalizedReason = Str::trim($cancellationReason);
        if ($normalizedReason === '' || mb_strlen($normalizedReason, 'UTF-8') > CancellationRestorationCalculator::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Cancellation reason must be non-empty and at most 500 characters.');
        }

        return DB::transaction(function () use ($actor, $actorId, $orderId, $normalizedReason, $afterRestored): Order {
            $order = Order::query()
                ->whereRaw('orders.id = CAST(? AS UNSIGNED)', [$orderId])
                ->lockForUpdate()
                ->first();

            // Re-read current DB roles after acquiring the Order row lock.
            $roleNames = $actor->roles()->pluck('role_name')->all();

            if (! $this->roleAbilityMap->allows($roleNames, 'orders.cancel')) {
                throw new AuthorizationException('You are not authorized to cancel orders.');
            }

            if ($order === null) {
                throw $this->orderNotFound($orderId);
            }

            $effectiveRoles = $this->roleSetRules->effectiveRoleNames($roleNames);
            $isCustomer = $effectiveRoles === ['Customer'];

            if (! $this->orderPolicy->cancel($actor, $order)) {
                if ($isCustomer) {
                    // Customer targeting another customer's Order maps to 404 NOT_FOUND at API boundary.
                    throw $this->orderNotFound($orderId);
                }

                throw new AuthorizationException('You are not authorized to cancel this order.');
            }

            $this->assertStatusEligibleForActor((string) $order->order_status, $isCustomer);

            // T2: Lock all Payment Attempts for this Order in ascending ID order (BR-06, BR-07).
            $lockedAttempts = PaymentAttempt::query()
                ->whereRaw('payment_attempts.order_id = CAST(? AS UNSIGNED)', [$orderId])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($lockedAttempts as $attempt) {
                if ((string) $attempt->attempt_status === PaymentAttempt::STATUS_PENDING
                    && $this->paymentStatusResolver->hasQualifyingSuccessConfirmation($attempt, $order)) {
                    throw new PaymentConfirmationInProgressException(
                        'This order cannot be cancelled while a confirmed payment is awaiting finalization.',
                    );
                }
            }

            $transitionedAnyPending = false;
            foreach ($lockedAttempts as $attempt) {
                if ((string) $attempt->attempt_status === PaymentAttempt::STATUS_PENDING) {
                    // Any Pending attempt with a non-null success_confirmed_at reaching here is
                    // guaranteed to be >= payment_deadline (non-qualifying per BR-09), so its
                    // failure reason is `order_expired` while preserving the audit timestamp.
                    $hasLateNonQualifyingConfirmation = $this->paymentStatusResolver->successConfirmedAtUtc($attempt) !== null;

                    $attempt->attempt_status = PaymentAttempt::STATUS_FAILED;
                    $attempt->failure_reason = $hasLateNonQualifyingConfirmation
                        ? PaymentAttempt::FAILURE_ORDER_EXPIRED
                        : PaymentAttempt::FAILURE_ORDER_CANCELLED;
                    $attempt->save();
                    $transitionedAnyPending = true;
                }
            }

            if ($transitionedAnyPending
                && (string) $order->payment_status !== PaymentAggregateStatusResolver::ORDER_PAYMENT_PAID) {
                $order->payment_status = $this->paymentStatusResolver->resolveFromAttempts($lockedAttempts);
            }

            $this->restorationService->restoreForOrder($order, $normalizedReason, $afterRestored);

            $order->order_status = OrderStatusTransitionCalculator::STATUS_CANCELLED;
            $order->cancelled_by = $actorId;
            $order->cancellation_reason = $normalizedReason;
            $order->updated_at = Carbon::instance(CarbonImmutable::now('UTC'));
            $order->save();

            return $order;
        }, self::TRANSACTION_ATTEMPTS);
    }

    private function assertStatusEligibleForActor(string $currentStatus, bool $isCustomer): void
    {
        if ($currentStatus === OrderStatusTransitionCalculator::STATUS_CANCELLED) {
            throw new OrderAlreadyCancelledException('This order has already been cancelled.');
        }

        if ($currentStatus === OrderStatusTransitionCalculator::STATUS_COMPLETED) {
            throw new OrderCancellationNotAllowedException('Completed orders cannot be cancelled.');
        }

        if ($isCustomer) {
            if ($currentStatus !== OrderStatusTransitionCalculator::STATUS_PENDING) {
                throw new OrderCancellationNotAllowedException('Customers can only cancel Pending orders.');
            }

            return;
        }

        if (! in_array($currentStatus, [
            OrderStatusTransitionCalculator::STATUS_PENDING,
            OrderStatusTransitionCalculator::STATUS_PROCESSING,
        ], true)) {
            throw new OrderCancellationNotAllowedException('This order cannot be cancelled in its current status.');
        }
    }

    private function orderNotFound(string $orderId): ModelNotFoundException
    {
        $exception = new ModelNotFoundException;
        $exception->setModel(Order::class, [$orderId]);

        return $exception;
    }
}
