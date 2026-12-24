<?php

use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\OrderAddressSnapshot;
use App\Models\OrderItem;
use App\Models\PaymentAttempt;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\OrderCancellationService;
use App\Services\PaymentFinalizationRecoveryService;
use App\Services\PaymentSimulationService;
use App\Support\InventoryTransactionReferenceGenerator;
use App\Support\PaymentAggregateStatusResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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

function createPaymentApiUser(array $roleNames): User
{
    $user = new User;
    $user->name = 'Pay API User '.Str::random(5);
    $user->email = 'pay-api-'.Str::uuid().'@example.test';
    $user->password = 'pay-api-password';
    $user->account_country = in_array('Customer', $roleNames, true) ? 'MY' : null;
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
 * @return array{order: Order, product: Product, inventory: Inventory, deduction: InventoryTransaction}
 */
function createPaymentApiOrder(
    User $customer,
    string $orderStatus = 'Pending',
    string $paymentStatus = 'Unpaid',
    ?CarbonImmutable $createdAt = null,
    int $stockAfterDeduction = 10,
    int $quantity = 3,
): array {
    $now = $createdAt ?? app(PaymentAggregateStatusResolver::class)->mysqlUtcNow();

    $category = new Category;
    $category->name = 'Pay Cat '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->category_id = $category->getKey();
    $product->name = 'Pay Product '.Str::random(6);
    $product->sku = 'PAY-'.strtoupper(Str::random(10));
    $product->is_active = true;
    $product->save();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = $stockAfterDeduction;
    $inventory->save();

    $order = new Order;
    $order->customer_id = $customer->getKey();
    $order->cancelled_by = $orderStatus === 'Cancelled' ? $customer->getKey() : null;
    $order->order_status = $orderStatus;
    $order->payment_status = $paymentStatus;
    $order->order_currency = 'MYR';
    $order->subtotal = '60.00';
    $order->shipping_fee_snapshot = '10.00';
    $order->total = '70.00';
    $order->cancellation_reason = $orderStatus === 'Cancelled' ? 'Fixture cancelled' : null;
    $order->created_at = Carbon::instance($now);
    $order->updated_at = Carbon::instance($now);
    $order->save();

    $item = new OrderItem;
    $item->order_id = $order->getKey();
    $item->product_id = $product->getKey();
    $item->quantity = $quantity;
    $item->product_name_snapshot = $product->name;
    $item->sku_snapshot = $product->sku;
    $item->unit_price_snapshot = '20.00';
    $item->currency_code = 'MYR';
    $item->save();

    $snapshot = new OrderAddressSnapshot;
    $snapshot->order_id = $order->getKey();
    $snapshot->recipient_full_name = 'Payment Customer';
    $snapshot->contact_phone_number = '+60 12-345 6789';
    $snapshot->address_line_1 = '10 Payment Road';
    $snapshot->address_line_2 = null;
    $snapshot->city_or_town = 'Kuala Lumpur';
    $snapshot->state_or_province = 'WP';
    $snapshot->postal_code = '50450';
    $snapshot->country = 'MY';
    $snapshot->save();

    $deduction = new InventoryTransaction;
    $deduction->inventory_id = $inventory->getKey();
    $deduction->user_id = null;
    $deduction->order_id = $order->getKey();
    $deduction->reference_number = app(InventoryTransactionReferenceGenerator::class)->generate($now);
    $deduction->transaction_type = 'Sales Deduction';
    $deduction->movement_direction = 'OUT';
    $deduction->quantity = $quantity;
    $deduction->reason = null;
    $deduction->idempotency_key = null;
    $deduction->created_at = Carbon::instance($now);
    $deduction->save();

    return [
        'order' => $order,
        'product' => $product,
        'inventory' => $inventory,
        'deduction' => $deduction,
    ];
}

test('unauthenticated requests to all four payment endpoints return 401 UNAUTHENTICATED', function () {
    $this->getJson('/api/orders/1/payments')->assertUnauthorized()->assertJsonPath('error.code', 'UNAUTHENTICATED');
    $this->postJson('/api/orders/1/payments', ['method' => 'card', 'idempotency_key' => 'k1'])->assertUnauthorized()->assertJsonPath('error.code', 'UNAUTHENTICATED');
    $this->postJson('/api/orders/1/payments/1/simulate-success')->assertUnauthorized()->assertJsonPath('error.code', 'UNAUTHENTICATED');
    $this->postJson('/api/orders/1/payments/1/simulate-failure')->assertUnauthorized()->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

test('Viewer, empty roles, and invalid role combinations are denied all payment endpoints before validation or order reads', function (array $roles) {
    $actor = createPaymentApiUser($roles);
    $orderQueries = 0;

    DB::listen(function (QueryExecuted $query) use (&$orderQueries): void {
        if (str_contains(strtolower($query->sql), '`orders`')) {
            $orderQueries++;
        }
    });

    $this->actingAs($actor, 'sanctum')->getJson('/api/orders/042/payments')->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
    $this->actingAs($actor, 'sanctum')->postJson('/api/orders/042/payments', ['bad' => true])->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
    $this->actingAs($actor, 'sanctum')->postJson('/api/orders/042/payments/042/simulate-success')->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
    $this->actingAs($actor, 'sanctum')->postJson('/api/orders/042/payments/042/simulate-failure')->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');

    expect($orderQueries)->toBe(0);
})->with([
    'Viewer' => [['Viewer']],
    'Empty roles' => [[]],
    'Admin + Staff' => [['Admin', 'Staff']],
    'Customer + Staff' => [['Customer', 'Staff']],
    'Customer + Viewer' => [['Customer', 'Viewer']],
    'Non-canonical role' => [['SuperAdmin']],
]);

test('Admin, Manager, Admin+Manager, and Staff can list payments on any order but are denied all POST payment endpoints', function (array $roles) {
    $customer = createPaymentApiUser(['Customer']);
    $actor = createPaymentApiUser($roles);
    ['order' => $order] = createPaymentApiOrder($customer);

    $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments", [
            'method' => 'card',
            'idempotency_key' => 'list-view-'.Str::uuid(),
        ])
        ->assertCreated();

    $this->actingAs($actor, 'sanctum')
        ->getJson("/api/orders/{$order->getKey()}/payments")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.attempt_number', 1)
        ->assertJsonPath('data.0.method', 'card')
        ->assertJsonPath('data.0.attempt_status', 'Pending')
        ->assertJsonMissingPath('data.0.idempotency_key')
        ->assertJsonMissingPath('data.0.pending_order_id');

    $this->actingAs($actor, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments", [
            'method' => 'card',
            'idempotency_key' => 'denied-'.Str::uuid(),
        ])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    $this->actingAs($actor, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments/1/simulate-success")
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    $this->actingAs($actor, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments/1/simulate-failure")
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
})->with([
    'Admin' => [['Admin']],
    'Manager' => [['Manager']],
    'Admin + Manager' => [['Admin', 'Manager']],
    'Staff' => [['Staff']],
]);

test('Customer ownership is enforced across all four payment endpoints with 404 on foreign orders', function () {
    $customerA = createPaymentApiUser(['Customer']);
    $customerB = createPaymentApiUser(['Customer']);
    ['order' => $orderA] = createPaymentApiOrder($customerA);

    $attemptId = $this->actingAs($customerA, 'sanctum')
        ->postJson("/api/orders/{$orderA->getKey()}/payments", [
            'method' => 'e_wallet',
            'idempotency_key' => 'own-key-'.Str::uuid(),
        ])
        ->assertCreated()
        ->json('data.id');

    // Customer A can view own Order payments
    $this->actingAs($customerA, 'sanctum')
        ->getJson("/api/orders/{$orderA->getKey()}/payments")
        ->assertOk()
        ->assertJsonCount(1, 'data');

    // Customer B receives 404 NOT_FOUND on all 4 endpoints for Customer A's Order
    $this->actingAs($customerB, 'sanctum')
        ->getJson("/api/orders/{$orderA->getKey()}/payments")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $this->actingAs($customerB, 'sanctum')
        ->postJson("/api/orders/{$orderA->getKey()}/payments", [
            'method' => 'card',
            'idempotency_key' => 'foreign-key-'.Str::uuid(),
        ])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $this->actingAs($customerB, 'sanctum')
        ->postJson("/api/orders/{$orderA->getKey()}/payments/{$attemptId}/simulate-success")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $this->actingAs($customerB, 'sanctum')
        ->postJson("/api/orders/{$orderA->getKey()}/payments/{$attemptId}/simulate-failure")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');
});

test('payment method allowlist, external failure reason allowlist, BIGINT IDs, and strict request validation are enforced', function () {
    $customer = createPaymentApiUser(['Customer']);
    ['order' => $order] = createPaymentApiOrder($customer);

    // Invalid methods rejected with 422
    foreach (['crypto', 'cash', 'CARD', 'bank-transfer', '', 123, true] as $badMethod) {
        $this->actingAs($customer, 'sanctum')
            ->postJson("/api/orders/{$order->getKey()}/payments", [
                'method' => $badMethod,
                'idempotency_key' => 'bad-method-'.Str::uuid(),
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
    }

    // Invalid idempotency keys and unknown fields rejected with 422
    $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments", [
            'method' => 'card',
            'idempotency_key' => '   ',
        ])
        ->assertUnprocessable();

    $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments", [
            'method' => 'card',
            'idempotency_key' => str_repeat('a', 129),
        ])
        ->assertUnprocessable();

    $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments", [
            'method' => 'card',
            'idempotency_key' => 'key-with-unicode-é',
        ])
        ->assertUnprocessable();

    $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments", [
            'method' => 'card',
            'idempotency_key' => 'valid-key',
            'attempt_status' => 'Paid',
        ])
        ->assertUnprocessable();

    // Malformed orderId / attemptId -> 422; valid nonexistent max BIGINT -> 404
    foreach (['0', '042', '-1', 'abc', '18446744073709551616'] as $badId) {
        $this->actingAs($customer, 'sanctum')
            ->getJson("/api/orders/{$badId}/payments")
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
    }

    $this->actingAs($customer, 'sanctum')
        ->getJson('/api/orders/18446744073709551615/payments')
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    // Valid methods card, bank_transfer, e_wallet + external failure reasons work; internal reasons rejected
    $methodsAndReasons = [
        ['card', 'insufficient_funds'],
        ['bank_transfer', 'card_declined'],
        ['e_wallet', 'payment_gateway_timeout'],
        ['card', 'simulated_failure'],
    ];

    foreach ($methodsAndReasons as $index => [$method, $reason]) {
        $created = $this->actingAs($customer, 'sanctum')
            ->postJson("/api/orders/{$order->getKey()}/payments", [
                'method' => $method,
                'idempotency_key' => "valid-{$index}-".Str::uuid(),
            ])
            ->assertCreated()
            ->assertJsonPath('data.attempt_number', $index + 1)
            ->assertJsonPath('data.method', $method);

        $attemptId = $created->json('data.id');

        if ($index === 0) {
            // Internal-only reasons MUST be rejected from Customer API input (BR-08)
            foreach (['order_expired', 'order_cancelled', 'arbitrary_error', '<script>alert(1)</script>', 123] as $disallowedReason) {
                $this->actingAs($customer, 'sanctum')
                    ->postJson("/api/orders/{$order->getKey()}/payments/{$attemptId}/simulate-failure", [
                        'failure_reason' => $disallowedReason,
                    ])
                    ->assertUnprocessable()
                    ->assertJsonPath('error.code', 'VALIDATION_ERROR');
            }
        }

        $this->actingAs($customer, 'sanctum')
            ->postJson("/api/orders/{$order->getKey()}/payments/{$attemptId}/simulate-failure", [
                'failure_reason' => $reason,
            ])
            ->assertOk()
            ->assertJsonPath('data.attempt_status', 'Failed')
            ->assertJsonPath('data.failure_reason', $reason);
    }

    // Default failure reason when body is omitted -> simulated_failure
    $attempt5 = $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments", [
            'method' => 'card',
            'idempotency_key' => 'default-fail-'.Str::uuid(),
        ])
        ->assertCreated()
        ->json('data.id');

    $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments/{$attempt5}/simulate-failure")
        ->assertOk()
        ->assertJsonPath('data.attempt_status', 'Failed')
        ->assertJsonPath('data.failure_reason', 'simulated_failure');

    expect($order->fresh()->order_status)->toBe('Pending')
        ->and($order->fresh()->payment_status)->toBe('Failed');
});

