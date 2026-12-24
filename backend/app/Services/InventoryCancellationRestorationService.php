<?php

namespace App\Services;

use App\Exceptions\InvalidSalesDeductionException;
use App\Exceptions\SalesDeductionAlreadyRestoredException;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Support\CancellationRestorationCalculation;
use App\Support\CancellationRestorationCalculator;
use App\Support\InventoryTransactionReferenceGenerator;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

final class InventoryCancellationRestorationService
{
    private const MAX_REFERENCE_ATTEMPTS = 10;

    public function __construct(
        private readonly CancellationRestorationCalculator $calculator,
        private readonly InventoryTransactionReferenceGenerator $referenceGenerator,
    ) {}

    /**
     * Restore Inventory stock for every Sales Deduction belonging to the given Order
     * inside the caller's active database transaction.
     *
     * Lock ordering (must follow the caller's `orders` row lock):
     * 1. Order's `Sales Deduction` rows in `inventory_transactions` (`ORDER BY id ASC FOR UPDATE`).
     * 2. Unlocked read of `inventories (id, product_id)` solely to discover affected `product_id`s
     *    without acquiring any Inventory lock prior to Product locks.
     * 3. Affected `products` rows (`ORDER BY id ASC FOR UPDATE`).
     * 4. Affected `inventories` rows (`ORDER BY id ASC FOR UPDATE`) — preserves `Product -> Inventory`
     *    ordering consistent with {@see StockAdjustmentService} and {@see ManualReversalService}.
     *
     * @param  (Closure(list<InventoryTransaction>): void)|null  $afterRestored
     * @return list<InventoryTransaction>
     */
    public function restoreForOrder(
        Order $order,
        string $normalizedReason,
        ?Closure $afterRestored = null,
    ): array {
        if (DB::transactionLevel() === 0) {
            throw new LogicException(
                'InventoryCancellationRestorationService::restoreForOrder() must run inside an active database transaction.',
            );
        }

        $orderId = (string) ($order->getAttributes()[$order->getKeyName()] ?? $order->getKey());

        // Unlocked read of immutable order_items belonging to the already-locked Order row.
        // Every OrderItem in StockFlow represents an inventory-tracked product that requires
        // complete matching Sales Deduction coverage before cancellation can proceed.
        $orderItems = OrderItem::query()
            ->whereRaw('order_items.order_id = CAST(? AS UNSIGNED)', [$orderId])
            ->orderBy('id')
            ->get();

        $requiredQtyByProductId = [];
        foreach ($orderItems as $orderItem) {
            $itemProductId = $orderItem->getAttributes()['product_id'] ?? $orderItem->product_id;
            if ($itemProductId === null) {
                throw new InvalidSalesDeductionException('An order item is missing its product reference.');
            }

            $pidStr = (string) $itemProductId;
            $requiredQtyByProductId[$pidStr] = ($requiredQtyByProductId[$pidStr] ?? 0) + (int) $orderItem->quantity;
        }

        $deductions = InventoryTransaction::query()
            ->whereRaw('inventory_transactions.order_id = CAST(? AS UNSIGNED)', [$orderId])
            ->where('transaction_type', CancellationRestorationCalculator::TRANSACTION_TYPE_SALES_DEDUCTION)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($deductions->isEmpty()) {
            if ($requiredQtyByProductId !== []) {
                throw new InvalidSalesDeductionException(
                    'Order has items requiring inventory restoration, but no Sales Deduction transactions were found.',
                );
            }

            return [];
        }

        $deductionIds = $deductions->map(
            static fn (InventoryTransaction $tx): string => (string) ($tx->getAttributes()[$tx->getKeyName()] ?? $tx->getKey()),
        )->all();

        $alreadyRestoredLookup = array_flip(
            InventoryTransaction::query()
                ->whereIn('restores_transaction_id', $deductionIds)
                ->pluck('restores_transaction_id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all(),
        );

        $rawInventoryIds = [];
        foreach ($deductions as $deduction) {
            $inventoryId = $deduction->getAttributes()['inventory_id'] ?? $deduction->inventory_id;
            if ($inventoryId === null) {
                throw new InvalidSalesDeductionException('Sales Deduction is missing its inventory reference.');
            }
            $rawInventoryIds[] = (string) $inventoryId;
        }
        $inventoryIds = $this->sortUnsignedDecimalIds($rawInventoryIds);

        // Unlocked discovery read: resolves product_ids without locking inventories before products.
        $discoveredInventoryRows = DB::table('inventories')
            ->select(['id', 'product_id'])
            ->whereIn('id', $inventoryIds)
            ->get();

        if ($discoveredInventoryRows->count() !== count($inventoryIds)) {
            throw new InvalidSalesDeductionException('One or more Inventory records referenced by Sales Deductions do not exist.');
        }

        $rawProductIds = [];
        foreach ($discoveredInventoryRows as $row) {
            if ($row->product_id === null) {
                throw new InvalidSalesDeductionException('An Inventory record is missing its Product reference.');
            }
            $rawProductIds[] = (string) $row->product_id;
        }
        $productIds = $this->sortUnsignedDecimalIds($rawProductIds);

        // Lock Products in deterministic ascending ID order BEFORE locking Inventories.
        $lockedProducts = Product::query()
            ->whereIn('id', $productIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(static fn (Product $product): string => (string) ($product->getAttributes()[$product->getKeyName()] ?? $product->getKey()));

        if ($lockedProducts->count() !== count($productIds)) {
            throw new InvalidSalesDeductionException('One or more Product records referenced by Inventory do not exist.');
        }

        // Lock Inventories in deterministic ascending ID order AFTER Products.
        $lockedInventories = Inventory::query()
            ->whereIn('id', $inventoryIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(static fn (Inventory $inventory): string => (string) ($inventory->getAttributes()[$inventory->getKeyName()] ?? $inventory->getKey()));

        if ($lockedInventories->count() !== count($inventoryIds)) {
            throw new InvalidSalesDeductionException('One or more Inventory records could not be locked for restoration.');
        }

        $currentStockByInventoryId = [];
        $productIdByInventoryId = [];
        foreach ($lockedInventories as $invId => $inventory) {
            $invProductId = (string) ($inventory->getAttributes()['product_id'] ?? $inventory->product_id);
            if (! $lockedProducts->has($invProductId)) {
                throw new InvalidSalesDeductionException('Inventory Product association is invalid or changed concurrently.');
            }

            $currentStockByInventoryId[$invId] = $inventory->current_stock;
            $productIdByInventoryId[$invId] = $invProductId;
        }

        $deductionInputs = [];
        foreach ($deductions as $deduction) {
            $deductionId = (string) ($deduction->getAttributes()[$deduction->getKeyName()] ?? $deduction->getKey());
            $deductionOrderId = $deduction->getAttributes()['order_id'] ?? $deduction->order_id;
            $deductionInventoryId = $deduction->getAttributes()['inventory_id'] ?? $deduction->inventory_id;

            $deductionInputs[] = [
                'id' => $deductionId,
                'order_id' => $deductionOrderId !== null ? (string) $deductionOrderId : null,
                'inventory_id' => $deductionInventoryId !== null ? (string) $deductionInventoryId : null,
                'transaction_type' => (string) $deduction->transaction_type,
                'movement_direction' => (string) $deduction->movement_direction,
                'quantity' => (int) $deduction->quantity,
                'already_restored' => isset($alreadyRestoredLookup[$deductionId]),
            ];
        }

        $calculations = $this->calculator->calculateBatch(
            orderId: $orderId,
            deductions: $deductionInputs,
            currentStockByInventoryId: $currentStockByInventoryId,
            reason: $normalizedReason,
        );

        // Fail closed if the Order has OrderItems whose products/quantities are not completely
        // covered by matching Sales Deduction transactions (before mutating any Inventory or inserting rows).
        if ($requiredQtyByProductId !== []) {
            $deductedQtyByProductId = [];
            foreach ($calculations as $calculation) {
                $pidStr = $productIdByInventoryId[$calculation->inventoryId];
                $deductedQtyByProductId[$pidStr] = ($deductedQtyByProductId[$pidStr] ?? 0) + $calculation->quantity;
            }

            if (count($deductedQtyByProductId) !== count($requiredQtyByProductId)) {
                throw new InvalidSalesDeductionException(
                    'Order items do not have complete matching Sales Deduction transactions for inventory restoration.',
                );
            }

            foreach ($requiredQtyByProductId as $pidStr => $requiredQty) {
                if (($deductedQtyByProductId[$pidStr] ?? null) !== $requiredQty) {
                    throw new InvalidSalesDeductionException(
                        'Order items do not have complete matching Sales Deduction transactions for inventory restoration.',
                    );
                }
            }
        }

        // Compute final accumulated stock per Inventory and update in ascending ID order.
        $finalStockByInventoryId = [];
        foreach ($calculations as $calculation) {
            $finalStockByInventoryId[$calculation->inventoryId] = $calculation->resultingStock;
        }

        foreach ($inventoryIds as $invId) {
            /** @var Inventory $inventory */
            $inventory = $lockedInventories->get($invId);
            $inventory->current_stock = $finalStockByInventoryId[$invId];
            $inventory->save();
        }

        // Insert exactly one Cancellation Restoration per Sales Deduction in ascending deduction ID order.
        $restorations = [];
        foreach ($calculations as $calculation) {
            $restorations[] = $this->persistRestorationTransaction($order, $calculation);
        }

        if ($afterRestored !== null) {
            $afterRestored($restorations);
        }

        return $restorations;
    }

    private function persistRestorationTransaction(
        Order $order,
        CancellationRestorationCalculation $calculation,
    ): InventoryTransaction {
        $createdAt = CarbonImmutable::now('UTC');

        for ($attempt = 1; $attempt <= self::MAX_REFERENCE_ATTEMPTS; $attempt++) {
            $referenceNumber = $this->referenceGenerator->generate($createdAt);

            if (preg_match('/\AINV-\d{8}-\d{6}\z/', $referenceNumber) !== 1) {
                throw new RuntimeException(
                    'Generated inventory transaction reference number does not match INV-YYYYMMDD-NNNNNN.',
                );
            }

            try {
                $restoration = new InventoryTransaction;
                $restoration->inventory_id = $calculation->inventoryId;
                $restoration->user_id = null;
                $restoration->order_id = $order->getAttributes()[$order->getKeyName()] ?? $order->getKey();
                $restoration->reference_number = $referenceNumber;
                $restoration->transaction_type = $calculation->transactionType;
                $restoration->movement_direction = $calculation->movementDirection;
                $restoration->quantity = $calculation->quantity;
                $restoration->reason = $calculation->reason;
                $restoration->idempotency_key = null;
                $restoration->reversal_of_transaction_id = null;
                $restoration->restores_transaction_id = $calculation->salesDeductionId;
                $restoration->created_at = Carbon::instance($createdAt);
                $restoration->save();

                return $restoration;
            } catch (QueryException $exception) {
                if ($this->isDuplicateReferenceNumberViolation($exception)) {
                    continue;
                }

                if ($this->isDuplicateRestorationViolation($exception)) {
                    throw new SalesDeductionAlreadyRestoredException(
                        'A Sales Deduction for this order has already been restored.',
                        previous: $exception,
                    );
                }

                throw $exception;
            }
        }

        throw new RuntimeException('Unable to generate a unique inventory transaction reference number.');
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function sortUnsignedDecimalIds(array $ids): array
    {
        $unique = array_values(array_unique($ids));

        usort(
            $unique,
            static fn (string $a, string $b): int => strlen($a) <=> strlen($b) ?: strcmp($a, $b),
        );

        return $unique;
    }

    private function isDuplicateReferenceNumberViolation(QueryException $exception): bool
    {
        return (int) ($exception->errorInfo[1] ?? 0) === 1062
            && str_contains((string) ($exception->errorInfo[2] ?? ''), 'inventory_transactions_reference_number_unique');
    }

    private function isDuplicateRestorationViolation(QueryException $exception): bool
    {
        return (int) ($exception->errorInfo[1] ?? 0) === 1062
            && str_contains((string) ($exception->errorInfo[2] ?? ''), 'inventory_transactions_restores_transaction_id_unique');
    }
}
