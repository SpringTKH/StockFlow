<?php

namespace App\Support;

final readonly class OrderStatusTransitionCalculation
{
    public function __construct(
        public string $previousStatus,
        public string $targetStatus,
        public string $paymentStatus,
    ) {}
}
