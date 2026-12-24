<?php

use App\Exceptions\InvalidSalesDeductionException;
use App\Exceptions\OrderAlreadyCancelledException;
use App\Exceptions\OrderCancellationNotAllowedException;
use App\Exceptions\StockCapacityExceededException;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\OrderAddressSnapshot;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\OrderCancellationService;
use App\Support\CancellationRestorationCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    DB::beginTransaction();

    foreach (['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'] as $roleName) {
        Role::query()->firstOrCreate(['role_name' => $roleName]);
    }

    DB::table('currencies')->insertOrIgnore([
        ['currency_code' => 'MYR', 'currency_name' => 'Malaysian Ringgit'],
    ]);
});

afterEach(function () {
    DB::rollBack();
});

function createCancelSvcUser(array $roleNames): User
{
    $user = new User;
    $user->name = 'Cancel Svc User '.Str::random(5);
    $user->email = 'cancel-svc-'.Str::uuid().'@example.test';
    $user->password = 'cancel-svc-password';
    $user->account_country = in_array('Customer', $roleNames, true) ? 'MY' : 'SG';
    $user->save();

    $roleIds = [];
    foreach ($roleNames as $roleName) {
        $role = Role::query()->firstOrCreate(['role_name' => $roleName]);
        $roleIds[] = $role->getKey();
    }

    sort($roleIds);
    $user->roles()->sync($roleIds);

    return $user;
}

function createCancelSvcOrderFixture(
    User $customer,
    string $orderStatus = 'Pending',
    string $paymentStatus = 'Paid',
    ?string $cancellationReason = null,
    array $deductionSpecs = [['stock' => 20, 'deducted' => 5]],
): array {
    $ts = CarbonImmutable::parse('2026-12-10 02:00:00.000000', 'UTC');

    $order = new Order;
    $order->customer_id = $customer->getKey();
    $order->cancelled_by = $orderStatus === 'Cancelled' ? $customer->getKey() : null;
    $order->order_status = $orderStatus;
    $order->payment_status = $paymentStatus;
    $order->order_currency = 'MYR';
    $order->subtotal = '100.00';
    $order->shipping_fee_snapshot = '0.00';
    $order->total = '100.00';
    $order->cancellation_reason = $cancellationReason;
    $order->created_at = Carbon::instance($ts);
    $order->updated_at = Carbon::instance($ts);
    $order->save();

    $snapshot = new OrderAddressSnapshot;
    $snapshot->order_id = $order->getKey();
    $snapshot->recipient_full_name = 'Alex Tan';
    $snapshot->contact_phone_number = '+60123456789';
    $snapshot->address_line_1 = '123 Jalan Ampang';
    $snapshot->address_line_2 = null;
    $snapshot->city_or_town = 'Kuala Lumpur';
    $snapshot->state_or_province = 'WP Kuala Lumpur';
    $snapshot->postal_code = '50450';
    $snapshot->country = 'MY';
    $snapshot->save();

    $paymentAttemptId = DB::table('payment_attempts')->insertGetId([
        'order_id' => $order->getKey(),
        'idempotency_key' => 'pay-cancel-'.Str::uuid(),
        'method' => 'card',
        'attempt_status' => $paymentStatus === 'Paid' ? 'Paid' : 'Failed',
        'attempted_at' => '2026-12-10 02:00:05.000000',
        'failure_reason' => $paymentStatus === 'Paid' ? null : 'declined',
        'success_confirmed_at' => $paymentStatus === 'Paid' ? '2026-12-10 02:00:06.000000' : null,
    ]);

    $inventories = [];
    $items = [];
    $deductions = [];

    foreach ($deductionSpecs as $spec) {
        $category = new Category;
        $category->name = 'Cancel Svc Category '.Str::uuid();
        $category->is_active = true;
        $category->save();

        $product = new Product;
        $product->name = 'Cancel Svc Product '.Str::random(5);
        $product->sku = 'CNL-SVC-'.Str::upper(Str::random(8));
        $product->category_id = $category->getKey();
        $product->is_active = true;
        $product->save();

        $inventory = new Inventory;
        $inventory->product_id = $product->getKey();
        $inventory->current_stock = $spec['stock'];
        $inventory->save();
        $inventories[] = $inventory;

        $item = new OrderItem;
        $item->order_id = $order->getKey();
        $item->product_id = $product->getKey();
        $item->quantity = $spec['deducted'];
        $item->product_name_snapshot = $product->name;
        $item->sku_snapshot = $product->sku;
        $item->unit_price_snapshot = '20.00';
        $item->currency_code = 'MYR';
        $item->save();
        $items[] = $item;

        $tx = new InventoryTransaction;
        $tx->inventory_id = $inventory->getKey();
        $tx->user_id = null;
        $tx->order_id = $order->getKey();
        $tx->reference_number = sprintf('INV-%s-%06d', $ts->format('Ymd'), random_int(100000, 999999));
        $tx->transaction_type = 'Sales Deduction';
        $tx->movement_direction = 'OUT';
        $tx->quantity = $spec['deducted'];
        $tx->reason = null;
        $tx->idempotency_key = null;
        $tx->created_at = Carbon::instance($ts);
        $tx->save();
        $deductions[] = $tx;
    }

    return [$order, $inventories, $items, $deductions, $snapshot, $paymentAttemptId];
}

