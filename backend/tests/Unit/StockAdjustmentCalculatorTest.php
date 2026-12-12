<?php

use App\Exceptions\InsufficientStockException;
use App\Exceptions\StockCapacityExceededException;
use App\Support\StockAdjustmentCalculation;
use App\Support\StockAdjustmentCalculator;

test('positive adjustment produces IN movement, positive magnitude, increased stock, and preserves reason', function () {
    $calculator = new StockAdjustmentCalculator;

    $result = $calculator->calculate(50, 10, 'Cycle count found extra units');

    expect($result)->toBeInstanceOf(StockAdjustmentCalculation::class)
        ->and($result->transactionType)->toBe('Stock Adjustment')
        ->and($result->movementDirection)->toBe('IN')
        ->and($result->transactionQuantity)->toBe(10)
        ->and($result->previousStock)->toBe(50)
        ->and($result->resultingStock)->toBe(60)
        ->and($result->reason)->toBe('Cycle count found extra units');

    $fromZero = $calculator->calculate(0, 1, '  Initial physical recount  ');

    expect($fromZero->movementDirection)->toBe('IN')
        ->and($fromZero->transactionQuantity)->toBe(1)
        ->and($fromZero->previousStock)->toBe(0)
        ->and($fromZero->resultingStock)->toBe(1)
        ->and($fromZero->reason)->toBe('Initial physical recount');
});

test('negative adjustment produces OUT movement, positive transaction magnitude, decreased stock, and preserves reason', function () {
    $calculator = new StockAdjustmentCalculator;

    $result = $calculator->calculate(50, -20, 'Damaged goods write-off');

    expect($result)->toBeInstanceOf(StockAdjustmentCalculation::class)
        ->and($result->transactionType)->toBe('Stock Adjustment')
        ->and($result->movementDirection)->toBe('OUT')
        ->and($result->transactionQuantity)->toBe(20)
        ->and($result->previousStock)->toBe(50)
        ->and($result->resultingStock)->toBe(30)
        ->and($result->reason)->toBe('Damaged goods write-off');
});

test('negative adjustment equal to current stock is accepted and results in zero stock', function (int $currentStock, int $adjustment) {
    $calculator = new StockAdjustmentCalculator;

    $result = $calculator->calculate($currentStock, $adjustment, 'Full write-off to zero');

    expect($result->transactionType)->toBe('Stock Adjustment')
        ->and($result->movementDirection)->toBe('OUT')
        ->and($result->transactionQuantity)->toBe($currentStock)
        ->and($result->previousStock)->toBe($currentStock)
        ->and($result->resultingStock)->toBe(0)
        ->and($result->reason)->toBe('Full write-off to zero');
})->with([
    'standard exact depletion' => [50, -50],
    'single unit depletion' => [1, -1],
    'maximum INT UNSIGNED depletion' => [StockAdjustmentCalculator::MAX_UNSIGNED_INT, -StockAdjustmentCalculator::MAX_UNSIGNED_INT],
]);

test('adjustment that would result in negative stock is rejected without clamping to zero', function (int $currentStock, int $adjustment) {
    $calculator = new StockAdjustmentCalculator;

    expect(fn () => $calculator->calculate($currentStock, $adjustment, 'Excessive write-off'))
        ->toThrow(InsufficientStockException::class, 'Stock adjustment would result in negative inventory.');
})->with([
    '50 minus 60' => [50, -60],
    '0 minus 1' => [0, -1],
    '10 minus 11' => [10, -11],
]);

test('zero adjustment is rejected', function () {
    $calculator = new StockAdjustmentCalculator;

    expect(fn () => $calculator->calculate(50, 0, 'No-op adjustment'))
        ->toThrow(InvalidArgumentException::class, 'Stock adjustment quantity must not be zero.');
});

test('positive INT UNSIGNED boundary is accepted and capacity overflow is rejected cleanly', function () {
    $calculator = new StockAdjustmentCalculator;
    $max = StockAdjustmentCalculator::MAX_UNSIGNED_INT;

    $atMax = $calculator->calculate(0, $max, 'Fill to INT UNSIGNED max');
    expect($atMax->movementDirection)->toBe('IN')
        ->and($atMax->transactionQuantity)->toBe($max)
        ->and($atMax->resultingStock)->toBe($max);

    expect(fn () => $calculator->calculate($max, 1, 'Overflow by one'))
        ->toThrow(StockCapacityExceededException::class, 'Stock adjustment would exceed maximum supported inventory capacity.');

    expect(fn () => $calculator->calculate($max - 5, 10, 'Overflow by five'))
        ->toThrow(StockCapacityExceededException::class, 'Stock adjustment would exceed maximum supported inventory capacity.');
});

test('out-of-range adjustment quantities and extreme PHP integers are rejected safely without overflow or sign bugs', function (int $invalidQuantity) {
    $calculator = new StockAdjustmentCalculator;

    expect(fn () => $calculator->calculate(50, $invalidQuantity, 'Out of range quantity'))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'above INT UNSIGNED max' => [StockAdjustmentCalculator::MAX_UNSIGNED_INT + 1],
    'below negative INT UNSIGNED max' => [-(StockAdjustmentCalculator::MAX_UNSIGNED_INT + 1)],
    'PHP_INT_MAX' => [PHP_INT_MAX],
    'PHP_INT_MIN' => [PHP_INT_MIN],
]);

test('out-of-range current stock is rejected', function (int $invalidCurrentStock) {
    $calculator = new StockAdjustmentCalculator;

    expect(fn () => $calculator->calculate($invalidCurrentStock, 5, 'Invalid current stock'))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'negative current stock' => [-1],
    'above INT UNSIGNED max' => [StockAdjustmentCalculator::MAX_UNSIGNED_INT + 1],
]);

test('reason length boundary is preserved and empty or oversized reasons are rejected', function () {
    $calculator = new StockAdjustmentCalculator;
    $maxReason = str_repeat('a', 500);

    $result = $calculator->calculate(10, 5, $maxReason);
    expect($result->reason)->toBe($maxReason);

    foreach (['', '   ', "\t\n", "\u{00A0}\u{00A0}", str_repeat('a', 501)] as $invalidReason) {
        expect(fn () => $calculator->calculate(10, 5, $invalidReason))
            ->toThrow(InvalidArgumentException::class);
    }
});
