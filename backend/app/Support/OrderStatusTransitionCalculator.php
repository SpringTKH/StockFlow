<?php

namespace App\Support;

use App\Exceptions\InvalidOrderStatusTransitionException;
use App\Exceptions\OrderPaymentNotPaidException;

final class OrderStatusTransitionCalculator
{
    public const STATUS_PENDING = 'Pending';

    public const STATUS_PROCESSING = 'Processing';

    public const STATUS_COMPLETED = 'Completed';

    public const STATUS_CANCELLED = 'Cancelled';

    public const PAYMENT_STATUS_PAID = 'Paid';

    /**
     * @var list<string>
     */
    public const KNOWN_ORDER_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PROCESSING,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
    ];

    /**
     * @var list<string>
     */
    public const ALLOWED_TARGET_STATUSES = [
        self::STATUS_PROCESSING,
        self::STATUS_COMPLETED,
    ];

    public function calculate(
        string $currentStatus,
        string $targetStatus,
        string $paymentStatus,
    ): OrderStatusTransitionCalculation {
        if (! in_array($currentStatus, self::KNOWN_ORDER_STATUSES, true)) {
            throw new InvalidOrderStatusTransitionException(
                'The current order status is invalid and cannot be transitioned.',
            );
        }

        if (! in_array($targetStatus, self::ALLOWED_TARGET_STATUSES, true)) {
            throw new InvalidOrderStatusTransitionException(
                'The requested target order status is not a permitted transition target.',
            );
        }

        if ($currentStatus === self::STATUS_PENDING && $targetStatus === self::STATUS_PROCESSING) {
            if ($paymentStatus !== self::PAYMENT_STATUS_PAID) {
                throw new OrderPaymentNotPaidException(
                    'Order payment status must be Paid before advancing to Processing.',
                );
            }

            return new OrderStatusTransitionCalculation(
                previousStatus: $currentStatus,
                targetStatus: $targetStatus,
                paymentStatus: $paymentStatus,
            );
        }

        if ($currentStatus === self::STATUS_PROCESSING && $targetStatus === self::STATUS_COMPLETED) {
            return new OrderStatusTransitionCalculation(
                previousStatus: $currentStatus,
                targetStatus: $targetStatus,
                paymentStatus: $paymentStatus,
            );
        }

        throw new InvalidOrderStatusTransitionException(
            "Order status cannot transition from {$currentStatus} to {$targetStatus}.",
        );
    }
}
