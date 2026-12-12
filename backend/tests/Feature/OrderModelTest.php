<?php

use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\OrderAddressSnapshot;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    DB::beginTransaction();

    DB::table('currencies')->insertOrIgnore([
        ['currency_code' => 'MYR', 'currency_name' => 'Malaysian Ringgit'],
        ['currency_code' => 'SGD', 'currency_name' => 'Singapore Dollar'],
        ['currency_code' => 'USD', 'currency_name' => 'US Dollar'],
    ]);
});

afterEach(function () {
    DB::rollBack();
});

function createOrderModelTestUser(string $name = 'Order Model User'): User
{
    $user = new User;
    $user->name = $name;
    $user->email = 'order-model-'.Str::uuid().'@example.test';
    $user->password = 'order-model-test-password';
    $user->account_country = 'MY';
    $user->save();

    return $user;
}

function createOrderModelTestProductAndInventory(int $currentStock = 30): array
{
    $category = new Category;
    $category->name = 'Order Model Category '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->name = 'Order Model Product '.Str::random(5);
    $product->sku = 'ORD-MDL-'.Str::upper(Str::random(8));
    $product->category_id = $category->getKey();
    $product->is_active = true;
    $product->save();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = $currentStock;
    $inventory->save();

    return [$product, $inventory];
}

function createOrderModelTestOrder(
    User $customer,
    ?User $cancelledBy = null,
    string $orderStatus = 'Pending',
    string $paymentStatus = 'Unpaid',
    string $currency = 'MYR',
    string $subtotal = '100.00',
    string $shippingFee = '0.00',
    string $total = '100.00',
    ?string $cancellationReason = null,
): Order {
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
    $order->save();

    return $order;
}

test('order, order item, and order address snapshot models match migration table, timestamp, and mass-assignment conventions', function () {
    $order = new Order;
    $item = new OrderItem;
    $snapshot = new OrderAddressSnapshot;

    expect($order->getTable())->toBe('orders')
        ->and($order->getKeyName())->toBe('id')
        ->and($order->usesTimestamps())->toBeTrue()
        ->and($order->getCreatedAtColumn())->toBe('created_at')
        ->and($order->getUpdatedAtColumn())->toBe('updated_at')
        ->and($order->getDateFormat())->toBe('Y-m-d H:i:s.u')
        ->and($order->getFillable())->toBe([])
        ->and($order->getGuarded())->toBe(['*'])
        ->and($item->getTable())->toBe('order_items')
        ->and($item->getKeyName())->toBe('id')
        ->and($item->usesTimestamps())->toBeFalse()
        ->and($item->getFillable())->toBe([])
        ->and($item->getGuarded())->toBe(['*'])
        ->and($snapshot->getTable())->toBe('order_address_snapshots')
        ->and($snapshot->getKeyName())->toBe('id')
        ->and($snapshot->usesTimestamps())->toBeFalse()
        ->and($snapshot->getFillable())->toBe([])
        ->and($snapshot->getGuarded())->toBe(['*']);
});

