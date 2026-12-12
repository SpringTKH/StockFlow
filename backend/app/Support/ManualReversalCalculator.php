<?php

namespace App\Support;

use App\Exceptions\InsufficientStockException;
use App\Exceptions\ReversalNotAllowedException;
use App\Exceptions\StockCapacityExceededException;
use App\Exceptions\TransactionAlreadyReversedException;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class ManualReversalCalculator
{
    public const DIRECTION_IN = 'IN';

    public const DIRECTION_OUT = 'OUT';

    public const MAX_UNSIGNED_INT = 4294967295;

    public const MAX_REASON_LENGTH = 500;

    /**
     * @var list<string>
     */
    public const ELIGIBLE_TRANSACTION_TYPES = [
        'Stock In',
        'Stock Out',
        'Stock Adjustment',
    ];

    /**
     * @var list<string>
     */
    public const INELIGIBLE_SYSTEM_TRANSACTION_TYPES = [
        'Sales Deduction',
        'Cancellation Restoration',
    ];

    public function calculate(
        string $originalTransactionType,
        string $originalMovementDirection,
        int $originalQuantity,
        string|int|null $reversalOfTransactionId,
        bool $alreadyReversed,
        int $currentStock,
        string $reason,
    ): ManualReversalCalculation {
        if ($reversalOfTransactionId !== null) {
            throw new ReversalNotAllowedException('A reversal transaction cannot itself be reversed.');
        }

        if (in_array($originalTransactionType, self::INELIGIBLE_SYSTEM_TRANSACTION_TYPES, true)) {
            throw new ReversalNotAllowedException(
                "Transactions of type '{$originalTransactionType}' cannot be manually reversed.",
            );
        }

        if (! in_array($originalTransactionType, self::ELIGIBLE_TRANSACTION_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported transaction type '{$originalTransactionType}'.");
        }

        if (! in_array($originalMovementDirection, [self::DIRECTION_IN, self::DIRECTION_OUT], true)) {
            throw new InvalidArgumentException("Invalid movement direction '{$originalMovementDirection}'.");
        }

        $this->assertValidTypeDirectionCombination($originalTransactionType, $originalMovementDirection);

        if ($originalQuantity <= 0 || $originalQuantity > self::MAX_UNSIGNED_INT) {
            throw new InvalidArgumentException('Original transaction quantity is out of the supported positive unsigned integer range.');
        }

        if ($currentStock < 0 || $currentStock > self::MAX_UNSIGNED_INT) {
            throw new InvalidArgumentException('Current stock is out of the supported unsigned integer range.');
        }

        $trimmedReason = Str::trim($reason);
        if ($trimmedReason === '') {
            throw new InvalidArgumentException('Reversal correction reason is required.');
        }

        if (mb_strlen($trimmedReason, 'UTF-8') > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Reversal correction reason must not exceed 500 characters.');
        }

        if ($alreadyReversed) {
            throw new TransactionAlreadyReversedException('This inventory transaction has already been reversed.');
        }

        if ($originalMovementDirection === self::DIRECTION_IN) {
            $reversalDirection = self::DIRECTION_OUT;

            if ($originalQuantity > $currentStock) {
                throw new InsufficientStockException('Reversal would result in negative inventory.');
            }

            $resultingStock = $currentStock - $originalQuantity;
        } else {
            $reversalDirection = self::DIRECTION_IN;

            if ($originalQuantity > self::MAX_UNSIGNED_INT - $currentStock) {
                throw new StockCapacityExceededException('Reversal would exceed maximum supported inventory capacity.');
            }

            $resultingStock = $currentStock + $originalQuantity;
        }

        return new ManualReversalCalculation(
            transactionType: $originalTransactionType,
            movementDirection: $reversalDirection,
            quantity: $originalQuantity,
            previousStock: $currentStock,
            resultingStock: $resultingStock,
            reason: $trimmedReason,
        );
    }

    private function assertValidTypeDirectionCombination(
        string $transactionType,
        string $movementDirection,
    ): void {
        if ($transactionType === 'Stock In' && $movementDirection !== self::DIRECTION_IN) {
            throw new InvalidArgumentException('Stock In transactions must have movement direction IN.');
        }

        if ($transactionType === 'Stock Out' && $movementDirection !== self::DIRECTION_OUT) {
            throw new InvalidArgumentException('Stock Out transactions must have movement direction OUT.');
        }
    }
}
