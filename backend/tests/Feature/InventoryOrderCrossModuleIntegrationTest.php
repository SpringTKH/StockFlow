<?php

use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\OrderAddressSnapshot;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Support\InventoryTransactionReferenceGenerator;
use Carbon\CarbonImmutable;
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

function createCrossModuleUser(array $roleNames, ?string $accountCountry = null, ?string $name = null): User
{
    $user = new User;
    $user->name = $name ?? 'Cross Module User '.Str::random(5);
    $user->email = 'cross-mod-'.Str::uuid().'@example.test';
    $user->password = 'cross-module-secret-password';
    $user->account_country = $accountCountry ?? (in_array('Customer', $roleNames, true) ? 'MY' : 'SG');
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
 * @return array{product: Product, inventory: ?Inventory, category: Category}
 */
function createCrossModuleProductFixture(
    int $initialStock = 0,
    bool $withInventory = true,
    string $sellingPrice = '60.00',
): array {
    $category = new Category;
    $category->name = 'Cross Module Category '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->name = 'Cross Module Product '.Str::random(6);
    $product->sku = 'XMOD-'.Str::upper(Str::random(10));
    $product->description = 'Integration test product';
    $product->category_id = $category->getKey();
    $product->is_active = true;
    $product->save();

    DB::table('product_prices')->insert([
        'product_id' => $product->getKey(),
        'currency_code' => 'MYR',
        'selling_price' => $sellingPrice,
        'cost_price' => '25.00',
        'price_version' => 1,
    ]);

    $inventory = null;
    if ($withInventory) {
        $inventory = new Inventory;
        $inventory->product_id = $product->getKey();
        $inventory->current_stock = $initialStock;
        $inventory->save();
    }

    return [
        'product' => $product,
        'inventory' => $inventory,
        'category' => $category,
    ];
}

/**
 * @param  list<array{product: Product, inventory: Inventory, quantity: int}>  $lineSpecs
 * @return array{order: Order, items: list<OrderItem>, salesDeductions: list<InventoryTransaction>}
 */
function createCrossModuleOrderFixture(
    User $customer,
    array $lineSpecs,
    string $orderStatus = 'Pending',
    string $paymentStatus = 'Paid',
): array {
    $timestamp = CarbonImmutable::parse('2026-12-11 08:00:00.000000', 'UTC');
    $referenceGenerator = app(InventoryTransactionReferenceGenerator::class);

    $subtotalUnits = 0;
    foreach ($lineSpecs as $spec) {
        $subtotalUnits += $spec['quantity'] * 60;
    }
    $formattedTotal = number_format($subtotalUnits, 2, '.', '');

    $order = new Order;
    $order->customer_id = $customer->getKey();
    $order->cancelled_by = null;
    $order->order_status = $orderStatus;
    $order->payment_status = $paymentStatus;
    $order->order_currency = 'MYR';
    $order->subtotal = $formattedTotal;
    $order->shipping_fee_snapshot = '0.00';
    $order->total = $formattedTotal;
    $order->cancellation_reason = null;
    $order->created_at = Carbon::instance($timestamp);
    $order->updated_at = Carbon::instance($timestamp);
    $order->save();

    $snapshot = new OrderAddressSnapshot;
    $snapshot->order_id = $order->getKey();
    $snapshot->recipient_full_name = 'Integration Test Recipient';
    $snapshot->contact_phone_number = '+60123456789';
    $snapshot->address_line_1 = '88 Jalan Tun Razak';
    $snapshot->address_line_2 = 'Suite 12-01';
    $snapshot->city_or_town = 'Kuala Lumpur';
    $snapshot->state_or_province = 'WP Kuala Lumpur';
    $snapshot->postal_code = '50400';
    $snapshot->country = 'MY';
    $snapshot->save();

    $items = [];
    $salesDeductions = [];

    foreach ($lineSpecs as $spec) {
        $product = $spec['product'];
        $inventory = $spec['inventory'];
        $quantity = $spec['quantity'];

        $item = new OrderItem;
        $item->order_id = $order->getKey();
        $item->product_id = $product->getKey();
        $item->quantity = $quantity;
        $item->product_name_snapshot = $product->name;
        $item->sku_snapshot = $product->sku;
        $item->unit_price_snapshot = '60.00';
        $item->currency_code = 'MYR';
        $item->save();
        $items[] = $item;

        $deduction = new InventoryTransaction;
        $deduction->inventory_id = $inventory->getKey();
        $deduction->user_id = null;
        $deduction->order_id = $order->getKey();
        $deduction->reference_number = $referenceGenerator->generate($timestamp);
        $deduction->transaction_type = 'Sales Deduction';
        $deduction->movement_direction = 'OUT';
        $deduction->quantity = $quantity;
        $deduction->reason = null;
        $deduction->idempotency_key = null;
        $deduction->reversal_of_transaction_id = null;
        $deduction->restores_transaction_id = null;
        $deduction->created_at = Carbon::instance($timestamp);
        $deduction->save();
        $salesDeductions[] = $deduction;
    }

    return [
        'order' => $order,
        'items' => $items,
        'salesDeductions' => $salesDeductions,
    ];
}

/**
 * Find a specific product entry from the paginated Customer Catalogue list endpoint.
 *
 * @return array<string, mixed>|null
 */
function findProductInCustomerCatalogueList(object $testCase, User $customer, string $productId): ?array
{
    $firstPage = $testCase->actingAs($customer, 'web')
        ->getJson('/api/products?per_page=100')
        ->assertOk();

    $lastPage = (int) $firstPage->json('meta.last_page');
    $response = $lastPage > 1
        ? $testCase->actingAs($customer, 'web')
            ->getJson("/api/products?per_page=100&page={$lastPage}")
            ->assertOk()
        : $firstPage;

    foreach ($response->json('data') as $item) {
        if ((string) $item['id'] === $productId) {
            return $item;
        }
    }

    return null;
}

test('INT-01: HTTP order cancellation restores zero-balance inventory, keeps original sales deduction immutable, and prevents duplicate restoration', function () {
    $customer = createCrossModuleUser(['Customer'], 'MY');
    $staff = createCrossModuleUser(['Staff']);
    $fixture = createCrossModuleProductFixture(initialStock: 0);
    $product = $fixture['product'];
    /** @var Inventory $inventory */
    $inventory = $fixture['inventory'];

    $orderFixture = createCrossModuleOrderFixture($customer, [
        ['product' => $product, 'inventory' => $inventory, 'quantity' => 7],
    ]);
    $order = $orderFixture['order'];
    $salesDeduction = $orderFixture['salesDeductions'][0];
    $originalDeductionSnapshot = $salesDeduction->fresh()->getAttributes();

    // Confirm initial Inventory balance through the Inventory API
    $this->actingAs($staff, 'sanctum')
        ->getJson("/api/inventory/{$product->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.product_id', (string) $product->getKey())
        ->assertJsonPath('data.current_stock', 0);

    $cancellationReason = 'Customer requested order cancellation prior to shipment';

    // Cancel the Order through the HTTP endpoint
    $cancelResponse = $this->actingAs($staff, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/cancel", [
            'cancellation_reason' => $cancellationReason,
        ])
        ->assertOk()
        ->assertJsonPath('data.id', (string) $order->getKey())
        ->assertJsonPath('data.order_status', 'Cancelled')
        ->assertJsonPath('data.payment_status', 'Paid')
        ->assertJsonPath('data.cancellation_reason', $cancellationReason)
        ->assertJsonPath('data.cancelled_by', (string) $staff->getKey());

    expect($cancelResponse->json('data.order_status'))->toBe('Cancelled');

    // Confirm restored Inventory balance through the Inventory API and database
    $this->actingAs($staff, 'sanctum')
        ->getJson("/api/inventory/{$product->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.current_stock', 7);

    $this->assertDatabaseHas('orders', [
        'id' => $order->getKey(),
        'order_status' => 'Cancelled',
        'cancelled_by' => $staff->getKey(),
        'cancellation_reason' => $cancellationReason,
    ]);
    $this->assertDatabaseHas('inventories', [
        'id' => $inventory->getKey(),
        'current_stock' => 7,
    ]);

    $restorations = InventoryTransaction::query()
        ->where('inventory_id', $inventory->getKey())
        ->where('transaction_type', 'Cancellation Restoration')
        ->get();

    expect($restorations)->toHaveCount(1)
        ->and((string) $restorations[0]->order_id)->toBe((string) $order->getKey())
        ->and((string) $restorations[0]->restores_transaction_id)->toBe((string) $salesDeduction->getKey())
        ->and($restorations[0]->movement_direction)->toBe('IN')
        ->and((int) $restorations[0]->quantity)->toBe(7)
        ->and($restorations[0]->user_id)->toBeNull()
        ->and($restorations[0]->reason)->toBe($cancellationReason);

    // Original Sales Deduction remains completely unchanged
    expect($salesDeduction->fresh()->getAttributes())->toBe($originalDeductionSnapshot);

    // Repeating cancellation via HTTP is rejected and creates no duplicate restoration
    $this->actingAs($staff, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/cancel", [
            'cancellation_reason' => 'Duplicate cancellation attempt',
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'ORDER_ALREADY_CANCELLED');

    expect(InventoryTransaction::query()
        ->where('inventory_id', $inventory->getKey())
        ->where('transaction_type', 'Cancellation Restoration')
        ->count())->toBe(1)
        ->and((int) $inventory->fresh()->current_stock)->toBe(7);
});

test('INT-01: HTTP order processing transition followed by cancellation restores inventory accurately', function () {
    $customer = createCrossModuleUser(['Customer'], 'MY');
    $manager = createCrossModuleUser(['Manager']);
    $fixture = createCrossModuleProductFixture(initialStock: 0);
    $product = $fixture['product'];
    /** @var Inventory $inventory */
    $inventory = $fixture['inventory'];

    $orderFixture = createCrossModuleOrderFixture($customer, [
        ['product' => $product, 'inventory' => $inventory, 'quantity' => 4],
    ], orderStatus: 'Pending', paymentStatus: 'Paid');
    $order = $orderFixture['order'];
    $salesDeduction = $orderFixture['salesDeductions'][0];

    // Advance Pending -> Processing through the Order Status Transition endpoint
    $this->actingAs($manager, 'sanctum')
        ->patchJson("/api/orders/{$order->getKey()}/status", [
            'status' => 'Processing',
        ])
        ->assertOk()
        ->assertJsonPath('data.order_status', 'Processing');

    // Advancing to Processing does not mutate Inventory
    $this->actingAs($manager, 'sanctum')
        ->getJson("/api/inventory/{$product->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.current_stock', 0);

    // Cancel the Processing Order through the Order Cancellation endpoint
    $this->actingAs($manager, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/cancel", [
            'cancellation_reason' => 'Cancelled during fulfilment processing',
        ])
        ->assertOk()
        ->assertJsonPath('data.order_status', 'Cancelled');

    $this->actingAs($manager, 'sanctum')
        ->getJson("/api/inventory/{$product->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.current_stock', 4);

    $this->assertDatabaseHas('inventory_transactions', [
        'inventory_id' => $inventory->getKey(),
        'order_id' => $order->getKey(),
        'transaction_type' => 'Cancellation Restoration',
        'movement_direction' => 'IN',
        'quantity' => 4,
        'restores_transaction_id' => $salesDeduction->getKey(),
        'user_id' => null,
    ]);
});

test('INT-02: cancellation restoration and original sales deduction appear accurately in inventory transaction history API', function () {
    $customer = createCrossModuleUser(['Customer'], 'MY');
    $admin = createCrossModuleUser(['Admin']);
    $fixture = createCrossModuleProductFixture(initialStock: 0);
    $product = $fixture['product'];
    /** @var Inventory $inventory */
    $inventory = $fixture['inventory'];

    $orderFixture = createCrossModuleOrderFixture($customer, [
        ['product' => $product, 'inventory' => $inventory, 'quantity' => 6],
    ]);
    $order = $orderFixture['order'];
    $salesDeduction = $orderFixture['salesDeductions'][0];
    $cancellationReason = 'Order cancelled due to delivery address issue';

    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/cancel", [
            'cancellation_reason' => $cancellationReason,
        ])
        ->assertOk()
        ->assertJsonPath('data.order_status', 'Cancelled');

    // Retrieve all transaction history for the Product
    $historyResponse = $this->actingAs($admin, 'sanctum')
        ->getJson("/api/inventory/transactions?product_id={$product->getKey()}")
        ->assertOk();

    $records = $historyResponse->json('data');
    expect($records)->toHaveCount(2)
        ->and($historyResponse->json('meta.total'))->toBe(2);

    $restorationRecord = collect($records)->firstWhere('transaction_type', 'Cancellation Restoration');
    $deductionRecord = collect($records)->firstWhere('transaction_type', 'Sales Deduction');

    expect($restorationRecord)->not->toBeNull()
        ->and($deductionRecord)->not->toBeNull();

    // Verify Cancellation Restoration API representation and linkage
    expect($restorationRecord['inventory_id'])->toBe((string) $inventory->getKey())
        ->and($restorationRecord['product_id'])->toBe((string) $product->getKey())
        ->and($restorationRecord['product'])->toBe([
            'id' => (string) $product->getKey(),
            'name' => $product->name,
            'sku' => $product->sku,
            'is_active' => true,
        ])
        ->and($restorationRecord['order_id'])->toBe((string) $order->getKey())
        ->and($restorationRecord['transaction_type'])->toBe('Cancellation Restoration')
        ->and($restorationRecord['movement_direction'])->toBe('IN')
        ->and($restorationRecord['quantity'])->toBe(6)
        ->and($restorationRecord['reason'])->toBe($cancellationReason)
        ->and($restorationRecord['performed_by'])->toBeNull()
        ->and($restorationRecord['reversal_of_transaction_id'])->toBeNull()
        ->and($restorationRecord['restores_transaction_id'])->toBe((string) $salesDeduction->getKey())
        ->and($restorationRecord['reference_number'])->toMatch('/\AINV-\d{8}-\d{6}\z/')
        ->and($restorationRecord['reference_number'])->not->toBe($salesDeduction->reference_number);

    // Verify original Sales Deduction remains present and intact in history
    expect($deductionRecord['id'])->toBe((string) $salesDeduction->getKey())
        ->and($deductionRecord['product_id'])->toBe((string) $product->getKey())
        ->and($deductionRecord['order_id'])->toBe((string) $order->getKey())
        ->and($deductionRecord['reference_number'])->toBe($salesDeduction->reference_number)
        ->and($deductionRecord['movement_direction'])->toBe('OUT')
        ->and($deductionRecord['quantity'])->toBe(6)
        ->and($deductionRecord['performed_by'])->toBeNull()
        ->and($deductionRecord['restores_transaction_id'])->toBeNull()
        ->and($deductionRecord['reversal_of_transaction_id'])->toBeNull();

    // Verify database user_id is NULL for the system-generated restoration record
    $this->assertDatabaseHas('inventory_transactions', [
        'id' => $restorationRecord['id'],
        'inventory_id' => $inventory->getKey(),
        'order_id' => $order->getKey(),
        'user_id' => null,
        'restores_transaction_id' => $salesDeduction->getKey(),
    ]);

    // Verify filtering by transaction_type and reference_number returns exact restoration record
    $filteredByType = $this->actingAs($admin, 'sanctum')
        ->getJson("/api/inventory/transactions?product_id={$product->getKey()}&transaction_type=Cancellation+Restoration")
        ->assertOk()
        ->json('data');

    expect($filteredByType)->toHaveCount(1)
        ->and($filteredByType[0]['id'])->toBe($restorationRecord['id']);

    $filteredByReference = $this->actingAs($admin, 'sanctum')
        ->getJson("/api/inventory/transactions?reference_number={$restorationRecord['reference_number']}")
        ->assertOk()
        ->json('data');

    expect($filteredByReference)->toHaveCount(1)
        ->and($filteredByReference[0]['id'])->toBe($restorationRecord['id']);
});

test('INT-03: order cancellation restoration transitions customer catalogue availability from OUT_OF_STOCK to IN_STOCK without read-time inventory mutation', function () {
    $customer = createCrossModuleUser(['Customer'], 'MY');
    $zeroStockFixture = createCrossModuleProductFixture(initialStock: 0);
    $product = $zeroStockFixture['product'];
    /** @var Inventory $inventory */
    $inventory = $zeroStockFixture['inventory'];

    // Secondary product with no Inventory row to confirm catalogue reads never create missing rows
    $missingInventoryFixture = createCrossModuleProductFixture(withInventory: false);
    $missingInventoryProduct = $missingInventoryFixture['product'];

    $inventoryWriteQueries = [];
    $trackInventoryWrites = true;
    DB::listen(function (QueryExecuted $query) use (&$trackInventoryWrites, &$inventoryWriteQueries): void {
        if (! $trackInventoryWrites) {
            return;
        }

        $sql = strtolower(ltrim($query->sql));
        if ((str_starts_with($sql, 'insert') || str_starts_with($sql, 'update') || str_starts_with($sql, 'delete'))
            && str_contains($sql, '`inventories`')) {
            $inventoryWriteQueries[] = $query->sql;
        }
    });

    // Before cancellation: both detail and list Customer Product Catalogue report OUT_OF_STOCK
    $beforeDetail = $this->actingAs($customer, 'web')
        ->getJson("/api/products/{$product->getKey()}")
        ->assertOk()
        ->json('data');
    $beforeListItem = findProductInCustomerCatalogueList($this, $customer, (string) $product->getKey());

    $missingBeforeDetail = $this->actingAs($customer, 'web')
        ->getJson("/api/products/{$missingInventoryProduct->getKey()}")
        ->assertOk()
        ->json('data');

    $trackInventoryWrites = false;

    expect($beforeDetail['availability_status'])->toBe('OUT_OF_STOCK')
        ->and($beforeDetail)->not->toHaveKey('current_stock')
        ->and($beforeDetail)->not->toHaveKey('available_stock')
        ->and($beforeListItem)->not->toBeNull()
        ->and($beforeListItem['availability_status'])->toBe('OUT_OF_STOCK')
        ->and($missingBeforeDetail['availability_status'])->toBe('OUT_OF_STOCK')
        ->and($inventoryWriteQueries)->toBe([]);

    $this->assertDatabaseMissing('inventories', ['product_id' => $missingInventoryProduct->getKey()]);

    // Create Pending Order with Sales Deduction and cancel via HTTP as the owning Customer
    $orderFixture = createCrossModuleOrderFixture($customer, [
        ['product' => $product, 'inventory' => $inventory, 'quantity' => 3],
    ], orderStatus: 'Pending', paymentStatus: 'Paid');
    $order = $orderFixture['order'];

    $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/cancel", [
            'cancellation_reason' => 'Changed my mind before processing',
        ])
        ->assertOk()
        ->assertJsonPath('data.order_status', 'Cancelled');

    // Re-enable write tracking for post-cancellation Customer Catalogue reads
    $inventoryWriteQueries = [];
    $trackInventoryWrites = true;

    $afterDetail = $this->actingAs($customer, 'web')
        ->getJson("/api/products/{$product->getKey()}")
        ->assertOk()
        ->json('data');
    $afterListItem = findProductInCustomerCatalogueList($this, $customer, (string) $product->getKey());

    $missingAfterDetail = $this->actingAs($customer, 'web')
        ->getJson("/api/products/{$missingInventoryProduct->getKey()}")
        ->assertOk()
        ->json('data');

    $trackInventoryWrites = false;

    expect($afterDetail['availability_status'])->toBe('IN_STOCK')
        ->and($afterDetail)->not->toHaveKey('current_stock')
        ->and($afterDetail)->not->toHaveKey('available_stock')
        ->and($afterListItem)->not->toBeNull()
        ->and($afterListItem['availability_status'])->toBe('IN_STOCK')
        ->and($missingAfterDetail['availability_status'])->toBe('OUT_OF_STOCK')
        ->and($inventoryWriteQueries)->toBe([]);

    $this->assertDatabaseHas('inventories', [
        'id' => $inventory->getKey(),
        'current_stock' => 3,
    ]);
    $this->assertDatabaseMissing('inventories', ['product_id' => $missingInventoryProduct->getKey()]);
});

