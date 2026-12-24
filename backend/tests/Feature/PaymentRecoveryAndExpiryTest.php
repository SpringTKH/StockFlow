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
use App\Services\OrderPaymentExpiryService;
use App\Services\PaymentFinalizationRecoveryService;
use App\Support\InventoryTransactionReferenceGenerator;
use App\Support\PaymentAggregateStatusResolver;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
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

function createExpiryTestOrderFixture(
    CarbonImmutable $createdAtUtc,
    string $orderStatus = 'Pending',
    string $paymentStatus = 'Unpaid',
    int $stock = 10,
    int $quantity = 4,
    bool $withSalesDeduction = true,
): array {
    $customer = new User;
    $customer->name = 'Expiry Customer';
    $customer->email = 'exp-cust-'.Str::uuid().'@example.test';
    $customer->password = 'expiry-password';
    $customer->account_country = 'MY';
    $customer->save();
    $customer->roles()->sync([Role::query()->where('role_name', 'Customer')->value('id')]);

    $category = new Category;
    $category->name = 'Exp Cat '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->category_id = $category->getKey();
    $product->name = 'Exp Product '.Str::random(6);
    $product->sku = 'EXP-'.strtoupper(Str::random(10));
    $product->is_active = true;
    $product->save();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = $stock;
    $inventory->save();

    $order = new Order;
    $order->customer_id = $customer->getKey();
    $order->cancelled_by = null;
    $order->order_status = $orderStatus;
    $order->payment_status = $paymentStatus;
    $order->order_currency = 'MYR';
    $order->subtotal = '80.00';
    $order->shipping_fee_snapshot = '0.00';
    $order->total = '80.00';
    $order->cancellation_reason = $orderStatus === 'Cancelled' ? 'Corrupt invariant test fixture' : null;
    $order->created_at = Carbon::instance($createdAtUtc);
    $order->updated_at = Carbon::instance($createdAtUtc);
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
    $snapshot->recipient_full_name = 'Expiry Customer';
    $snapshot->contact_phone_number = '+60 12-345 6789';
    $snapshot->address_line_1 = '24 Expiry Lane';
    $snapshot->address_line_2 = null;
    $snapshot->city_or_town = 'Kuala Lumpur';
    $snapshot->state_or_province = 'WP';
    $snapshot->postal_code = '50450';
    $snapshot->country = 'MY';
    $snapshot->save();

    $deduction = null;
    if ($withSalesDeduction) {
        $deduction = new InventoryTransaction;
        $deduction->inventory_id = $inventory->getKey();
        $deduction->user_id = null;
        $deduction->order_id = $order->getKey();
        $deduction->reference_number = app(InventoryTransactionReferenceGenerator::class)->generate($createdAtUtc);
        $deduction->transaction_type = 'Sales Deduction';
        $deduction->movement_direction = 'OUT';
        $deduction->quantity = $quantity;
        $deduction->reason = null;
        $deduction->idempotency_key = null;
        $deduction->created_at = Carbon::instance($createdAtUtc);
        $deduction->save();
    }

    return [
        'customer' => $customer,
        'order' => $order,
        'product' => $product,
        'inventory' => $inventory,
        'deduction' => $deduction,
    ];
}

function createExpiryTestAttempt(
    Order $order,
    string $status = 'Pending',
    ?CarbonImmutable $successConfirmedAt = null,
    ?string $failureReason = null,
): PaymentAttempt {
    $now = app(PaymentAggregateStatusResolver::class)->mysqlUtcNow();

    $attempt = new PaymentAttempt;
    $attempt->order_id = $order->getKey();
    $attempt->idempotency_key = 'exp-attempt-'.Str::uuid();
    $attempt->method = 'card';
    $attempt->attempt_status = $status;
    $attempt->attempted_at = Carbon::instance($now);
    $attempt->failure_reason = $failureReason;
    $attempt->success_confirmed_at = $successConfirmedAt !== null ? Carbon::instance($successConfirmedAt) : null;
    $attempt->save();

    return $attempt;
}

