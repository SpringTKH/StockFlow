<?php

use App\Exceptions\InvalidSalesDeductionException;
use App\Exceptions\SalesDeductionAlreadyRestoredException;
use App\Exceptions\StockCapacityExceededException;
use App\Support\CancellationRestorationCalculation;
use App\Support\CancellationRestorationCalculator;

test('calculator computes single and cumulative multi-deduction restorations for the same and different inventories', function () {
    $calculator = new CancellationRestorationCalculator;

    $results = $calculator->calculateBatch(
        orderId: '500',
        deductions: [
            [
                'id' => '101',
                'order_id' => '500',
                'inventory_id' => '10',
                'transaction_type' => 'Sales Deduction',
                'movement_direction' => 'OUT',
                'quantity' => 5,
                'already_restored' => false,
            ],
            [
                'id' => '102',
                'order_id' => '500',
                'inventory_id' => '20',
                'transaction_type' => 'Sales Deduction',
                'movement_direction' => 'OUT',
                'quantity' => 8,
                'already_restored' => false,
            ],
            [
                'id' => '103',
                'order_id' => '500',
                'inventory_id' => '10',
                'transaction_type' => 'Sales Deduction',
                'movement_direction' => 'OUT',
                'quantity' => 7,
                'already_restored' => false,
            ],
        ],
        currentStockByInventoryId: [
            '10' => 20,
            '20' => 0,
        ],
        reason: '  Customer cancelled order  ',
    );

    expect($results)->toHaveCount(3)
        ->and($results[0])->toBeInstanceOf(CancellationRestorationCalculation::class)
        ->and($results[0]->salesDeductionId)->toBe('101')
        ->and($results[0]->inventoryId)->toBe('10')
        ->and($results[0]->quantity)->toBe(5)
        ->and($results[0]->previousStock)->toBe(20)
        ->and($results[0]->resultingStock)->toBe(25)
        ->and($results[0]->transactionType)->toBe('Cancellation Restoration')
        ->and($results[0]->movementDirection)->toBe('IN')
        ->and($results[0]->reason)->toBe('Customer cancelled order')
        ->and($results[1]->salesDeductionId)->toBe('102')
        ->and($results[1]->previousStock)->toBe(0)
        ->and($results[1]->resultingStock)->toBe(8)
        ->and($results[2]->salesDeductionId)->toBe('103')
        ->and($results[2]->previousStock)->toBe(25)
        ->and($results[2]->resultingStock)->toBe(32);

    expect((new ReflectionClass($results[0]))->isReadOnly())->toBeTrue();
});

test('calculator permits exact maximum INT UNSIGNED capacity and rejects single or cumulative overflow', function () {
    $calculator = new CancellationRestorationCalculator;
    $max = CancellationRestorationCalculator::MAX_UNSIGNED_INT;

    $exact = $calculator->calculateBatch(
        orderId: '501',
        deductions: [
            [
                'id' => '201',
                'order_id' => '501',
                'inventory_id' => '10',
                'transaction_type' => 'Sales Deduction',
                'movement_direction' => 'OUT',
                'quantity' => 5,
                'already_restored' => false,
            ],
        ],
        currentStockByInventoryId: ['10' => $max - 5],
        reason: 'Exact max boundary',
    );

    expect($exact[0]->resultingStock)->toBe($max);

    // Single overflow
    expect(fn () => $calculator->calculateBatch(
        orderId: '501',
        deductions: [
            [
                'id' => '202',
                'order_id' => '501',
                'inventory_id' => '10',
                'transaction_type' => 'Sales Deduction',
                'movement_direction' => 'OUT',
                'quantity' => 6,
                'already_restored' => false,
            ],
        ],
        currentStockByInventoryId: ['10' => $max - 5],
        reason: 'Overflow boundary',
    ))->toThrow(StockCapacityExceededException::class);

    // Cumulative overflow on second deduction for same inventory
    expect(fn () => $calculator->calculateBatch(
        orderId: '501',
        deductions: [
            [
                'id' => '203',
                'order_id' => '501',
                'inventory_id' => '10',
                'transaction_type' => 'Sales Deduction',
                'movement_direction' => 'OUT',
                'quantity' => 3,
                'already_restored' => false,
            ],
            [
                'id' => '204',
                'order_id' => '501',
                'inventory_id' => '10',
                'transaction_type' => 'Sales Deduction',
                'movement_direction' => 'OUT',
                'quantity' => 3,
                'already_restored' => false,
            ],
        ],
        currentStockByInventoryId: ['10' => $max - 5],
        reason: 'Cumulative overflow',
    ))->toThrow(StockCapacityExceededException::class);
});

test('calculator fails closed on invalid deduction type, direction, quantity, order mismatch, missing inventory, and already-restored anomaly', function (
    array $deductionOverride,
    string $expectedException,
) {
    $calculator = new CancellationRestorationCalculator;

    $baseDeduction = [
        'id' => '301',
        'order_id' => '500',
        'inventory_id' => '10',
        'transaction_type' => 'Sales Deduction',
        'movement_direction' => 'OUT',
        'quantity' => 4,
        'already_restored' => false,
    ];

    expect(fn () => $calculator->calculateBatch(
        orderId: '500',
        deductions: [array_merge($baseDeduction, $deductionOverride)],
        currentStockByInventoryId: ['10' => 25],
        reason: 'Valid reason',
    ))->toThrow($expectedException);
})->with([
    'wrong order_id' => [['order_id' => '999'], InvalidSalesDeductionException::class],
    'null order_id' => [['order_id' => null], InvalidSalesDeductionException::class],
    'wrong transaction_type Stock Out' => [['transaction_type' => 'Stock Out'], InvalidSalesDeductionException::class],
    'wrong transaction_type Cancellation Restoration' => [['transaction_type' => 'Cancellation Restoration'], InvalidSalesDeductionException::class],
    'wrong movement_direction IN' => [['movement_direction' => 'IN'], InvalidSalesDeductionException::class],
    'zero quantity' => [['quantity' => 0], InvalidSalesDeductionException::class],
    'negative quantity' => [['quantity' => -3], InvalidSalesDeductionException::class],
    'missing inventory reference' => [['inventory_id' => '999'], InvalidSalesDeductionException::class],
    'null inventory reference' => [['inventory_id' => null], InvalidSalesDeductionException::class],
    'already restored anomaly' => [['already_restored' => true], SalesDeductionAlreadyRestoredException::class],
]);

test('calculator handles empty batch and rejects invalid stock range or invalid reason', function () {
    $calculator = new CancellationRestorationCalculator;

    expect($calculator->calculateBatch('500', [], [], 'No deductions'))->toBe([]);

    expect(fn () => $calculator->calculateBatch('500', [], ['10' => -1], 'Negative stock'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $calculator->calculateBatch('500', [], ['10' => CancellationRestorationCalculator::MAX_UNSIGNED_INT + 1], 'Too large stock'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $calculator->calculateBatch('500', [], [], '   '))->toThrow(InvalidArgumentException::class);
    expect(fn () => $calculator->calculateBatch('500', [], [], str_repeat('a', 501)))->toThrow(InvalidArgumentException::class);
});
