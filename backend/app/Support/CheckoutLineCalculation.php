<?php

namespace App\Support;

final readonly class CheckoutLineCalculation
{
    public function __construct(
        public string $cartItemId,
        public string $productId,
        public string $inventoryId,
        public string $productNameSnapshot,
        public string $skuSnapshot,
        public int $quantity,
        public string $unitPriceSnapshot,
        public string $currencyCode,
        public int $previousStock,
        public int $resultingStock,
    ) {}
}
