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
use App\Support\CancellationRestorationCalculator;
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

function createCancelApiUser(array $roleNames, ?string $email = null): User
{
    $user = new User;
    $user->name = 'Cancel API User '.Str::random(5);
    $user->email = $email ?? 'cancel-api-'.Str::uuid().'@example.test';
    $user->password = 'cancel-api-secret-password';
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
 * @param  list<array{stock: int, deductions: list<int>, direction?: string}>  $inventorySpecs
 */
function createCancelApiOrderFixture(
    User $customer,
    string $orderStatus = 'Pending',
    string $paymentStatus = 'Paid',
    ?string $cancellationReason = null,
    array $inventorySpecs = [['stock' => 20, 'deductions' => [5]]],
): array {
    $ts = CarbonImmutable::parse('2026-12-10 04:00:00.000000', 'UTC');

    $order = new Order;
    $order->customer_id = $customer->getKey();
    $order->cancelled_by = $orderStatus === 'Cancelled' ? $customer->getKey() : null;
    $order->order_status = $orderStatus;
    $order->payment_status = $paymentStatus;
    $order->order_currency = 'MYR';
    $order->subtotal = '120.00';
    $order->shipping_fee_snapshot = '0.00';
    $order->total = '120.00';
    $order->cancellation_reason = $cancellationReason;
    $order->created_at = Carbon::instance($ts);
    $order->updated_at = Carbon::instance($ts);
    $order->save();

    $snapshot = new OrderAddressSnapshot;
    $snapshot->order_id = $order->getKey();
    $snapshot->recipient_full_name = 'Alex Tan Recipient';
    $snapshot->contact_phone_number = '+60123456789';
    $snapshot->address_line_1 = '123 Jalan Ampang';
    $snapshot->address_line_2 = 'Unit 8-02';
    $snapshot->city_or_town = 'Kuala Lumpur';
    $snapshot->state_or_province = 'WP Kuala Lumpur';
    $snapshot->postal_code = '50450';
    $snapshot->country = 'MY';
    $snapshot->save();

    $inventories = [];
    $items = [];
    $deductions = [];

    foreach ($inventorySpecs as $idx => $spec) {
        $category = new Category;
        $category->name = 'Cancel API Category '.Str::uuid();
        $category->is_active = true;
        $category->save();

        $product = new Product;
        $product->name = 'Cancel API Product '.($idx + 1);
        $product->sku = 'CNL-API-'.Str::upper(Str::random(8));
        $product->category_id = $category->getKey();
        $product->is_active = true;
        $product->save();

        DB::table('product_prices')->insert([
            'product_id' => $product->getKey(),
            'currency_code' => 'MYR',
            'selling_price' => '60.00',
            'cost_price' => '23.45',
            'price_version' => 1,
        ]);

        $inventory = new Inventory;
        $inventory->product_id = $product->getKey();
        $inventory->current_stock = $spec['stock'];
        $inventory->save();
        $inventories[] = $inventory;

        $item = new OrderItem;
        $item->order_id = $order->getKey();
        $item->product_id = $product->getKey();
        $item->quantity = array_sum($spec['deductions']) ?: 1;
        $item->product_name_snapshot = $product->name;
        $item->sku_snapshot = $product->sku;
        $item->unit_price_snapshot = '60.00';
        $item->currency_code = 'MYR';
        $item->save();
        $items[] = $item;

        foreach ($spec['deductions'] as $qty) {
            $tx = new InventoryTransaction;
            $tx->inventory_id = $inventory->getKey();
            $tx->user_id = null;
            $tx->order_id = $order->getKey();
            $tx->reference_number = sprintf('INV-%s-%06d', $ts->format('Ymd'), random_int(100000, 999999));
            $tx->transaction_type = 'Sales Deduction';
            $tx->movement_direction = $spec['direction'] ?? 'OUT';
            $tx->quantity = $qty;
            $tx->reason = null;
            $tx->idempotency_key = null;
            $tx->created_at = Carbon::instance($ts);
            $tx->save();
            $deductions[] = $tx;
        }
    }

    return [$order, $inventories, $items, $deductions, $snapshot];
}

test('unauthenticated and visitor requests to POST order cancel return 401 UNAUTHENTICATED', function () {
    $this->postJson('/api/orders/042/cancel', ['unexpected' => 'value'])
        ->assertUnauthorized()
        ->assertExactJson([
            'error' => [
                'code' => 'UNAUTHENTICATED',
                'message' => 'Authentication required.',
            ],
        ]);
});

test('Viewer, empty role set, and invalid role combinations receive 403 FORBIDDEN before validation or order reads', function (array $roles) {
    $actor = createCancelApiUser($roles);
    $orderSelectCount = 0;

    DB::listen(function (QueryExecuted $query) use (&$orderSelectCount): void {
        $sql = strtolower($query->sql);
        if (str_starts_with(ltrim($sql), 'select') && str_contains($sql, '`orders`')) {
            $orderSelectCount++;
        }
    });

    $this->actingAs($actor, 'sanctum')
        ->postJson('/api/orders/042/cancel', ['unexpected' => 'value'])
        ->assertForbidden()
        ->assertExactJson([
            'error' => [
                'code' => 'FORBIDDEN',
                'message' => 'Forbidden.',
            ],
        ]);

    expect($orderSelectCount)->toBe(0);
})->with([
    'Viewer' => [['Viewer']],
    'Empty role set' => [[]],
    'Staff + Viewer' => [['Staff', 'Viewer']],
    'Admin + Staff' => [['Admin', 'Staff']],
    'Manager + Viewer' => [['Manager', 'Viewer']],
    'Customer + Admin' => [['Customer', 'Admin']],
    'Customer + Viewer' => [['Customer', 'Viewer']],
    'Admin + Manager + Staff' => [['Admin', 'Manager', 'Staff']],
    'Non-canonical role' => [['SuperAdmin']],
]);

test('Admin, Manager, and Admin plus Manager cancel Pending and Processing orders with HTTP 200 and full role-aware OrderResource', function (
    array $roles,
    string $initialStatus,
) {
    $customer = createCancelApiUser(['Customer'], 'hidden-cust-email@example.test');
    $actor = createCancelApiUser($roles);
    [$order, $inventories] = createCancelApiOrderFixture($customer, $initialStatus, 'Paid');

    $response = $this->actingAs($actor, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/cancel", [
            'cancellation_reason' => '  Cancelled by operations  ',
        ])
        ->assertOk();

    $data = $response->json('data');

    expect(array_keys($data))->toBe([
        'id',
        'customer_id',
        'cancelled_by',
        'order_status',
        'payment_status',
        'order_currency',
        'subtotal',
        'shipping_fee_snapshot',
        'total',
        'cancellation_reason',
        'created_at',
        'updated_at',
        'items',
        'shipping_address',
    ])
        ->and($data['id'])->toBe((string) $order->getKey())
        ->and($data['customer_id'])->toBe((string) $customer->getKey())
        ->and($data['cancelled_by'])->toBe((string) $actor->getKey())
        ->and($data['order_status'])->toBe('Cancelled')
        ->and($data['payment_status'])->toBe('Paid')
        ->and($data['cancellation_reason'])->toBe('Cancelled by operations')
        ->and($data['items'][0])->toHaveKey('sku_snapshot')
        ->and($data['shipping_address']['recipient_full_name'])->toBe('Alex Tan Recipient')
        ->and($response->getContent())->not->toContain('hidden-cust-email@example.test')
        ->and($response->getContent())->not->toContain('23.45');

    $this->assertDatabaseHas('inventories', ['id' => $inventories[0]->getKey(), 'current_stock' => 25]);
})->with([
    'Admin cancels Pending' => [['Admin'], 'Pending'],
    'Manager cancels Pending' => [['Manager'], 'Pending'],
    'Admin + Manager cancels Processing' => [['Admin', 'Manager'], 'Processing'],
]);

