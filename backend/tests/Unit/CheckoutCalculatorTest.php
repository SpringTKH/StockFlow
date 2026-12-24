<?php

use App\Exceptions\CartItemIneligibleException;
use App\Exceptions\CheckoutPriceChangedException;
use App\Exceptions\EmptyCartException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\MissingPriceVersionException;
use App\Support\CheckoutCalculator;
use App\Support\CheckoutIntentFingerprint;

test('CheckoutIntentFingerprint is deterministic, sorts items by unsigned product_id, and produces 32-byte SHA-256', function () {
    $fp = new CheckoutIntentFingerprint;

    $json1 = $fp->canonicalJson('123', 'MYR', [
        ['product_id' => '100', 'quantity' => 2, 'expected_price_version' => 3],
        ['product_id' => '9', 'quantity' => 1, 'expected_price_version' => 1],
    ]);

    $json2 = $fp->canonicalJson('123', 'MYR', [
        ['expected_price_version' => 1, 'quantity' => 1, 'product_id' => '9'],
        ['quantity' => 2, 'product_id' => '100', 'expected_price_version' => 3],
    ]);

    expect($json1)->toBe($json2)
        ->and($json1)->toBe('{"currency_code":"MYR","items":[{"expected_price_version":1,"product_id":"9","quantity":1},{"expected_price_version":3,"product_id":"100","quantity":2}],"shipping_address_id":"123"}');

    $digest1 = $fp->compute('123', 'MYR', [
        ['product_id' => '100', 'quantity' => 2, 'expected_price_version' => 3],
        ['product_id' => '9', 'quantity' => 1, 'expected_price_version' => 1],
    ]);
    $digest2 = $fp->compute('123', 'MYR', [
        ['product_id' => '9', 'quantity' => 1, 'expected_price_version' => 1],
        ['product_id' => '100', 'quantity' => 2, 'expected_price_version' => 3],
    ]);
    $digestDifferent = $fp->compute('124', 'MYR', [
        ['product_id' => '9', 'quantity' => 1, 'expected_price_version' => 1],
        ['product_id' => '100', 'quantity' => 2, 'expected_price_version' => 3],
    ]);

    expect(strlen($digest1))->toBe(32)
        ->and(hash_equals($digest1, $digest2))->toBeTrue()
        ->and(hash_equals($digest1, $digestDifferent))->toBeFalse();
});

test('CheckoutCalculator computes exact minor-unit subtotal, shipping fee, total, and stock deductions', function () {
    $calculator = new CheckoutCalculator;

    $result = $calculator->calculate(
        items: [
            [
                'cart_item_id' => '11',
                'product_id' => '20',
                'quantity' => 3,
                'product_name' => 'Widget B',
                'product_sku' => 'SKU-B',
                'product_is_active' => true,
                'category_is_active' => true,
                'price_currency_code' => 'SGD',
                'selling_price' => '19.99',
                'price_version' => 2,
                'inventory_id' => '50',
                'current_stock' => 10,
            ],
            [
                'cart_item_id' => '10',
                'product_id' => '5',
                'quantity' => 2,
                'product_name' => 'Widget A',
                'product_sku' => 'SKU-A',
                'product_is_active' => true,
                'category_is_active' => true,
                'price_currency_code' => 'SGD',
                'selling_price' => '10.05',
                'price_version' => 1,
                'inventory_id' => '49',
                'current_stock' => 2,
            ],
        ],
        submittedPriceVersions: ['5' => 1, '20' => 2],
        orderCurrency: 'SGD',
        shippingFee: '5.00',
    );

    // 2 * 10.05 = 20.10; 3 * 19.99 = 59.97; subtotal = 80.07; shipping = 5.00; total = 85.07
    expect($result->orderCurrency)->toBe('SGD')
        ->and($result->subtotal)->toBe('80.07')
        ->and($result->shippingFeeSnapshot)->toBe('5.00')
        ->and($result->total)->toBe('85.07')
        ->and($result->lines)->toHaveCount(2)
        ->and($result->lines[0]->productId)->toBe('5')
        ->and($result->lines[0]->resultingStock)->toBe(0)
        ->and($result->lines[1]->productId)->toBe('20')
        ->and($result->lines[1]->resultingStock)->toBe(7);
});

test('CheckoutCalculator rejects empty cart, archived/unpriced items, missing versions, price changes, and insufficient stock', function () {
    $calculator = new CheckoutCalculator;

    expect(fn () => $calculator->calculate([], ['1' => 1], 'MYR', '0.00'))
        ->toThrow(EmptyCartException::class);

    $baseItem = [
        'cart_item_id' => '1',
        'product_id' => '10',
        'quantity' => 2,
        'product_name' => 'Test',
        'product_sku' => 'SKU-10',
        'product_is_active' => true,
        'category_is_active' => true,
        'price_currency_code' => 'MYR',
        'selling_price' => '25.00',
        'price_version' => 4,
        'inventory_id' => '100',
        'current_stock' => 5,
    ];

    expect(fn () => $calculator->calculate([array_merge($baseItem, ['product_is_active' => false])], ['10' => 4], 'MYR', '0.00'))
        ->toThrow(CartItemIneligibleException::class);

    expect(fn () => $calculator->calculate([array_merge($baseItem, ['category_is_active' => false])], ['10' => 4], 'MYR', '0.00'))
        ->toThrow(CartItemIneligibleException::class);

    expect(fn () => $calculator->calculate([array_merge($baseItem, ['selling_price' => null, 'price_version' => null])], ['10' => 4], 'MYR', '0.00'))
        ->toThrow(CartItemIneligibleException::class);

    expect(fn () => $calculator->calculate([$baseItem], ['99' => 1], 'MYR', '0.00'))
        ->toThrow(MissingPriceVersionException::class);

    try {
        $calculator->calculate([$baseItem], ['10' => 3], 'MYR', '0.00');
        $this->fail('Expected CheckoutPriceChangedException');
    } catch (CheckoutPriceChangedException $e) {
        expect($e->changedItems)->toBe([[
            'product_id' => '10',
            'currency_code' => 'MYR',
            'current_price_version' => 4,
            'current_selling_price' => '25.00',
            'expected_price_version' => 3,
        ]]);
    }

    expect(fn () => $calculator->calculate([array_merge($baseItem, ['current_stock' => 1])], ['10' => 4], 'MYR', '0.00'))
        ->toThrow(InsufficientStockException::class);

    expect(fn () => $calculator->calculate([array_merge($baseItem, ['inventory_id' => null, 'current_stock' => 0])], ['10' => 4], 'MYR', '0.00'))
        ->toThrow(InsufficientStockException::class);
});