test('expiry boundary arbitration enforces strict success_confirmed_at < payment_deadline across <, =, and > cases', function () {
    $mysqlNow = app(PaymentAggregateStatusResolver::class)->mysqlUtcNow();
    // Order created 25 hours ago -> deadline was 1 hour ago (strictly expired at mysqlNow)
    $createdAt = $mysqlNow->subHours(25);
    $deadline = $createdAt->addHours(24);

    // Case 1: success_confirmed_at < payment_deadline (1 microsecond BEFORE deadline) -> SUCCESS WINS
    $before = createExpiryTestOrderFixture($createdAt, paymentStatus: 'Pending', stock: 10, quantity: 3);
    $beforeAttempt = createExpiryTestAttempt($before['order'], 'Pending', $deadline->subMicrosecond());

    // Case 2: success_confirmed_at = payment_deadline (EXACT equality) -> EXPIRY WINS
    $equal = createExpiryTestOrderFixture($createdAt, paymentStatus: 'Pending', stock: 20, quantity: 4);
    $equalAttempt = createExpiryTestAttempt($equal['order'], 'Pending', $deadline);

    // Case 3: success_confirmed_at > payment_deadline (1 microsecond AFTER deadline) -> EXPIRY WINS
    $after = createExpiryTestOrderFixture($createdAt, paymentStatus: 'Pending', stock: 30, quantity: 5);
    $afterAttempt = createExpiryTestAttempt($after['order'], 'Pending', $deadline->addMicrosecond());

    $expirySummary = app(OrderPaymentExpiryService::class)->expireBatch(50);

    expect($expirySummary['deferred_to_recovery'])->toBeGreaterThanOrEqual(1)
        ->and($expirySummary['expired'])->toBeGreaterThanOrEqual(2);

    // Verify Case 1 (< deadline): NOT cancelled, NOT failed, stock NOT restored; Recovery then finalizes to Paid
    expect($before['order']->fresh()->order_status)->toBe('Pending')
        ->and($before['order']->fresh()->payment_status)->toBe('Pending')
        ->and($beforeAttempt->fresh()->attempt_status)->toBe('Pending')
        ->and($before['inventory']->fresh()->current_stock)->toBe(10);

    $recoverySummary = app(PaymentFinalizationRecoveryService::class)->recoverBatch(50);
    expect($recoverySummary['finalized'])->toBe(1)
        ->and($before['order']->fresh()->order_status)->toBe('Pending')
        ->and($before['order']->fresh()->payment_status)->toBe('Paid')
        ->and($beforeAttempt->fresh()->attempt_status)->toBe('Paid')
        ->and($beforeAttempt->fresh()->getRawOriginal('success_confirmed_at'))->toBe($deadline->subMicrosecond()->format('Y-m-d H:i:s.u'));

    // Repeated Recovery is idempotent
    $repeatRecovery = app(PaymentFinalizationRecoveryService::class)->recoverBatch(50);
    expect($repeatRecovery['scanned'])->toBe(0)
        ->and($repeatRecovery['finalized'])->toBe(0);

    // Verify Case 2 (= deadline): EXPIRED, Failed with order_expired, cancelled_by=NULL, exact reason, stock restored
    expect($equal['order']->fresh()->order_status)->toBe('Cancelled')
        ->and($equal['order']->fresh()->cancelled_by)->toBeNull()
        ->and($equal['order']->fresh()->cancellation_reason)->toBe(OrderPaymentExpiryService::EXPIRY_CANCELLATION_REASON)
        ->and($equal['order']->fresh()->payment_status)->toBe('Failed')
        ->and($equalAttempt->fresh()->attempt_status)->toBe('Failed')
        ->and($equalAttempt->fresh()->failure_reason)->toBe('order_expired')
        ->and($equal['inventory']->fresh()->current_stock)->toBe(24)
        ->and(InventoryTransaction::query()->where('order_id', $equal['order']->getKey())->where('transaction_type', 'Cancellation Restoration')->count())->toBe(1);

    // Verify Case 3 (> deadline): EXPIRED, Failed with order_expired, cancelled_by=NULL, exact reason, stock restored
    expect($after['order']->fresh()->order_status)->toBe('Cancelled')
        ->and($after['order']->fresh()->cancelled_by)->toBeNull()
        ->and($after['order']->fresh()->cancellation_reason)->toBe(OrderPaymentExpiryService::EXPIRY_CANCELLATION_REASON)
        ->and($after['order']->fresh()->payment_status)->toBe('Failed')
        ->and($afterAttempt->fresh()->attempt_status)->toBe('Failed')
        ->and($afterAttempt->fresh()->failure_reason)->toBe('order_expired')
        ->and($after['inventory']->fresh()->current_stock)->toBe(35)
        ->and(InventoryTransaction::query()->where('order_id', $after['order']->getKey())->where('transaction_type', 'Cancellation Restoration')->count())->toBe(1);
});