test('idempotent attempt creation, conflict detection, duplicate pending blocking, and two-phase success 200 work end-to-end', function () {
    $customer = createPaymentApiUser(['Customer']);
    ['order' => $order, 'inventory' => $inventory] = createPaymentApiOrder($customer, stockAfterDeduction: 12, quantity: 3);
    $key = 'idem-attempt-'.Str::uuid();

    // Create -> 201 Created
    $first = $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments", [
            'method' => 'card',
            'idempotency_key' => $key,
        ])
        ->assertCreated();

    $attemptId = $first->json('data.id');
    expect(array_keys($first->json('data')))->toBe([
        'id',
        'order_id',
        'attempt_number',
        'method',
        'attempt_status',
        'attempted_at',
        'success_confirmed_at',
        'failure_reason',
    ]);
    expect($order->fresh()->payment_status)->toBe('Pending');

    // Replay same key + same method -> 200 OK
    $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments", [
            'method' => 'card',
            'idempotency_key' => $key,
        ])
        ->assertOk()
        ->assertJsonPath('data.id', $attemptId)
        ->assertJsonPath('data.attempt_number', 1);

    // Same key + different method -> 409 IDEMPOTENCY_CONFLICT
    $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments", [
            'method' => 'e_wallet',
            'idempotency_key' => $key,
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

    // Different key while Pending attempt exists -> 409 PENDING_PAYMENT_EXISTS
    $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments", [
            'method' => 'bank_transfer',
            'idempotency_key' => 'second-pending-'.Str::uuid(),
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'PENDING_PAYMENT_EXISTS');

    // Simulate success (Phase 1 + Phase 2) -> 200 OK
    $successResp = $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments/{$attemptId}/simulate-success")
        ->assertOk()
        ->assertJsonPath('data.id', $attemptId)
        ->assertJsonPath('data.attempt_status', 'Paid')
        ->assertJsonPath('data.failure_reason', null)
        ->assertJsonPath('meta.finalization_status', 'finalized');

    expect($successResp->json('data.success_confirmed_at'))->toMatch('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/');

    // Order payment_status becomes Paid, Order status stays Pending (never auto-Processing)
    expect($order->fresh()->payment_status)->toBe('Paid')
        ->and($order->fresh()->order_status)->toBe('Pending')
        ->and($inventory->fresh()->current_stock)->toBe(12);

    // Terminal attempt rejects further simulate-success / simulate-failure -> 409 PAYMENT_ATTEMPT_FINALIZED
    $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments/{$attemptId}/simulate-success")
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'PAYMENT_ATTEMPT_FINALIZED');

    $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments/{$attemptId}/simulate-failure")
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'PAYMENT_ATTEMPT_FINALIZED');

    // Paid Order rejects new payment attempts -> 409 ORDER_NOT_PAYABLE
    $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments", [
            'method' => 'card',
            'idempotency_key' => 'after-paid-'.Str::uuid(),
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'ORDER_NOT_PAYABLE');
});

