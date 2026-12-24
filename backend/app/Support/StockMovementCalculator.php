<?php

namespace App\Support;

use App\Exceptions\InsufficientStockException;
use App\Exceptions\StockCapacityExceededException;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class StockMovementCalculator
{
    public const TRANSACTION_TYPE_STOCK_IN = 'Stock In';

    public const TRANSACTION_TYPE_STOCK_OUT = 'Stock Out';

    public const DIRECTION_IN = 'IN';

    public const DIRECTION_OUT = 'OUT';

    public const MAX_UNSIGNED_INT = 4294967295;

    public const MAX_REASON_LENGTH = 500;

    public function calculateStockIn(
        int $currentStock,
        int $quantity,
        string $reason,
    ): StockMovementCalculation {
        $trimmedReason = $this->validateCommonInputs($currentStock, $quantity, $reason);

        if ($quantity > self::MAX_UNSIGNED_INT - $currentStock) {
            throw new StockCapacityExceededException('Stock In would exceed maximum supported inventory capacity.');
        }

        return new StockMovementCalculation(
            transactionType: self::TRANSACTION_TYPE_STOCK_IN,
            movementDirection: self::DIRECTION_IN,
            transactionQuantity: $quantity,
            previousStock: $currentStock,
            resultingStock: $currentStock + $quantity,
            reason: $trimmedReason,
        );
    }

    public function calculateStockOut(
        int $currentStock,
        int $quantity,
        string $reason,
    ): StockMovementCalculation {
        $trimmedReason = $this->validateCommonInputs($currentStock, $quantity, $reason);

        if ($quantity > $currentStock) {
            throw new InsufficientStockException('Stock Out would result in negative inventory.');
        }

        return new StockMovementCalculation(
            transactionType: self::TRANSACTION_TYPE_STOCK_OUT,
            movementDirection: self::DIRECTION_OUT,
            transactionQuantity: $quantity,
            previousStock: $currentStock,
            resultingStock: $currentStock - $quantity,
            reason: $trimmedReason,
        );
    }

    private function validateCommonInputs(int $currentStock, int $quantity, string $reason): string
    {
        if ($currentStock < 0 || $currentStock > self::MAX_UNSIGNED_INT) {
            throw new InvalidArgumentException('Current stock is out of the supported unsigned integer range.');
        }

        if ($quantity <= 0 || $quantity > self::MAX_UNSIGNED_INT) {
            throw new InvalidArgumentException('Stock movement quantity must be a positive unsigned integer.');
        }

        $trimmedReason = Str::trim($reason);
        if ($trimmedReason === '') {
            throw new InvalidArgumentException('Stock movement reason is required.');
        }

        if (mb_strlen($trimmedReason, 'UTF-8') > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Stock movement reason must not exceed 500 characters.');
        }

        return $trimmedReason;
    }
}
