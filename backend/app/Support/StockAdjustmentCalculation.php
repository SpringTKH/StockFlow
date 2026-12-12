<?php

namespace App\Support;

final readonly class StockAdjustmentCalculation
{
    public function __construct(
        public string $transactionType,
        public string $movementDirection,
        public int $transactionQuantity,
        public int $previousStock,
        public int $resultingStock,
        public string $reason,
    ) {}
}
