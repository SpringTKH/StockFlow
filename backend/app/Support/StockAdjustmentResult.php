<?php

namespace App\Support;

use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Product;

final readonly class StockAdjustmentResult
{
    public function __construct(
        public Inventory $inventory,
        public Product $product,
        public InventoryTransaction $transaction,
        public ?StockAdjustmentCalculation $calculation,
        public bool $inventoryCreated,
        public bool $replayed = false,
    ) {}
}
