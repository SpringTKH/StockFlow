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
use App\Services\StockAdjustmentService;
use App\Support\InventoryTransactionReferenceGenerator;
use Carbon\CarbonImmutable;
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

function createAuthRegressionUser(array $roleNames, ?string $accountCountry = null): User
{
    $user = new User;
    $user->name = 'Auth Reg User '.Str::random(5);
    $user->email = 'auth-reg-'.Str::uuid().'@example.test';
    $user->password = 'auth-regression-secret-password';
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
 * @return array{product: Product, inventory: Inventory}
 */
function createAuthRegressionProductAndInventory(int $initialStock = 10): array
{
    $category = new Category;
    $category->name = 'Auth Reg Category '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->name = 'Auth Reg Product '.Str::random(6);
    $product->sku = 'AREG-'.Str::upper(Str::random(10));
    $product->category_id = $category->getKey();
    $product->is_active = true;
    $product->save();

    DB::table('product_prices')->insert([
        'product_id' => $product->getKey(),
        'currency_code' => 'MYR',
        'selling_price' => '80.00',
        'cost_price' => '31.50',
        'price_version' => 1,
    ]);

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = $initialStock;
    $inventory->save();

    return ['product' => $product, 'inventory' => $inventory];
}

/**
 * @return array{order: Order, salesDeduction: InventoryTransaction}
 */
function createAuthRegressionOrder(
    User $customer,
    Product $product,
    Inventory $inventory,
    string $orderStatus = 'Pending',
    string $paymentStatus = 'Paid',
    int $quantity = 3,
): array {
    $timestamp = CarbonImmutable::parse('2026-12-12 01:00:00.000000', 'UTC');

    $order = new Order;
    $order->customer_id = $customer->getKey();
    $order->cancelled_by = $orderStatus === 'Cancelled' ? $customer->getKey() : null;
    $order->order_status = $orderStatus;
    $order->payment_status = $paymentStatus;
    $order->order_currency = 'MYR';
    $order->subtotal = '240.00';
    $order->shipping_fee_snapshot = '0.00';
    $order->total = '240.00';
    $order->cancellation_reason = $orderStatus === 'Cancelled' ? 'Already cancelled fixture' : null;
    $order->created_at = Carbon::instance($timestamp);
    $order->updated_at = Carbon::instance($timestamp);
    $order->save();

    $snapshot = new OrderAddressSnapshot;
    $snapshot->order_id = $order->getKey();
    $snapshot->recipient_full_name = 'Sensitive Recipient Name';
    $snapshot->contact_phone_number = '+60198887777';
    $snapshot->address_line_1 = '99 Private Residence Road';
    $snapshot->address_line_2 = 'Penthouse A';
    $snapshot->city_or_town = 'Kuala Lumpur';
    $snapshot->state_or_province = 'WP Kuala Lumpur';
    $snapshot->postal_code = '50450';
    $snapshot->country = 'MY';
    $snapshot->save();

    $item = new OrderItem;
    $item->order_id = $order->getKey();
    $item->product_id = $product->getKey();
    $item->quantity = $quantity;
    $item->product_name_snapshot = $product->name;
    $item->sku_snapshot = $product->sku;
    $item->unit_price_snapshot = '80.00';
    $item->currency_code = 'MYR';
    $item->save();

    $salesDeduction = new InventoryTransaction;
    $salesDeduction->inventory_id = $inventory->getKey();
    $salesDeduction->user_id = null;
    $salesDeduction->order_id = $order->getKey();
    $salesDeduction->reference_number = app(InventoryTransactionReferenceGenerator::class)->generate($timestamp);
    $salesDeduction->transaction_type = 'Sales Deduction';
    $salesDeduction->movement_direction = 'OUT';
    $salesDeduction->quantity = $quantity;
    $salesDeduction->reason = null;
    $salesDeduction->idempotency_key = null;
    $salesDeduction->created_at = Carbon::instance($timestamp);
    $salesDeduction->save();

    return ['order' => $order, 'salesDeduction' => $salesDeduction];
}

test('production stock adjustment HTTP route enforces Admin and Manager authorization and rejects Staff, Viewer, and Customer', function (array $roles, bool $allowed) {
    $actor = createAuthRegressionUser($roles);
    ['product' => $product, 'inventory' => $inventory] = createAuthRegressionProductAndInventory(initialStock: 15);

    $response = $this->actingAs($actor, 'sanctum')
        ->postJson("/api/inventory/{$product->getKey()}/adjustments", [
            'quantity' => 5,
            'reason' => 'Production HTTP stock adjustment authorization check',
            'idempotency_key' => 'prod-adj-auth-'.Str::uuid(),
        ]);

    if ($allowed) {
        $response->assertCreated()
            ->assertJsonPath('data.inventory.current_stock', 20)
            ->assertJsonPath('data.transaction.transaction_type', 'Stock Adjustment');
        $this->assertDatabaseHas('inventories', ['id' => $inventory->getKey(), 'current_stock' => 20]);
        expect(InventoryTransaction::query()->where('inventory_id', $inventory->getKey())->count())->toBe(1);
    } else {
        $response->assertForbidden()
            ->assertJsonPath('error.code', 'FORBIDDEN');
        $this->assertDatabaseHas('inventories', ['id' => $inventory->getKey(), 'current_stock' => 15]);
        expect(InventoryTransaction::query()->where('inventory_id', $inventory->getKey())->count())->toBe(0);
    }
})->with([
    'Admin' => [['Admin'], true],
    'Manager' => [['Manager'], true],
    'Staff' => [['Staff'], false],
    'Viewer' => [['Viewer'], false],
    'Customer' => [['Customer'], false],
]);

test('post-cancellation cross-module authorization and field visibility remain enforced across Customer, Viewer, Staff, and Admin', function () {
    $ownerCustomer = createAuthRegressionUser(['Customer'], 'MY');
    $otherCustomer = createAuthRegressionUser(['Customer'], 'MY');
    $viewer = createAuthRegressionUser(['Viewer']);
    $staff = createAuthRegressionUser(['Staff']);
    $admin = createAuthRegressionUser(['Admin']);

    ['product' => $product, 'inventory' => $inventory] = createAuthRegressionProductAndInventory(initialStock: 0);
    ['order' => $order] = createAuthRegressionOrder($ownerCustomer, $product, $inventory, 'Pending', 'Paid', 4);

    // Owner Customer cancels own Pending order via HTTP
    $cancelResponse = $this->actingAs($ownerCustomer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/cancel", [
            'cancellation_reason' => 'Customer initiated cancellation',
        ])
        ->assertOk()
        ->assertJsonPath('data.order_status', 'Cancelled')
        ->assertJsonPath('data.shipping_address.recipient_full_name', 'Sensitive Recipient Name');

    expect($cancelResponse->json('data.items.0'))->not->toHaveKey('sku_snapshot');

    $restoration = InventoryTransaction::query()
        ->where('order_id', $order->getKey())
        ->where('transaction_type', 'Cancellation Restoration')
        ->firstOrFail();

    // 1. Owning Customer still cannot access any internal Inventory endpoint or Order status transition
    $this->actingAs($ownerCustomer, 'sanctum')->getJson('/api/inventory')->assertForbidden();
    $this->actingAs($ownerCustomer, 'sanctum')->getJson("/api/inventory/{$product->getKey()}")->assertForbidden();
    $this->actingAs($ownerCustomer, 'sanctum')->getJson("/api/inventory/transactions?product_id={$product->getKey()}")->assertForbidden();
    $this->actingAs($ownerCustomer, 'sanctum')
        ->postJson("/api/inventory/transactions/{$restoration->getKey()}/reverse", [
            'reason' => 'Customer reversal attempt',
            'idempotency_key' => 'cust-rev-'.Str::uuid(),
        ])
        ->assertForbidden();
    $this->actingAs($ownerCustomer, 'sanctum')
        ->patchJson("/api/orders/{$order->getKey()}/status", ['status' => 'Processing'])
        ->assertForbidden();

    // 2. Viewer sees cancelled Order summary only (no PII, no items, no actor IDs), can read restored inventory & history,
    //    and is denied status transition, cancellation, and manual reversal
    $viewerOrder = $this->actingAs($viewer, 'sanctum')
        ->getJson("/api/orders/{$order->getKey()}")
        ->assertOk()
        ->json('data');

    expect($viewerOrder['order_status'])->toBe('Cancelled')
        ->and($viewerOrder['cancellation_reason'])->toBe('Customer initiated cancellation')
        ->and($viewerOrder)->not->toHaveKey('customer_id')
        ->and($viewerOrder)->not->toHaveKey('cancelled_by')
        ->and($viewerOrder)->not->toHaveKey('items')
        ->and($viewerOrder)->not->toHaveKey('shipping_address');

    $this->actingAs($viewer, 'sanctum')
        ->getJson("/api/inventory/{$product->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.current_stock', 4)
        ->assertJsonMissingPath('data.cost_price')
        ->assertJsonMissingPath('data.selling_price');

    $viewerTx = $this->actingAs($viewer, 'sanctum')
        ->getJson("/api/inventory/transactions?product_id={$product->getKey()}&transaction_type=Cancellation+Restoration")
        ->assertOk()
        ->json('data.0');

    expect($viewerTx['id'])->toBe((string) $restoration->getKey())
        ->and($viewerTx)->not->toHaveKey('idempotency_key');

    $this->actingAs($viewer, 'sanctum')
        ->patchJson("/api/orders/{$order->getKey()}/status", ['status' => 'Processing'])
        ->assertForbidden();
    $this->actingAs($viewer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/cancel", ['cancellation_reason' => 'Viewer attempt'])
        ->assertForbidden();
    $this->actingAs($viewer, 'sanctum')
        ->postJson("/api/inventory/transactions/{$restoration->getKey()}/reverse", [
            'reason' => 'Viewer reversal attempt',
            'idempotency_key' => 'viewer-rev-'.Str::uuid(),
        ])
        ->assertForbidden();

    // 3. Staff sees cancelled Order items (with sku_snapshot) but NOT shipping_address, can read Inventory,
    //    and is denied status transition and manual reversal
    $staffOrder = $this->actingAs($staff, 'sanctum')
        ->getJson("/api/orders/{$order->getKey()}")
        ->assertOk()
        ->json('data');

    expect($staffOrder['items'][0]['sku_snapshot'])->toBe($product->sku)
        ->and($staffOrder)->not->toHaveKey('shipping_address');

    $this->actingAs($staff, 'sanctum')
        ->patchJson("/api/orders/{$order->getKey()}/status", ['status' => 'Processing'])
        ->assertForbidden();
    $this->actingAs($staff, 'sanctum')
        ->postJson("/api/inventory/transactions/{$restoration->getKey()}/reverse", [
            'reason' => 'Staff reversal attempt',
            'idempotency_key' => 'staff-rev-'.Str::uuid(),
        ])
        ->assertForbidden();

    // 4. Another Customer cannot discover the cancelled order in list or detail
    $otherListIds = collect($this->actingAs($otherCustomer, 'sanctum')->getJson('/api/orders')->assertOk()->json('data'))
        ->pluck('id')
        ->all();
    expect($otherListIds)->not->toContain((string) $order->getKey());

    $this->actingAs($otherCustomer, 'sanctum')
        ->getJson("/api/orders/{$order->getKey()}")
        ->assertNotFound()
        ->assertExactJson([
            'error' => [
                'code' => 'NOT_FOUND',
                'message' => 'The requested order was not found.',
            ],
        ]);

    // 5. Admin sees full detail including shipping_address and sku_snapshot
    $adminOrder = $this->actingAs($admin, 'sanctum')
        ->getJson("/api/orders/{$order->getKey()}")
        ->assertOk()
        ->json('data');

    expect($adminOrder['items'][0]['sku_snapshot'])->toBe($product->sku)
        ->and($adminOrder['shipping_address']['recipient_full_name'])->toBe('Sensitive Recipient Name');
});

test('Customer targeting another customer order in any lifecycle state receives identical 404 NOT_FOUND with zero status disclosure', function (string $status) {
    $owner = createAuthRegressionUser(['Customer'], 'MY');
    $attacker = createAuthRegressionUser(['Customer'], 'MY');
    ['product' => $product, 'inventory' => $inventory] = createAuthRegressionProductAndInventory(initialStock: 10);
    ['order' => $foreignOrder] = createAuthRegressionOrder($owner, $product, $inventory, $status, 'Paid', 2);

    $expectedNotFound = [
        'error' => [
            'code' => 'NOT_FOUND',
            'message' => 'The requested order was not found.',
        ],
    ];

    // Baseline nonexistent Order ID response
    $nonexistentShow = $this->actingAs($attacker, 'sanctum')
        ->getJson('/api/orders/999999999999')
        ->assertNotFound()
        ->json();
    $nonexistentCancel = $this->actingAs($attacker, 'sanctum')
        ->postJson('/api/orders/999999999999/cancel', ['cancellation_reason' => 'Probe nonexistent'])
        ->assertNotFound()
        ->json();

    expect($nonexistentShow)->toBe($expectedNotFound)
        ->and($nonexistentCancel)->toBe($expectedNotFound);

    // Foreign Order in Pending, Processing, Completed, or Cancelled must return byte-for-byte identical 404
    $this->actingAs($attacker, 'sanctum')
        ->getJson("/api/orders/{$foreignOrder->getKey()}")
        ->assertNotFound()
        ->assertExactJson($expectedNotFound);

    $this->actingAs($attacker, 'sanctum')
        ->postJson("/api/orders/{$foreignOrder->getKey()}/cancel", [
            'cancellation_reason' => 'Cross-customer cancellation probe',
        ])
        ->assertNotFound()
        ->assertExactJson($expectedNotFound);

    $this->assertDatabaseHas('orders', [
        'id' => $foreignOrder->getKey(),
        'order_status' => $status,
    ]);
    $this->assertDatabaseHas('inventories', [
        'id' => $inventory->getKey(),
        'current_stock' => 10,
    ]);
})->with([
    'Pending' => ['Pending'],
    'Processing' => ['Processing'],
    'Completed' => ['Completed'],
    'Cancelled' => ['Cancelled'],
]);

test('live role demotion in database immediately revokes Order and Inventory mutation and read permissions', function () {
    $customer = createAuthRegressionUser(['Customer'], 'MY');
    $actor = createAuthRegressionUser(['Admin']);

    ['product' => $product, 'inventory' => $inventory] = createAuthRegressionProductAndInventory(initialStock: 20);
    ['order' => $order] = createAuthRegressionOrder($customer, $product, $inventory, 'Pending', 'Paid', 3);

    // Create an eligible manual Stock Adjustment while actor is Admin
    $adjustment = app(StockAdjustmentService::class)->adjust(
        $actor,
        (string) $product->getKey(),
        5,
        'Initial adjustment before role demotion',
        'live-demotion-orig-'.Str::uuid(),
    );

    // Confirm Admin currently has access to Inventory read
    $this->actingAs($actor, 'sanctum')
        ->getJson("/api/inventory/{$product->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.current_stock', 25);

    // Demote Admin -> Viewer in DB (without creating a new User instance)
    $viewerRoleId = Role::query()->where('role_name', 'Viewer')->value('id');
    $actor->roles()->sync([$viewerRoleId]);

    $this->actingAs($actor, 'sanctum')
        ->patchJson("/api/orders/{$order->getKey()}/status", ['status' => 'Processing'])
        ->assertForbidden();
    $this->actingAs($actor, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/cancel", ['cancellation_reason' => 'Demoted actor cancel'])
        ->assertForbidden();
    $this->actingAs($actor, 'sanctum')
        ->postJson("/api/inventory/transactions/{$adjustment->transaction->getKey()}/reverse", [
            'reason' => 'Demoted actor reverse',
            'idempotency_key' => 'demoted-rev-'.Str::uuid(),
        ])
        ->assertForbidden();

    // Further demote Viewer -> Customer in DB; Inventory reads are now immediately revoked
    $customerRoleId = Role::query()->where('role_name', 'Customer')->value('id');
    $actor->roles()->sync([$customerRoleId]);

    $this->actingAs($actor, 'sanctum')->getJson('/api/inventory')->assertForbidden();
    $this->actingAs($actor, 'sanctum')->getJson("/api/inventory/{$product->getKey()}")->assertForbidden();
    $this->actingAs($actor, 'sanctum')->getJson('/api/inventory/transactions')->assertForbidden();

    // Confirm zero unintended state mutations occurred
    $this->assertDatabaseHas('orders', ['id' => $order->getKey(), 'order_status' => 'Pending']);
    $this->assertDatabaseHas('inventories', ['id' => $inventory->getKey(), 'current_stock' => 25]);
    expect(InventoryTransaction::query()->where('reversal_of_transaction_id', $adjustment->transaction->getKey())->count())->toBe(0);
});

test('unauthenticated requests and invalid role combinations are rejected across all eight Inventory and Order endpoints', function () {
    $customer = createAuthRegressionUser(['Customer'], 'MY');
    ['product' => $product, 'inventory' => $inventory] = createAuthRegressionProductAndInventory(initialStock: 10);
    ['order' => $order, 'salesDeduction' => $salesDeduction] = createAuthRegressionOrder($customer, $product, $inventory, 'Pending', 'Paid', 2);

    $endpoints = [
        ['GET', '/api/inventory', []],
        ['GET', "/api/inventory/{$product->getKey()}", []],
        ['GET', '/api/inventory/transactions', []],
        ['POST', "/api/inventory/transactions/{$salesDeduction->getKey()}/reverse", ['reason' => 'Unauth', 'idempotency_key' => 'unauth-rev']],
        ['GET', '/api/orders', []],
        ['GET', "/api/orders/{$order->getKey()}", []],
        ['PATCH', "/api/orders/{$order->getKey()}/status", ['status' => 'Processing']],
        ['POST', "/api/orders/{$order->getKey()}/cancel", ['cancellation_reason' => 'Unauth cancel']],
    ];

    foreach ($endpoints as [$method, $uri, $payload]) {
        $this->json($method, $uri, $payload)
            ->assertUnauthorized()
            ->assertExactJson([
                'error' => [
                    'code' => 'UNAUTHENTICATED',
                    'message' => 'Authentication required.',
                ],
            ]);
    }

    foreach ([[], ['Customer', 'Admin'], ['Staff', 'Viewer'], ['Manager', 'Staff']] as $invalidRoles) {
        $invalidUser = createAuthRegressionUser($invalidRoles);

        foreach ($endpoints as [$method, $uri, $payload]) {
            $this->actingAs($invalidUser, 'sanctum')
                ->json($method, $uri, $payload)
                ->assertForbidden()
                ->assertExactJson([
                    'error' => [
                        'code' => 'FORBIDDEN',
                        'message' => 'Forbidden.',
                    ],
                ]);
        }
    }

    $this->assertDatabaseHas('orders', ['id' => $order->getKey(), 'order_status' => 'Pending']);
    $this->assertDatabaseHas('inventories', ['id' => $inventory->getKey(), 'current_stock' => 10]);
});