test('Staff cancels Processing order returning HTTP 200 with item sku_snapshot, no shipping address, and zero address queries', function () {
    $customer = createCancelApiUser(['Customer']);
    $staff = createCancelApiUser(['Staff']);
    [$order, $inventories] = createCancelApiOrderFixture($customer, 'Processing', 'Paid');

    $addressQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$addressQueries): void {
        if (str_contains(strtolower($query->sql), '`order_address_snapshots`')) {
            $addressQueries[] = $query->sql;
        }
    });

    $response = $this->actingAs($staff, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/cancel", [
            'cancellation_reason' => 'Warehouse stock issue',
        ])
        ->assertOk();

    $data = $response->json('data');

    expect(array_keys($data))->toBe([
        'id',
        'customer_id',
        'cancelled_by',
        'order_status',
        'payment_status',
        'order_currency',
        'subtotal',
        'shipping_fee_snapshot',
        'total',
        'cancellation_reason',
        'created_at',
        'updated_at',
        'items',
    ])
        ->and($data['order_status'])->toBe('Cancelled')
        ->and($data['cancelled_by'])->toBe((string) $staff->getKey())
        ->and($data['payment_status'])->toBe('Paid')
        ->and($data['items'][0])->toHaveKey('sku_snapshot')
        ->and($data)->not->toHaveKey('shipping_address')
        ->and($addressQueries)->toBe([])
        ->and($response->getContent())->not->toContain('Alex Tan Recipient');

    $this->assertDatabaseHas('inventories', ['id' => $inventories[0]->getKey(), 'current_stock' => 25]);
});

