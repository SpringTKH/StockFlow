<?php

use App\Exceptions\InvalidSalesDeductionException;
use App\Exceptions\SalesDeductionAlreadyRestoredException;
use App\Exceptions\StockCapacityExceededException;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryCancellationRestorationService;
use App\Support\CancellationRestorationCalculator;
use App\Support\InventoryTransactionReferenceGenerator;
use Carbon\CarbonImmutable;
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

function createRestorationServiceTestProductAndInventory(int $currentStock): array
{
    $category = new Category;
    $category->name = 'Rest Svc Category '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->name = 'Rest Svc Product '.Str::random(5);
    $product->sku = 'RST-SVC-'.Str::upper(Str::random(8));
    $product->category_id = $category->getKey();
    $product->is_active = true;
    $product->save();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = $currentStock;
    $inventory->save();

    return [$product, $inventory];
}

function createRestorationServiceTestOrder(): Order
{
    $customer = new User;
    $customer->name = 'Restoration Service Customer';
    $customer->email = 'rest-svc-'.Str::uuid().'@example.test';
    $customer->password = 'rest-svc-password';
    $customer->account_country = 'MY';
    $customer->save();

    $order = new Order;
    $order->customer_id = $customer->getKey();
    $order->order_status = 'Pending';
    $order->payment_status = 'Unpaid';
    $order->order_currency = 'MYR';
    $order->subtotal = '100.00';
    $order->shipping_fee_snapshot = '0.00';
    $order->total = '100.00';
    $order->save();

    return $order;
}

function createSalesDeductionFixture(
    Order $order,
    Inventory $inventory,
    int $quantity,
    string $movementDirection = 'OUT',
    ?string $referenceNumber = null,
): InventoryTransaction {
    $now = CarbonImmutable::now('UTC');

    $tx = new InventoryTransaction;
    $tx->inventory_id = $inventory->getKey();
    $tx->user_id = null;
    $tx->order_id = $order->getKey();
    $tx->reference_number = $referenceNumber
        ?? sprintf('INV-%s-%06d', $now->format('Ymd'), random_int(100000, 999999));
    $tx->transaction_type = 'Sales Deduction';
    $tx->movement_direction = $movementDirection;
    $tx->quantity = $quantity;
    $tx->reason = null;
    $tx->idempotency_key = null;
    $tx->created_at = Carbon::instance($now);
    $tx->save();

    return $tx;
}