test('expiry cancels unpaid orders with 0 attempts keeping payment_status Unpaid, follows BR-06 lock order, and is idempotent on repeat runs', function () {
    $mysqlNow = app(PaymentAggregateStatusResolver::class)->mysqlUtcNow();
    $expiredFixture = createExpiryTestOrderFixture($mysqlNow->subHours(26), paymentStatus: 'Unpaid', stock: 15, quantity: 6);
    $freshFixture = createExpiryTestOrderFixture($mysqlNow->subHours(2), paymentStatus: 'Unpaid', stock: 20, quantity: 2);

    $sqlLog = [];
    DB::listen(function (QueryExecuted $query) use (&$sqlLog): void {
        $sqlLog[] = strtolower($query->sql);
    });

    $outcome = app(OrderPaymentExpiryService::class)->expireOrder((string) $expiredFixture['order']->getKey());
    expect($outcome)->toBe('expired');

    // Verify lock ordering: orders -> payment_attempts -> inventory_transactions -> products -> inventories
    $orderIdx = null;
    $attemptIdx = null;
    $txIdx = null;
    $prodIdx = null;
    $invIdx = null;

    foreach ($sqlLog as $idx => $sql) {
        if ($orderIdx === null && str_contains($sql, 'from `orders`') && str_contains($sql, 'for update')) {
            $orderIdx = $idx;
        }
        if ($attemptIdx === null && str_contains($sql, 'from `payment_attempts`') && str_contains($sql, 'for update')) {
            $attemptIdx = $idx;
        }
        if ($txIdx === null && str_contains($sql, 'from `inventory_transactions`') && str_contains($sql, 'for update')) {
            $txIdx = $idx;
        }
        if ($prodIdx === null && str_contains($sql, 'from `products`') && str_contains($sql, 'for update')) {
            $prodIdx = $idx;
        }
        if ($invIdx === null && str_contains($sql, 'from `inventories`') && str_contains($sql, 'for update')) {
            $invIdx = $idx;
        }
    }

    expect($orderIdx)->not->toBeNull()
        ->and($attemptIdx)->not->toBeNull()
        ->and($txIdx)->not->toBeNull()
        ->and($prodIdx)->not->toBeNull()
        ->and($invIdx)->not->toBeNull()
        ->and($orderIdx)->toBeLessThan($attemptIdx)
        ->and($attemptIdx)->toBeLessThan($txIdx)
        ->and($txIdx)->toBeLessThan($prodIdx)
        ->and($prodIdx)->toBeLessThan($invIdx);

    expect($expiredFixture['order']->fresh()->order_status)->toBe('Cancelled')
        ->and($expiredFixture['order']->fresh()->cancelled_by)->toBeNull()
        ->and($expiredFixture['order']->fresh()->payment_status)->toBe('Unpaid')
        ->and($expiredFixture['order']->fresh()->cancellation_reason)->toBe(OrderPaymentExpiryService::EXPIRY_CANCELLATION_REASON)
        ->and($expiredFixture['inventory']->fresh()->current_stock)->toBe(21)
        ->and(InventoryTransaction::query()->where('order_id', $expiredFixture['order']->getKey())->where('transaction_type', 'Cancellation Restoration')->count())->toBe(1);

    // Unexpired order untouched
    expect(app(OrderPaymentExpiryService::class)->expireOrder((string) $freshFixture['order']->getKey()))->toBe('skipped')
        ->and($freshFixture['order']->fresh()->order_status)->toBe('Pending')
        ->and($freshFixture['inventory']->fresh()->current_stock)->toBe(20);

    // Repeated expiry run does not duplicate restoration or mutate stock
    $this->artisan('stockflow:expire-unpaid-orders', ['--limit' => 50])->assertSuccessful();
    expect($expiredFixture['inventory']->fresh()->current_stock)->toBe(21)
        ->and(InventoryTransaction::query()->where('order_id', $expiredFixture['order']->getKey())->where('transaction_type', 'Cancellation Restoration')->count())->toBe(1);
});