test('Customer cancels own Pending order returning HTTP 200 with shipping address and without sku_snapshot', function () {
    $customer = createCancelApiUser(['Customer'], 'own-cancel-email@example.test');
    [$order, $inventories] = createCancelApiOrderFixture($customer, 'Pending', 'Unpaid');

    $response = $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/cancel?cancellation_reason=Query+Ignored", [
            'cancellation_reason' => '  Customer requested cancellation before fulfilment  ',
        ])
        ->assertOk();

    $data = $response->json('data');

    expect($data['order_status'])->toBe('Cancelled')
        ->and($data['cancelled_by'])->toBe((string) $customer->getKey())
        ->and($data['cancellation_reason'])->toBe('Customer requested cancellation before fulfilment')
        ->and($data['payment_status'])->toBe('Unpaid')
        ->and($data['shipping_address']['recipient_full_name'])->toBe('Alex Tan Recipient')
        ->and($data['items'][0])->not->toHaveKey('sku_snapshot')
        ->and($response->getContent())->not->toContain('own-cancel-email@example.test')
        ->and($response->getContent())->not->toContain('23.45');

    $this->assertDatabaseHas('inventories', ['id' => $inventories[0]->getKey(), 'current_stock' => 25]);
});

test('ownership and status error mappings return exact 404 and 409 API error responses', function () {
    $customerA = createCancelApiUser(['Customer']);
    $customerB = createCancelApiUser(['Customer']);
    $admin = createCancelApiUser(['Admin']);

    [$otherOrder] = createCancelApiOrderFixture($customerB, 'Pending', 'Paid');
    [$ownProcessing] = createCancelApiOrderFixture($customerA, 'Processing', 'Paid');
    [$completedOrder] = createCancelApiOrderFixture($customerA, 'Completed', 'Paid');
    [$cancelledOrder] = createCancelApiOrderFixture($customerA, 'Cancelled', 'Unpaid', 'Previously cancelled');

    // Customer cancelling another Customer's Order -> 404 NOT_FOUND
    $this->actingAs($customerA, 'sanctum')
        ->postJson("/api/orders/{$otherOrder->getKey()}/cancel", [
            'cancellation_reason' => 'Not my order',
        ])
        ->assertNotFound()
        ->assertExactJson([
            'error' => [
                'code' => 'NOT_FOUND',
                'message' => 'The requested order was not found.',
            ],
        ]);

    // Customer cancelling own Processing Order -> 409 ORDER_CANCELLATION_NOT_ALLOWED
    $this->actingAs($customerA, 'sanctum')
        ->postJson("/api/orders/{$ownProcessing->getKey()}/cancel", [
            'cancellation_reason' => 'Too late to cancel',
        ])
        ->assertStatus(409)
        ->assertExactJson([
            'error' => [
                'code' => 'ORDER_CANCELLATION_NOT_ALLOWED',
                'message' => 'This order cannot be cancelled.',
            ],
        ]);

    // Completed Order -> 409 ORDER_CANCELLATION_NOT_ALLOWED
    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/orders/{$completedOrder->getKey()}/cancel", [
            'cancellation_reason' => 'Cannot cancel completed',
        ])
        ->assertStatus(409)
        ->assertExactJson([
            'error' => [
                'code' => 'ORDER_CANCELLATION_NOT_ALLOWED',
                'message' => 'This order cannot be cancelled.',
            ],
        ]);

    // Already Cancelled Order -> 409 ORDER_ALREADY_CANCELLED
    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/orders/{$cancelledOrder->getKey()}/cancel", [
            'cancellation_reason' => 'Duplicate cancel',
        ])
        ->assertStatus(409)
        ->assertExactJson([
            'error' => [
                'code' => 'ORDER_ALREADY_CANCELLED',
                'message' => 'This order has already been cancelled.',
            ],
        ]);

    // Nonexistent valid canonical Order IDs including max unsigned BIGINT -> 404 NOT_FOUND
    foreach (['999999999999999999', '18446744073709551615'] as $missingId) {
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/orders/{$missingId}/cancel", [
                'cancellation_reason' => 'Missing order',
            ])
            ->assertNotFound()
            ->assertExactJson([
                'error' => [
                    'code' => 'NOT_FOUND',
                    'message' => 'The requested order was not found.',
                ],
            ]);
    }
});