test('order persists UTC microsecond timestamps and exact DECIMAL(12,2) monetary precision without float casts', function () {
    $customer = createOrderModelTestUser();
    $explicitCreatedAt = CarbonImmutable::parse('2026-12-10 06:30:45.123456', 'UTC');
    $explicitUpdatedAt = CarbonImmutable::parse('2026-12-10 06:31:00.654321', 'UTC');

    $order = new Order;
    $order->customer_id = $customer->getKey();
    $order->order_status = 'Pending';
    $order->payment_status = 'Unpaid';
    $order->order_currency = 'USD';
    $order->subtotal = '9999999989.99';
    $order->shipping_fee_snapshot = '10.00';
    $order->total = '9999999999.99';
    $order->created_at = Carbon::instance($explicitCreatedAt);
    $order->updated_at = Carbon::instance($explicitUpdatedAt);
    $order->save();

    $reloaded = Order::query()->findOrFail($order->getKey());

    expect($reloaded->created_at)->toBeInstanceOf(CarbonInterface::class)
        ->and($reloaded->updated_at)->toBeInstanceOf(CarbonInterface::class)
        ->and($reloaded->created_at->getTimezone()->getName())->toBe('UTC')
        ->and($reloaded->updated_at->getTimezone()->getName())->toBe('UTC')
        ->and($reloaded->created_at->format('Y-m-d H:i:s.u'))->toBe('2026-12-10 06:30:45.123456')
        ->and($reloaded->updated_at->format('Y-m-d H:i:s.u'))->toBe('2026-12-10 06:31:00.654321')
        ->and($reloaded->subtotal)->toBe('9999999989.99')
        ->and($reloaded->subtotal)->toBeString()
        ->and($reloaded->shipping_fee_snapshot)->toBe('10.00')
        ->and($reloaded->shipping_fee_snapshot)->toBeString()
        ->and($reloaded->total)->toBe('9999999999.99')
        ->and($reloaded->total)->toBeString();

    $this->assertDatabaseHas('orders', [
        'id' => $order->getKey(),
        'subtotal' => '9999999989.99',
        'shipping_fee_snapshot' => '10.00',
        'total' => '9999999999.99',
        'created_at' => '2026-12-10 06:30:45.123456',
        'updated_at' => '2026-12-10 06:31:00.654321',
    ]);
});

test('order, order item, and order address snapshot preserve unsigned BIGINT identifiers without unsafe integer casts', function () {
    $order = new Order;
    $item = new OrderItem;
    $snapshot = new OrderAddressSnapshot;

    expect($order->getCasts())->not->toHaveKey('customer_id')
        ->and($order->getCasts())->not->toHaveKey('cancelled_by')
        ->and($item->getCasts())->not->toHaveKey('order_id')
        ->and($item->getCasts())->not->toHaveKey('product_id')
        ->and($snapshot->getCasts())->not->toHaveKey('order_id');

    $order->setRawAttributes([
        'id' => '18446744073709551615',
        'customer_id' => '9007199254740993',
        'cancelled_by' => '9007199254740995',
        'subtotal' => '125.50',
        'shipping_fee_snapshot' => '5.00',
        'total' => '130.50',
    ], true);

    $item->setRawAttributes([
        'id' => '18446744073709551614',
        'order_id' => '18446744073709551615',
        'product_id' => '9007199254740997',
        'quantity' => '4',
        'unit_price_snapshot' => '1234567890.15',
    ], true);

    $snapshot->setRawAttributes([
        'id' => '18446744073709551613',
        'order_id' => '18446744073709551615',
    ], true);

    expect((string) $order->getRawOriginal('id'))->toBe('18446744073709551615')
        ->and($order->customer_id)->toBe('9007199254740993')
        ->and($order->cancelled_by)->toBe('9007199254740995')
        ->and((string) $item->getRawOriginal('id'))->toBe('18446744073709551614')
        ->and($item->order_id)->toBe('18446744073709551615')
        ->and($item->product_id)->toBe('9007199254740997')
        ->and($item->quantity)->toBe(4)
        ->and($item->quantity)->toBeInt()
        ->and($item->unit_price_snapshot)->toBe('1234567890.15')
        ->and($item->unit_price_snapshot)->toBeString()
        ->and((string) $snapshot->getRawOriginal('id'))->toBe('18446744073709551613')
        ->and($snapshot->order_id)->toBe('18446744073709551615');
});

