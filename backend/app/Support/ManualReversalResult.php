<?php

namespace App\Support;

use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Product;

final readonly class ManualReversalResult
{
    public function __construct(
        public Inventory $inventory,
        public Product $product,
        public InventoryTransaction $originalTransaction,
        public InventoryTransaction $reversalTransaction,
        public ?ManualReversalCalculation $calculation,
        public bool $replayed = false,
    ) {}
}