test('request validation rejects invalid cancellation_reason, unknown fields, query-string injection, and malformed orderId with 422 VALIDATION_ERROR', function (
    string $uri,
    array $payload,
    string $expectedErrorKey,
) {
    $admin = createCancelApiUser(['Admin']);

    $this->actingAs($admin, 'sanctum')
        ->postJson($uri, $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure([
            'error' => ['code', 'message', 'errors' => [$expectedErrorKey]],
        ]);
})->with([
    'missing cancellation_reason' => ['/api/orders/42/cancel', [], 'cancellation_reason'],
    'empty cancellation_reason' => ['/api/orders/42/cancel', ['cancellation_reason' => ''], 'cancellation_reason'],
    'whitespace-only cancellation_reason' => ['/api/orders/42/cancel', ['cancellation_reason' => " \t\n "], 'cancellation_reason'],
    'non-string int cancellation_reason' => ['/api/orders/42/cancel', ['cancellation_reason' => 123], 'cancellation_reason'],
    'non-string bool cancellation_reason' => ['/api/orders/42/cancel', ['cancellation_reason' => true], 'cancellation_reason'],
    'non-string array cancellation_reason' => ['/api/orders/42/cancel', ['cancellation_reason' => ['a']], 'cancellation_reason'],
    'null cancellation_reason' => ['/api/orders/42/cancel', ['cancellation_reason' => null], 'cancellation_reason'],
    'cancellation_reason exceeding 500 chars' => ['/api/orders/42/cancel', ['cancellation_reason' => str_repeat('a', 501)], 'cancellation_reason'],
    'unknown field reason' => ['/api/orders/42/cancel', ['cancellation_reason' => 'Valid', 'reason' => 'Wrong field'], 'reason'],
    'unknown field payment_status' => ['/api/orders/42/cancel', ['cancellation_reason' => 'Valid', 'payment_status' => 'Failed'], 'payment_status'],
    'unknown field idempotency_key' => ['/api/orders/42/cancel', ['cancellation_reason' => 'Valid', 'idempotency_key' => 'k-1'], 'idempotency_key'],
    'query string cancellation_reason injection' => ['/api/orders/42/cancel?cancellation_reason=Injected', [], 'cancellation_reason'],
    'zero orderId' => ['/api/orders/0/cancel', ['cancellation_reason' => 'Valid'], 'orderId'],
    'leading-zeros zero orderId' => ['/api/orders/000/cancel', ['cancellation_reason' => 'Valid'], 'orderId'],
    'leading-zero orderId' => ['/api/orders/042/cancel', ['cancellation_reason' => 'Valid'], 'orderId'],
    'negative orderId' => ['/api/orders/-5/cancel', ['cancellation_reason' => 'Valid'], 'orderId'],
    'decimal orderId' => ['/api/orders/1.5/cancel', ['cancellation_reason' => 'Valid'], 'orderId'],
    'non-numeric orderId' => ['/api/orders/abc/cancel', ['cancellation_reason' => 'Valid'], 'orderId'],
    'BIGINT overflow orderId' => ['/api/orders/18446744073709551616/cancel', ['cancellation_reason' => 'Valid'], 'orderId'],
]);

test('missing JSON body, non-JSON request, malformed JSON, and JSON arrays return 422 VALIDATION_ERROR', function () {
    $admin = createCancelApiUser(['Admin']);
    $customer = createCancelApiUser(['Customer']);
    [$order] = createCancelApiOrderFixture($customer, 'Pending', 'Paid');

    // Non-JSON form request
    $this->actingAs($admin, 'sanctum')
        ->post("/api/orders/{$order->getKey()}/cancel", ['cancellation_reason' => 'Form reason'], [
            'Accept' => 'application/json',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['code', 'message', 'errors' => ['body']]]);

    // Missing JSON body (empty raw body)
    $this->actingAs($admin, 'sanctum')
        ->call('POST', "/api/orders/{$order->getKey()}/cancel", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], '')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['code', 'message', 'errors' => ['body']]]);

    // Malformed JSON
    $this->actingAs($admin, 'sanctum')
        ->call('POST', "/api/orders/{$order->getKey()}/cancel", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], '{"cancellation_reason": ')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['code', 'message', 'errors' => ['body']]]);

    // JSON array instead of object
    $this->actingAs($admin, 'sanctum')
        ->call('POST', "/api/orders/{$order->getKey()}/cancel", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], '["Reason"]')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['code', 'message', 'errors' => ['body']]]);

    $this->assertDatabaseHas('orders', ['id' => $order->getKey(), 'order_status' => 'Pending']);
});