test('order customer and cancelledBy relationships and inverse user orders and cancelledOrders relationships resolve distinctly', function () {
    $customer = createOrderModelTestUser('Customer Owner');
    $staff = createOrderModelTestUser('Cancelling Staff');

    $activeOrder = createOrderModelTestOrder($customer);
    $cancelledOrder = createOrderModelTestOrder(
        customer: $customer,
        cancelledBy: $staff,
        orderStatus: 'Cancelled',
        paymentStatus: 'Unpaid',
        cancellationReason: 'Cancelled by staff on request',
    );

    expect($activeOrder->customer())->toBeInstanceOf(BelongsTo::class)
        ->and($activeOrder->cancelledBy())->toBeInstanceOf(BelongsTo::class)
        ->and($customer->orders())->toBeInstanceOf(HasMany::class)
        ->and($staff->cancelledOrders())->toBeInstanceOf(HasMany::class);

    $loadedActive = Order::query()->with(['customer', 'cancelledBy'])->findOrFail($activeOrder->getKey());
    expect($loadedActive->customer->getKey())->toBe($customer->getKey())
        ->and($loadedActive->cancelled_by)->toBeNull()
        ->and($loadedActive->cancelledBy)->toBeNull();

    $loadedCancelled = Order::query()->with(['customer', 'cancelledBy'])->findOrFail($cancelledOrder->getKey());
    expect($loadedCancelled->customer->getKey())->toBe($customer->getKey())
        ->and($loadedCancelled->cancelledBy)->toBeInstanceOf(User::class)
        ->and($loadedCancelled->cancelledBy->getKey())->toBe($staff->getKey());

    $loadedCustomer = User::query()->with(['orders', 'cancelledOrders'])->findOrFail($customer->getKey());
    expect($loadedCustomer->orders->pluck('id')->sort()->values()->all())
        ->toBe([$activeOrder->getKey(), $cancelledOrder->getKey()])
        ->and($loadedCustomer->cancelledOrders)->toHaveCount(0);

    $loadedStaff = User::query()->with(['orders', 'cancelledOrders'])->findOrFail($staff->getKey());
    expect($loadedStaff->orders)->toHaveCount(0)
        ->and($loadedStaff->cancelledOrders->pluck('id')->all())
        ->toBe([$cancelledOrder->getKey()]);
});

test('order items and product orderItems relationships persist without timestamps and support multiple lines for the same product', function () {
    $customer = createOrderModelTestUser();
    [$product] = createOrderModelTestProductAndInventory();
    $order = createOrderModelTestOrder($customer, currency: 'SGD', subtotal: '45.50', shippingFee: '5.00', total: '50.50');

    $firstItem = new OrderItem;
    $firstItem->order_id = $order->getKey();
    $firstItem->product_id = $product->getKey();
    $firstItem->quantity = 2;
    $firstItem->product_name_snapshot = 'Snapshot Product Name A';
    $firstItem->sku_snapshot = 'SNAP-SKU-001';
    $firstItem->unit_price_snapshot = '15.25';
    $firstItem->currency_code = 'SGD';
    $firstItem->save();

    $secondItem = new OrderItem;
    $secondItem->order_id = $order->getKey();
    $secondItem->product_id = $product->getKey();
    $secondItem->quantity = 1;
    $secondItem->product_name_snapshot = 'Snapshot Product Name B';
    $secondItem->sku_snapshot = 'SNAP-SKU-001';
    $secondItem->unit_price_snapshot = '15.00';
    $secondItem->currency_code = 'SGD';
    $secondItem->save();

    expect($order->items())->toBeInstanceOf(HasMany::class)
        ->and($firstItem->order())->toBeInstanceOf(BelongsTo::class)
        ->and($firstItem->product())->toBeInstanceOf(BelongsTo::class)
        ->and($product->orderItems())->toBeInstanceOf(HasMany::class);

    $loadedOrder = Order::query()->with('items')->findOrFail($order->getKey());
    expect($loadedOrder->items)->toHaveCount(2)
        ->and($loadedOrder->items->pluck('id')->sort()->values()->all())
        ->toBe([$firstItem->getKey(), $secondItem->getKey()]);

    $loadedItem = OrderItem::query()->with(['order', 'product'])->findOrFail($firstItem->getKey());
    expect($loadedItem->order->getKey())->toBe($order->getKey())
        ->and($loadedItem->product->getKey())->toBe($product->getKey())
        ->and($loadedItem->quantity)->toBe(2)
        ->and($loadedItem->unit_price_snapshot)->toBe('15.25')
        ->and($loadedItem->sku_snapshot)->toBe('SNAP-SKU-001')
        ->and($loadedItem->currency_code)->toBe('SGD');

    $loadedProduct = Product::query()->with('orderItems')->findOrFail($product->getKey());
    expect($loadedProduct->orderItems)->toHaveCount(2)
        ->and($loadedProduct->orderItems->pluck('id')->sort()->values()->all())
        ->toBe([$firstItem->getKey(), $secondItem->getKey()]);
});