test('INT-04: manual reversal endpoint rejects workflow Sales Deduction and Cancellation Restoration transactions with 409 REVERSAL_NOT_ALLOWED', function () {
    $customer = createCrossModuleUser(['Customer'], 'MY');
    $admin = createCrossModuleUser(['Admin']);
    $manager = createCrossModuleUser(['Manager']);
    $fixture = createCrossModuleProductFixture(initialStock: 0);
    $product = $fixture['product'];
    /** @var Inventory $inventory */
    $inventory = $fixture['inventory'];

    $orderFixture = createCrossModuleOrderFixture($customer, [
        ['product' => $product, 'inventory' => $inventory, 'quantity' => 8],
    ]);
    $order = $orderFixture['order'];
    $salesDeduction = $orderFixture['salesDeductions'][0];

    // Produce a real Cancellation Restoration through the Order Cancellation HTTP endpoint
    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/cancel", [
            'cancellation_reason' => 'Cancel order to generate restoration record',
        ])
        ->assertOk()
        ->assertJsonPath('data.order_status', 'Cancelled');

    $restoration = InventoryTransaction::query()
        ->where('inventory_id', $inventory->getKey())
        ->where('transaction_type', 'Cancellation Restoration')
        ->firstOrFail();

    $salesDeductionBefore = $salesDeduction->fresh()->getAttributes();
    $restorationBefore = $restoration->fresh()->getAttributes();

    expect((int) $inventory->fresh()->current_stock)->toBe(8)
        ->and(InventoryTransaction::query()->where('inventory_id', $inventory->getKey())->count())->toBe(2);

    // 1. Attempt to manually reverse the Sales Deduction
    $salesDeductionReverseKey = 'int04-rev-sales-'.Str::uuid();
    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/inventory/transactions/{$salesDeduction->getKey()}/reverse", [
            'reason' => 'Attempt to manually reverse sales deduction',
            'idempotency_key' => $salesDeductionReverseKey,
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'REVERSAL_NOT_ALLOWED');

    expect($salesDeduction->fresh()->getAttributes())->toBe($salesDeductionBefore)
        ->and($restoration->fresh()->getAttributes())->toBe($restorationBefore)
        ->and((int) $inventory->fresh()->current_stock)->toBe(8)
        ->and(InventoryTransaction::query()->where('inventory_id', $inventory->getKey())->count())->toBe(2);
    $this->assertDatabaseMissing('inventory_transactions', ['idempotency_key' => $salesDeductionReverseKey]);

    // 2. Attempt to manually reverse the workflow-created Cancellation Restoration
    $restorationReverseKey = 'int04-rev-restoration-'.Str::uuid();
    $this->actingAs($manager, 'sanctum')
        ->postJson("/api/inventory/transactions/{$restoration->getKey()}/reverse", [
            'reason' => 'Attempt to manually reverse cancellation restoration',
            'idempotency_key' => $restorationReverseKey,
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'REVERSAL_NOT_ALLOWED');

    expect($salesDeduction->fresh()->getAttributes())->toBe($salesDeductionBefore)
        ->and($restoration->fresh()->getAttributes())->toBe($restorationBefore)
        ->and((int) $inventory->fresh()->current_stock)->toBe(8)
        ->and(InventoryTransaction::query()->where('inventory_id', $inventory->getKey())->count())->toBe(2);
    $this->assertDatabaseMissing('inventory_transactions', ['idempotency_key' => $restorationReverseKey]);

    // Confirm HTTP Inventory and Transaction History views remain completely unchanged
    $this->actingAs($admin, 'sanctum')
        ->getJson("/api/inventory/{$product->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.current_stock', 8);

    $this->actingAs($admin, 'sanctum')
        ->getJson("/api/inventory/transactions?product_id={$product->getKey()}")
        ->assertOk()
        ->assertJsonPath('meta.total', 2);
});