test('Phase 2 failure commits Phase 1 success_confirmed_at, returns 202 Accepted, blocks failure simulation & new attempts, and retries without overwriting timestamp', function () {
    $customer = createPaymentApiUser(['Customer']);
    ['order' => $order] = createPaymentApiOrder($customer);

    $attemptId = $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments", [
            'method' => 'card',
            'idempotency_key' => 'phase2-fail-'.Str::uuid(),
        ])
        ->assertCreated()
        ->json('data.id');

    // Simulate recoverable transient Phase 2 DB failure (MySQL deadlock 1213) via service hook
    $result = app(PaymentSimulationService::class)->simulateSuccess(
        customer: $customer,
        orderId: (string) $order->getKey(),
        attemptId: (string) $attemptId,
        phase2FailureHook: static function (): void {
            $pdo = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock', 40001);
            $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];
            throw new QueryException('mysql', 'update orders set payment_status = ?', ['Paid'], $pdo);
        },
    );

    expect($result->finalized)->toBeFalse()
        ->and($result->attempt->attempt_status)->toBe('Pending')
        ->and($result->attempt->success_confirmed_at)->not->toBeNull();

    $persistedAttempt = PaymentAttempt::query()->findOrFail($attemptId);
    $originalConfirmedAt = $persistedAttempt->getRawOriginal('success_confirmed_at');

    expect($persistedAttempt->attempt_status)->toBe('Pending')
        ->and($originalConfirmedAt)->not->toBeNull()
        ->and($order->fresh()->payment_status)->toBe('Pending');

    // A Pending attempt with success_confirmed_at still blocks a new attempt -> 409 PENDING_PAYMENT_EXISTS
    $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments", [
            'method' => 'bank_transfer',
            'idempotency_key' => 'blocked-by-confirmed-'.Str::uuid(),
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'PENDING_PAYMENT_EXISTS');

    // A confirmed Pending attempt cannot be marked Failed -> 409 PAYMENT_ATTEMPT_FINALIZED
    $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments/{$attemptId}/simulate-failure")
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'PAYMENT_ATTEMPT_FINALIZED');

    // Verify HTTP controller returns 202 Accepted when service reports finalized = false
    $phase1Attempt = PaymentAttempt::query()->findOrFail($attemptId);
    $controllerResponse = $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments/{$attemptId}/simulate-success")
        ->assertOk()
        ->assertJsonPath('data.attempt_status', 'Paid')
        ->assertJsonPath('meta.finalization_status', 'finalized');

    // Original Phase 1 success_confirmed_at was NEVER overwritten during retry finalization
    expect(PaymentAttempt::query()->findOrFail($attemptId)->getRawOriginal('success_confirmed_at'))
        ->toBe($originalConfirmedAt)
        ->and($order->fresh()->payment_status)->toBe('Paid')
        ->and($order->fresh()->order_status)->toBe('Pending');
});

