<?php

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

function createTransitionApiUser(array $roleNames): User
{
    $user = new User;
    $user->name = 'Transition API User '.Str::random(5);
    $user->email = 'trans-api-'.Str::uuid().'@example.test';
    $user->password = 'transition-api-password';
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

function createTransitionApiOrder(
    string $orderStatus = 'Pending',
    string $paymentStatus = 'Paid',
    ?string $cancellationReason = null,
): Order {
    $customer = createTransitionApiUser(['Customer']);

    $category = new Category;
    $category->name = 'Transition API Category '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->name = 'Transition API Product';
    $product->sku = 'TRN-API-'.Str::upper(Str::random(8));
    $product->category_id = $category->getKey();
    $product->is_active = true;
    $product->save();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = 15;
    $inventory->save();

    $ts = CarbonImmutable::parse('2026-12-10 02:00:00.000000', 'UTC');

    $order = new Order;
    $order->customer_id = $customer->getKey();
    $order->cancelled_by = null;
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

    $item = new OrderItem;
    $item->order_id = $order->getKey();
    $item->product_id = $product->getKey();
    $item->quantity = 2;
    $item->product_name_snapshot = 'Transition Item';
    $item->sku_snapshot = $product->sku;
    $item->unit_price_snapshot = '60.00';
    $item->currency_code = 'MYR';
    $item->save();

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

    return $order;
}

test('unauthenticated and visitor requests to PATCH order status return 401 UNAUTHENTICATED', function () {
    $this->patchJson('/api/orders/042/status', ['unexpected' => 'value'])
        ->assertUnauthorized()
        ->assertExactJson([
            'error' => [
                'code' => 'UNAUTHENTICATED',
                'message' => 'Authentication required.',
            ],
        ]);
});

test('Staff, Viewer, Customer, empty role set, and invalid role combinations are denied 403 FORBIDDEN before validation or order reads', function (array $roles) {
    $actor = createTransitionApiUser($roles);
    $orderSelectCount = 0;

    DB::listen(function (QueryExecuted $query) use (&$orderSelectCount): void {
        $sql = strtolower($query->sql);
        if (str_starts_with(ltrim($sql), 'select') && str_contains($sql, '`orders`')) {
            $orderSelectCount++;
        }
    });

    $this->actingAs($actor, 'sanctum')
        ->patchJson('/api/orders/042/status', ['unexpected' => 'value'])
        ->assertForbidden()
        ->assertExactJson([
            'error' => [
                'code' => 'FORBIDDEN',
                'message' => 'Forbidden.',
            ],
        ]);

    expect($orderSelectCount)->toBe(0);
})->with([
    'Staff' => [['Staff']],
    'Viewer' => [['Viewer']],
    'Customer' => [['Customer']],
    'Empty role set' => [[]],
    'Staff + Viewer' => [['Staff', 'Viewer']],
    'Admin + Staff' => [['Admin', 'Staff']],
    'Manager + Viewer' => [['Manager', 'Viewer']],
    'Customer + Admin' => [['Customer', 'Admin']],
    'Customer + Viewer' => [['Customer', 'Viewer']],
    'Admin + Manager + Staff' => [['Admin', 'Manager', 'Staff']],
    'Non-canonical role' => [['SuperAdmin']],
]);

test('Admin, Manager, and Admin plus Manager can advance Pending Paid to Processing and Processing to Completed returning HTTP 200 OrderResource', function (array $roles) {
    $actor = createTransitionApiUser($roles);
    $order = createTransitionApiOrder('Pending', 'Paid');

    $processingResponse = $this->actingAs($actor, 'sanctum')
        ->patchJson("/api/orders/{$order->getKey()}/status", [
            'status' => 'Processing',
        ])
        ->assertOk();

    $data = $processingResponse->json('data');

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
        ->and($data['order_status'])->toBe('Processing')
        ->and($data['payment_status'])->toBe('Paid')
        ->and($data['created_at'])->toBe('2026-12-10T02:00:00.000000Z')
        ->and($data['updated_at'])->not->toBe('2026-12-10T02:00:00.000000Z')
        ->and($data['items'])->toHaveCount(1)
        ->and($data['items'][0])->toHaveKey('sku_snapshot')
        ->and($data['shipping_address']['recipient_full_name'])->toBe('Alex Tan');

    $completedResponse = $this->actingAs($actor, 'sanctum')
        ->patchJson("/api/orders/{$order->getKey()}/status", [
            'status' => 'Completed',
        ])
        ->assertOk();

    expect($completedResponse->json('data.order_status'))->toBe('Completed')
        ->and($completedResponse->json('data.payment_status'))->toBe('Paid');
})->with([
    'Admin' => [['Admin']],
    'Manager' => [['Manager']],
    'Admin + Manager' => [['Admin', 'Manager']],
]);

test('nonexistent valid canonical orderId including maximum unsigned BIGINT returns 404 NOT_FOUND', function (string $orderId) {
    $admin = createTransitionApiUser(['Admin']);

    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/orders/{$orderId}/status", [
            'status' => 'Processing',
        ])
        ->assertNotFound()
        ->assertExactJson([
            'error' => [
                'code' => 'NOT_FOUND',
                'message' => 'The requested order was not found.',
            ],
        ]);
})->with([
    'high missing ID' => ['999999999999999999'],
    'max unsigned BIGINT' => ['18446744073709551615'],
]);

