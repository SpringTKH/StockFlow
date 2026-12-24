<?php

use App\Exceptions\InsufficientStockException;
use App\Exceptions\StockCapacityExceededException;
use App\Support\StockMovementCalculator;

test('stock movement calculator computes Stock In and trims reason', function () {
    $calculator = new StockMovementCalculator;

    $result = $calculator->calculateStockIn(25, 15, '  Supplier delivery #104  ');

    expect($result->transactionType)->toBe('Stock In')
        ->and($result->movementDirection)->toBe('IN')
        ->and($result->transactionQuantity)->toBe(15)
        ->and($result->previousStock)->toBe(25)
        ->and($result->resultingStock)->toBe(40)
        ->and($result->reason)->toBe('Supplier delivery #104');
});

test('stock movement calculator computes Stock Out and trims reason', function () {
    $calculator = new StockMovementCalculator;

    $result = $calculator->calculateStockOut(25, 25, '  Warehouse dispatch  ');

    expect($result->transactionType)->toBe('Stock Out')
        ->and($result->movementDirection)->toBe('OUT')
        ->and($result->transactionQuantity)->toBe(25)
        ->and($result->previousStock)->toBe(25)
        ->and($result->resultingStock)->toBe(0)
        ->and($result->reason)->toBe('Warehouse dispatch');
});

test('stock movement calculator rejects Stock In exceeding INT UNSIGNED max capacity', function () {
    $calculator = new StockMovementCalculator;

    expect(fn () => $calculator->calculateStockIn(StockMovementCalculator::MAX_UNSIGNED_INT, 1, 'Overflow'))
        ->toThrow(StockCapacityExceededException::class);
});

test('stock movement calculator rejects Stock Out causing negative inventory', function () {
    $calculator = new StockMovementCalculator;

    expect(fn () => $calculator->calculateStockOut(5, 6, 'Exceeds stock'))
        ->toThrow(InsufficientStockException::class);
});

test('stock movement calculator rejects non-positive quantity or blank reason', function () {
    $calculator = new StockMovementCalculator;

    expect(fn () => $calculator->calculateStockIn(10, 0, 'Zero qty'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $calculator->calculateStockIn(10, -5, 'Negative qty'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $calculator->calculateStockOut(10, 0, 'Zero qty'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $calculator->calculateStockOut(10, 1, "   \t\n "))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $calculator->calculateStockIn(10, 1, str_repeat('a', 501)))
        ->toThrow(InvalidArgumentException::class);
});