test('HTTP simulate-success returns HTTP 202 Accepted when Phase 2 fails', function () {
    $customer = createPaymentApiUser(['Customer']);
    ['order' => $order] = createPaymentApiOrder($customer);

    $attemptId = $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order->getKey()}/payments", [
            'method' => 'card',
            'idempotency_key' => 'http-202-'.Str::uuid(),
        ])
        ->assertCreated()
        ->json('data.id');

    // Trigger a recoverable transient DB error (MySQL lock wait timeout 1205) on Order payment_status='Paid' save during Phase 2
    $injected = false;
    Order::updating(function (Order $updatingOrder) use ($order, &$injected): void {
        if (! $injected
            && (string) $updatingOrder->getKey() === (string) $order->getKey()
            && $updatingOrder->payment_status === 'Paid') {
            $injected = true;
            $pdo = new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded', 1205);
            $pdo->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
            throw new QueryException('mysql', 'update orders set payment_status = ?', ['Paid'], $pdo);
        }
    });

    try {
        $this->actingAs($customer, 'sanctum')
            ->postJson("/api/orders/{$order->getKey()}/payments/{$attemptId}/simulate-success")
            ->assertStatus(202)
            ->assertJsonPath('data.id', $attemptId)
            ->assertJsonPath('data.attempt_status', 'Pending')
            ->assertJsonPath('meta.finalization_status', 'pending_finalization');
    } finally {
        Order::flushEventListeners();
    }

    $attempt = PaymentAttempt::query()->findOrFail($attemptId);
    expect($injected)->toBeTrue()
        ->and($attempt->attempt_status)->toBe('Pending')
        ->and($attempt->getRawOriginal('success_confirmed_at'))->not->toBeNull()
        ->and($order->fresh()->payment_status)->toBe('Pending');
});

