<?php

use App\Exceptions\InvalidOrderStatusTransitionException;
use App\Exceptions\OrderPaymentNotPaidException;
use App\Support\OrderStatusTransitionCalculation;
use App\Support\OrderStatusTransitionCalculator;

test('Pending to Processing is permitted when payment status is Paid and returns an immutable calculation DTO', function () {
    $calculator = new OrderStatusTransitionCalculator;
    $calculation = $calculator->calculate('Pending', 'Processing', 'Paid');

    expect($calculation)->toBeInstanceOf(OrderStatusTransitionCalculation::class)
        ->and($calculation->previousStatus)->toBe('Pending')
        ->and($calculation->targetStatus)->toBe('Processing')
        ->and($calculation->paymentStatus)->toBe('Paid');

    $reflection = new ReflectionClass($calculation);
    expect($reflection->isReadOnly())->toBeTrue();
});

test('Pending to Processing is rejected with OrderPaymentNotPaidException when payment status is not Paid', function (string $paymentStatus) {
    $calculator = new OrderStatusTransitionCalculator;

    expect(fn () => $calculator->calculate('Pending', 'Processing', $paymentStatus))
        ->toThrow(OrderPaymentNotPaidException::class);
})->with([
    'Unpaid' => ['Unpaid'],
    'Pending' => ['Pending'],
    'Failed' => ['Failed'],
    'Unknown payment status' => ['Refunded'],
]);

test('Processing to Completed is permitted', function (string $paymentStatus) {
    $calculator = new OrderStatusTransitionCalculator;
    $calculation = $calculator->calculate('Processing', 'Completed', $paymentStatus);

    expect($calculation)->toBeInstanceOf(OrderStatusTransitionCalculation::class)
        ->and($calculation->previousStatus)->toBe('Processing')
        ->and($calculation->targetStatus)->toBe('Completed')
        ->and($calculation->paymentStatus)->toBe($paymentStatus);
})->with([
    'Paid' => ['Paid'],
]);

test('skipped, backward, repeated, terminal, unknown-current, and unknown-target transitions are rejected with InvalidOrderStatusTransitionException', function (
    string $currentStatus,
    string $targetStatus,
    string $paymentStatus,
) {
    $calculator = new OrderStatusTransitionCalculator;

    expect(fn () => $calculator->calculate($currentStatus, $targetStatus, $paymentStatus))
        ->toThrow(InvalidOrderStatusTransitionException::class);
})->with([
    'Pending -> Completed (Paid still cannot skip Processing)' => ['Pending', 'Completed', 'Paid'],
    'Pending -> Completed (Unpaid cannot skip Processing)' => ['Pending', 'Completed', 'Unpaid'],
    'Pending -> Pending' => ['Pending', 'Pending', 'Paid'],
    'Pending -> Cancelled' => ['Pending', 'Cancelled', 'Paid'],
    'Processing -> Pending' => ['Processing', 'Pending', 'Paid'],
    'Processing -> Processing (self-transition)' => ['Processing', 'Processing', 'Paid'],
    'Processing -> Cancelled' => ['Processing', 'Cancelled', 'Paid'],
    'Completed -> Pending' => ['Completed', 'Pending', 'Paid'],
    'Completed -> Processing' => ['Completed', 'Processing', 'Paid'],
    'Completed -> Completed (self-transition)' => ['Completed', 'Completed', 'Paid'],
    'Completed -> Cancelled' => ['Completed', 'Cancelled', 'Paid'],
    'Cancelled -> Pending' => ['Cancelled', 'Pending', 'Unpaid'],
    'Cancelled -> Processing' => ['Cancelled', 'Processing', 'Paid'],
    'Cancelled -> Completed' => ['Cancelled', 'Completed', 'Paid'],
    'Cancelled -> Cancelled' => ['Cancelled', 'Cancelled', 'Unpaid'],
    'Unknown current status' => ['Shipped', 'Completed', 'Paid'],
    'Empty current status' => ['', 'Processing', 'Paid'],
    'Unknown target status' => ['Pending', 'Shipped', 'Paid'],
    'Lowercase target status' => ['Pending', 'processing', 'Paid'],
]);