test('HTTP cancellation restores multiple deductions across same and multiple inventories atomically, preserves payment and snapshots, and rejects repeat cancel', function () {
    $customer = createCancelApiUser(['Customer']);
    $admin = createCancelApiUser(['Admin']);
    [$order, $inventories, $items, $deductions, $snapshot] = createCancelApiOrderFixture(
        customer: $customer,
        orderStatus: 'Processing',
        paymentStatus: 'Paid',
        inventorySpecs: [
            ['stock' => 10, 'deductions' => [4, 6]],
            ['stock' => 25, 'deductions' => [7]],
        ],
    );

    $item0Before = (array) DB::table('order_items')->where('id', $items[0]->getKey())->first();
    $item1Before = (array) DB::table('order_items')->where('id', $items[1]->getKey())->first();
    $snapshotBefore = (array) DB::table('order_address_snapshots')->where('id', $snapshot->getKey())->first();

    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/cancel", [
            'cancellation_reason' => 'Multi-inventory atomic cancellation',
        ])
        ->assertOk()
        ->assertJsonPath('data.order_status', 'Cancelled')
        ->assertJsonPath('data.payment_status', 'Paid');

    // Inventory 0: 10 + 4 + 6 = 20; Inventory 1: 25 + 7 = 32
    $this->assertDatabaseHas('inventories', ['id' => $inventories[0]->getKey(), 'current_stock' => 20]);
    $this->assertDatabaseHas('inventories', ['id' => $inventories[1]->getKey(), 'current_stock' => 32]);

    $restorations = InventoryTransaction::query()
        ->where('order_id', $order->getKey())
        ->where('transaction_type', 'Cancellation Restoration')
        ->orderBy('restores_transaction_id')
        ->get();

    expect($restorations)->toHaveCount(3);
    foreach ($restorations as $index => $restoration) {
        $orig = $deductions[$index];
        expect((string) $restoration->restores_transaction_id)->toBe((string) $orig->getKey())
            ->and((string) $restoration->inventory_id)->toBe((string) $orig->inventory_id)
            ->and($restoration->movement_direction)->toBe('IN')
            ->and($restoration->quantity)->toBe($orig->quantity)
            ->and($restoration->user_id)->toBeNull()
            ->and($restoration->idempotency_key)->toBeNull()
            ->and($restoration->reversal_of_transaction_id)->toBeNull()
            ->and($restoration->reason)->toBe('Multi-inventory atomic cancellation')
            ->and($restoration->reference_number)->toMatch('/\AINV-\d{8}-\d{6}\z/');
    }

    // OrderItems and Address Snapshot untouched
    expect((array) DB::table('order_items')->where('id', $items[0]->getKey())->first())->toBe($item0Before)
        ->and((array) DB::table('order_items')->where('id', $items[1]->getKey())->first())->toBe($item1Before)
        ->and((array) DB::table('order_address_snapshots')->where('id', $snapshot->getKey())->first())->toBe($snapshotBefore);

    // Repeating cancellation fails with 409 ORDER_ALREADY_CANCELLED and creates zero duplicate restorations
    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/cancel", [
            'cancellation_reason' => 'Repeat cancellation',
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'ORDER_ALREADY_CANCELLED');

    $this->assertDatabaseHas('inventories', ['id' => $inventories[0]->getKey(), 'current_stock' => 20]);
    $this->assertDatabaseHas('inventories', ['id' => $inventories[1]->getKey(), 'current_stock' => 32]);
    expect(DB::table('inventory_transactions')->where('order_id', $order->getKey())->where('transaction_type', 'Cancellation Restoration')->count())->toBe(3);
});