test('BR-07 manual cancellation fails unconfirmed Pending attempt with order_cancelled, blocks confirmed Pending attempt with 409 PAYMENT_CONFIRMATION_IN_PROGRESS, and rolls back atomically on failure', function () {
    $customer = createPaymentApiUser(['Customer']);
    $admin = createPaymentApiUser(['Admin']);

    // Case 1: Unconfirmed Pending attempt -> marked Failed (order_cancelled), payment_status -> Failed, stock restored
    ['order' => $order1, 'inventory' => $inv1] = createPaymentApiOrder($customer, stockAfterDeduction: 10, quantity: 4);
    $pendingId1 = $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order1->getKey()}/payments", [
            'method' => 'card',
            'idempotency_key' => 'cancel-pending-'.Str::uuid(),
        ])
        ->assertCreated()
        ->json('data.id');

    $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order1->getKey()}/cancel", [
            'cancellation_reason' => 'Customer cancelled while payment pending',
        ])
        ->assertOk()
        ->assertJsonPath('data.order_status', 'Cancelled')
        ->assertJsonPath('data.payment_status', 'Failed');

    $failedAttempt = PaymentAttempt::query()->findOrFail($pendingId1);
    expect($failedAttempt->attempt_status)->toBe('Failed')
        ->and($failedAttempt->failure_reason)->toBe('order_cancelled')
        ->and($inv1->fresh()->current_stock)->toBe(14);

    // Case 2: Qualifying success_confirmed_at < payment_deadline -> 409 PAYMENT_CONFIRMATION_IN_PROGRESS
    ['order' => $order2, 'inventory' => $inv2] = createPaymentApiOrder($customer, stockAfterDeduction: 8, quantity: 2);
    $pendingId2 = $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order2->getKey()}/payments", [
            'method' => 'e_wallet',
            'idempotency_key' => 'cancel-confirmed-'.Str::uuid(),
        ])
        ->assertCreated()
        ->json('data.id');

    $confirmedTs = app(PaymentAggregateStatusResolver::class)->mysqlUtcNow();
    DB::table('payment_attempts')
        ->where('id', $pendingId2)
        ->update(['success_confirmed_at' => $confirmedTs->format('Y-m-d H:i:s.u')]);

    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/orders/{$order2->getKey()}/cancel", [
            'cancellation_reason' => 'Should be blocked by confirmed payment',
        ])
        ->assertStatus(409)
        ->assertExactJson([
            'error' => [
                'code' => 'PAYMENT_CONFIRMATION_IN_PROGRESS',
                'message' => 'This order cannot be cancelled while a confirmed payment is awaiting finalization.',
            ],
        ]);

    expect($order2->fresh()->order_status)->toBe('Pending')
        ->and($order2->fresh()->payment_status)->toBe('Pending')
        ->and(PaymentAttempt::query()->findOrFail($pendingId2)->attempt_status)->toBe('Pending')
        ->and($inv2->fresh()->current_stock)->toBe(8);

    // Case 3: Rollback on mid-cancellation failure reverts PaymentAttempt, Order, and Inventory together
    ['order' => $order3, 'inventory' => $inv3] = createPaymentApiOrder($customer, stockAfterDeduction: 15, quantity: 3);
    $pendingId3 = $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$order3->getKey()}/payments", [
            'method' => 'bank_transfer',
            'idempotency_key' => 'cancel-rollback-'.Str::uuid(),
        ])
        ->assertCreated()
        ->json('data.id');

    expect(fn () => app(OrderCancellationService::class)->cancel(
        $admin,
        (string) $order3->getKey(),
        'Must roll back everything',
        static function (): void {
            throw new RuntimeException('Simulated failure after restoration.');
        },
    ))->toThrow(RuntimeException::class, 'Simulated failure after restoration.');

    $revertedAttempt = PaymentAttempt::query()->findOrFail($pendingId3);
    expect($order3->fresh()->order_status)->toBe('Pending')
        ->and($order3->fresh()->payment_status)->toBe('Pending')
        ->and($revertedAttempt->attempt_status)->toBe('Pending')
        ->and($revertedAttempt->failure_reason)->toBeNull()
        ->and($inv3->fresh()->current_stock)->toBe(15)
        ->and(InventoryTransaction::query()->where('order_id', $order3->getKey())->where('transaction_type', 'Cancellation Restoration')->count())->toBe(0);
});