test('Admin, Manager, Admin plus Manager, and Staff can cancel Pending and Processing orders and restore stock atomically', function (
    array $roles,
    string $initialStatus,
    string $paymentStatus,
) {
    $customer = createCancelSvcUser(['Customer']);
    $actor = createCancelSvcUser($roles);
    [$order, $inventories, $items, $deductions, $snapshot, $paymentAttemptId] = createCancelSvcOrderFixture(
        customer: $customer,
        orderStatus: $initialStatus,
        paymentStatus: $paymentStatus,
        deductionSpecs: [
            ['stock' => 20, 'deducted' => 5],
            ['stock' => 10, 'deducted' => 3],
        ],
    );

    $orderBefore = (array) DB::table('orders')->where('id', $order->getKey())->first();
    $itemBefore = (array) DB::table('order_items')->where('id', $items[0]->getKey())->first();
    $snapshotBefore = (array) DB::table('order_address_snapshots')->where('id', $snapshot->getKey())->first();
    $paymentBefore = (array) DB::table('payment_attempts')->where('id', $paymentAttemptId)->first();

    $sqlLog = [];
    DB::listen(function (QueryExecuted $query) use (&$sqlLog): void {
        $sqlLog[] = strtolower($query->sql);
    });

    $cancelled = app(OrderCancellationService::class)->cancel(
        $actor,
        (string) $order->getKey(),
        '  Operational cancellation reason  ',
    );

    expect($cancelled->order_status)->toBe('Cancelled')
        ->and((string) $cancelled->cancelled_by)->toBe((string) $actor->getKey())
        ->and($cancelled->cancellation_reason)->toBe('Operational cancellation reason')
        ->and($cancelled->payment_status)->toBe($paymentStatus)
        ->and((string) $cancelled->customer_id)->toBe((string) $customer->getKey());

    $orderAfter = (array) DB::table('orders')->where('id', $order->getKey())->first();
    expect($orderAfter['customer_id'])->toBe($orderBefore['customer_id'])
        ->and($orderAfter['payment_status'])->toBe($orderBefore['payment_status'])
        ->and($orderAfter['order_currency'])->toBe($orderBefore['order_currency'])
        ->and($orderAfter['subtotal'])->toBe($orderBefore['subtotal'])
        ->and($orderAfter['shipping_fee_snapshot'])->toBe($orderBefore['shipping_fee_snapshot'])
        ->and($orderAfter['total'])->toBe($orderBefore['total'])
        ->and($orderAfter['created_at'])->toBe($orderBefore['created_at'])
        ->and($orderAfter['updated_at'])->not->toBe($orderBefore['updated_at'])
        ->and((array) DB::table('order_items')->where('id', $items[0]->getKey())->first())->toBe($itemBefore)
        ->and((array) DB::table('order_address_snapshots')->where('id', $snapshot->getKey())->first())->toBe($snapshotBefore)
        ->and((array) DB::table('payment_attempts')->where('id', $paymentAttemptId)->first())->toBe($paymentBefore);

    $this->assertDatabaseHas('inventories', ['id' => $inventories[0]->getKey(), 'current_stock' => 25]);
    $this->assertDatabaseHas('inventories', ['id' => $inventories[1]->getKey(), 'current_stock' => 13]);

    expect(DB::table('inventory_transactions')
        ->where('order_id', $order->getKey())
        ->where('transaction_type', 'Cancellation Restoration')
        ->count())->toBe(2);

    // Verify full global lock order: orders -> inventory_transactions -> products -> inventories
    $orderLockIdx = null;
    $txLockIdx = null;
    $prodLockIdx = null;
    $invLockIdx = null;

    foreach ($sqlLog as $idx => $sql) {
        if ($orderLockIdx === null && str_contains($sql, 'from `orders`') && str_contains($sql, 'for update')) {
            $orderLockIdx = $idx;
        }
        if ($txLockIdx === null && str_contains($sql, 'from `inventory_transactions`') && str_contains($sql, 'for update')) {
            $txLockIdx = $idx;
        }
        if ($prodLockIdx === null && str_contains($sql, 'from `products`') && str_contains($sql, 'for update')) {
            $prodLockIdx = $idx;
        }
        if ($invLockIdx === null && str_contains($sql, 'from `inventories`') && str_contains($sql, 'for update')) {
            $invLockIdx = $idx;
        }
    }

    expect($orderLockIdx)->not->toBeNull()
        ->and($txLockIdx)->not->toBeNull()
        ->and($prodLockIdx)->not->toBeNull()
        ->and($invLockIdx)->not->toBeNull()
        ->and($orderLockIdx)->toBeLessThan($txLockIdx)
        ->and($txLockIdx)->toBeLessThan($prodLockIdx)
        ->and($prodLockIdx)->toBeLessThan($invLockIdx);
})->with([
    'Admin cancels Pending Unpaid' => [['Admin'], 'Pending', 'Unpaid'],
    'Admin cancels Processing Paid' => [['Admin'], 'Processing', 'Paid'],
    'Manager cancels Pending Paid' => [['Manager'], 'Pending', 'Paid'],
    'Manager cancels Processing Paid' => [['Manager'], 'Processing', 'Paid'],
    'Admin + Manager cancels Processing Paid' => [['Admin', 'Manager'], 'Processing', 'Paid'],
    'Staff cancels Pending Unpaid' => [['Staff'], 'Pending', 'Unpaid'],
    'Staff cancels Processing Paid' => [['Staff'], 'Processing', 'Paid'],
]);

