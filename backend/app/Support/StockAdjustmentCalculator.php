<?php

namespace App\Support;

use App\Exceptions\InsufficientStockException;
use App\Exceptions\StockCapacityExceededException;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class StockAdjustmentCalculator
{
    public const TRANSACTION_TYPE = 'Stock Adjustment';

    public const DIRECTION_IN = 'IN';

    public const DIRECTION_OUT = 'OUT';

    public const MAX_UNSIGNED_INT = 4294967295;

    public const MAX_REASON_LENGTH = 500;

    public function calculate(
        int $currentStock,
        int $adjustmentQuantity,
        string $reason,
    ): StockAdjustmentCalculation {
        if ($currentStock < 0 || $currentStock > self::MAX_UNSIGNED_INT) {
            throw new InvalidArgumentException('Current stock is out of the supported unsigned integer range.');
        }

        if ($adjustmentQuantity === 0) {
            throw new InvalidArgumentException('Stock adjustment quantity must not be zero.');
        }

        if ($adjustmentQuantity > self::MAX_UNSIGNED_INT || $adjustmentQuantity < -self::MAX_UNSIGNED_INT) {
            throw new InvalidArgumentException('Stock adjustment quantity is out of the supported unsigned integer range.');
        }

        $trimmedReason = Str::trim($reason);
        if ($trimmedReason === '') {
            throw new InvalidArgumentException('Stock adjustment reason is required.');
        }

        if (mb_strlen($trimmedReason, 'UTF-8') > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Stock adjustment reason must not exceed 500 characters.');
        }

        if ($adjustmentQuantity > 0) {
            $movementDirection = self::DIRECTION_IN;
            $transactionQuantity = $adjustmentQuantity;

            if ($transactionQuantity > self::MAX_UNSIGNED_INT - $currentStock) {
                throw new StockCapacityExceededException('Stock adjustment would exceed maximum supported inventory capacity.');
            }

            $resultingStock = $currentStock + $transactionQuantity;
        } else {
            $movementDirection = self::DIRECTION_OUT;
            $transactionQuantity = -$adjustmentQuantity;

            if ($transactionQuantity > $currentStock) {
                throw new InsufficientStockException('Stock adjustment would result in negative inventory.');
            }

            $resultingStock = $currentStock - $transactionQuantity;
        }

        return new StockAdjustmentCalculation(
            transactionType: self::TRANSACTION_TYPE,
            movementDirection: $movementDirection,
            transactionQuantity: $transactionQuantity,
            previousStock: $currentStock,
            resultingStock: $resultingStock,
            reason: $trimmedReason,
        );
    }
}