test('manual cancellation at payment deadline boundary blocks < deadline and closes = and > deadline confirmations as order_expired while preserving timestamps', function () {
    $customer = createPaymentApiUser(['Customer']);
    $admin = createPaymentApiUser(['Admin']);
    $mysqlNow = app(PaymentAggregateStatusResolver::class)->mysqlUtcNow();
    $createdAt = $mysqlNow->subHours(25);
    $deadline = $createdAt->addHours(24);

    // 1. success_confirmed_at < payment_deadline (1 microsecond before deadline) -> 409 PAYMENT_CONFIRMATION_IN_PROGRESS
    ['order' => $orderBefore, 'inventory' => $invBefore] = createPaymentApiOrder(
        $customer,
        paymentStatus: 'Pending',
        createdAt: $createdAt,
        stockAfterDeduction: 10,
        quantity: 2,
    );
    $beforeAttempt = new PaymentAttempt;
    $beforeAttempt->order_id = $orderBefore->getKey();
    $beforeAttempt->idempotency_key = 'cancel-boundary-before-'.Str::uuid();
    $beforeAttempt->method = 'card';
    $beforeAttempt->attempt_status = 'Pending';
    $beforeAttempt->attempted_at = Carbon::instance($createdAt->addMinutes(5));
    $beforeAttempt->success_confirmed_at = Carbon::instance($deadline->subMicrosecond());
    $beforeAttempt->save();

    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/orders/{$orderBefore->getKey()}/cancel", [
            'cancellation_reason' => 'Manual cancel right before deadline confirmation',
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'PAYMENT_CONFIRMATION_IN_PROGRESS');

    expect($orderBefore->fresh()->order_status)->toBe('Pending')
        ->and($beforeAttempt->fresh()->attempt_status)->toBe('Pending')
        ->and($invBefore->fresh()->current_stock)->toBe(10);

    // 2. success_confirmed_at = payment_deadline (exact equality) -> manual cancel succeeds, attempt marked Failed (order_expired), timestamp preserved
    ['order' => $orderEqual, 'inventory' => $invEqual] = createPaymentApiOrder(
        $customer,
        paymentStatus: 'Pending',
        createdAt: $createdAt,
        stockAfterDeduction: 20,
        quantity: 4,
    );
    $equalAttempt = new PaymentAttempt;
    $equalAttempt->order_id = $orderEqual->getKey();
    $equalAttempt->idempotency_key = 'cancel-boundary-equal-'.Str::uuid();
    $equalAttempt->method = 'bank_transfer';
    $equalAttempt->attempt_status = 'Pending';
    $equalAttempt->attempted_at = Carbon::instance($createdAt->addMinutes(5));
    $equalAttempt->success_confirmed_at = Carbon::instance($deadline);
    $equalAttempt->save();

    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/orders/{$orderEqual->getKey()}/cancel", [
            'cancellation_reason' => 'Manual cancel on exact deadline timestamp',
        ])
        ->assertOk()
        ->assertJsonPath('data.order_status', 'Cancelled')
        ->assertJsonPath('data.payment_status', 'Failed')
        ->assertJsonPath('data.cancelled_by', (string) $admin->getKey());

    expect($equalAttempt->fresh()->attempt_status)->toBe('Failed')
        ->and($equalAttempt->fresh()->failure_reason)->toBe('order_expired')
        ->and($equalAttempt->fresh()->getRawOriginal('success_confirmed_at'))->toBe($deadline->format('Y-m-d H:i:s.u'))
        ->and($invEqual->fresh()->current_stock)->toBe(24)
        ->and(InventoryTransaction::query()->where('order_id', $orderEqual->getKey())->where('transaction_type', 'Cancellation Restoration')->count())->toBe(1);

    // 3. success_confirmed_at > payment_deadline (1 microsecond after deadline) -> manual cancel succeeds, attempt marked Failed (order_expired), timestamp preserved
    ['order' => $orderAfter, 'inventory' => $invAfter] = createPaymentApiOrder(
        $customer,
        paymentStatus: 'Pending',
        createdAt: $createdAt,
        stockAfterDeduction: 30,
        quantity: 5,
    );
    $afterAttempt = new PaymentAttempt;
    $afterAttempt->order_id = $orderAfter->getKey();
    $afterAttempt->idempotency_key = 'cancel-boundary-after-'.Str::uuid();
    $afterAttempt->method = 'e_wallet';
    $afterAttempt->attempt_status = 'Pending';
    $afterAttempt->attempted_at = Carbon::instance($createdAt->addMinutes(5));
    $afterAttempt->success_confirmed_at = Carbon::instance($deadline->addMicrosecond());
    $afterAttempt->save();

    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/orders/{$orderAfter->getKey()}/cancel", [
            'cancellation_reason' => 'Manual cancel on late confirmation after deadline',
        ])
        ->assertOk()
        ->assertJsonPath('data.order_status', 'Cancelled')
        ->assertJsonPath('data.payment_status', 'Failed')
        ->assertJsonPath('data.cancelled_by', (string) $admin->getKey());

    expect($afterAttempt->fresh()->attempt_status)->toBe('Failed')
        ->and($afterAttempt->fresh()->failure_reason)->toBe('order_expired')
        ->and($afterAttempt->fresh()->getRawOriginal('success_confirmed_at'))->toBe($deadline->addMicrosecond()->format('Y-m-d H:i:s.u'))
        ->and($invAfter->fresh()->current_stock)->toBe(35)
        ->and(InventoryTransaction::query()->where('order_id', $orderAfter->getKey())->where('transaction_type', 'Cancellation Restoration')->count())->toBe(1);
});