test('Customer can cancel own Pending order, gets ModelNotFoundException for another customer order, and gets OrderCancellationNotAllowedException for own Processing order', function () {
    $customerA = createCancelSvcUser(['Customer']);
    $customerB = createCancelSvcUser(['Customer']);

    [$ownPending, $ownInventories] = createCancelSvcOrderFixture($customerA, 'Pending', 'Paid');
    [$otherPending, $otherInventories] = createCancelSvcOrderFixture($customerB, 'Pending', 'Paid');
    [$ownProcessing, $procInventories] = createCancelSvcOrderFixture($customerA, 'Processing', 'Paid');

    $service = app(OrderCancellationService::class);

    // Own Pending succeeds; payment_status Paid remains Paid
    $cancelled = $service->cancel($customerA, (string) $ownPending->getKey(), 'Changed my mind');
    expect($cancelled->order_status)->toBe('Cancelled')
        ->and((string) $cancelled->cancelled_by)->toBe((string) $customerA->getKey())
        ->and($cancelled->payment_status)->toBe('Paid');
    $this->assertDatabaseHas('inventories', ['id' => $ownInventories[0]->getKey(), 'current_stock' => 25]);

    // Another Customer's Order -> ModelNotFoundException (maps to 404 NOT_FOUND)
    expect(fn () => $service->cancel($customerA, (string) $otherPending->getKey(), 'Not mine'))
        ->toThrow(ModelNotFoundException::class);
    $this->assertDatabaseHas('orders', ['id' => $otherPending->getKey(), 'order_status' => 'Pending']);
    $this->assertDatabaseHas('inventories', ['id' => $otherInventories[0]->getKey(), 'current_stock' => 20]);

    // Own Processing Order -> OrderCancellationNotAllowedException (maps to 409 ORDER_CANCELLATION_NOT_ALLOWED)
    expect(fn () => $service->cancel($customerA, (string) $ownProcessing->getKey(), 'Too late'))
        ->toThrow(OrderCancellationNotAllowedException::class);
    $this->assertDatabaseHas('orders', ['id' => $ownProcessing->getKey(), 'order_status' => 'Processing']);
    $this->assertDatabaseHas('inventories', ['id' => $procInventories[0]->getKey(), 'current_stock' => 20]);
});

