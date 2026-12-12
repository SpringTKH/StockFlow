<?php

use App\Exceptions\InvalidOrderStatusTransitionException;
use App\Exceptions\OrderPaymentNotPaidException;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderStatusTransitionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    DB::beginTransaction();

    DB::table('currencies')->insertOrIgnore([
        ['currency_code' => 'MYR', 'currency_name' => 'Malaysian Ringgit'],
    ]);
});

afterEach(function () {
    DB::rollBack();
});

function createTransitionServiceTestFixture(
    string $orderStatus = 'Pending',
    string $paymentStatus = 'Paid',
    ?string $cancellationReason = null,
): array {
    $customer = new User;
    $customer->name = 'Transition Service Customer';
    $customer->email = 'trans-svc-'.Str::uuid().'@example.test';
    $customer->password = 'transition-service-password';
    $customer->account_country = 'MY';
    $customer->save();

    $category = new Category;
    $category->name = 'Transition Svc Category '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->name = 'Transition Svc Product';
    $product->sku = 'TRN-SVC-'.Str::upper(Str::random(8));
    $product->category_id = $category->getKey();
    $product->is_active = true;
    $product->save();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = 40;
    $inventory->save();

    $initialTimestamp = CarbonImmutable::parse('2026-12-10 01:00:00.000000', 'UTC');

    $order = new Order;
    $order->customer_id = $customer->getKey();
    $order->cancelled_by = null;
    $order->order_status = $orderStatus;
    $order->payment_status = $paymentStatus;
    $order->order_currency = 'MYR';
    $order->subtotal = '100.00';
    $order->shipping_fee_snapshot = '0.00';
    $order->total = '100.00';
    $order->cancellation_reason = $cancellationReason;
    $order->created_at = Carbon::instance($initialTimestamp);
    $order->updated_at = Carbon::instance($initialTimestamp);
    $order->save();

    $item = new OrderItem;
    $item->order_id = $order->getKey();
    $item->product_id = $product->getKey();
    $item->quantity = 2;
    $item->product_name_snapshot = 'Snapshot Product';
    $item->sku_snapshot = $product->sku;
    $item->unit_price_snapshot = '50.00';
    $item->currency_code = 'MYR';
    $item->save();

    $salesTx = new InventoryTransaction;
    $salesTx->inventory_id = $inventory->getKey();
    $salesTx->user_id = null;
    $salesTx->order_id = $order->getKey();
    $salesTx->reference_number = sprintf('INV-%s-%06d', $initialTimestamp->format('Ymd'), random_int(100000, 999999));
    $salesTx->transaction_type = 'Sales Deduction';
    $salesTx->movement_direction = 'OUT';
    $salesTx->quantity = 2;
    $salesTx->reason = null;
    $salesTx->created_at = Carbon::instance($initialTimestamp);
    $salesTx->save();

    $paymentAttemptId = DB::table('payment_attempts')->insertGetId([
        'order_id' => $order->getKey(),
        'idempotency_key' => 'pay-trans-'.Str::uuid(),
        'method' => 'card',
        'attempt_status' => $paymentStatus === 'Paid' ? 'Paid' : 'Failed',
        'attempted_at' => '2026-12-10 01:00:05.000000',
        'failure_reason' => $paymentStatus === 'Paid' ? null : 'declined',
        'success_confirmed_at' => $paymentStatus === 'Paid' ? '2026-12-10 01:00:06.000000' : null,
    ]);

    return [$order, $item, $inventory, $salesTx, $paymentAttemptId];
}

