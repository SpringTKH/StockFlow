<?php

namespace App\Support;

use App\Exceptions\InvalidSalesDeductionException;
use App\Exceptions\SalesDeductionAlreadyRestoredException;
use App\Exceptions\StockCapacityExceededException;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class CancellationRestorationCalculator
{
    public const MAX_UNSIGNED_INT = 4294967295;

    public const MAX_REASON_LENGTH = 500;

    public const TRANSACTION_TYPE_SALES_DEDUCTION = 'Sales Deduction';

    public const TRANSACTION_TYPE_CANCELLATION_RESTORATION = 'Cancellation Restoration';

    public const DIRECTION_IN = 'IN';

    public const DIRECTION_OUT = 'OUT';

    /**
     * Validate a batch of source Sales Deductions for a single Order and compute
     * cumulative per-Inventory Cancellation Restoration movements without DB access.
     *
     * @param  list<array{
     *     id: string,
     *     order_id: string|null,
     *     inventory_id: string|null,
     *     transaction_type: string,
     *     movement_direction: string,
     *     quantity: int,
     *     already_restored: bool
     * }>  $deductions
     * @param  array<string, int>  $currentStockByInventoryId
     * @return list<CancellationRestorationCalculation>
     */
    public function calculateBatch(
        string $orderId,
        array $deductions,
        array $currentStockByInventoryId,
        string $reason,
    ): array {
        $normalizedReason = Str::trim($reason);

        if ($normalizedReason === '' || mb_strlen($normalizedReason, 'UTF-8') > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Cancellation restoration reason must be non-empty and at most 500 characters.');
        }

        $runningStock = [];
        foreach ($currentStockByInventoryId as $inventoryId => $stock) {
            if ($stock < 0 || $stock > self::MAX_UNSIGNED_INT) {
                throw new InvalidArgumentException('Current inventory stock must be within the unsigned integer range.');
            }

            $runningStock[(string) $inventoryId] = $stock;
        }

        if ($deductions === []) {
            return [];
        }

        $calculations = [];

        foreach ($deductions as $deduction) {
            $deductionId = $deduction['id'];
            $deductionOrderId = $deduction['order_id'];
            $inventoryId = $deduction['inventory_id'];
            $transactionType = $deduction['transaction_type'];
            $movementDirection = $deduction['movement_direction'];
            $quantity = $deduction['quantity'];
            $alreadyRestored = $deduction['already_restored'];

            if ($deductionOrderId === null || $deductionOrderId !== $orderId) {
                throw new InvalidSalesDeductionException('Sales Deduction does not belong to the target order.');
            }

            if ($transactionType !== self::TRANSACTION_TYPE_SALES_DEDUCTION) {
                throw new InvalidSalesDeductionException('Only Sales Deduction transactions may be restored on cancellation.');
            }

            if ($movementDirection !== self::DIRECTION_OUT) {
                throw new InvalidSalesDeductionException('Sales Deduction transaction must have movement direction OUT.');
            }

            if ($quantity <= 0 || $quantity > self::MAX_UNSIGNED_INT) {
                throw new InvalidSalesDeductionException('Sales Deduction quantity must be a positive unsigned integer.');
            }

            if ($alreadyRestored) {
                throw new SalesDeductionAlreadyRestoredException(
                    'A Sales Deduction for this order has already been restored.',
                );
            }

            if ($inventoryId === null || ! array_key_exists($inventoryId, $runningStock)) {
                throw new InvalidSalesDeductionException('The inventory record referenced by the Sales Deduction is missing.');
            }

            $previousStock = $runningStock[$inventoryId];

            if ($quantity > (self::MAX_UNSIGNED_INT - $previousStock)) {
                throw new StockCapacityExceededException(
                    'Restoring inventory would exceed the maximum supported stock capacity.',
                );
            }

            $resultingStock = $previousStock + $quantity;
            $runningStock[$inventoryId] = $resultingStock;

            $calculations[] = new CancellationRestorationCalculation(
                salesDeductionId: $deductionId,
                inventoryId: $inventoryId,
                quantity: $quantity,
                previousStock: $previousStock,
                resultingStock: $resultingStock,
                transactionType: self::TRANSACTION_TYPE_CANCELLATION_RESTORATION,
                movementDirection: self::DIRECTION_IN,
                reason: $normalizedReason,
            );
        }

        return $calculations;
    }
}