test('restores single and multiple Sales Deductions including repeated deductions on the same Inventory with exact fields and lock order', function () {
    $order = createRestorationServiceTestOrder();
    [, $inventoryA] = createRestorationServiceTestProductAndInventory(10);
    [, $inventoryB] = createRestorationServiceTestProductAndInventory(25);

    $deduction1 = createSalesDeductionFixture($order, $inventoryA, 4);
    $deduction2 = createSalesDeductionFixture($order, $inventoryB, 7);
    $deduction3 = createSalesDeductionFixture($order, $inventoryA, 6);

    $sqlLog = [];
    DB::listen(function (QueryExecuted $query) use (&$sqlLog): void {
        $sqlLog[] = strtolower($query->sql);
    });

    $restorations = app(InventoryCancellationRestorationService::class)
        ->restoreForOrder($order, 'Customer cancelled before fulfilment');

    expect($restorations)->toHaveCount(3);

    $expectedPairs = [
        [$deduction1, $inventoryA, 4],
        [$deduction2, $inventoryB, 7],
        [$deduction3, $inventoryA, 6],
    ];

    foreach ($expectedPairs as $index => [$deduction, $inventory, $qty]) {
        $restoration = $restorations[$index];
        expect((string) $restoration->inventory_id)->toBe((string) $inventory->getKey())
            ->and((string) $restoration->order_id)->toBe((string) $order->getKey())
            ->and($restoration->user_id)->toBeNull()
            ->and($restoration->idempotency_key)->toBeNull()
            ->and($restoration->reversal_of_transaction_id)->toBeNull()
            ->and((string) $restoration->restores_transaction_id)->toBe((string) $deduction->getKey())
            ->and($restoration->transaction_type)->toBe('Cancellation Restoration')
            ->and($restoration->movement_direction)->toBe('IN')
            ->and($restoration->quantity)->toBe($qty)
            ->and($restoration->reason)->toBe('Customer cancelled before fulfilment')
            ->and($restoration->reference_number)->toMatch('/\AINV-\d{8}-\d{6}\z/');
    }

    // Inventory A accumulated +4 + +6 = 20; Inventory B accumulated +7 = 32
    $this->assertDatabaseHas('inventories', ['id' => $inventoryA->getKey(), 'current_stock' => 20]);
    $this->assertDatabaseHas('inventories', ['id' => $inventoryB->getKey(), 'current_stock' => 32]);

    // Verify exact lock ordering: inventory_transactions FOR UPDATE -> products FOR UPDATE -> inventories FOR UPDATE
    $txLockIndex = null;
    $productLockIndex = null;
    $inventoryLockIndex = null;
    $inventoryUpdateIndex = null;

    foreach ($sqlLog as $index => $sql) {
        if ($txLockIndex === null && str_contains($sql, 'from `inventory_transactions`') && str_contains($sql, 'for update')) {
            $txLockIndex = $index;
        }
        if ($productLockIndex === null && str_contains($sql, 'from `products`') && str_contains($sql, 'for update')) {
            $productLockIndex = $index;
        }
        if ($inventoryLockIndex === null && str_contains($sql, 'from `inventories`') && str_contains($sql, 'for update')) {
            $inventoryLockIndex = $index;
        }
        if ($inventoryUpdateIndex === null && str_starts_with(ltrim($sql), 'update `inventories`')) {
            $inventoryUpdateIndex = $index;
        }
    }

    expect($txLockIndex)->not->toBeNull()
        ->and($productLockIndex)->not->toBeNull()
        ->and($inventoryLockIndex)->not->toBeNull()
        ->and($inventoryUpdateIndex)->not->toBeNull()
        ->and($txLockIndex)->toBeLessThan($productLockIndex)
        ->and($productLockIndex)->toBeLessThan($inventoryLockIndex)
        ->and($inventoryLockIndex)->toBeLessThan($inventoryUpdateIndex);
});

test('restoring an order with zero Sales Deductions succeeds without creating any transactions', function () {
    $order = createRestorationServiceTestOrder();
    $txCountBefore = DB::table('inventory_transactions')->count();

    $restorations = app(InventoryCancellationRestorationService::class)
        ->restoreForOrder($order, 'No deductions fixture');

    expect($restorations)->toBe([])
        ->and(DB::table('inventory_transactions')->count())->toBe($txCountBefore);
});

test('existing restoration anomaly and malformed Sales Deduction direction fail closed without mutating stock', function () {
    $order = createRestorationServiceTestOrder();
    [, $inventory] = createRestorationServiceTestProductAndInventory(15);
    $deduction = createSalesDeductionFixture($order, $inventory, 5);

    // Pre-insert a Cancellation Restoration referencing $deduction to simulate partial corruption anomaly
    $now = CarbonImmutable::now('UTC');
    $existingRestoration = new InventoryTransaction;
    $existingRestoration->inventory_id = $inventory->getKey();
    $existingRestoration->user_id = null;
    $existingRestoration->order_id = $order->getKey();
    $existingRestoration->reference_number = sprintf('INV-%s-%06d', $now->format('Ymd'), random_int(100000, 999999));
    $existingRestoration->transaction_type = 'Cancellation Restoration';
    $existingRestoration->movement_direction = 'IN';
    $existingRestoration->quantity = 5;
    $existingRestoration->reason = 'Pre-existing restoration';
    $existingRestoration->restores_transaction_id = $deduction->getKey();
    $existingRestoration->created_at = Carbon::instance($now);
    $existingRestoration->save();

    expect(fn () => app(InventoryCancellationRestorationService::class)->restoreForOrder($order, 'Retry attempt'))
        ->toThrow(SalesDeductionAlreadyRestoredException::class);

    $this->assertDatabaseHas('inventories', ['id' => $inventory->getKey(), 'current_stock' => 15]);

    // Malformed Sales Deduction with direction IN fails closed
    $badOrder = createRestorationServiceTestOrder();
    createSalesDeductionFixture($badOrder, $inventory, 3, movementDirection: 'IN');

    expect(fn () => app(InventoryCancellationRestorationService::class)->restoreForOrder($badOrder, 'Corrupted direction'))
        ->toThrow(InvalidSalesDeductionException::class);

    $this->assertDatabaseHas('inventories', ['id' => $inventory->getKey(), 'current_stock' => 15]);
});