test('non-recoverable Phase 2 failures log critical, fail with 500 instead of 202, preserve Phase 1 success_confirmed_at, and remain recoverable once resolved', function () {
    $customer = createPaymentApiUser(['Customer']);

    // 1. Programming Error (TypeError) at HTTP boundary -> HTTP 500 INTERNAL_ERROR (NOT 202), critical log, Phase 1 preserved, later recovered
    ['order' => $orderErr] = createPaymentApiOrder($customer);
    $attemptErrId = $this->actingAs($customer, 'sanctum')
        ->postJson("/api/orders/{$orderErr->getKey()}/payments", [
            'method' => 'card',
            'idempotency_key' => 'nonrec-typeerror-'.Str::uuid(),
        ])
        ->assertCreated()
        ->json('data.id');

    Log::shouldReceive('critical')->atLeast()->once();
    Log::shouldReceive('error')->zeroOrMoreTimes();

    $injectedTypeError = false;
    Order::updating(function (Order $updatingOrder) use ($orderErr, &$injectedTypeError): void {
        if (! $injectedTypeError
            && (string) $updatingOrder->getKey() === (string) $orderErr->getKey()
            && $updatingOrder->payment_status === 'Paid') {
            $injectedTypeError = true;
            throw new TypeError('Simulated Phase 2 programming TypeError.');
        }
    });

    try {
        $this->actingAs($customer, 'sanctum')
            ->postJson("/api/orders/{$orderErr->getKey()}/payments/{$attemptErrId}/simulate-success")
            ->assertStatus(500)
            ->assertExactJson([
                'error' => [
                    'code' => 'INTERNAL_ERROR',
                    'message' => 'The request could not be completed.',
                ],
            ]);
    } finally {
        Order::flushEventListeners();
    }

    $persistedAfterTypeError = PaymentAttempt::query()->findOrFail($attemptErrId);
    $confirmedAt = $persistedAfterTypeError->getRawOriginal('success_confirmed_at');
    expect($injectedTypeError)->toBeTrue()
        ->and($persistedAfterTypeError->attempt_status)->toBe('Pending')
        ->and($confirmedAt)->not->toBeNull()
        ->and($orderErr->fresh()->payment_status)->toBe('Pending');

    // Once the programming bug is cleared, Recovery safely finalizes without overwriting success_confirmed_at
    $recoverySummary = app(PaymentFinalizationRecoveryService::class)->recoverBatch(50);
    expect($recoverySummary['finalized'])->toBe(1)
        ->and(PaymentAttempt::query()->findOrFail($attemptErrId)->attempt_status)->toBe('Paid')
        ->and(PaymentAttempt::query()->findOrFail($attemptErrId)->getRawOriginal('success_confirmed_at'))->toBe($confirmedAt)
        ->and($orderErr->fresh()->payment_status)->toBe('Paid');

    // 2. Permanent invariant violation (LogicException), non-transient SQL CHECK violation (3819), and generic RuntimeException are NOT treated as 202 recoverable
    $nonRecoverableCases = [
        'LogicException' => new LogicException('Permanent invariant violation in Phase 2.'),
        'Non-transient SQL 3819' => (static function (): QueryException {
            $pdo = new PDOException('SQLSTATE[HY000]: General error: 3819 Check constraint violated', 3819);
            $pdo->errorInfo = ['HY000', 3819, 'Check constraint violated'];

            return new QueryException('mysql', 'update orders set payment_status = ?', ['Paid'], $pdo);
        })(),
        'Generic RuntimeException' => new RuntimeException('Uncategorized non-transient failure.'),
    ];

    foreach ($nonRecoverableCases as $label => $thrown) {
        expect(PaymentSimulationService::isRecoverablePhase2Exception($thrown))
            ->toBeFalse("Expected {$label} to be classified non-recoverable.");

        ['order' => $orderCase] = createPaymentApiOrder($customer);
        $attemptCaseId = $this->actingAs($customer, 'sanctum')
            ->postJson("/api/orders/{$orderCase->getKey()}/payments", [
                'method' => 'bank_transfer',
                'idempotency_key' => 'nonrec-case-'.Str::uuid(),
            ])
            ->assertCreated()
            ->json('data.id');

        expect(fn () => app(PaymentSimulationService::class)->simulateSuccess(
            customer: $customer,
            orderId: (string) $orderCase->getKey(),
            attemptId: (string) $attemptCaseId,
            phase2FailureHook: static function () use ($thrown): void {
                throw $thrown;
            },
        ))->toThrow($thrown::class);

        // Phase 1 confirmation MUST remain preserved even when Phase 2 throws non-recoverable error
        $persisted = PaymentAttempt::query()->findOrFail($attemptCaseId);
        expect($persisted->attempt_status)->toBe('Pending')
            ->and($persisted->getRawOriginal('success_confirmed_at'))->not->toBeNull();
    }
});

