<?php

use App\Http\Resources\OrderResource;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\OrderAddressSnapshot;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    DB::beginTransaction();

    foreach (['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'] as $roleName) {
        Role::query()->firstOrCreate(['role_name' => $roleName]);
    }

    DB::table('currencies')->insertOrIgnore([
        ['currency_code' => 'MYR', 'currency_name' => 'Malaysian Ringgit'],
        ['currency_code' => 'SGD', 'currency_name' => 'Singapore Dollar'],
        ['currency_code' => 'USD', 'currency_name' => 'US Dollar'],
    ]);
});

afterEach(function () {
    DB::rollBack();
});

function createOrderQueryTestUser(array $roleNames, ?string $email = null): User
{
    $user = new User;
    $user->name = 'Order Query User '.Str::random(5);
    $user->email = $email ?? 'order-query-'.Str::uuid().'@example.test';
    $user->password = 'super-secret-password-value';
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

function createOrderQueryTestProduct(bool $withInventory = true): Product
{
    $category = new Category;
    $category->name = 'Order Query Category '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->name = 'Order Query Product '.Str::random(5);
    $product->sku = 'ORD-QRY-'.Str::upper(Str::random(8));
    $product->category_id = $category->getKey();
    $product->is_active = true;
    $product->save();

    DB::table('product_prices')->insert([
        'product_id' => $product->getKey(),
        'currency_code' => 'MYR',
        'selling_price' => '100.00',
        'cost_price' => '42.75',
        'price_version' => 1,
    ]);

    if ($withInventory) {
        $inventory = new Inventory;
        $inventory->product_id = $product->getKey();
        $inventory->current_stock = 20;
        $inventory->save();
    }

    return $product;
}

function createOrderQueryFixture(
    User $customer,
    ?User $cancelledBy = null,
    string $orderStatus = 'Pending',
    string $paymentStatus = 'Unpaid',
    string $currency = 'MYR',
    string $subtotal = '100.00',
    string $shippingFee = '0.00',
    string $total = '100.00',
    ?string $cancellationReason = null,
    ?CarbonImmutable $createdAt = null,
    ?CarbonImmutable $updatedAt = null,
    bool $withAddress = true,
    int $itemCount = 1,
    ?Product $product = null,
): Order {
    $created = $createdAt ?? CarbonImmutable::now('UTC');
    $updated = $updatedAt ?? $created;

    $order = new Order;
    $order->customer_id = $customer->getKey();
    $order->cancelled_by = $cancelledBy?->getKey();
    $order->order_status = $orderStatus;
    $order->payment_status = $paymentStatus;
    $order->order_currency = $currency;
    $order->subtotal = $subtotal;
    $order->shipping_fee_snapshot = $shippingFee;
    $order->total = $total;
    $order->cancellation_reason = $cancellationReason;
    $order->created_at = Carbon::instance($created);
    $order->updated_at = Carbon::instance($updated);
    $order->save();

    $itemProduct = $product ?? createOrderQueryTestProduct();

    for ($i = 1; $i <= $itemCount; $i++) {
        $item = new OrderItem;
        $item->order_id = $order->getKey();
        $item->product_id = $itemProduct->getKey();
        $item->quantity = $i;
        $item->product_name_snapshot = "Snapshot Product #{$i}";
        $item->sku_snapshot = "SECRET-SKU-{$i}";
        $item->unit_price_snapshot = '50.00';
        $item->currency_code = $currency;
        $item->save();
    }

    if ($withAddress) {
        $snapshot = new OrderAddressSnapshot;
        $snapshot->order_id = $order->getKey();
        $snapshot->recipient_full_name = 'Alex Tan Recipient';
        $snapshot->contact_phone_number = '+60129998888';
        $snapshot->address_line_1 = '88 Jalan Bukit Bintang';
        $snapshot->address_line_2 = 'Unit 12-03';
        $snapshot->city_or_town = 'Kuala Lumpur';
        $snapshot->state_or_province = 'WP Kuala Lumpur';
        $snapshot->postal_code = '55100';
        $snapshot->country = 'MY';
        $snapshot->save();
    }

    return $order;
}

test('unauthenticated and visitor requests to order list and detail return 401 UNAUTHENTICATED', function () {
    $this->getJson('/api/orders?unknown=1')
        ->assertUnauthorized()
        ->assertExactJson([
            'error' => [
                'code' => 'UNAUTHENTICATED',
                'message' => 'Authentication required.',
            ],
        ]);

    $this->getJson('/api/orders/042')
        ->assertUnauthorized()
        ->assertExactJson([
            'error' => [
                'code' => 'UNAUTHENTICATED',
                'message' => 'Authentication required.',
            ],
        ]);
});

test('empty role set and invalid role combinations are denied 403 FORBIDDEN on list and detail before validation or order reads', function (array $roles) {
    $user = createOrderQueryTestUser($roles);
    $orderSelectCount = 0;

    DB::listen(function (QueryExecuted $query) use (&$orderSelectCount): void {
        $sql = strtolower($query->sql);
        if (str_starts_with(ltrim($sql), 'select') && str_contains($sql, '`orders`')) {
            $orderSelectCount++;
        }
    });

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/orders?unknown=1&page=0')
        ->assertForbidden()
        ->assertExactJson([
            'error' => [
                'code' => 'FORBIDDEN',
                'message' => 'Forbidden.',
            ],
        ]);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/orders/042')
        ->assertForbidden()
        ->assertExactJson([
            'error' => [
                'code' => 'FORBIDDEN',
                'message' => 'Forbidden.',
            ],
        ]);

    expect($orderSelectCount)->toBe(0);
})->with([
    'Empty role set' => [[]],
    'Staff + Viewer' => [['Staff', 'Viewer']],
    'Admin + Staff' => [['Admin', 'Staff']],
    'Manager + Viewer' => [['Manager', 'Viewer']],
    'Customer + Admin' => [['Customer', 'Admin']],
    'Customer + Viewer' => [['Customer', 'Viewer']],
    'Admin + Manager + Staff' => [['Admin', 'Manager', 'Staff']],
    'Non-canonical role' => [['SuperAdmin']],
]);

test('Admin, Manager, Admin plus Manager, and Staff can list all orders with approved list fields and no shipping address or PII', function (array $roles) {
    $customerA = createOrderQueryTestUser(['Customer'], 'cust-a-secret@example.test');
    $customerB = createOrderQueryTestUser(['Customer'], 'cust-b-secret@example.test');
    $staffCanceller = createOrderQueryTestUser(['Staff']);

    $orderA = createOrderQueryFixture(
        customer: $customerA,
        createdAt: CarbonImmutable::parse('2026-12-10 01:00:00.000001', 'UTC'),
    );
    $orderB = createOrderQueryFixture(
        customer: $customerB,
        cancelledBy: $staffCanceller,
        orderStatus: 'Cancelled',
        paymentStatus: 'Paid',
        cancellationReason: 'Out of operational window',
        createdAt: CarbonImmutable::parse('2026-12-10 02:00:00.123456', 'UTC'),
    );

    // Insert a payment attempt and saved address to confirm neither leaks into order list.
    DB::table('payment_attempts')->insert([
        'order_id' => $orderB->getKey(),
        'idempotency_key' => 'secret-pay-idem-001',
        'method' => 'card',
        'attempt_status' => 'Paid',
        'attempted_at' => '2026-12-10 02:00:01.000000',
        'failure_reason' => null,
        'success_confirmed_at' => '2026-12-10 02:00:02.000000',
    ]);
    DB::table('saved_addresses')->insert([
        'user_id' => $customerB->getKey(),
        'recipient_full_name' => 'Secret Saved Address Name',
        'contact_phone_number' => '+60190000000',
        'address_line_1' => '99 Secret Saved Street',
        'address_line_2' => null,
        'city_or_town' => 'Penang',
        'state_or_province' => 'Penang',
        'postal_code' => '10000',
        'country' => 'MY',
        'is_default' => true,
    ]);

    $actor = createOrderQueryTestUser($roles);
    $response = $this->actingAs($actor, 'sanctum')
        ->getJson('/api/orders?per_page=100')
        ->assertOk();

    $itemsById = collect($response->json('data'))->keyBy('id');

    expect($itemsById->has((string) $orderA->getKey()))->toBeTrue()
        ->and($itemsById->has((string) $orderB->getKey()))->toBeTrue();

    $rowB = $itemsById->get((string) $orderB->getKey());
    expect(array_keys($rowB))->toBe([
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
    ])
        ->and($rowB['id'])->toBe((string) $orderB->getKey())
        ->and($rowB['customer_id'])->toBe((string) $customerB->getKey())
        ->and($rowB['cancelled_by'])->toBe((string) $staffCanceller->getKey())
        ->and($rowB['created_at'])->toBe('2026-12-10T02:00:00.123456Z')
        ->and($rowB)->not->toHaveKey('shipping_address')
        ->and($rowB)->not->toHaveKey('items')
        ->and($rowB)->not->toHaveKey('sku_snapshot')
        ->and($rowB)->not->toHaveKey('cost_price')
        ->and($rowB)->not->toHaveKey('payment_attempts')
        ->and($response->getContent())->not->toContain('cust-a-secret@example.test')
        ->and($response->getContent())->not->toContain('cust-b-secret@example.test')
        ->and($response->getContent())->not->toContain('88 Jalan Bukit Bintang')
        ->and($response->getContent())->not->toContain('Secret Saved Address Name')
        ->and($response->getContent())->not->toContain('secret-pay-idem-001')
        ->and($response->getContent())->not->toContain('SECRET-SKU-1')
        ->and($response->getContent())->not->toContain('42.75');
})->with([
    'Admin' => [['Admin']],
    'Manager' => [['Manager']],
    'Admin + Manager' => [['Admin', 'Manager']],
    'Staff' => [['Staff']],
]);

test('Viewer can list all orders but receives only approved basic fields without customer_id, cancelled_by, items, or shipping address', function () {
    $customer = createOrderQueryTestUser(['Customer'], 'viewer-hidden-email@example.test');
    $canceller = createOrderQueryTestUser(['Admin']);
    $order = createOrderQueryFixture(
        customer: $customer,
        cancelledBy: $canceller,
        orderStatus: 'Cancelled',
        cancellationReason: 'Customer changed mind',
        createdAt: CarbonImmutable::parse('2026-12-10 03:00:00.500000', 'UTC'),
    );

    $viewer = createOrderQueryTestUser(['Viewer']);
    $response = $this->actingAs($viewer, 'sanctum')
        ->getJson('/api/orders?per_page=100')
        ->assertOk();

    $row = collect($response->json('data'))->firstWhere('id', (string) $order->getKey());
    expect($row)->not->toBeNull()
        ->and(array_keys($row))->toBe([
            'id',
            'order_status',
            'payment_status',
            'order_currency',
            'subtotal',
            'shipping_fee_snapshot',
            'total',
            'cancellation_reason',
            'created_at',
            'updated_at',
        ])
        ->and($row)->not->toHaveKey('customer_id')
        ->and($row)->not->toHaveKey('cancelled_by')
        ->and($row)->not->toHaveKey('shipping_address')
        ->and($row)->not->toHaveKey('items')
        ->and($response->getContent())->not->toContain('viewer-hidden-email@example.test')
        ->and($response->getContent())->not->toContain('Alex Tan Recipient');
});

test('Customer lists only their own orders and cannot infer other customers orders through pagination or totals', function () {
    $customerA = createOrderQueryTestUser(['Customer']);
    $customerB = createOrderQueryTestUser(['Customer']);
    $customerEmpty = createOrderQueryTestUser(['Customer']);

    $orderA1 = createOrderQueryFixture($customerA, createdAt: CarbonImmutable::parse('2026-12-10 04:00:00.000001', 'UTC'));
    $orderA2 = createOrderQueryFixture($customerA, createdAt: CarbonImmutable::parse('2026-12-10 04:01:00.000001', 'UTC'));
    createOrderQueryFixture($customerB, createdAt: CarbonImmutable::parse('2026-12-10 04:02:00.000001', 'UTC'));
    createOrderQueryFixture($customerB, createdAt: CarbonImmutable::parse('2026-12-10 04:03:00.000001', 'UTC'));
    createOrderQueryFixture($customerB, createdAt: CarbonImmutable::parse('2026-12-10 04:04:00.000001', 'UTC'));

    $responseA = $this->actingAs($customerA, 'sanctum')
        ->getJson('/api/orders')
        ->assertOk();

    expect($responseA->json('meta'))->toBe([
        'current_page' => 1,
        'per_page' => 20,
        'total' => 2,
        'last_page' => 1,
    ])
        ->and(array_column($responseA->json('data'), 'id'))->toBe([
            (string) $orderA2->getKey(),
            (string) $orderA1->getKey(),
        ])
        ->and($responseA->json('data.0'))->not->toHaveKey('shipping_address')
        ->and($responseA->json('data.0'))->not->toHaveKey('items')
        ->and($responseA->json('data.0.customer_id'))->toBe((string) $customerA->getKey());

    // Customer with zero orders sees completely empty collection and total 0 regardless of other customers' orders.
    $responseEmpty = $this->actingAs($customerEmpty, 'sanctum')
        ->getJson('/api/orders')
        ->assertOk();

    expect($responseEmpty->json())->toBe([
        'data' => [],
        'meta' => [
            'current_page' => 1,
            'per_page' => 20,
            'total' => 0,
            'last_page' => 1,
        ],
    ]);
});

test('order list supports default/custom pagination, ordering by created_at DESC then id DESC, out-of-range page preservation, and avoids N+1 queries', function () {
    $customer = createOrderQueryTestUser(['Customer']);
    $sharedProduct = createOrderQueryTestProduct();

    $sameTimestamp = CarbonImmutable::parse('2026-12-10 05:00:00.123456', 'UTC');
    $older = createOrderQueryFixture($customer, createdAt: CarbonImmutable::parse('2026-12-10 04:59:59.999999', 'UTC'), product: $sharedProduct);
    $tieLowerId = createOrderQueryFixture($customer, createdAt: $sameTimestamp, product: $sharedProduct);
    $tieHigherId = createOrderQueryFixture($customer, createdAt: $sameTimestamp, product: $sharedProduct);
    $newest = createOrderQueryFixture($customer, createdAt: CarbonImmutable::parse('2026-12-10 05:00:00.123457', 'UTC'), product: $sharedProduct);

    for ($i = 1; $i <= 20; $i++) {
        createOrderQueryFixture(
            customer: $customer,
            createdAt: CarbonImmutable::parse('2026-12-09 08:00:00.000000', 'UTC')->addSeconds($i),
            product: $sharedProduct,
        );
    }

    $selectQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$selectQueries): void {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $selectQueries[] = strtolower($query->sql);
        }
    });

    $defaultPage = $this->actingAs($customer, 'sanctum')
        ->getJson('/api/orders')
        ->assertOk();

    $itemOrAddressQueries = array_filter(
        $selectQueries,
        static fn (string $sql): bool => str_contains($sql, '`order_items`') || str_contains($sql, '`order_address_snapshots`'),
    );

    expect(count($selectQueries))->toBeLessThanOrEqual(6)
        ->and($itemOrAddressQueries)->toBe([])
        ->and($defaultPage->json('meta'))->toBe([
            'current_page' => 1,
            'per_page' => 20,
            'total' => 24,
            'last_page' => 2,
        ])
        ->and(count($defaultPage->json('data')))->toBe(20)
        ->and(array_slice(array_column($defaultPage->json('data'), 'id'), 0, 4))->toBe([
            (string) $newest->getKey(),
            (string) $tieHigherId->getKey(),
            (string) $tieLowerId->getKey(),
            (string) $older->getKey(),
        ]);

    // Custom page and per_page
    $customPage = $this->actingAs($customer, 'sanctum')
        ->getJson('/api/orders?page=2&per_page=5')
        ->assertOk();

    expect($customPage->json('meta'))->toBe([
        'current_page' => 2,
        'per_page' => 5,
        'total' => 24,
        'last_page' => 5,
    ])
        ->and(count($customPage->json('data')))->toBe(5);

    // Page beyond last_page preserves requested current_page
    $beyondLastPage = $this->actingAs($customer, 'sanctum')
        ->getJson('/api/orders?page=9&per_page=10')
        ->assertOk();

    expect($beyondLastPage->json())->toBe([
        'data' => [],
        'meta' => [
            'current_page' => 9,
            'per_page' => 10,
            'total' => 24,
            'last_page' => 3,
        ],
    ]);
});

