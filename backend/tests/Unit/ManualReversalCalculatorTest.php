<?php

use App\Exceptions\InsufficientStockException;
use App\Exceptions\ReversalNotAllowedException;
use App\Exceptions\StockCapacityExceededException;
use App\Exceptions\TransactionAlreadyReversedException;
use App\Support\ManualReversalCalculation;
use App\Support\ManualReversalCalculator;

test('eligible manual transactions reverse with retained type, opposite direction, positive quantity, accurate stock, and normalized reason', function (
    string $originalType,
    string $originalDirection,
    int $originalQuantity,
    int $currentStock,
    string $rawReason,
    string $expectedDirection,
    int $expectedStock,
    string $expectedReason,
) {
    $calculator = new ManualReversalCalculator;

    $result = $calculator->calculate(
        originalTransactionType: $originalType,
        originalMovementDirection: $originalDirection,
        originalQuantity: $originalQuantity,
        reversalOfTransactionId: null,
        alreadyReversed: false,
        currentStock: $currentStock,
        reason: $rawReason,
    );

    expect($result)->toBeInstanceOf(ManualReversalCalculation::class)
        ->and($result->transactionType)->toBe($originalType)
        ->and($result->movementDirection)->toBe($expectedDirection)
        ->and($result->quantity)->toBe($originalQuantity)
        ->and($result->previousStock)->toBe($currentStock)
        ->and($result->resultingStock)->toBe($expectedStock)
        ->and($result->reason)->toBe($expectedReason);
})->with([
    'Stock In reversal' => ['Stock In', 'IN', 20, 50, '  Incorrect receipt quantity  ', 'OUT', 30, 'Incorrect receipt quantity'],
    'Stock Out reversal' => ['Stock Out', 'OUT', 15, 40, 'Cancelled warehouse dispatch', 'IN', 55, 'Cancelled warehouse dispatch'],
    'Stock Adjustment IN reversal' => ['Stock Adjustment', 'IN', 10, 30, 'Duplicate positive count', 'OUT', 20, 'Duplicate positive count'],
    'Stock Adjustment OUT reversal' => ['Stock Adjustment', 'OUT', 8, 12, 'Wrong item written off', 'IN', 20, 'Wrong item written off'],
]);

test('exact depletion to zero and exact INT UNSIGNED capacity fill are accepted', function () {
    $calculator = new ManualReversalCalculator;
    $max = ManualReversalCalculator::MAX_UNSIGNED_INT;

    $depleted = $calculator->calculate('Stock In', 'IN', 50, null, false, 50, 'Exact zero depletion');
    expect($depleted->movementDirection)->toBe('OUT')
        ->and($depleted->quantity)->toBe(50)
        ->and($depleted->previousStock)->toBe(50)
        ->and($depleted->resultingStock)->toBe(0);

    $maxDepleted = $calculator->calculate('Stock Adjustment', 'IN', $max, null, false, $max, 'Max depletion to zero');
    expect($maxDepleted->movementDirection)->toBe('OUT')
        ->and($maxDepleted->quantity)->toBe($max)
        ->and($maxDepleted->resultingStock)->toBe(0);

    $maxFilled = $calculator->calculate('Stock Out', 'OUT', $max, null, false, 0, 'Fill to INT UNSIGNED max');
    expect($maxFilled->movementDirection)->toBe('IN')
        ->and($maxFilled->quantity)->toBe($max)
        ->and($maxFilled->resultingStock)->toBe($max);
});

test('system-generated transactions are rejected with ReversalNotAllowedException', function (string $systemType, string $direction) {
    $calculator = new ManualReversalCalculator;

    expect(fn () => $calculator->calculate($systemType, $direction, 10, null, false, 50, 'Attempt manual reversal'))
        ->toThrow(ReversalNotAllowedException::class);
})->with([
    'Sales Deduction' => ['Sales Deduction', 'OUT'],
    'Cancellation Restoration' => ['Cancellation Restoration', 'IN'],
]);

test('a transaction that is itself a reversal cannot be reversed', function (string|int $reversalParentId, bool $alreadyReversed) {
    $calculator = new ManualReversalCalculator;

    expect(fn () => $calculator->calculate('Stock In', 'OUT', 10, $reversalParentId, $alreadyReversed, 50, 'Reverse a reversal'))
        ->toThrow(ReversalNotAllowedException::class, 'A reversal transaction cannot itself be reversed.');
})->with([
    'string transaction ID' => ['42', false],
    'max unsigned BIGINT string ID' => ['18446744073709551615', false],
    'integer ID even if alreadyReversed flag is true' => [10, true],
]);

test('an eligible original transaction that has already been reversed is rejected with TransactionAlreadyReversedException', function (int $currentStock) {
    $calculator = new ManualReversalCalculator;

    expect(fn () => $calculator->calculate('Stock In', 'IN', 20, null, true, $currentStock, 'Second reversal attempt'))
        ->toThrow(TransactionAlreadyReversedException::class, 'This inventory transaction has already been reversed.');
})->with([
    'sufficient stock' => [50],
    'insufficient stock still reports already reversed first' => [5],
]);

