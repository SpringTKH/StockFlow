<?php

namespace App\Support;

use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Product;

final readonly class StockMovementResult
{
    public function __construct(
        public Inventory $inventory,
        public Product $product,
        public InventoryTransaction $transaction,
        public ?StockMovementCalculation $calculation,
        public bool $inventoryCreated,
        public bool $replayed = false,
    ) {}
}