test('reference number unique collision retries safely and stock capacity overflow or persistence failure rolls back completely', function () {
    $order = createRestorationServiceTestOrder();
    [, $inventory] = createRestorationServiceTestProductAndInventory(20);
    $collidingRef = 'INV-20261210-111222';
    $nextRef = 'INV-20261210-333444';
    createSalesDeductionFixture($order, $inventory, 5, referenceNumber: $collidingRef);

    $candidates = [$collidingRef, $nextRef];
    $attempt = 0;

    $service = new InventoryCancellationRestorationService(
        new CancellationRestorationCalculator,
        new InventoryTransactionReferenceGenerator(function () use ($candidates, &$attempt): string {
            return $candidates[$attempt++];
        }),
    );

    $restorations = $service->restoreForOrder($order, 'Collision recovery');
    expect($attempt)->toBe(2)
        ->and($restorations)->toHaveCount(1)
        ->and($restorations[0]->reference_number)->toBe($nextRef)
        ->and(Inventory::query()->findOrFail($inventory->getKey())->current_stock)->toBe(25);

    // Capacity overflow rolls back all inventories in a multi-item order (nested DB::transaction savepoint)
    $overflowOrder = createRestorationServiceTestOrder();
    [, $normalInventory] = createRestorationServiceTestProductAndInventory(10);
    [, $fullInventory] = createRestorationServiceTestProductAndInventory(CancellationRestorationCalculator::MAX_UNSIGNED_INT);
    createSalesDeductionFixture($overflowOrder, $normalInventory, 4);
    createSalesDeductionFixture($overflowOrder, $fullInventory, 1);

    expect(fn () => DB::transaction(function () use ($overflowOrder): void {
        app(InventoryCancellationRestorationService::class)->restoreForOrder($overflowOrder, 'Overflow test');
    }))->toThrow(StockCapacityExceededException::class);

    $this->assertDatabaseHas('inventories', ['id' => $normalInventory->getKey(), 'current_stock' => 10]);
    $this->assertDatabaseHas('inventories', ['id' => $fullInventory->getKey(), 'current_stock' => CancellationRestorationCalculator::MAX_UNSIGNED_INT]);
    expect(DB::table('inventory_transactions')->where('order_id', $overflowOrder->getKey())->where('transaction_type', 'Cancellation Restoration')->count())->toBe(0);

    // Post-restoration failure rolls back every inventory increment and inserted restoration row
    $rollbackOrder = createRestorationServiceTestOrder();
    [, $rollbackInvA] = createRestorationServiceTestProductAndInventory(30);
    [, $rollbackInvB] = createRestorationServiceTestProductAndInventory(40);
    createSalesDeductionFixture($rollbackOrder, $rollbackInvA, 5);
    createSalesDeductionFixture($rollbackOrder, $rollbackInvB, 8);

    expect(fn () => DB::transaction(function () use ($rollbackOrder): void {
        app(InventoryCancellationRestorationService::class)->restoreForOrder(
            $rollbackOrder,
            'Simulated failure',
            static function (array $created): void {
                expect($created)->toHaveCount(2);
                throw new RuntimeException('Simulated persistence failure after restoration.');
            },
        );
    }))->toThrow(RuntimeException::class, 'Simulated persistence failure after restoration.');

    $this->assertDatabaseHas('inventories', ['id' => $rollbackInvA->getKey(), 'current_stock' => 30]);
    $this->assertDatabaseHas('inventories', ['id' => $rollbackInvB->getKey(), 'current_stock' => 40]);
    expect(DB::table('inventory_transactions')->where('order_id', $rollbackOrder->getKey())->where('transaction_type', 'Cancellation Restoration')->count())->toBe(0);
});

test('restoration service refuses to execute outside an active database transaction', function () {
    // Temporarily commit/rollback to reach transactionLevel 0, test LogicException, then reopen for afterEach.
    DB::rollBack();

    try {
        $fakeOrder = new Order;
        $fakeOrder->setRawAttributes(['id' => '999999'], true);

        expect(fn () => app(InventoryCancellationRestorationService::class)->restoreForOrder($fakeOrder, 'No tx'))
            ->toThrow(LogicException::class);
    } finally {
        DB::beginTransaction();
    }
});