test('Viewer, empty role set, and invalid role combinations are denied cancellation with AuthorizationException', function (array $roles) {
    $customer = createCancelSvcUser(['Customer']);
    $actor = createCancelSvcUser($roles);
    [$order, $inventories] = createCancelSvcOrderFixture($customer, 'Pending', 'Unpaid');

    expect(fn () => app(OrderCancellationService::class)->cancel($actor, (string) $order->getKey(), 'Unauthorized'))
        ->toThrow(AuthorizationException::class);

    $this->assertDatabaseHas('orders', ['id' => $order->getKey(), 'order_status' => 'Pending']);
    $this->assertDatabaseHas('inventories', ['id' => $inventories[0]->getKey(), 'current_stock' => 20]);
})->with([
    'Viewer' => [['Viewer']],
    'Empty role set' => [[]],
    'Staff + Viewer' => [['Staff', 'Viewer']],
    'Customer + Admin' => [['Customer', 'Admin']],
    'Non-canonical role' => [['SuperAdmin']],
]);

test('Completed and Already Cancelled orders, missing orders, malformed IDs, and invalid reasons are rejected cleanly', function () {
    $customer = createCancelSvcUser(['Customer']);
    $admin = createCancelSvcUser(['Admin']);
    [$completedOrder] = createCancelSvcOrderFixture($customer, 'Completed', 'Paid');
    [$cancelledOrder] = createCancelSvcOrderFixture($customer, 'Cancelled', 'Unpaid', 'Already cancelled');

    $service = app(OrderCancellationService::class);

    expect(fn () => $service->cancel($admin, (string) $completedOrder->getKey(), 'Cannot cancel completed'))
        ->toThrow(OrderCancellationNotAllowedException::class);

    expect(fn () => $service->cancel($admin, (string) $cancelledOrder->getKey(), 'Cannot cancel twice'))
        ->toThrow(OrderAlreadyCancelledException::class);

    expect(fn () => $service->cancel($admin, '999999999999999999', 'Missing order'))
        ->toThrow(ModelNotFoundException::class);

    foreach (['0', '042', '-5', 'abc', '18446744073709551616'] as $invalidId) {
        expect(fn () => $service->cancel($admin, $invalidId, 'Valid reason'))
            ->toThrow(InvalidArgumentException::class);
    }

    expect(fn () => $service->cancel($admin, (string) $completedOrder->getKey(), '   '))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => $service->cancel($admin, (string) $completedOrder->getKey(), str_repeat('x', 501)))
        ->toThrow(InvalidArgumentException::class);
});

test('cancellation with zero Sales Deductions succeeds and mid-restoration failure rolls back both inventory and order changes atomically', function () {
    $customer = createCancelSvcUser(['Customer']);
    $admin = createCancelSvcUser(['Admin']);

    // Zero Sales Deductions succeeds cleanly
    [$emptyOrder] = createCancelSvcOrderFixture($customer, 'Pending', 'Unpaid', deductionSpecs: []);
    $txCountBefore = DB::table('inventory_transactions')->count();

    $cancelledEmpty = app(OrderCancellationService::class)->cancel($admin, (string) $emptyOrder->getKey(), 'Zero deductions fixture');
    expect($cancelledEmpty->order_status)->toBe('Cancelled')
        ->and(DB::table('inventory_transactions')->count())->toBe($txCountBefore);

    // Capacity overflow on 2nd deduction rolls back 1st deduction and Order status
    [$overflowOrder, $overflowInventories] = createCancelSvcOrderFixture(
        customer: $customer,
        orderStatus: 'Pending',
        paymentStatus: 'Paid',
        deductionSpecs: [
            ['stock' => 15, 'deducted' => 5],
            ['stock' => CancellationRestorationCalculator::MAX_UNSIGNED_INT, 'deducted' => 1],
        ],
    );

    expect(fn () => app(OrderCancellationService::class)->cancel($admin, (string) $overflowOrder->getKey(), 'Will overflow'))
        ->toThrow(StockCapacityExceededException::class);

    $this->assertDatabaseHas('orders', ['id' => $overflowOrder->getKey(), 'order_status' => 'Pending', 'cancelled_by' => null]);
    $this->assertDatabaseHas('inventories', ['id' => $overflowInventories[0]->getKey(), 'current_stock' => 15]);
    $this->assertDatabaseHas('inventories', ['id' => $overflowInventories[1]->getKey(), 'current_stock' => CancellationRestorationCalculator::MAX_UNSIGNED_INT]);
    expect(DB::table('inventory_transactions')->where('order_id', $overflowOrder->getKey())->where('transaction_type', 'Cancellation Restoration')->count())->toBe(0);

    // Failure after restorations are inserted rolls back all stock updates, restorations, and Order status
    [$rollbackOrder, $rollbackInventories] = createCancelSvcOrderFixture(
        customer: $customer,
        orderStatus: 'Processing',
        paymentStatus: 'Paid',
        deductionSpecs: [
            ['stock' => 10, 'deducted' => 4],
            ['stock' => 20, 'deducted' => 6],
        ],
    );

    expect(fn () => app(OrderCancellationService::class)->cancel(
        $admin,
        (string) $rollbackOrder->getKey(),
        'Must roll back',
        static function (array $restorations): void {
            expect($restorations)->toHaveCount(2);
            throw new RuntimeException('Simulated post-restoration failure.');
        },
    ))->toThrow(RuntimeException::class, 'Simulated post-restoration failure.');

    $this->assertDatabaseHas('orders', ['id' => $rollbackOrder->getKey(), 'order_status' => 'Processing', 'cancelled_by' => null, 'cancellation_reason' => null]);
    $this->assertDatabaseHas('inventories', ['id' => $rollbackInventories[0]->getKey(), 'current_stock' => 10]);
    $this->assertDatabaseHas('inventories', ['id' => $rollbackInventories[1]->getKey(), 'current_stock' => 20]);
    expect(DB::table('inventory_transactions')->where('order_id', $rollbackOrder->getKey())->where('transaction_type', 'Cancellation Restoration')->count())->toBe(0);
});