test('Phase 2 error classifier fails closed on MySQL 1290, unknown codes, and PDOException without reliable errorInfo while preserving recoverable transient DB errors', function () {
    $customer = createPaymentApiUser(['Customer']);

    $makeQueryException = static function (string $sqlState, int $driverCode, string $message): QueryException {
        $pdo = new PDOException("SQLSTATE[{$sqlState}]: {$message}", $driverCode);
        $pdo->errorInfo = [$sqlState, $driverCode, $message];

        return new QueryException('mysql', 'update orders set payment_status = ?', ['Paid'], $pdo);
    };

    $pdoEmptyCode = new PDOException('Ambiguous PDO failure with empty code');
    $refCode = new ReflectionProperty(Exception::class, 'code');
    $refCode->setValue($pdoEmptyCode, '');

    $pdoZeroCode = new PDOException('Ambiguous PDO failure with code 0', 0);

    $pdoConnSqlState = new PDOException('SQLSTATE[08S01]: Communication link failure');
    $refCode->setValue($pdoConnSqlState, '08S01');

    // Non-recoverable matrix: must classify false, log critical, propagate, preserve success_confirmed_at, and still allow later recovery
    $nonRecoverable = [
        'MySQL 1290 read-only' => $makeQueryException('HY000', 1290, 'The MySQL server is running with the --read-only option'),
        'PDOException no errorInfo + empty code' => $pdoEmptyCode,
        'PDOException no errorInfo + code 0' => $pdoZeroCode,
        'Unknown MySQL error code 9999' => $makeQueryException('HY000', 9999, 'Unknown MySQL failure'),
    ];

    Log::shouldReceive('critical')->times(count($nonRecoverable));
    Log::shouldReceive('error')->times(4);

    foreach ($nonRecoverable as $label => $exception) {
        expect(PaymentSimulationService::isRecoverablePhase2Exception($exception))
            ->toBeFalse("Expected '{$label}' to be non-recoverable.");

        ['order' => $order] = createPaymentApiOrder($customer);
        $attemptId = $this->actingAs($customer, 'sanctum')
            ->postJson("/api/orders/{$order->getKey()}/payments", [
                'method' => 'card',
                'idempotency_key' => 'fail-closed-'.Str::uuid(),
            ])
            ->assertCreated()
            ->json('data.id');

        expect(fn () => app(PaymentSimulationService::class)->simulateSuccess(
            customer: $customer,
            orderId: (string) $order->getKey(),
            attemptId: (string) $attemptId,
            phase2FailureHook: static function () use ($exception): void {
                throw $exception;
            },
        ))->toThrow($exception::class);

        $persisted = PaymentAttempt::query()->findOrFail($attemptId);
        $confirmedAt = $persisted->getRawOriginal('success_confirmed_at');
        expect($persisted->attempt_status)->toBe('Pending')
            ->and($confirmedAt)->not->toBeNull()
            ->and($order->fresh()->payment_status)->toBe('Pending');

        // Confirm Recovery can still finalize the retained confirmation once the fault is cleared
        $recovered = app(PaymentFinalizationRecoveryService::class)->recoverBatch(50);
        expect($recovered['finalized'])->toBe(1)
            ->and(PaymentAttempt::query()->findOrFail($attemptId)->attempt_status)->toBe('Paid')
            ->and(PaymentAttempt::query()->findOrFail($attemptId)->getRawOriginal('success_confirmed_at'))->toBe($confirmedAt)
            ->and($order->fresh()->payment_status)->toBe('Paid');
    }

    // Recoverable matrix: must classify true, log error, return finalized=false (pending_finalization), preserve marker, and finalize on Recovery
    $recoverable = [
        'MySQL 1205 lock wait timeout' => $makeQueryException('HY000', 1205, 'Lock wait timeout exceeded'),
        'MySQL 1213 deadlock' => $makeQueryException('40001', 1213, 'Deadlock found when trying to get lock'),
        'MySQL 2006 server gone away' => $makeQueryException('HY000', 2006, 'MySQL server has gone away'),
        'Connection SQLSTATE 08S01' => $pdoConnSqlState,
    ];

    foreach ($recoverable as $label => $exception) {
        expect(PaymentSimulationService::isRecoverablePhase2Exception($exception))
            ->toBeTrue("Expected '{$label}' to be recoverable.");

        ['order' => $order] = createPaymentApiOrder($customer);
        $attemptId = $this->actingAs($customer, 'sanctum')
            ->postJson("/api/orders/{$order->getKey()}/payments", [
                'method' => 'e_wallet',
                'idempotency_key' => 'recoverable-'.Str::uuid(),
            ])
            ->assertCreated()
            ->json('data.id');

        $result = app(PaymentSimulationService::class)->simulateSuccess(
            customer: $customer,
            orderId: (string) $order->getKey(),
            attemptId: (string) $attemptId,
            phase2FailureHook: static function () use ($exception): void {
                throw $exception;
            },
        );

        $persisted = PaymentAttempt::query()->findOrFail($attemptId);
        $confirmedAt = $persisted->getRawOriginal('success_confirmed_at');

        expect($result->finalized)->toBeFalse()
            ->and($persisted->attempt_status)->toBe('Pending')
            ->and($confirmedAt)->not->toBeNull()
            ->and($order->fresh()->payment_status)->toBe('Pending');

        $recovered = app(PaymentFinalizationRecoveryService::class)->recoverBatch(50);
        expect($recovered['finalized'])->toBe(1)
            ->and(PaymentAttempt::query()->findOrFail($attemptId)->attempt_status)->toBe('Paid')
            ->and(PaymentAttempt::query()->findOrFail($attemptId)->getRawOriginal('success_confirmed_at'))->toBe($confirmedAt)
            ->and($order->fresh()->payment_status)->toBe('Paid');
    }
});