test('stock capacity overflow and anomalous restoration data fail closed with safe 409 errors and full rollback', function () {
    $customer = createCancelApiUser(['Customer']);
    $admin = createCancelApiUser(['Admin']);

    // 1. Capacity overflow on second inventory rolls back first inventory and Order status
    [$overflowOrder, $overflowInvs] = createCancelApiOrderFixture(
        customer: $customer,
        orderStatus: 'Pending',
        paymentStatus: 'Paid',
        inventorySpecs: [
            ['stock' => 15, 'deductions' => [5]],
            ['stock' => CancellationRestorationCalculator::MAX_UNSIGNED_INT, 'deductions' => [1]],
        ],
    );

    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/orders/{$overflowOrder->getKey()}/cancel", [
            'cancellation_reason' => 'Overflow test',
        ])
        ->assertStatus(409)
        ->assertExactJson([
            'error' => [
                'code' => 'STOCK_CAPACITY_EXCEEDED',
                'message' => 'The resulting inventory stock exceeds the maximum supported capacity.',
            ],
        ]);

    $this->assertDatabaseHas('orders', ['id' => $overflowOrder->getKey(), 'order_status' => 'Pending', 'cancelled_by' => null]);
    $this->assertDatabaseHas('inventories', ['id' => $overflowInvs[0]->getKey(), 'current_stock' => 15]);
    $this->assertDatabaseHas('inventories', ['id' => $overflowInvs[1]->getKey(), 'current_stock' => CancellationRestorationCalculator::MAX_UNSIGNED_INT]);
    expect(DB::table('inventory_transactions')->where('order_id', $overflowOrder->getKey())->where('transaction_type', 'Cancellation Restoration')->count())->toBe(0);

    // 2. Pre-existing restoration anomaly -> 409 INVENTORY_RESTORATION_CONFLICT (fail closed, no leakage)
    [$anomalyOrder, $anomalyInvs, , $anomalyDeductions] = createCancelApiOrderFixture($customer, 'Pending', 'Paid');
    $now = CarbonImmutable::now('UTC');
    $existingRest = new InventoryTransaction;
    $existingRest->inventory_id = $anomalyInvs[0]->getKey();
    $existingRest->user_id = null;
    $existingRest->order_id = $anomalyOrder->getKey();
    $existingRest->reference_number = sprintf('INV-%s-%06d', $now->format('Ymd'), random_int(100000, 999999));
    $existingRest->transaction_type = 'Cancellation Restoration';
    $existingRest->movement_direction = 'IN';
    $existingRest->quantity = 5;
    $existingRest->reason = 'Corrupt pre-existing restoration';
    $existingRest->restores_transaction_id = $anomalyDeductions[0]->getKey();
    $existingRest->created_at = Carbon::instance($now);
    $existingRest->save();

    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/orders/{$anomalyOrder->getKey()}/cancel", [
            'cancellation_reason' => 'Should fail closed',
        ])
        ->assertStatus(409)
        ->assertExactJson([
            'error' => [
                'code' => 'INVENTORY_RESTORATION_CONFLICT',
                'message' => 'Order inventory restoration could not be completed due to inconsistent transaction state.',
            ],
        ]);

    $this->assertDatabaseHas('orders', ['id' => $anomalyOrder->getKey(), 'order_status' => 'Pending']);
    $this->assertDatabaseHas('inventories', ['id' => $anomalyInvs[0]->getKey(), 'current_stock' => 20]);

    // 3. Invalid source deduction direction ('IN') -> 409 INVENTORY_RESTORATION_INVALID (fail closed, no leakage)
    [$badDirOrder, $badDirInvs] = createCancelApiOrderFixture(
        customer: $customer,
        orderStatus: 'Pending',
        paymentStatus: 'Paid',
        inventorySpecs: [
            ['stock' => 20, 'deductions' => [4], 'direction' => 'IN'],
        ],
    );

    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/orders/{$badDirOrder->getKey()}/cancel", [
            'cancellation_reason' => 'Should fail closed on bad direction',
        ])
        ->assertStatus(409)
        ->assertExactJson([
            'error' => [
                'code' => 'INVENTORY_RESTORATION_INVALID',
                'message' => 'Order inventory restoration could not be completed due to invalid transaction state.',
            ],
        ]);

    $this->assertDatabaseHas('orders', ['id' => $badDirOrder->getKey(), 'order_status' => 'Pending']);
    $this->assertDatabaseHas('inventories', ['id' => $badDirInvs[0]->getKey(), 'current_stock' => 20]);
});