test('INT-05: multi-item HTTP order cancellation restores each product independently with 1-to-1 restoration linkage and zero cross-contamination', function () {
    $customer = createCrossModuleUser(['Customer'], 'MY');
    $manager = createCrossModuleUser(['Manager']);

    $fixtureA = createCrossModuleProductFixture(initialStock: 0);
    $fixtureB = createCrossModuleProductFixture(initialStock: 10);
    $fixtureC = createCrossModuleProductFixture(initialStock: 2);
    $unrelatedFixture = createCrossModuleProductFixture(initialStock: 9);

    $productA = $fixtureA['product'];
    $productB = $fixtureB['product'];
    $productC = $fixtureC['product'];
    $unrelatedProduct = $unrelatedFixture['product'];

    /** @var Inventory $inventoryA */
    $inventoryA = $fixtureA['inventory'];
    /** @var Inventory $inventoryB */
    $inventoryB = $fixtureB['inventory'];
    /** @var Inventory $inventoryC */
    $inventoryC = $fixtureC['inventory'];
    /** @var Inventory $unrelatedInventory */
    $unrelatedInventory = $unrelatedFixture['inventory'];

    // Verify Product A starts OUT_OF_STOCK in the Customer Catalogue
    $this->actingAs($customer, 'web')
        ->getJson("/api/products/{$productA->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.availability_status', 'OUT_OF_STOCK');

    $orderFixture = createCrossModuleOrderFixture($customer, [
        ['product' => $productA, 'inventory' => $inventoryA, 'quantity' => 4],
        ['product' => $productB, 'inventory' => $inventoryB, 'quantity' => 7],
        ['product' => $productC, 'inventory' => $inventoryC, 'quantity' => 15],
    ]);
    $order = $orderFixture['order'];
    [$deductionA, $deductionB, $deductionC] = $orderFixture['salesDeductions'];

    $originalSnapshots = [
        'A' => $deductionA->fresh()->getAttributes(),
        'B' => $deductionB->fresh()->getAttributes(),
        'C' => $deductionC->fresh()->getAttributes(),
    ];

    $cancellationReason = 'Multi-item order cancelled prior to dispatch';

    // Cancel the multi-item Order via HTTP
    $this->actingAs($manager, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/cancel", [
            'cancellation_reason' => $cancellationReason,
        ])
        ->assertOk()
        ->assertJsonPath('data.id', (string) $order->getKey())
        ->assertJsonPath('data.order_status', 'Cancelled')
        ->assertJsonPath('data.cancellation_reason', $cancellationReason);

    // Verify Order status in database
    $this->assertDatabaseHas('orders', [
        'id' => $order->getKey(),
        'order_status' => 'Cancelled',
        'cancelled_by' => $manager->getKey(),
    ]);

    // Verify each Product received its exact restored stock via HTTP Inventory API & database
    $expectedStocks = [
        [$productA, $inventoryA, 4, $deductionA, 4],
        [$productB, $inventoryB, 17, $deductionB, 7],
        [$productC, $inventoryC, 17, $deductionC, 15],
    ];

    foreach ($expectedStocks as [$product, $inventory, $expectedStock, $deduction, $expectedRestoredQty]) {
        $this->actingAs($manager, 'sanctum')
            ->getJson("/api/inventory/{$product->getKey()}")
            ->assertOk()
            ->assertJsonPath('data.product_id', (string) $product->getKey())
            ->assertJsonPath('data.current_stock', $expectedStock);

        $this->assertDatabaseHas('inventories', [
            'id' => $inventory->getKey(),
            'current_stock' => $expectedStock,
        ]);

        // Verify exactly one Cancellation Restoration per Product via Transaction History API
        $history = $this->actingAs($manager, 'sanctum')
            ->getJson("/api/inventory/transactions?product_id={$product->getKey()}&transaction_type=Cancellation+Restoration")
            ->assertOk()
            ->json('data');

        expect($history)->toHaveCount(1)
            ->and($history[0]['product_id'])->toBe((string) $product->getKey())
            ->and($history[0]['inventory_id'])->toBe((string) $inventory->getKey())
            ->and($history[0]['order_id'])->toBe((string) $order->getKey())
            ->and($history[0]['movement_direction'])->toBe('IN')
            ->and($history[0]['quantity'])->toBe($expectedRestoredQty)
            ->and($history[0]['reason'])->toBe($cancellationReason)
            ->and($history[0]['performed_by'])->toBeNull()
            ->and($history[0]['restores_transaction_id'])->toBe((string) $deduction->getKey());
    }

    // Verify total Cancellation Restoration records for the Order is exactly 3
    expect(InventoryTransaction::query()
        ->where('order_id', $order->getKey())
        ->where('transaction_type', 'Cancellation Restoration')
        ->count())->toBe(3);

    // Verify all three original Sales Deductions remained immutable
    expect($deductionA->fresh()->getAttributes())->toBe($originalSnapshots['A'])
        ->and($deductionB->fresh()->getAttributes())->toBe($originalSnapshots['B'])
        ->and($deductionC->fresh()->getAttributes())->toBe($originalSnapshots['C']);

    // Verify unrelated Product D was completely unaffected
    $this->actingAs($manager, 'sanctum')
        ->getJson("/api/inventory/{$unrelatedProduct->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.current_stock', 9);
    expect(InventoryTransaction::query()->where('inventory_id', $unrelatedInventory->getKey())->count())->toBe(0);

    // Verify Product A now reports IN_STOCK in the Customer Product Catalogue
    $this->actingAs($customer, 'web')
        ->getJson("/api/products/{$productA->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.availability_status', 'IN_STOCK');
});