test('invalid transaction types, invalid directions, and inconsistent type-direction pairs are rejected without silent repair', function (string $type, string $direction) {
    $calculator = new ManualReversalCalculator;

    expect(fn () => $calculator->calculate($type, $direction, 10, null, false, 50, 'Malformed historical row'))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'unknown transaction type' => ['Transfer', 'IN'],
    'empty transaction type' => ['', 'IN'],
    'lowercase transaction type' => ['stock in', 'IN'],
    'non-existent Reversal type' => ['Reversal', 'OUT'],
    'Stock In with OUT direction' => ['Stock In', 'OUT'],
    'Stock Out with IN direction' => ['Stock Out', 'IN'],
    'lowercase direction in' => ['Stock In', 'in'],
    'lowercase direction out' => ['Stock Out', 'out'],
    'unknown direction BOTH' => ['Stock Adjustment', 'BOTH'],
    'empty direction' => ['Stock Adjustment', ''],
]);

test('reversal that would result in negative stock is rejected with InsufficientStockException', function (int $currentStock, int $originalQuantity) {
    $calculator = new ManualReversalCalculator;

    expect(fn () => $calculator->calculate('Stock In', 'IN', $originalQuantity, null, false, $currentStock, 'Exceeds current stock'))
        ->toThrow(InsufficientStockException::class, 'Reversal would result in negative inventory.');
})->with([
    '50 minus 60' => [50, 60],
    '0 minus 1' => [0, 1],
    '10 minus 11' => [10, 11],
]);

test('reversal IN that would exceed INT UNSIGNED maximum is rejected with StockCapacityExceededException', function (int $currentStock, int $originalQuantity) {
    $calculator = new ManualReversalCalculator;

    expect(fn () => $calculator->calculate('Stock Out', 'OUT', $originalQuantity, null, false, $currentStock, 'Exceeds INT UNSIGNED capacity'))
        ->toThrow(StockCapacityExceededException::class, 'Reversal would exceed maximum supported inventory capacity.');
})->with([
    'max plus 1' => [ManualReversalCalculator::MAX_UNSIGNED_INT, 1],
    'max minus 5 plus 10' => [ManualReversalCalculator::MAX_UNSIGNED_INT - 5, 10],
]);

test('invalid current stock and invalid original quantity values are rejected', function (int $currentStock, int $originalQuantity) {
    $calculator = new ManualReversalCalculator;

    expect(fn () => $calculator->calculate('Stock Adjustment', 'IN', $originalQuantity, null, false, $currentStock, 'Boundary check'))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'zero original quantity' => [50, 0],
    'negative original quantity' => [50, -5],
    'PHP_INT_MIN original quantity' => [50, PHP_INT_MIN],
    'original quantity above INT UNSIGNED max' => [50, ManualReversalCalculator::MAX_UNSIGNED_INT + 1],
    'PHP_INT_MAX original quantity' => [50, PHP_INT_MAX],
    'negative current stock' => [-1, 5],
    'current stock above INT UNSIGNED max' => [ManualReversalCalculator::MAX_UNSIGNED_INT + 1, 5],
    'PHP_INT_MIN current stock' => [PHP_INT_MIN, 5],
    'PHP_INT_MAX current stock' => [PHP_INT_MAX, 5],
]);

test('correction reason validation accepts 500 characters and rejects empty, whitespace-only, or oversized reasons', function () {
    $calculator = new ManualReversalCalculator;
    $maxReason = str_repeat('c', 500);

    $valid = $calculator->calculate('Stock In', 'IN', 5, null, false, 10, $maxReason);
    expect($valid->reason)->toBe($maxReason);

    foreach (['', '   ', "\t\n", "\u{00A0}\u{00A0}", str_repeat('c', 501)] as $invalidReason) {
        expect(fn () => $calculator->calculate('Stock In', 'IN', 5, null, false, 10, $invalidReason))
            ->toThrow(InvalidArgumentException::class);
    }
});

test('calculator is pure and leaves source transaction state untouched on both success and rejection', function () {
    $calculator = new ManualReversalCalculator;
    $sourceSnapshot = (object) [
        'transaction_type' => 'Stock In',
        'movement_direction' => 'IN',
        'quantity' => 25,
        'reversal_of_transaction_id' => null,
        'reason' => 'Original stock receipt',
    ];
    $before = clone $sourceSnapshot;

    $result = $calculator->calculate(
        $sourceSnapshot->transaction_type,
        $sourceSnapshot->movement_direction,
        $sourceSnapshot->quantity,
        $sourceSnapshot->reversal_of_transaction_id,
        false,
        40,
        'Correction reason',
    );

    expect($result->resultingStock)->toBe(15)
        ->and($sourceSnapshot)->toEqual($before);

    $thrown = false;
    $rejectedResult = null;

    try {
        $rejectedResult = $calculator->calculate(
            $sourceSnapshot->transaction_type,
            $sourceSnapshot->movement_direction,
            $sourceSnapshot->quantity,
            $sourceSnapshot->reversal_of_transaction_id,
            false,
            10,
            'Insufficient stock rejection',
        );
    } catch (InsufficientStockException) {
        $thrown = true;
    }

    expect($thrown)->toBeTrue()
        ->and($rejectedResult)->toBeNull()
        ->and($sourceSnapshot)->toEqual($before);
});