test('HTTP cancellation fails closed with 409 INVENTORY_RESTORATION_INVALID when OrderItems are missing required Sales Deductions', function () {
    $customer = createCancelApiUser(['Customer']);
    $admin = createCancelApiUser(['Admin']);

    // 1. Order with OrderItem and zero Sales Deductions -> 409 INVENTORY_RESTORATION_INVALID
    [$missingAllOrder, $missingAllInvs, , $missingAllDeductions] = createCancelApiOrderFixture(
        customer: $customer,
        orderStatus: 'Pending',
        paymentStatus: 'Paid',
        inventorySpecs: [['stock' => 18, 'deductions' => [4]]],
    );
    DB::table('inventory_transactions')->where('id', $missingAllDeductions[0]->getKey())->delete();

    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/orders/{$missingAllOrder->getKey()}/cancel", [
            'cancellation_reason' => 'Cancel order missing all sales deductions',
        ])
        ->assertStatus(409)
        ->assertExactJson([
            'error' => [
                'code' => 'INVENTORY_RESTORATION_INVALID',
                'message' => 'Order inventory restoration could not be completed due to invalid transaction state.',
            ],
        ]);

    $this->assertDatabaseHas('orders', [
        'id' => $missingAllOrder->getKey(),
        'order_status' => 'Pending',
        'cancelled_by' => null,
        'cancellation_reason' => null,
    ]);
    $this->assertDatabaseHas('inventories', ['id' => $missingAllInvs[0]->getKey(), 'current_stock' => 18]);
    expect(DB::table('inventory_transactions')
        ->where('order_id', $missingAllOrder->getKey())
        ->where('transaction_type', 'Cancellation Restoration')
        ->count())->toBe(0);

    // 2. Multi-item Order missing 1 of 2 Sales Deductions -> 409 INVENTORY_RESTORATION_INVALID, zero partial changes
    [$partialOrder, $partialInvs, , $partialDeductions] = createCancelApiOrderFixture(
        customer: $customer,
        orderStatus: 'Processing',
        paymentStatus: 'Paid',
        inventorySpecs: [
            ['stock' => 10, 'deductions' => [3]],
            ['stock' => 25, 'deductions' => [5]],
        ],
    );
    DB::table('inventory_transactions')->where('id', $partialDeductions[1]->getKey())->delete();

    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/orders/{$partialOrder->getKey()}/cancel", [
            'cancellation_reason' => 'Cancel order missing second sales deduction',
        ])
        ->assertStatus(409)
        ->assertExactJson([
            'error' => [
                'code' => 'INVENTORY_RESTORATION_INVALID',
                'message' => 'Order inventory restoration could not be completed due to invalid transaction state.',
            ],
        ]);

    $this->assertDatabaseHas('orders', [
        'id' => $partialOrder->getKey(),
        'order_status' => 'Processing',
        'cancelled_by' => null,
        'cancellation_reason' => null,
    ]);
    $this->assertDatabaseHas('inventories', ['id' => $partialInvs[0]->getKey(), 'current_stock' => 10]);
    $this->assertDatabaseHas('inventories', ['id' => $partialInvs[1]->getKey(), 'current_stock' => 25]);
    expect(DB::table('inventory_transactions')
        ->where('order_id', $partialOrder->getKey())
        ->where('transaction_type', 'Cancellation Restoration')
        ->count())->toBe(0);
});
