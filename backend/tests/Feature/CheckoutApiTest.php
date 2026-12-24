<?php

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\CheckoutIdempotency;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\OrderAddressSnapshot;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\SavedAddress;
use App\Models\User;
use App\Services\CheckoutService;
use App\Services\OrderCancellationService;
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
        ['currency_code' => 'USD', 'currency_name' => 'United States Dollar'],
    ]);
});

afterEach(function () {
    DB::rollBack();
});

function createCheckoutTestUser(array $roleNames, ?string $country = 'MY'): User
{
    $user = new User;
    $user->name = 'Checkout Test User';
    $user->email = 'checkout-'.Str::uuid().'@example.test';
    $user->password = 'checkout-test-password';
    $user->account_country = $country;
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

function createCheckoutTestAddress(User $user, string $country, bool $isDefault, string $label = 'Home'): SavedAddress
{
    $address = new SavedAddress;
    $address->user_id = $user->getKey();
    $address->recipient_full_name = $label.' Recipient';
    $address->contact_phone_number = '+60 12-345 6789';
    $address->address_line_1 = '10 '.$label.' Street';
    $address->address_line_2 = 'Suite 4B';
    $address->city_or_town = $country === 'SG' ? 'Singapore' : ($country === 'US' ? 'Seattle' : 'Kuala Lumpur');
    $address->state_or_province = $country === 'SG' ? 'Central' : ($country === 'US' ? 'Washington' : 'WP');
    $address->postal_code = $country === 'SG' ? '018956' : ($country === 'US' ? '98101' : '50450');
    $address->country = $country;
    $address->is_default = $isDefault;
    $address->save();

    return $address;
}

/**
 * @return array{product: Product, price: ProductPrice, inventory: Inventory}
 */
function createCheckoutTestProduct(string $currency, string $priceStr, int $stock, int $version = 1): array
{
    $category = new Category;
    $category->name = 'Checkout Cat '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->category_id = $category->getKey();
    $product->name = 'Checkout Product '.Str::random(6);
    $product->sku = 'CHK-'.strtoupper(Str::random(10));
    $product->is_active = true;
    $product->save();

    $price = new ProductPrice;
    $price->product_id = $product->getKey();
    $price->currency_code = $currency;
    $price->selling_price = $priceStr;
    $price->cost_price = '5.00';
    $price->price_version = $version;
    $price->save();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = $stock;
    $inventory->save();

    return ['product' => $product, 'price' => $price, 'inventory' => $inventory];
}

function addCheckoutCartItem(User $customer, Product $product, int $quantity): CartItem
{
    $cart = Cart::query()->where('user_id', $customer->getKey())->where('is_active', true)->first();
    if ($cart === null) {
        $cart = new Cart;
        $cart->user_id = $customer->getKey();
        $cart->is_active = true;
        $cart->save();
    }

    $item = new CartItem;
    $item->cart_id = $cart->getKey();
    $item->product_id = $product->getKey();
    $item->quantity = $quantity;
    $item->save();

    return $item;
}

test('successful checkout creates Order, OrderItems, immutable AddressSnapshot, Sales Deductions, consumes Cart, and replays 200', function () {
    $customer = createCheckoutTestUser(['Customer'], 'SG');
    $defaultAddr = createCheckoutTestAddress($customer, 'SG', true, 'SG Default');
    $altAddr = createCheckoutTestAddress($customer, 'SG', false, 'SG Alt');

    ['product' => $p1, 'inventory' => $inv1] = createCheckoutTestProduct('SGD', '25.50', 10, 2);
    ['product' => $p2, 'inventory' => $inv2] = createCheckoutTestProduct('SGD', '10.00', 5, 1);

    addCheckoutCartItem($customer, $p1, 2); // 51.00
    addCheckoutCartItem($customer, $p2, 3); // 30.00 -> subtotal 81.00 + shipping 5.00 = 86.00

    $idempotencyKey = 'chk-ok-'.Str::uuid();

    // Explicit own shipping_address_id ($altAddr)
    $createRes = $this->actingAs($customer, 'web')
        ->postJson('/api/orders/checkout', [
            'idempotency_key' => $idempotencyKey,
            'shipping_address_id' => (int) $altAddr->getKey(),
            'price_versions' => [
                (string) $p1->getKey() => 2,
                (string) $p2->getKey() => 1,
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.order_status', 'Pending')
        ->assertJsonPath('data.payment_status', 'Unpaid')
        ->assertJsonPath('data.order_currency', 'SGD')
        ->assertJsonPath('data.subtotal', '81.00')
        ->assertJsonPath('data.shipping_fee_snapshot', '5.00')
        ->assertJsonPath('data.total', '86.00')
        ->assertJsonPath('data.shipping_address.recipient_full_name', 'SG Alt Recipient')
        ->assertJsonCount(2, 'data.items');

    // Customer response MUST NOT expose sku_snapshot
    expect($createRes->json('data.items.0'))->not->toHaveKey('sku_snapshot');

    $orderId = $createRes->json('data.id');

    // Verify DB records: OrderItem sku_snapshot persisted, Inventory deducted, 2 Sales Deductions, 0 PaymentAttempts
    expect(OrderItem::query()->where('order_id', $orderId)->where('product_id', $p1->getKey())->value('sku_snapshot'))
        ->toBe($p1->sku)
        ->and($inv1->fresh()->current_stock)->toBe(8)
        ->and($inv2->fresh()->current_stock)->toBe(2)
        ->and(InventoryTransaction::query()->where('order_id', $orderId)->where('transaction_type', 'Sales Deduction')->count())->toBe(2)
        ->and(DB::table('payment_attempts')->where('order_id', $orderId)->count())->toBe(0);

    // Cart items consumed while Cart remains Active
    $cart = Cart::query()->where('user_id', $customer->getKey())->where('is_active', true)->firstOrFail();
    expect(CartItem::query()->where('cart_id', $cart->getKey())->count())->toBe(0);

    // Mutate SavedAddress after checkout -> OrderAddressSnapshot MUST remain immutable
    $altAddr->recipient_full_name = 'Changed Later';
    $altAddr->save();
    expect(OrderAddressSnapshot::query()->where('order_id', $orderId)->value('recipient_full_name'))
        ->toBe('SG Alt Recipient');

    // Add a new item to the Cart after checkout, then replay same idempotency key -> 200 OK, later Cart item preserved!
    ['product' => $p3] = createCheckoutTestProduct('SGD', '12.00', 5, 1);
    addCheckoutCartItem($customer, $p3, 1);

    $this->actingAs($customer, 'web')
        ->postJson('/api/orders/checkout', [
            'idempotency_key' => $idempotencyKey,
            'shipping_address_id' => (int) $altAddr->getKey(),
            'price_versions' => [
                (string) $p1->getKey() => 2,
                (string) $p2->getKey() => 1,
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.id', $orderId);

    // Stock NOT re-deducted; later-added p3 still in cart
    expect($inv1->fresh()->current_stock)->toBe(8)
        ->and($inv2->fresh()->current_stock)->toBe(2)
        ->and(CartItem::query()->where('cart_id', $cart->getKey())->where('product_id', $p3->getKey())->count())->toBe(1);

    // Same key with DIFFERENT fingerprint (e.g. different address or price version) -> 409 IDEMPOTENCY_CONFLICT
    $this->actingAs($customer, 'web')
        ->postJson('/api/orders/checkout', [
            'idempotency_key' => $idempotencyKey,
            'shipping_address_id' => (int) $defaultAddr->getKey(),
            'price_versions' => [
                (string) $p1->getKey() => 2,
                (string) $p2->getKey() => 1,
            ],
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

    // Verify existing OrderCancellationService can cancel the Checkout-created Order and restore stock cleanly!
    app(OrderCancellationService::class)->cancel($customer, $orderId, 'Customer changed mind');
    expect($inv1->fresh()->current_stock)->toBe(10)
        ->and($inv2->fresh()->current_stock)->toBe(5)
        ->and(InventoryTransaction::query()->where('order_id', $orderId)->where('transaction_type', 'Cancellation Restoration')->count())->toBe(2);
});

test('checkout uses Default Saved Address when shipping_address_id is omitted and enforces address/cart/stock preconditions without committing idempotency', function () {
    $customer = createCheckoutTestUser(['Customer'], 'MY');
    $otherCustomer = createCheckoutTestUser(['Customer'], 'MY');
    $otherAddr = createCheckoutTestAddress($otherCustomer, 'MY', true, 'Other User');
    ['product' => $p1, 'inventory' => $inv1] = createCheckoutTestProduct('MYR', '40.00', 3, 1);

    // 1. Empty cart -> 409 EMPTY_CART, zero idempotency row persisted
    $emptyKey = 'chk-empty-'.Str::uuid();
    $this->actingAs($customer, 'web')
        ->postJson('/api/orders/checkout', [
            'idempotency_key' => $emptyKey,
            'price_versions' => [(string) $p1->getKey() => 1],
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'EMPTY_CART');
    expect(CheckoutIdempotency::query()->where('idempotency_key', $emptyKey)->exists())->toBeFalse();

    addCheckoutCartItem($customer, $p1, 2);

    // 2. Missing Default Address -> 409 DEFAULT_ADDRESS_REQUIRED, zero idempotency row persisted
    $noDefKey = 'chk-nodef-'.Str::uuid();
    $this->actingAs($customer, 'web')
        ->postJson('/api/orders/checkout', [
            'idempotency_key' => $noDefKey,
            'price_versions' => [(string) $p1->getKey() => 1],
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'DEFAULT_ADDRESS_REQUIRED');
    expect(CheckoutIdempotency::query()->where('idempotency_key', $noDefKey)->exists())->toBeFalse();

    // 3. Foreign address -> 404 NOT_FOUND
    $foreignKey = 'chk-foreign-'.Str::uuid();
    $this->actingAs($customer, 'web')
        ->postJson('/api/orders/checkout', [
            'idempotency_key' => $foreignKey,
            'shipping_address_id' => (int) $otherAddr->getKey(),
            'price_versions' => [(string) $p1->getKey() => 1],
        ])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');
    expect(CheckoutIdempotency::query()->where('idempotency_key', $foreignKey)->exists())->toBeFalse();

    // Create MY default + SG non-default
    $myDefault = createCheckoutTestAddress($customer, 'MY', true, 'MY Default');
    $sgAddr = createCheckoutTestAddress($customer, 'SG', false, 'SG NonDefault');

    // 4. Country mismatch explicit address -> 409 ADDRESS_COUNTRY_MISMATCH
    $mismatchKey = 'chk-country-'.Str::uuid();
    $this->actingAs($customer, 'web')
        ->postJson('/api/orders/checkout', [
            'idempotency_key' => $mismatchKey,
            'shipping_address_id' => (int) $sgAddr->getKey(),
            'price_versions' => [(string) $p1->getKey() => 1],
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'ADDRESS_COUNTRY_MISMATCH');
    expect(CheckoutIdempotency::query()->where('idempotency_key', $mismatchKey)->exists())->toBeFalse();

    // 5. Insufficient stock -> 409 INSUFFICIENT_STOCK, zero idempotency row persisted
    $inv1->current_stock = 1;
    $inv1->save();
    $insuffKey = 'chk-insuff-'.Str::uuid();
    $this->actingAs($customer, 'web')
        ->postJson('/api/orders/checkout', [
            'idempotency_key' => $insuffKey,
            'price_versions' => [(string) $p1->getKey() => 1],
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');
    expect(CheckoutIdempotency::query()->where('idempotency_key', $insuffKey)->exists())->toBeFalse();

    // 6. Restore stock and omit shipping_address_id -> uses Default MY address with MYR 0.00 shipping
    $inv1->current_stock = 5;
    $inv1->save();

    $this->actingAs($customer, 'web')
        ->postJson('/api/orders/checkout', [
            'idempotency_key' => 'chk-default-'.Str::uuid(),
            'price_versions' => [(string) $p1->getKey() => 1],
        ])
        ->assertCreated()
        ->assertJsonPath('data.order_currency', 'MYR')
        ->assertJsonPath('data.subtotal', '80.00')
        ->assertJsonPath('data.shipping_fee_snapshot', '0.00')
        ->assertJsonPath('data.total', '80.00')
        ->assertJsonPath('data.shipping_address.recipient_full_name', $myDefault->recipient_full_name);
});

test('409 PRICE_CHANGED commits idempotency outcome with zero business side effects, replays identically, rejects conflict, and allows new key to succeed', function () {
    $customer = createCheckoutTestUser(['Customer'], 'MY');
    createCheckoutTestAddress($customer, 'MY', true, 'MY Home');
    ['product' => $p1, 'price' => $price1, 'inventory' => $inv1] = createCheckoutTestProduct('MYR', '25.00', 10, 4);
    addCheckoutCartItem($customer, $p1, 2);

    $oldKey = 'chk-price-changed-'.Str::uuid();
    $ordersBefore = Order::query()->count();

    // Submit outdated price_version 3 (authoritative is 4)
    $first = $this->actingAs($customer, 'web')
        ->postJson('/api/orders/checkout', [
            'idempotency_key' => $oldKey,
            'price_versions' => [(string) $p1->getKey() => 3],
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'PRICE_CHANGED')
        ->assertJsonPath('error.details.changed_items.0.product_id', (string) $p1->getKey())
        ->assertJsonPath('error.details.changed_items.0.expected_price_version', 3)
        ->assertJsonPath('error.details.changed_items.0.current_price_version', 4)
        ->assertJsonPath('error.details.changed_items.0.current_selling_price', '25.00')
        ->assertJsonPath('error.details.changed_items.0.currency_code', 'MYR');

    $firstPayload = $first->json();

    // Zero Order/Inventory/Cart side effects; PRICE_CHANGED outcome persisted
    expect(Order::query()->count())->toBe($ordersBefore)
        ->and($inv1->fresh()->current_stock)->toBe(10)
        ->and(CartItem::query()->where('product_id', $p1->getKey())->count())->toBe(1)
        ->and(CheckoutIdempotency::query()->where('idempotency_key', $oldKey)->value('outcome_status'))->toBe('PRICE_CHANGED');

    // Even if price changes AGAIN to version 5 / 30.00, identical retry with old key replays EXACT stored 409 payload!
    $price1->selling_price = '30.00';
    $price1->price_version = 5;
    $price1->save();

    $replay = $this->actingAs($customer, 'web')
        ->postJson('/api/orders/checkout', [
            'idempotency_key' => $oldKey,
            'price_versions' => [(string) $p1->getKey() => 3],
        ])
        ->assertStatus(409);

    expect($replay->json())->toBe($firstPayload);

    // Same old key with updated price_version 5 (different intent!) -> 409 IDEMPOTENCY_CONFLICT
    $this->actingAs($customer, 'web')
        ->postJson('/api/orders/checkout', [
            'idempotency_key' => $oldKey,
            'price_versions' => [(string) $p1->getKey() => 5],
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

    // New key with updated price_version 5 succeeds with 201 Created!
    $this->actingAs($customer, 'web')
        ->postJson('/api/orders/checkout', [
            'idempotency_key' => 'chk-price-accepted-'.Str::uuid(),
            'price_versions' => [(string) $p1->getKey() => 5],
        ])
        ->assertCreated()
        ->assertJsonPath('data.subtotal', '60.00')
        ->assertJsonPath('data.total', '60.00');
});

test('archived product or category blocks checkout with 409 CART_ITEM_INELIGIBLE and rolls back claim', function () {
    $customer = createCheckoutTestUser(['Customer'], 'MY');
    createCheckoutTestAddress($customer, 'MY', true, 'MY Home');
    ['product' => $p1] = createCheckoutTestProduct('MYR', '20.00', 10, 1);
    addCheckoutCartItem($customer, $p1, 1);

    $p1->is_active = false;
    $p1->save();

    $key = 'chk-archived-'.Str::uuid();
    $this->actingAs($customer, 'web')
        ->postJson('/api/orders/checkout', [
            'idempotency_key' => $key,
            'price_versions' => [(string) $p1->getKey() => 1],
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'CART_ITEM_INELIGIBLE');

    expect(CheckoutIdempotency::query()->where('idempotency_key', $key)->exists())->toBeFalse();
});

test('checkout rejects unknown fields, client-submitted totals/prices, missing price versions, and non-Customer roles', function () {
    $customer = createCheckoutTestUser(['Customer'], 'MY');
    createCheckoutTestAddress($customer, 'MY', true, 'MY Home');
    ['product' => $p1] = createCheckoutTestProduct('MYR', '20.00', 10, 1);
    addCheckoutCartItem($customer, $p1, 1);

    // Client attempts to submit authoritative price/total -> 422 unknown field
    $this->actingAs($customer, 'web')
        ->postJson('/api/orders/checkout', [
            'idempotency_key' => 'chk-tamper-'.Str::uuid(),
            'price_versions' => [(string) $p1->getKey() => 1],
            'total' => '0.01',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    // Missing product in price_versions -> 422
    $this->actingAs($customer, 'web')
        ->postJson('/api/orders/checkout', [
            'idempotency_key' => 'chk-missing-ver-'.Str::uuid(),
            'price_versions' => ['999999' => 1],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    // Non-customer role -> 403
    $admin = createCheckoutTestUser(['Admin'], null);
    $this->actingAs($admin, 'sanctum')
        ->postJson('/api/orders/checkout', [
            'idempotency_key' => 'chk-admin-'.Str::uuid(),
            'price_versions' => [(string) $p1->getKey() => 1],
        ])
        ->assertForbidden();
});

test('atomic rollback reverts ALL checkout mutations on failure injected at every persistence stage', function (string $stage) {
    $customer = createCheckoutTestUser(['Customer'], 'MY');
    $addr = createCheckoutTestAddress($customer, 'MY', true, 'MY Home');
    ['product' => $p1, 'inventory' => $inv1] = createCheckoutTestProduct('MYR', '20.00', 10, 1);
    ['product' => $p2, 'inventory' => $inv2] = createCheckoutTestProduct('MYR', '30.00', 8, 1);
    addCheckoutCartItem($customer, $p1, 2);
    addCheckoutCartItem($customer, $p2, 3);

    $ordersBefore = Order::query()->count();
    $orderItemsBefore = OrderItem::query()->count();
    $snapshotsBefore = OrderAddressSnapshot::query()->count();
    $txBefore = InventoryTransaction::query()->count();
    $key = "chk-rollback-{$stage}-".Str::uuid();

    expect(function () use ($customer, $addr, $p1, $p2, $key, $stage): void {
        app(CheckoutService::class)->checkout(
            customer: $customer,
            idempotencyKey: $key,
            shippingAddressId: (string) $addr->getKey(),
            priceVersions: [
                (string) $p1->getKey() => 1,
                (string) $p2->getKey() => 1,
            ],
            failureHook: static function (string $currentStage) use ($stage): void {
                if ($currentStage === $stage) {
                    throw new RuntimeException("Injected failure at {$stage}");
                }
            },
        );
    })->toThrow(RuntimeException::class, "Injected failure at {$stage}");

    // Every single table rolled back cleanly!
    expect(Order::query()->count())->toBe($ordersBefore)
        ->and(OrderItem::query()->count())->toBe($orderItemsBefore)
        ->and(OrderAddressSnapshot::query()->count())->toBe($snapshotsBefore)
        ->and(InventoryTransaction::query()->count())->toBe($txBefore)
        ->and($inv1->fresh()->current_stock)->toBe(10)
        ->and($inv2->fresh()->current_stock)->toBe(8)
        ->and(CartItem::query()->whereIn('product_id', [$p1->getKey(), $p2->getKey()])->count())->toBe(2)
        ->and(CheckoutIdempotency::query()->where('idempotency_key', $key)->exists())->toBeFalse();
})->with([
    'after_order',
    'after_order_items',
    'after_address_snapshot',
    'after_first_inventory_deduction',
    'after_first_sales_deduction',
    'before_idempotency_completion',
]);