test('order list rejects invalid pagination parameters and unknown query parameters with 422 VALIDATION_ERROR', function (string $queryString, string $expectedErrorKey) {
    $admin = createOrderQueryTestUser(['Admin']);

    $this->actingAs($admin, 'sanctum')
        ->getJson("/api/orders?{$queryString}")
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure([
            'error' => [
                'code',
                'message',
                'errors' => [$expectedErrorKey],
            ],
        ]);
})->with([
    'page zero' => ['page=0', 'page'],
    'page negative' => ['page=-1', 'page'],
    'page non-integer' => ['page=abc', 'page'],
    'page decimal' => ['page=1.5', 'page'],
    'page empty' => ['page=', 'page'],
    'per_page zero' => ['per_page=0', 'per_page'],
    'per_page negative' => ['per_page=-5', 'per_page'],
    'per_page above 100' => ['per_page=101', 'per_page'],
    'per_page non-integer' => ['per_page=abc', 'per_page'],
    'per_page empty' => ['per_page=', 'per_page'],
    'unsupported order_status filter' => ['order_status=Pending', 'order_status'],
    'unsupported payment_status filter' => ['payment_status=Paid', 'payment_status'],
    'unsupported date_from filter' => ['date_from=2026-12-10', 'date_from'],
    'unsupported date_to filter' => ['date_to=2026-12-10', 'date_to'],
    'unknown customer_id filter' => ['customer_id=1', 'customer_id'],
    'unknown search param' => ['search=abc', 'search'],
]);