test('cancelling an Order with OrderItems missing required Sales Deductions fails closed and leaves order and inventory untouched', function () {
    $customer = createCancelSvcUser(['Customer']);
    $admin = createCancelSvcUser(['Admin']);

    // 1. Order with 1 OrderItem and 0 Sales Deductions fails closed
    [$missingAllOrder, $missingAllInvs, , $missingAllDeductions] = createCancelSvcOrderFixture(
        customer: $customer,
        orderStatus: 'Pending',
        paymentStatus: 'Paid',
        deductionSpecs: [['stock' => 12, 'deducted' => 4]],
    );
    DB::table('inventory_transactions')->where('id', $missingAllDeductions[0]->getKey())->delete();

    $orderBefore = (array) DB::table('orders')->where('id', $missingAllOrder->getKey())->first();

    expect(fn () => app(OrderCancellationService::class)->cancel($admin, (string) $missingAllOrder->getKey(), 'Attempt cancel without deduction'))
        ->toThrow(InvalidSalesDeductionException::class);

    expect((array) DB::table('orders')->where('id', $missingAllOrder->getKey())->first())->toBe($orderBefore);
    $this->assertDatabaseHas('inventories', ['id' => $missingAllInvs[0]->getKey(), 'current_stock' => 12]);
    expect(DB::table('inventory_transactions')
        ->where('order_id', $missingAllOrder->getKey())
        ->where('transaction_type', 'Cancellation Restoration')
        ->count())->toBe(0);

    // 2. Multi-item Processing Order missing 1 of 2 Sales Deductions fails closed without mutating either inventory
    [$partialOrder, $partialInvs, , $partialDeductions] = createCancelSvcOrderFixture(
        customer: $customer,
        orderStatus: 'Processing',
        paymentStatus: 'Paid',
        deductionSpecs: [
            ['stock' => 20, 'deducted' => 5],
            ['stock' => 30, 'deducted' => 7],
        ],
    );
    DB::table('inventory_transactions')->where('id', $partialDeductions[1]->getKey())->delete();

    $partialOrderBefore = (array) DB::table('orders')->where('id', $partialOrder->getKey())->first();

    expect(fn () => app(OrderCancellationService::class)->cancel($admin, (string) $partialOrder->getKey(), 'Attempt cancel with partial deductions'))
        ->toThrow(InvalidSalesDeductionException::class);

    expect((array) DB::table('orders')->where('id', $partialOrder->getKey())->first())->toBe($partialOrderBefore);
    $this->assertDatabaseHas('inventories', ['id' => $partialInvs[0]->getKey(), 'current_stock' => 20]);
    $this->assertDatabaseHas('inventories', ['id' => $partialInvs[1]->getKey(), 'current_stock' => 30]);
    expect(DB::table('inventory_transactions')
        ->where('order_id', $partialOrder->getKey())
        ->where('transaction_type', 'Cancellation Restoration')
        ->count())->toBe(0);
});