test('orders with OrderItems missing complete Sales Deductions fail closed without mutating inventory or creating partial restorations', function () {
    // 1. Order with an OrderItem and zero Sales Deductions fails closed
    $orderNoDeductions = createRestorationServiceTestOrder();
    [$productA, $inventoryA] = createRestorationServiceTestProductAndInventory(10);

    $itemA = new OrderItem;
    $itemA->order_id = $orderNoDeductions->getKey();
    $itemA->product_id = $productA->getKey();
    $itemA->quantity = 3;
    $itemA->product_name_snapshot = $productA->name;
    $itemA->sku_snapshot = $productA->sku;
    $itemA->unit_price_snapshot = '20.00';
    $itemA->currency_code = 'MYR';
    $itemA->save();

    $txCountBefore = DB::table('inventory_transactions')->count();

    expect(fn () => app(InventoryCancellationRestorationService::class)->restoreForOrder($orderNoDeductions, 'Missing all deductions'))
        ->toThrow(InvalidSalesDeductionException::class);

    $this->assertDatabaseHas('inventories', ['id' => $inventoryA->getKey(), 'current_stock' => 10]);
    expect(DB::table('inventory_transactions')->count())->toBe($txCountBefore);

    // 2. Multi-item order where only Product B has a Sales Deduction and Product C is missing fails closed
    $orderPartial = createRestorationServiceTestOrder();
    [$productB, $inventoryB] = createRestorationServiceTestProductAndInventory(15);
    [$productC, $inventoryC] = createRestorationServiceTestProductAndInventory(25);

    foreach ([[$productB, 4], [$productC, 6]] as [$product, $qty]) {
        $item = new OrderItem;
        $item->order_id = $orderPartial->getKey();
        $item->product_id = $product->getKey();
        $item->quantity = $qty;
        $item->product_name_snapshot = $product->name;
        $item->sku_snapshot = $product->sku;
        $item->unit_price_snapshot = '20.00';
        $item->currency_code = 'MYR';
        $item->save();
    }

    createSalesDeductionFixture($orderPartial, $inventoryB, 4);

    expect(fn () => app(InventoryCancellationRestorationService::class)->restoreForOrder($orderPartial, 'Missing second item deduction'))
        ->toThrow(InvalidSalesDeductionException::class);

    $this->assertDatabaseHas('inventories', ['id' => $inventoryB->getKey(), 'current_stock' => 15]);
    $this->assertDatabaseHas('inventories', ['id' => $inventoryC->getKey(), 'current_stock' => 25]);
    expect(DB::table('inventory_transactions')
        ->where('order_id', $orderPartial->getKey())
        ->where('transaction_type', 'Cancellation Restoration')
        ->count())->toBe(0);

    // 3. OrderItem quantity mismatch against Sales Deduction quantity fails closed
    $orderQtyMismatch = createRestorationServiceTestOrder();
    [$productD, $inventoryD] = createRestorationServiceTestProductAndInventory(30);

    $itemD = new OrderItem;
    $itemD->order_id = $orderQtyMismatch->getKey();
    $itemD->product_id = $productD->getKey();
    $itemD->quantity = 5;
    $itemD->product_name_snapshot = $productD->name;
    $itemD->sku_snapshot = $productD->sku;
    $itemD->unit_price_snapshot = '20.00';
    $itemD->currency_code = 'MYR';
    $itemD->save();

    createSalesDeductionFixture($orderQtyMismatch, $inventoryD, 3);

    expect(fn () => app(InventoryCancellationRestorationService::class)->restoreForOrder($orderQtyMismatch, 'Mismatched deduction qty'))
        ->toThrow(InvalidSalesDeductionException::class);

    $this->assertDatabaseHas('inventories', ['id' => $inventoryD->getKey(), 'current_stock' => 30]);
    expect(DB::table('inventory_transactions')
        ->where('order_id', $orderQtyMismatch->getKey())
        ->where('transaction_type', 'Cancellation Restoration')
        ->count())->toBe(0);
});