test('Admin, Manager, and Admin plus Manager retrieve full approved order detail including item sku_snapshot and shipping address', function (array $roles) {
    $customer = createOrderQueryTestUser(['Customer'], 'detail-owner-email@example.test');
    $canceller = createOrderQueryTestUser(['Manager']);
    $order = createOrderQueryFixture(
        customer: $customer,
        cancelledBy: $canceller,
        orderStatus: 'Cancelled',
        paymentStatus: 'Paid',
        currency: 'USD',
        subtotal: '9999999989.99',
        shippingFee: '10.00',
        total: '9999999999.99',
        cancellationReason: 'Manager cancellation test',
        createdAt: CarbonImmutable::parse('2026-12-10 06:00:00.123456', 'UTC'),
        updatedAt: CarbonImmutable::parse('2026-12-10 06:05:00.654321', 'UTC'),
        withAddress: true,
        itemCount: 2,
    );

    $actor = createOrderQueryTestUser($roles);
    $selectQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$selectQueries): void {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $selectQueries[] = strtolower($query->sql);
        }
    });

    $response = $this->actingAs($actor, 'sanctum')
        ->getJson("/api/orders/{$order->getKey()}")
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
        ->and($data['cancelled_by'])->toBe((string) $canceller->getKey())
        ->and($data['subtotal'])->toBe('9999999989.99')
        ->and($data['shipping_fee_snapshot'])->toBe('10.00')
        ->and($data['total'])->toBe('9999999999.99')
        ->and($data['created_at'])->toBe('2026-12-10T06:00:00.123456Z')
        ->and($data['updated_at'])->toBe('2026-12-10T06:05:00.654321Z')
        ->and($data['items'])->toHaveCount(2)
        ->and(array_keys($data['items'][0]))->toBe([
            'id',
            'product_id',
            'product_name_snapshot',
            'sku_snapshot',
            'quantity',
            'unit_price_snapshot',
            'currency_code',
        ])
        ->and($data['items'][0]['id'])->toBeString()
        ->and($data['items'][0]['product_id'])->toBeString()
        ->and($data['items'][0]['sku_snapshot'])->toBe('SECRET-SKU-1')
        ->and($data['items'][0]['unit_price_snapshot'])->toBe('50.00')
        ->and($data['shipping_address'])->toBe([
            'recipient_full_name' => 'Alex Tan Recipient',
            'contact_phone_number' => '+60129998888',
            'address_line_1' => '88 Jalan Bukit Bintang',
            'address_line_2' => 'Unit 12-03',
            'city_or_town' => 'Kuala Lumpur',
            'state_or_province' => 'WP Kuala Lumpur',
            'postal_code' => '55100',
            'country' => 'MY',
        ])
        ->and(count($selectQueries))->toBeLessThanOrEqual(7)
        ->and($response->getContent())->not->toContain('detail-owner-email@example.test')
        ->and($response->getContent())->not->toContain('super-secret-password-value')
        ->and($response->getContent())->not->toContain('42.75');
})->with([
    'Admin' => [['Admin']],
    'Manager' => [['Manager']],
    'Admin + Manager' => [['Admin', 'Manager']],
]);