test('expiry rolls back atomically on restoration failure and recovery never erases valid success_confirmed_at on transient or persistent errors', function () {
    $mysqlNow = app(PaymentAggregateStatusResolver::class)->mysqlUtcNow();

    // 1. Expiry missing Sales Deduction fails closed (logs critical, rolls back everything)
    $brokenExpiry = createExpiryTestOrderFixture($mysqlNow->subHours(25), paymentStatus: 'Pending', stock: 12, quantity: 3, withSalesDeduction: false);
    $brokenAttempt = createExpiryTestAttempt($brokenExpiry['order'], 'Pending');

    Log::shouldReceive('critical')->atLeast()->once();
    Log::shouldReceive('error')->zeroOrMoreTimes();

    $summary = app(OrderPaymentExpiryService::class)->expireBatch(50);
    expect($summary['failed'])->toBeGreaterThanOrEqual(1)
        ->and($brokenExpiry['order']->fresh()->order_status)->toBe('Pending')
        ->and($brokenAttempt->fresh()->attempt_status)->toBe('Pending')
        ->and($brokenExpiry['inventory']->fresh()->current_stock)->toBe(12);

    // 2. Recovery transient DB failure (MySQL 2006 server gone away) logs error, preserves success_confirmed_at, and later succeeds
    $recoverable = createExpiryTestOrderFixture($mysqlNow->subHours(2), paymentStatus: 'Pending', stock: 9, quantity: 2);
    $confirmedAt = $mysqlNow->subHour();
    $recoverableAttempt = createExpiryTestAttempt($recoverable['order'], 'Pending', $confirmedAt);

    $failedRun = app(PaymentFinalizationRecoveryService::class)->recoverBatch(
        limit: 50,
        phase2FailureHook: static function (): void {
            $pdo = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away', 2006);
            $pdo->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];
            throw new QueryException('mysql', 'update orders set payment_status = ?', ['Paid'], $pdo);
        },
    );

    expect($failedRun['failed'])->toBeGreaterThanOrEqual(1)
        ->and($recoverableAttempt->fresh()->attempt_status)->toBe('Pending')
        ->and($recoverableAttempt->fresh()->getRawOriginal('success_confirmed_at'))->toBe($confirmedAt->format('Y-m-d H:i:s.u'));

    // Next recovery tick succeeds cleanly
    $this->artisan('stockflow:recover-payment-finalizations', ['--limit' => 50])->assertSuccessful();
    expect($recoverableAttempt->fresh()->attempt_status)->toBe('Paid')
        ->and($recoverable['order']->fresh()->payment_status)->toBe('Paid')
        ->and($recoverableAttempt->fresh()->getRawOriginal('success_confirmed_at'))->toBe($confirmedAt->format('Y-m-d H:i:s.u'));

    // 3. Persistent invariant failure (Cancelled order with qualifying success_confirmed_at) never erases marker
    $cancelledWithMarker = createExpiryTestOrderFixture($mysqlNow->subHours(3), orderStatus: 'Cancelled', paymentStatus: 'Pending', stock: 5, quantity: 1);
    DB::table('orders')->where('id', $cancelledWithMarker['order']->getKey())->update([
        'cancellation_reason' => 'Corrupt invariant test fixture',
    ]);
    $markerAttempt = createExpiryTestAttempt($cancelledWithMarker['order'], 'Pending', $mysqlNow->subHours(2));

    $invariantRun = app(PaymentFinalizationRecoveryService::class)->recoverBatch(50);
    expect($invariantRun['failed'])->toBe(1)
        ->and($markerAttempt->fresh()->attempt_status)->toBe('Pending')
        ->and($markerAttempt->fresh()->getRawOriginal('success_confirmed_at'))->not->toBeNull();
});

test('Artisan commands validate --limit and both commands are registered everyMinute with withoutOverlapping in Laravel Schedule', function () {
    $this->artisan('stockflow:recover-payment-finalizations', ['--limit' => '0'])->assertFailed();
    $this->artisan('stockflow:expire-unpaid-orders', ['--limit' => 'abc'])->assertFailed();

    $schedule = app(Schedule::class);
    $events = $schedule->events();

    $recoveryEvent = null;
    $expiryEvent = null;

    foreach ($events as $event) {
        $cmd = (string) $event->command;
        if (str_contains($cmd, 'stockflow:recover-payment-finalizations --limit=50')) {
            $recoveryEvent = $event;
        }
        if (str_contains($cmd, 'stockflow:expire-unpaid-orders --limit=50')) {
            $expiryEvent = $event;
        }
    }

    expect($recoveryEvent)->not->toBeNull()
        ->and($recoveryEvent->expression)->toBe('* * * * *')
        ->and($recoveryEvent->withoutOverlapping)->toBeTrue()
        ->and($expiryEvent)->not->toBeNull()
        ->and($expiryEvent->expression)->toBe('* * * * *')
        ->and($expiryEvent->withoutOverlapping)->toBeTrue();
});