test('order addressSnapshot relationship and inverse orderAddressSnapshot order relationship persist without timestamps', function () {
    $customer = createOrderModelTestUser();
    $order = createOrderModelTestOrder($customer);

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

    expect($order->addressSnapshot())->toBeInstanceOf(HasOne::class)
        ->and($snapshot->order())->toBeInstanceOf(BelongsTo::class);

    $loadedOrder = Order::query()->with('addressSnapshot')->findOrFail($order->getKey());
    expect($loadedOrder->addressSnapshot)->toBeInstanceOf(OrderAddressSnapshot::class)
        ->and($loadedOrder->addressSnapshot->getKey())->toBe($snapshot->getKey())
        ->and($loadedOrder->addressSnapshot->recipient_full_name)->toBe('Alex Tan')
        ->and($loadedOrder->addressSnapshot->address_line_2)->toBeNull()
        ->and($loadedOrder->addressSnapshot->country)->toBe('MY');

    $loadedSnapshot = OrderAddressSnapshot::query()->with('order')->findOrFail($snapshot->getKey());
    expect($loadedSnapshot->order)->toBeInstanceOf(Order::class)
        ->and($loadedSnapshot->order->getKey())->toBe($order->getKey());
});

test('order inventoryTransactions relationship and inverse inventoryTransaction order relationship resolve with nullable order_id', function () {
    $customer = createOrderModelTestUser();
    [, $inventory] = createOrderModelTestProductAndInventory(50);
    $order = createOrderModelTestOrder($customer);
    $now = CarbonImmutable::now('UTC');

    $salesDeduction = new InventoryTransaction;
    $salesDeduction->inventory_id = $inventory->getKey();
    $salesDeduction->user_id = null;
    $salesDeduction->order_id = $order->getKey();
    $salesDeduction->reference_number = sprintf('INV-%s-%06d', $now->format('Ymd'), random_int(100000, 999999));
    $salesDeduction->transaction_type = 'Sales Deduction';
    $salesDeduction->movement_direction = 'OUT';
    $salesDeduction->quantity = 5;
    $salesDeduction->reason = null;
    $salesDeduction->created_at = Carbon::instance($now);
    $salesDeduction->save();

    $manualTx = new InventoryTransaction;
    $manualTx->inventory_id = $inventory->getKey();
    $manualTx->user_id = $customer->getKey();
    $manualTx->order_id = null;
    $manualTx->reference_number = sprintf('INV-%s-%06d', $now->format('Ymd'), random_int(100000, 999999));
    $manualTx->transaction_type = 'Stock In';
    $manualTx->movement_direction = 'IN';
    $manualTx->quantity = 10;
    $manualTx->reason = 'Manual restock';
    $manualTx->created_at = Carbon::instance($now);
    $manualTx->save();

    expect($order->inventoryTransactions())->toBeInstanceOf(HasMany::class)
        ->and($salesDeduction->order())->toBeInstanceOf(BelongsTo::class);

    $loadedOrder = Order::query()->with('inventoryTransactions')->findOrFail($order->getKey());
    expect($loadedOrder->inventoryTransactions)->toHaveCount(1)
        ->and($loadedOrder->inventoryTransactions->first()->getKey())->toBe($salesDeduction->getKey());

    $loadedSalesTx = InventoryTransaction::query()->with('order')->findOrFail($salesDeduction->getKey());
    expect($loadedSalesTx->order)->toBeInstanceOf(Order::class)
        ->and($loadedSalesTx->order->getKey())->toBe($order->getKey());

    $loadedManualTx = InventoryTransaction::query()->with('order')->findOrFail($manualTx->getKey());
    expect($loadedManualTx->order_id)->toBeNull()
        ->and($loadedManualTx->order)->toBeNull();
});