test('Staff retrieves order detail with item sku_snapshot but without shipping address and without querying address snapshots', function () {
    $customer = createOrderQueryTestUser(['Customer']);
    $order = createOrderQueryFixture($customer, itemCount: 2, withAddress: true);
    $staff = createOrderQueryTestUser(['Staff']);

    $selectQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$selectQueries): void {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $selectQueries[] = strtolower($query->sql);
        }
    });

    $response = $this->actingAs($staff, 'sanctum')
        ->getJson("/api/orders/{$order->getKey()}")
        ->assertOk();

    $data = $response->json('data');
    $addressQueries = array_filter($selectQueries, static fn (string $sql): bool => str_contains($sql, '`order_address_snapshots`'));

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
        ->and($data)->not->toHaveKey('shipping_address')
        ->and($data['items'])->toHaveCount(2)
        ->and($data['items'][0]['sku_snapshot'])->toBe('SECRET-SKU-1')
        ->and($addressQueries)->toBe([])
        ->and($response->getContent())->not->toContain('Alex Tan Recipient')
        ->and($response->getContent())->not->toContain('88 Jalan Bukit Bintang');
});

test('Viewer retrieves basic order detail only, omits items, sku_snapshot, customer_id, cancelled_by, and shipping address, and executes zero item/address queries', function () {
    $customer = createOrderQueryTestUser(['Customer'], 'viewer-detail-email@example.test');
    $order = createOrderQueryFixture($customer, itemCount: 2, withAddress: true);
    $viewer = createOrderQueryTestUser(['Viewer']);

    $selectQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$selectQueries): void {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $selectQueries[] = strtolower($query->sql);
        }
    });

    $response = $this->actingAs($viewer, 'sanctum')
        ->getJson("/api/orders/{$order->getKey()}")
        ->assertOk();

    $data = $response->json('data');
    $blockedRelationQueries = array_filter(
        $selectQueries,
        static fn (string $sql): bool => str_contains($sql, '`order_items`') || str_contains($sql, '`order_address_snapshots`'),
    );

    expect(array_keys($data))->toBe([
        'id',
        'order_status',
        'payment_status',
        'order_currency',
        'subtotal',
        'shipping_fee_snapshot',
        'total',
        'cancellation_reason',
        'created_at',
        'updated_at',
    ])
        ->and($data)->not->toHaveKey('customer_id')
        ->and($data)->not->toHaveKey('cancelled_by')
        ->and($data)->not->toHaveKey('items')
        ->and($data)->not->toHaveKey('shipping_address')
        ->and($blockedRelationQueries)->toBe([])
        ->and($response->getContent())->not->toContain('SECRET-SKU-1')
        ->and($response->getContent())->not->toContain('Alex Tan Recipient')
        ->and($response->getContent())->not->toContain('viewer-detail-email@example.test');
});

