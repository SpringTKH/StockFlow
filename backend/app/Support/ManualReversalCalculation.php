<?php

namespace App\Support;

final readonly class ManualReversalCalculation
{
    public function __construct(
        public string $transactionType,
        public string $movementDirection,
        public int $quantity,
        public int $previousStock,
        public int $resultingStock,
        public string $reason,
    ) {}
}