test('service advances Pending Paid to Processing and Processing to Completed, locks orders row only, updates updated_at, and preserves all unrelated records', function () {
    [$order, $item, $inventory, $salesTx, $paymentAttemptId] = createTransitionServiceTestFixture('Pending', 'Paid');

    $orderBefore = (array) DB::table('orders')->where('id', $order->getKey())->first();
    $itemBefore = (array) DB::table('order_items')->where('id', $item->getKey())->first();
    $inventoryBefore = (array) DB::table('inventories')->where('id', $inventory->getKey())->first();
    $txBefore = (array) DB::table('inventory_transactions')->where('id', $salesTx->getKey())->first();
    $txCountBefore = DB::table('inventory_transactions')->count();
    $inventoryCountBefore = DB::table('inventories')->count();
    $paymentAttemptBefore = (array) DB::table('payment_attempts')->where('id', $paymentAttemptId)->first();

    $sqlLog = [];
    DB::listen(function (QueryExecuted $query) use (&$sqlLog): void {
        $sqlLog[] = strtolower($query->sql);
    });

    $service = app(OrderStatusTransitionService::class);
    $processingOrder = $service->transition((string) $order->getKey(), 'Processing');

    $orderLocks = array_filter($sqlLog, static fn (string $sql): bool => str_contains($sql, 'from `orders`') && str_contains($sql, 'for update'));
    $disallowedLocks = array_filter(
        $sqlLog,
        static fn (string $sql): bool => str_contains($sql, 'for update')
            && (str_contains($sql, '`inventories`') || str_contains($sql, '`products`') || str_contains($sql, '`inventory_transactions`')),
    );

    expect($processingOrder->order_status)->toBe('Processing')
        ->and($processingOrder->payment_status)->toBe('Paid')
        ->and($orderLocks)->not->toBe([])
        ->and($disallowedLocks)->toBe([]);

    $orderAfterProcessing = (array) DB::table('orders')->where('id', $order->getKey())->first();
    expect($orderAfterProcessing['order_status'])->toBe('Processing')
        ->and($orderAfterProcessing['updated_at'])->not->toBe($orderBefore['updated_at'])
        ->and($orderAfterProcessing['payment_status'])->toBe($orderBefore['payment_status'])
        ->and($orderAfterProcessing['customer_id'])->toBe($orderBefore['customer_id'])
        ->and($orderAfterProcessing['cancelled_by'])->toBe($orderBefore['cancelled_by'])
        ->and($orderAfterProcessing['cancellation_reason'])->toBe($orderBefore['cancellation_reason'])
        ->and($orderAfterProcessing['subtotal'])->toBe($orderBefore['subtotal'])
        ->and($orderAfterProcessing['shipping_fee_snapshot'])->toBe($orderBefore['shipping_fee_snapshot'])
        ->and($orderAfterProcessing['total'])->toBe($orderBefore['total'])
        ->and($orderAfterProcessing['created_at'])->toBe($orderBefore['created_at'])
        ->and((array) DB::table('order_items')->where('id', $item->getKey())->first())->toBe($itemBefore)
        ->and((array) DB::table('inventories')->where('id', $inventory->getKey())->first())->toBe($inventoryBefore)
        ->and((array) DB::table('inventory_transactions')->where('id', $salesTx->getKey())->first())->toBe($txBefore)
        ->and(DB::table('inventory_transactions')->count())->toBe($txCountBefore)
        ->and(DB::table('inventories')->count())->toBe($inventoryCountBefore)
        ->and((array) DB::table('payment_attempts')->where('id', $paymentAttemptId)->first())->toBe($paymentAttemptBefore);

    // Advance Processing -> Completed
    $completedOrder = $service->transition((string) $order->getKey(), 'Completed');
    $orderAfterCompleted = (array) DB::table('orders')->where('id', $order->getKey())->first();

    expect($completedOrder->order_status)->toBe('Completed')
        ->and($completedOrder->payment_status)->toBe('Paid')
        ->and($orderAfterCompleted['updated_at'])->not->toBe($orderAfterProcessing['updated_at'])
        ->and(DB::table('inventory_transactions')->count())->toBe($txCountBefore);
});

test('service rejects Pending to Processing when payment status is Unpaid, Pending, or Failed', function (string $paymentStatus) {
    [$order] = createTransitionServiceTestFixture('Pending', $paymentStatus);

    expect(fn () => app(OrderStatusTransitionService::class)->transition((string) $order->getKey(), 'Processing'))
        ->toThrow(OrderPaymentNotPaidException::class);

    $this->assertDatabaseHas('orders', [
        'id' => $order->getKey(),
        'order_status' => 'Pending',
        'payment_status' => $paymentStatus,
    ]);
})->with([
    'Unpaid' => ['Unpaid'],
    'Pending' => ['Pending'],
    'Failed' => ['Failed'],
]);

test('service rejects skipped, backward, repeated, and terminal transitions without modifying the order', function (
    string $initialStatus,
    string $paymentStatus,
    ?string $cancellationReason,
    string $targetStatus,
) {
    [$order] = createTransitionServiceTestFixture($initialStatus, $paymentStatus, $cancellationReason);
    $before = (array) DB::table('orders')->where('id', $order->getKey())->first();

    expect(fn () => app(OrderStatusTransitionService::class)->transition((string) $order->getKey(), $targetStatus))
        ->toThrow(InvalidOrderStatusTransitionException::class);

    expect((array) DB::table('orders')->where('id', $order->getKey())->first())->toBe($before);
})->with([
    'Pending -> Completed' => ['Pending', 'Paid', null, 'Completed'],
    'Processing -> Pending' => ['Processing', 'Paid', null, 'Pending'],
    'Processing -> Processing' => ['Processing', 'Paid', null, 'Processing'],
    'Completed -> Processing' => ['Completed', 'Paid', null, 'Processing'],
    'Completed -> Completed' => ['Completed', 'Paid', null, 'Completed'],
    'Cancelled -> Processing' => ['Cancelled', 'Paid', 'Order cancelled', 'Processing'],
    'Cancelled -> Completed' => ['Cancelled', 'Paid', 'Order cancelled', 'Completed'],
]);

test('service throws ModelNotFoundException for nonexistent order ID and rolls back completely when a post-update failure occurs', function () {
    expect(fn () => app(OrderStatusTransitionService::class)->transition('999999999999999999', 'Processing'))
        ->toThrow(ModelNotFoundException::class);

    expect(fn () => app(OrderStatusTransitionService::class)->transition('042', 'Processing'))
        ->toThrow(InvalidArgumentException::class);

    [$order] = createTransitionServiceTestFixture('Pending', 'Paid');
    $before = (array) DB::table('orders')->where('id', $order->getKey())->first();

    expect(fn () => app(OrderStatusTransitionService::class)->transition(
        (string) $order->getKey(),
        'Processing',
        static function (Order $updated): void {
            expect($updated->order_status)->toBe('Processing');
            throw new RuntimeException('Simulated post-update database failure.');
        },
    ))->toThrow(RuntimeException::class, 'Simulated post-update database failure.');

    expect((array) DB::table('orders')->where('id', $order->getKey())->first())->toBe($before);
});