test('Customer retrieves own order detail with shipping address and without sku_snapshot, and receives 404 for another customer order', function () {
    $customerA = createOrderQueryTestUser(['Customer'], 'own-customer-email@example.test');
    $customerB = createOrderQueryTestUser(['Customer'], 'other-customer-email@example.test');

    $orderA = createOrderQueryFixture($customerA, itemCount: 2, withAddress: true);
    $orderB = createOrderQueryFixture($customerB, itemCount: 1, withAddress: true);

    $ownResponse = $this->actingAs($customerA, 'sanctum')
        ->getJson("/api/orders/{$orderA->getKey()}")
        ->assertOk();

    $data = $ownResponse->json('data');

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
        ->and($data['items'])->toHaveCount(2)
        ->and(array_keys($data['items'][0]))->toBe([
            'id',
            'product_id',
            'product_name_snapshot',
            'quantity',
            'unit_price_snapshot',
            'currency_code',
        ])
        ->and($data['items'][0])->not->toHaveKey('sku_snapshot')
        ->and($data['shipping_address']['recipient_full_name'])->toBe('Alex Tan Recipient')
        ->and($ownResponse->getContent())->not->toContain('SECRET-SKU-1')
        ->and($ownResponse->getContent())->not->toContain('own-customer-email@example.test')
        ->and($ownResponse->getContent())->not->toContain('42.75');

    // Another customer's order returns 404 NOT_FOUND without loading its items or address.
    $otherOrderRelationQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$otherOrderRelationQueries): void {
        $sql = strtolower($query->sql);
        if (str_contains($sql, '`order_items`') || str_contains($sql, '`order_address_snapshots`')) {
            $otherOrderRelationQueries[] = $sql;
        }
    });

    $this->actingAs($customerA, 'sanctum')
        ->getJson("/api/orders/{$orderB->getKey()}")
        ->assertNotFound()
        ->assertExactJson([
            'error' => [
                'code' => 'NOT_FOUND',
                'message' => 'The requested order was not found.',
            ],
        ]);

    expect($otherOrderRelationQueries)->toBe([]);
});

