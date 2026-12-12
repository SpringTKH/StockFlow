<?php

namespace App\Support;

final readonly class CancellationRestorationCalculation
{
    public function __construct(
        public string $salesDeductionId,
        public string $inventoryId,
        public int $quantity,
        public int $previousStock,
        public int $resultingStock,
        public string $transactionType,
        public string $movementDirection,
        public string $reason,
    ) {}
}
