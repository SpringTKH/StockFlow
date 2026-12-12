<?php

use App\Exceptions\InvalidSalesDeductionException;
use App\Exceptions\SalesDeductionAlreadyRestoredException;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Policies\OrderPolicy;
use App\Services\InventoryCancellationRestorationService;
use App\Services\OrderCancellationService;
use App\Support\CancellationRestorationCalculator;
use App\Support\InventoryTransactionReferenceGenerator;
use App\Support\RoleAbilityMap;
use App\Support\RoleSetRules;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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

function createFailurePathUser(array $roleNames): User
{
    $user = new User;
    $user->name = 'Failure Path User '.Str::random(5);
    $user->email = 'fail-path-'.Str::uuid().'@example.test';
    $user->password = 'failure-path-password';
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

/**
 * @param  list<array{stock: int, quantity: int, direction?: string, reference_number?: string}>  $lineSpecs
 * @return array{order: Order, inventories: list<Inventory>, deductions: list<InventoryTransaction>}
 */
function createFailurePathOrderFixture(
    User $customer,
    array $lineSpecs,
    string $orderStatus = 'Pending',
    string $paymentStatus = 'Paid',
): array {
    $timestamp = CarbonImmutable::parse('2026-12-11 09:00:00.000000', 'UTC');
    $referenceGenerator = app(InventoryTransactionReferenceGenerator::class);

    $order = new Order;
    $order->customer_id = $customer->getKey();
    $order->cancelled_by = null;
    $order->order_status = $orderStatus;
    $order->payment_status = $paymentStatus;
    $order->order_currency = 'MYR';
    $order->subtotal = '200.00';
    $order->shipping_fee_snapshot = '0.00';
    $order->total = '200.00';
    $order->cancellation_reason = null;
    $order->created_at = Carbon::instance($timestamp);
    $order->updated_at = Carbon::instance($timestamp);
    $order->save();

    $inventories = [];
    $deductions = [];

    foreach ($lineSpecs as $idx => $spec) {
        $category = new Category;
        $category->name = 'Failure Path Category '.Str::uuid();
        $category->is_active = true;
        $category->save();

        $product = new Product;
        $product->name = 'Failure Path Product '.($idx + 1);
        $product->sku = 'FAIL-'.Str::upper(Str::random(10));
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
        $item->quantity = $spec['quantity'];
        $item->product_name_snapshot = $product->name;
        $item->sku_snapshot = $product->sku;
        $item->unit_price_snapshot = '50.00';
        $item->currency_code = 'MYR';
        $item->save();

        $deduction = new InventoryTransaction;
        $deduction->inventory_id = $inventory->getKey();
        $deduction->user_id = null;
        $deduction->order_id = $order->getKey();
        $deduction->reference_number = $spec['reference_number'] ?? $referenceGenerator->generate($timestamp);
        $deduction->transaction_type = 'Sales Deduction';
        $deduction->movement_direction = $spec['direction'] ?? 'OUT';
        $deduction->quantity = $spec['quantity'];
        $deduction->reason = null;
        $deduction->idempotency_key = null;
        $deduction->created_at = Carbon::instance($timestamp);
        $deduction->save();
        $deductions[] = $deduction;
    }

    return [
        'order' => $order,
        'inventories' => $inventories,
        'deductions' => $deductions,
    ];
}

test('FAIL-01: mid-batch restoration insert failure rolls back the first succeeded restoration, all inventory updates, and order metadata atomically', function () {
    $customer = createFailurePathUser(['Customer']);
    $admin = createFailurePathUser(['Admin']);

    $fixture = createFailurePathOrderFixture($customer, [
        ['stock' => 12, 'quantity' => 4],
        ['stock' => 20, 'quantity' => 6],
    ], orderStatus: 'Pending', paymentStatus: 'Paid');

    $order = $fixture['order'];
    [$inventoryA, $inventoryB] = $fixture['inventories'];
    [$deductionA, $deductionB] = $fixture['deductions'];

    $orderBefore = $order->fresh()->getAttributes();
    $deductionABefore = $deductionA->fresh()->getAttributes();
    $deductionBBefore = $deductionB->fresh()->getAttributes();

    $validFirstRestorationRef = app(InventoryTransactionReferenceGenerator::class)->generate(CarbonImmutable::now('UTC'));
    $collidingRef = $deductionA->reference_number;
    $generatorCalls = 0;

    // 1st restoration insert receives a valid unique reference number and succeeds in MySQL;
    // 2nd restoration insert repeatedly collides with an existing unique reference number until
    // MAX_REFERENCE_ATTEMPTS (10) is exhausted and throws RuntimeException.
    $deterministicGenerator = new InventoryTransactionReferenceGenerator(
        function () use (&$generatorCalls, $validFirstRestorationRef, $collidingRef): string {
            $generatorCalls++;

            return $generatorCalls === 1 ? $validFirstRestorationRef : $collidingRef;
        },
    );

    $restorationService = new InventoryCancellationRestorationService(
        new CancellationRestorationCalculator,
        $deterministicGenerator,
    );
    $cancellationService = new OrderCancellationService(
        $restorationService,
        app(RoleAbilityMap::class),
        app(RoleSetRules::class),
        app(OrderPolicy::class),
    );

    $inventoryUpdateCount = 0;
    $restorationInsertCount = 0;
    $orderUpdateCount = 0;

    DB::listen(function (QueryExecuted $query) use (&$inventoryUpdateCount, &$restorationInsertCount, &$orderUpdateCount): void {
        $sql = strtolower(ltrim($query->sql));
        if (str_starts_with($sql, 'update `inventories`')) {
            $inventoryUpdateCount++;
        } elseif (str_starts_with($sql, 'insert into `inventory_transactions`')) {
            $restorationInsertCount++;
        } elseif (str_starts_with($sql, 'update `orders`')) {
            $orderUpdateCount++;
        }
    });

    expect(fn () => $cancellationService->cancel($admin, (string) $order->getKey(), 'Mid-batch failure test'))
        ->toThrow(RuntimeException::class, 'Unable to generate a unique inventory transaction reference number.');

    // Prove the 1st restoration INSERT actually succeeded and the 2nd failed after exhausting retries
    expect($generatorCalls)->toBe(11)
        ->and($inventoryUpdateCount)->toBe(2)
        ->and($restorationInsertCount)->toBeGreaterThanOrEqual(1)
        ->and($orderUpdateCount)->toBe(0);

    // Every write rolled back completely
    expect($order->fresh()->getAttributes())->toBe($orderBefore)
        ->and($deductionA->fresh()->getAttributes())->toBe($deductionABefore)
        ->and($deductionB->fresh()->getAttributes())->toBe($deductionBBefore);

    $this->assertDatabaseHas('inventories', ['id' => $inventoryA->getKey(), 'current_stock' => 12]);
    $this->assertDatabaseHas('inventories', ['id' => $inventoryB->getKey(), 'current_stock' => 20]);
    expect(InventoryTransaction::query()
        ->where('order_id', $order->getKey())
        ->where('transaction_type', 'Cancellation Restoration')
        ->count())->toBe(0);
    $this->assertDatabaseMissing('inventory_transactions', ['reference_number' => $validFirstRestorationRef]);
});

test('FAIL-02: order save failure after restoration work rolls back all inventory increments and restoration transactions', function () {
    $customer = createFailurePathUser(['Customer']);
    $admin = createFailurePathUser(['Admin']);

    $fixture = createFailurePathOrderFixture($customer, [
        ['stock' => 15, 'quantity' => 5],
        ['stock' => 30, 'quantity' => 9],
    ], orderStatus: 'Processing', paymentStatus: 'Paid');

    $order = $fixture['order'];
    [$inventoryA, $inventoryB] = $fixture['inventories'];
    [$deductionA, $deductionB] = $fixture['deductions'];

    $orderBefore = $order->fresh()->getAttributes();
    $deductionABefore = $deductionA->fresh()->getAttributes();
    $deductionBBefore = $deductionB->fresh()->getAttributes();

    $inventoryUpdateCount = 0;
    $restorationInsertCount = 0;
    $orderUpdatingFired = false;

    DB::listen(function (QueryExecuted $query) use (&$inventoryUpdateCount, &$restorationInsertCount): void {
        $sql = strtolower(ltrim($query->sql));
        if (str_starts_with($sql, 'update `inventories`')) {
            $inventoryUpdateCount++;
        } elseif (str_starts_with($sql, 'insert into `inventory_transactions`')) {
            $restorationInsertCount++;
        }
    });

    Event::listen('eloquent.updating: '.Order::class, function (Order $updatingOrder) use ($order, $admin, &$orderUpdatingFired): void {
        if ((string) $updatingOrder->getKey() !== (string) $order->getKey()) {
            return;
        }

        expect($updatingOrder->order_status)->toBe('Cancelled')
            ->and((string) $updatingOrder->cancelled_by)->toBe((string) $admin->getKey());

        $orderUpdatingFired = true;

        throw new RuntimeException('Simulated failure while saving cancelled order state.');
    });

    try {
        expect(fn () => app(OrderCancellationService::class)->cancel(
            $admin,
            (string) $order->getKey(),
            'Order save failure rollback test',
        ))->toThrow(RuntimeException::class, 'Simulated failure while saving cancelled order state.');
    } finally {
        Event::forget('eloquent.updating: '.Order::class);
    }

    // Confirm restoration work executed fully before Order::save() failed
    expect($inventoryUpdateCount)->toBe(2)
        ->and($restorationInsertCount)->toBe(2)
        ->and($orderUpdatingFired)->toBeTrue();

    // Confirm full atomic rollback
    expect($order->fresh()->getAttributes())->toBe($orderBefore)
        ->and($deductionA->fresh()->getAttributes())->toBe($deductionABefore)
        ->and($deductionB->fresh()->getAttributes())->toBe($deductionBBefore);

    $this->assertDatabaseHas('inventories', ['id' => $inventoryA->getKey(), 'current_stock' => 15]);
    $this->assertDatabaseHas('inventories', ['id' => $inventoryB->getKey(), 'current_stock' => 30]);
    expect(InventoryTransaction::query()
        ->where('order_id', $order->getKey())
        ->where('transaction_type', 'Cancellation Restoration')
        ->count())->toBe(0);
});

test('FAIL-03: multi-item order with partial pre-existing restoration fails closed through OrderCancellationService without mutating remaining items', function () {
    $customer = createFailurePathUser(['Customer']);
    $admin = createFailurePathUser(['Admin']);

    $fixture = createFailurePathOrderFixture($customer, [
        ['stock' => 10, 'quantity' => 4],
        ['stock' => 25, 'quantity' => 6],
    ], orderStatus: 'Pending', paymentStatus: 'Paid');

    $order = $fixture['order'];
    [$inventoryA, $inventoryB] = $fixture['inventories'];
    [$deductionA, $deductionB] = $fixture['deductions'];

    // Simulate inconsistent partial restoration: deduction A already restored, deduction B unrestored
    $now = CarbonImmutable::now('UTC');
    $preExistingRestoration = new InventoryTransaction;
    $preExistingRestoration->inventory_id = $inventoryA->getKey();
    $preExistingRestoration->user_id = null;
    $preExistingRestoration->order_id = $order->getKey();
    $preExistingRestoration->reference_number = app(InventoryTransactionReferenceGenerator::class)->generate($now);
    $preExistingRestoration->transaction_type = 'Cancellation Restoration';
    $preExistingRestoration->movement_direction = 'IN';
    $preExistingRestoration->quantity = 4;
    $preExistingRestoration->reason = 'Pre-existing partial anomaly';
    $preExistingRestoration->restores_transaction_id = $deductionA->getKey();
    $preExistingRestoration->created_at = Carbon::instance($now);
    $preExistingRestoration->save();

    $orderBefore = $order->fresh()->getAttributes();
    $deductionABefore = $deductionA->fresh()->getAttributes();
    $deductionBBefore = $deductionB->fresh()->getAttributes();
    $preExistingBefore = $preExistingRestoration->fresh()->getAttributes();

    expect(fn () => app(OrderCancellationService::class)->cancel($admin, (string) $order->getKey(), 'Attempt cancel with partial restoration'))
        ->toThrow(SalesDeductionAlreadyRestoredException::class);

    // Order stays Pending; neither Inventory A nor unrestored Inventory B is modified
    expect($order->fresh()->getAttributes())->toBe($orderBefore)
        ->and($deductionA->fresh()->getAttributes())->toBe($deductionABefore)
        ->and($deductionB->fresh()->getAttributes())->toBe($deductionBBefore)
        ->and($preExistingRestoration->fresh()->getAttributes())->toBe($preExistingBefore);

    $this->assertDatabaseHas('inventories', ['id' => $inventoryA->getKey(), 'current_stock' => 10]);
    $this->assertDatabaseHas('inventories', ['id' => $inventoryB->getKey(), 'current_stock' => 25]);
    expect(InventoryTransaction::query()
        ->where('order_id', $order->getKey())
        ->where('transaction_type', 'Cancellation Restoration')
        ->count())->toBe(1);
});

test('FAIL-03: multi-item order with one valid deduction and one malformed deduction fails closed through OrderCancellationService', function () {
    $customer = createFailurePathUser(['Customer']);
    $admin = createFailurePathUser(['Admin']);

    $fixture = createFailurePathOrderFixture($customer, [
        ['stock' => 10, 'quantity' => 4, 'direction' => 'OUT'],
        ['stock' => 25, 'quantity' => 6, 'direction' => 'IN'],
    ], orderStatus: 'Pending', paymentStatus: 'Paid');

    $order = $fixture['order'];
    [$inventoryA, $inventoryB] = $fixture['inventories'];
    [$deductionA, $deductionB] = $fixture['deductions'];

    $orderBefore = $order->fresh()->getAttributes();
    $deductionABefore = $deductionA->fresh()->getAttributes();
    $deductionBBefore = $deductionB->fresh()->getAttributes();

    expect(fn () => app(OrderCancellationService::class)->cancel($admin, (string) $order->getKey(), 'Attempt cancel with malformed second deduction'))
        ->toThrow(InvalidSalesDeductionException::class);

    expect($order->fresh()->getAttributes())->toBe($orderBefore)
        ->and($deductionA->fresh()->getAttributes())->toBe($deductionABefore)
        ->and($deductionB->fresh()->getAttributes())->toBe($deductionBBefore);

    $this->assertDatabaseHas('inventories', ['id' => $inventoryA->getKey(), 'current_stock' => 10]);
    $this->assertDatabaseHas('inventories', ['id' => $inventoryB->getKey(), 'current_stock' => 25]);
    expect(InventoryTransaction::query()
        ->where('order_id', $order->getKey())
        ->where('transaction_type', 'Cancellation Restoration')
        ->count())->toBe(0);
});

test('FAIL-03: unexpected cross-order restoration referencing target sales deduction fails closed through OrderCancellationService', function () {
    $customer = createFailurePathUser(['Customer']);
    $admin = createFailurePathUser(['Admin']);

    $targetFixture = createFailurePathOrderFixture($customer, [
        ['stock' => 18, 'quantity' => 5],
    ], orderStatus: 'Pending', paymentStatus: 'Paid');
    $otherFixture = createFailurePathOrderFixture($customer, [], orderStatus: 'Pending', paymentStatus: 'Unpaid');

    $targetOrder = $targetFixture['order'];
    $otherOrder = $otherFixture['order'];
    $inventory = $targetFixture['inventories'][0];
    $targetDeduction = $targetFixture['deductions'][0];

    // Insert an anomalous Cancellation Restoration attached to $otherOrder that claims $targetDeduction
    $now = CarbonImmutable::now('UTC');
    $foreignRestoration = new InventoryTransaction;
    $foreignRestoration->inventory_id = $inventory->getKey();
    $foreignRestoration->user_id = null;
    $foreignRestoration->order_id = $otherOrder->getKey();
    $foreignRestoration->reference_number = app(InventoryTransactionReferenceGenerator::class)->generate($now);
    $foreignRestoration->transaction_type = 'Cancellation Restoration';
    $foreignRestoration->movement_direction = 'IN';
    $foreignRestoration->quantity = 5;
    $foreignRestoration->reason = 'Cross-order unexpected restoration';
    $foreignRestoration->restores_transaction_id = $targetDeduction->getKey();
    $foreignRestoration->created_at = Carbon::instance($now);
    $foreignRestoration->save();

    $targetOrderBefore = $targetOrder->fresh()->getAttributes();
    $targetDeductionBefore = $targetDeduction->fresh()->getAttributes();
    $foreignRestorationBefore = $foreignRestoration->fresh()->getAttributes();

    expect(fn () => app(OrderCancellationService::class)->cancel($admin, (string) $targetOrder->getKey(), 'Cancel with foreign restoration conflict'))
        ->toThrow(SalesDeductionAlreadyRestoredException::class);

    expect($targetOrder->fresh()->getAttributes())->toBe($targetOrderBefore)
        ->and($targetDeduction->fresh()->getAttributes())->toBe($targetDeductionBefore)
        ->and($foreignRestoration->fresh()->getAttributes())->toBe($foreignRestorationBefore);

    $this->assertDatabaseHas('inventories', ['id' => $inventory->getKey(), 'current_stock' => 18]);
    expect(InventoryTransaction::query()
        ->where('restores_transaction_id', $targetDeduction->getKey())
        ->count())->toBe(1);
});