test('order detail validates canonical unsigned BIGINT orderId, handles max BIGINT safely, rejects unknown query params, and returns 404 when absent', function () {
    $admin = createOrderQueryTestUser(['Admin']);

    // Nonexistent valid canonical IDs including maximum unsigned BIGINT -> 404 NOT_FOUND (never PHP int overflow)
    foreach (['999999999999999999', '18446744073709551615'] as $missingId) {
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/orders/{$missingId}")
            ->assertNotFound()
            ->assertExactJson([
                'error' => [
                    'code' => 'NOT_FOUND',
                    'message' => 'The requested order was not found.',
                ],
            ]);
    }

    // Malformed / non-canonical IDs -> 422 VALIDATION_ERROR
    foreach (['0', '000', '042', '00042', '-5', '1.5', 'abc', '18446744073709551616'] as $invalidId) {
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/orders/{$invalidId}")
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure([
                'error' => ['code', 'message', 'errors' => ['orderId']],
            ]);
    }

    // Unknown query parameter on detail endpoint -> 422 VALIDATION_ERROR
    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/orders/42?include=payment_attempts')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure([
            'error' => ['code', 'message', 'errors' => ['include']],
        ]);

    // Direct OrderResource BIGINT serialization test above JS MAX_SAFE_INTEGER and PHP_INT_MAX
    $bigItem = new OrderItem;
    $bigItem->setRawAttributes([
        'id' => '18446744073709551614',
        'order_id' => '18446744073709551615',
        'product_id' => '9007199254740997',
        'product_name_snapshot' => 'BigInt Item',
        'sku_snapshot' => 'BIG-SKU',
        'quantity' => 3,
        'unit_price_snapshot' => '1234567890.15',
        'currency_code' => 'USD',
    ], true);

    $bigOrder = new Order;
    $bigOrder->setRawAttributes([
        'id' => '18446744073709551615',
        'customer_id' => '9007199254740993',
        'cancelled_by' => '9007199254740995',
        'order_status' => 'Cancelled',
        'payment_status' => 'Paid',
        'order_currency' => 'USD',
        'subtotal' => '9999999989.99',
        'shipping_fee_snapshot' => '10.00',
        'total' => '9999999999.99',
        'cancellation_reason' => 'BigInt verification',
        'created_at' => '2026-12-10 06:00:00.010203',
        'updated_at' => '2026-12-10 06:01:00.040506',
    ], true);
    $bigOrder->setRelation('items', new Collection([$bigItem]));
    $bigOrder->setRelation('addressSnapshot', null);

    $bigResponse = (new OrderResource($bigOrder, ['Admin'], includeDetails: true))->response();
    expect($bigResponse->getContent())
        ->toContain('"id":"18446744073709551615"')
        ->toContain('"customer_id":"9007199254740993"')
        ->toContain('"cancelled_by":"9007199254740995"')
        ->toContain('"id":"18446744073709551614"')
        ->toContain('"product_id":"9007199254740997"')
        ->toContain('"unit_price_snapshot":"1234567890.15"')
        ->toContain('"created_at":"2026-12-10T06:00:00.010203Z"')
        ->toContain('"updated_at":"2026-12-10T06:01:00.040506Z"')
        ->toContain('"shipping_address":null');
});