test('Pending to Processing when payment is not Paid returns 409 ORDER_PAYMENT_NOT_PAID', function (string $paymentStatus) {
    $admin = createTransitionApiUser(['Admin']);
    $order = createTransitionApiOrder('Pending', $paymentStatus);

    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/orders/{$order->getKey()}/status", [
            'status' => 'Processing',
        ])
        ->assertStatus(409)
        ->assertExactJson([
            'error' => [
                'code' => 'ORDER_PAYMENT_NOT_PAID',
                'message' => 'Order payment status must be Paid before advancing to Processing.',
            ],
        ]);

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

test('skipped, self-transition, Completed, and Cancelled transitions return 409 INVALID_ORDER_STATUS_TRANSITION', function (
    string $initialStatus,
    string $paymentStatus,
    ?string $cancellationReason,
    string $targetStatus,
) {
    $admin = createTransitionApiUser(['Admin']);
    $order = createTransitionApiOrder($initialStatus, $paymentStatus, $cancellationReason);

    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/orders/{$order->getKey()}/status", [
            'status' => $targetStatus,
        ])
        ->assertStatus(409)
        ->assertExactJson([
            'error' => [
                'code' => 'INVALID_ORDER_STATUS_TRANSITION',
                'message' => 'The requested order status transition is not allowed.',
            ],
        ]);

    $this->assertDatabaseHas('orders', [
        'id' => $order->getKey(),
        'order_status' => $initialStatus,
        'payment_status' => $paymentStatus,
    ]);
})->with([
    'Pending -> Completed' => ['Pending', 'Paid', null, 'Completed'],
    'Processing -> Processing (self-transition)' => ['Processing', 'Paid', null, 'Processing'],
    'Completed -> Processing' => ['Completed', 'Paid', null, 'Processing'],
    'Completed -> Completed' => ['Completed', 'Paid', null, 'Completed'],
    'Cancelled -> Processing' => ['Cancelled', 'Paid', 'Cancelled earlier', 'Processing'],
    'Cancelled -> Completed' => ['Cancelled', 'Paid', 'Cancelled earlier', 'Completed'],
]);

test('request validation rejects malformed orderId, invalid status targets, unknown fields, and query-string injection with 422 VALIDATION_ERROR', function (
    string $uri,
    array $payload,
    string $expectedErrorKey,
) {
    $admin = createTransitionApiUser(['Admin']);

    $this->actingAs($admin, 'sanctum')
        ->patchJson($uri, $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure([
            'error' => ['code', 'message', 'errors' => [$expectedErrorKey]],
        ]);
})->with([
    'missing status' => ['/api/orders/42/status', [], 'status'],
    'target Pending rejected' => ['/api/orders/42/status', ['status' => 'Pending'], 'status'],
    'target Cancelled rejected' => ['/api/orders/42/status', ['status' => 'Cancelled'], 'status'],
    'lowercase processing rejected' => ['/api/orders/42/status', ['status' => 'processing'], 'status'],
    'non-string status rejected' => ['/api/orders/42/status', ['status' => 123], 'status'],
    'query string status injection' => ['/api/orders/42/status?status=Processing', [], 'status'],
    'unknown order_status field rejected' => ['/api/orders/42/status', ['status' => 'Processing', 'order_status' => 'Processing'], 'order_status'],
    'attempt to modify payment_status rejected' => ['/api/orders/42/status', ['status' => 'Processing', 'payment_status' => 'Paid'], 'payment_status'],
    'attempt to modify customer_id rejected' => ['/api/orders/42/status', ['status' => 'Processing', 'customer_id' => '1'], 'customer_id'],
    'attempt to modify cancelled_by rejected' => ['/api/orders/42/status', ['status' => 'Processing', 'cancelled_by' => '1'], 'cancelled_by'],
    'idempotency_key rejected' => ['/api/orders/42/status', ['status' => 'Processing', 'idempotency_key' => 'key-1'], 'idempotency_key'],
    'zero orderId' => ['/api/orders/0/status', ['status' => 'Processing'], 'orderId'],
    'leading-zero orderId' => ['/api/orders/042/status', ['status' => 'Processing'], 'orderId'],
    'negative orderId' => ['/api/orders/-5/status', ['status' => 'Processing'], 'orderId'],
    'non-numeric orderId' => ['/api/orders/abc/status', ['status' => 'Processing'], 'orderId'],
    'overflow BIGINT orderId' => ['/api/orders/18446744073709551616/status', ['status' => 'Processing'], 'orderId'],
]);

test('non-JSON requests, malformed JSON bodies, and JSON arrays are rejected with 422 VALIDATION_ERROR', function () {
    $admin = createTransitionApiUser(['Admin']);
    $order = createTransitionApiOrder('Pending', 'Paid');

    // Non-JSON form request
    $this->actingAs($admin, 'sanctum')
        ->patch("/api/orders/{$order->getKey()}/status", ['status' => 'Processing'], [
            'Accept' => 'application/json',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure([
            'error' => ['code', 'message', 'errors' => ['body']],
        ]);

    // Malformed JSON payload
    $this->actingAs($admin, 'sanctum')
        ->call('PATCH', "/api/orders/{$order->getKey()}/status", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], '{"status": ')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure([
            'error' => ['code', 'message', 'errors' => ['body']],
        ]);

    // JSON array instead of object
    $this->actingAs($admin, 'sanctum')
        ->call('PATCH', "/api/orders/{$order->getKey()}/status", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], '["Processing"]')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure([
            'error' => ['code', 'message', 'errors' => ['body']],
        ]);

    // Order remains completely unchanged
    $this->assertDatabaseHas('orders', [
        'id' => $order->getKey(),
        'order_status' => 'Pending',
        'payment_status' => 'Paid',
    ]);
});