test('order list and detail endpoints are strictly read-only and create or mutate no database records', function () {
    $customer = createOrderQueryTestUser(['Customer']);
    $admin = createOrderQueryTestUser(['Admin']);
    $productWithoutInventory = createOrderQueryTestProduct(withInventory: false);
    $order = createOrderQueryFixture(
        customer: $customer,
        withAddress: false,
        itemCount: 1,
        product: $productWithoutInventory,
    );

    $ordersCountBefore = DB::table('orders')->count();
    $itemsCountBefore = DB::table('order_items')->count();
    $snapshotsCountBefore = DB::table('order_address_snapshots')->count();
    $inventoriesCountBefore = DB::table('inventories')->count();
    $txCountBefore = DB::table('inventory_transactions')->count();
    $orderRowBefore = (array) DB::table('orders')->where('id', $order->getKey())->first();

    $this->actingAs($admin, 'sanctum')->getJson('/api/orders')->assertOk();
    $this->actingAs($admin, 'sanctum')
        ->getJson("/api/orders/{$order->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.shipping_address', null);

    $this->actingAs($customer, 'sanctum')->getJson('/api/orders')->assertOk();
    $this->actingAs($customer, 'sanctum')->getJson("/api/orders/{$order->getKey()}")->assertOk();

    expect(DB::table('orders')->count())->toBe($ordersCountBefore)
        ->and(DB::table('order_items')->count())->toBe($itemsCountBefore)
        ->and(DB::table('order_address_snapshots')->count())->toBe($snapshotsCountBefore)
        ->and(DB::table('inventories')->count())->toBe($inventoriesCountBefore)
        ->and(DB::table('inventory_transactions')->count())->toBe($txCountBefore)
        ->and((array) DB::table('orders')->where('id', $order->getKey())->first())->toBe($orderRowBefore);

    $this->assertDatabaseMissing('inventories', ['product_id' => $productWithoutInventory->getKey()]);
    $this->assertDatabaseMissing('order_address_snapshots', ['order_id' => $order->getKey()]);
});
