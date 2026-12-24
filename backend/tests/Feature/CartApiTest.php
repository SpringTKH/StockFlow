<?php

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\User;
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

function createCartTestUser(array $roleNames, ?string $country = 'MY'): User
{
    $user = new User;
    $user->name = 'Cart Test User';
    $user->email = 'cart-test-'.Str::uuid().'@example.test';
    $user->password = 'cart-test-password';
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

function createCartTestProduct(
    bool $productActive = true,
    bool $categoryActive = true,
    ?string $myrPrice = '25.00',
    ?int $stock = 10,
): Product {
    $category = new Category;
    $category->name = 'Cart Cat '.Str::uuid();
    $category->is_active = $categoryActive;
    $category->save();

    $product = new Product;
    $product->category_id = $category->getKey();
    $product->name = 'Cart Product '.Str::random(6);
    $product->sku = 'CART-'.strtoupper(Str::random(10));
    $product->image_reference = 'products/demo/sample.jpg';
    $product->is_active = $productActive;
    $product->save();

    if ($myrPrice !== null) {
        $price = new ProductPrice;
        $price->product_id = $product->getKey();
        $price->currency_code = 'MYR';
        $price->selling_price = $myrPrice;
        $price->cost_price = '10.00';
        $price->price_version = 1;
        $price->save();
    }

    if ($stock !== null) {
        $inventory = new Inventory;
        $inventory->product_id = $product->getKey();
        $inventory->current_stock = $stock;
        $inventory->save();
    }

    return $product;
}

test('GET /api/cart returns virtual empty cart without creating any database cart row', function () {
    $customer = createCartTestUser(['Customer'], 'MY');
    $cartCountBefore = Cart::query()->count();

    $this->actingAs($customer, 'web')
        ->getJson('/api/cart')
        ->assertOk()
        ->assertExactJson([
            'data' => [
                'id' => null,
                'currency_code' => 'MYR',
                'items' => [],
            ],
        ]);

    expect(Cart::query()->count())->toBe($cartCountBefore);
});

test('customer can add, increment, update, remove, and clear cart items while keeping cart active', function () {
    $customer = createCartTestUser(['Customer'], 'MY');
    $productA = createCartTestProduct(myrPrice: '15.50', stock: 10);
    $productB = createCartTestProduct(myrPrice: '30.00', stock: 5);

    // Add productA x2
    $add1 = $this->actingAs($customer, 'web')
        ->postJson('/api/cart/items', [
            'product_id' => (int) $productA->getKey(),
            'quantity' => 2,
        ])
        ->assertOk()
        ->assertJsonCount(1, 'data.items')
        ->assertJsonPath('data.currency_code', 'MYR')
        ->assertJsonPath('data.items.0.product_id', (string) $productA->getKey())
        ->assertJsonPath('data.items.0.quantity', 2)
        ->assertJsonPath('data.items.0.current_unit_price', '15.50')
        ->assertJsonPath('data.items.0.price_version', 1)
        ->assertJsonPath('data.items.0.availability_status', 'IN_STOCK')
        ->assertJsonPath('data.items.0.is_checkout_eligible', true)
        ->assertJsonPath('data.items.0.reason', null)
        ->assertJsonMissingPath('data.items.0.ineligibility_reason');

    $cartId = $add1->json('data.id');
    $itemAId = $add1->json('data.items.0.id');

    // Adding same productA x3 increments existing line to 5 (no duplicate row)
    $this->actingAs($customer, 'web')
        ->postJson('/api/cart/items', [
            'product_id' => (string) $productA->getKey(),
            'quantity' => 3,
        ])
        ->assertOk()
        ->assertJsonCount(1, 'data.items')
        ->assertJsonPath('data.items.0.id', $itemAId)
        ->assertJsonPath('data.items.0.quantity', 5);

    // Add productB x1
    $add2 = $this->actingAs($customer, 'web')
        ->postJson('/api/cart/items', [
            'product_id' => (int) $productB->getKey(),
            'quantity' => 1,
        ])
        ->assertOk()
        ->assertJsonCount(2, 'data.items');

    $itemBId = $add2->json('data.items.1.id');

    // Update productA quantity to 8
    $this->actingAs($customer, 'web')
        ->patchJson("/api/cart/items/{$itemAId}", ['quantity' => 8])
        ->assertOk()
        ->assertJsonPath('data.items.0.quantity', 8);

    // Remove productA
    $this->actingAs($customer, 'web')
        ->deleteJson("/api/cart/items/{$itemAId}")
        ->assertNoContent();

    expect(CartItem::query()->where('cart_id', $cartId)->count())->toBe(1);

    // Clear all items (keeps Active Cart row!)
    $this->actingAs($customer, 'web')
        ->deleteJson('/api/cart/items')
        ->assertNoContent();

    expect(CartItem::query()->where('cart_id', $cartId)->count())->toBe(0)
        ->and((bool) Cart::query()->find($cartId)?->is_active)->toBeTrue();

    // Clearing when no active cart exists for a fresh customer is also safe
    $freshCustomer = createCartTestUser(['Customer'], 'SG');
    $this->actingAs($freshCustomer, 'sanctum')
        ->deleteJson('/api/cart/items')
        ->assertNoContent();
});

test('cart enforces BR-01 quantity limits (1-999) and max 100 distinct items', function () {
    $customer = createCartTestUser(['Customer'], 'MY');
    $product = createCartTestProduct(myrPrice: '10.00', stock: 2000);

    // Invalid quantities rejected with 422
    foreach ([0, -1, 1000, 1.5, '2', true] as $badQty) {
        $this->actingAs($customer, 'web')
            ->postJson('/api/cart/items', [
                'product_id' => (int) $product->getKey(),
                'quantity' => $badQty,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
    }

    // Add 995 then try incrementing by 5 (would exceed 999) -> 422
    $itemId = $this->actingAs($customer, 'web')
        ->postJson('/api/cart/items', [
            'product_id' => (int) $product->getKey(),
            'quantity' => 995,
        ])
        ->assertOk()
        ->json('data.items.0.id');

    $this->actingAs($customer, 'web')
        ->postJson('/api/cart/items', [
            'product_id' => (int) $product->getKey(),
            'quantity' => 5,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    // PATCH quantity 0 or 1000 rejected (never silently deletes)
    $this->actingAs($customer, 'web')
        ->patchJson("/api/cart/items/{$itemId}", ['quantity' => 0])
        ->assertUnprocessable();

    $this->actingAs($customer, 'web')
        ->patchJson("/api/cart/items/{$itemId}", ['quantity' => 1000])
        ->assertUnprocessable();

    expect(CartItem::query()->find($itemId)?->quantity)->toBe(995);

    // Seed 99 more distinct lines (total 100) then verify 101st distinct line is rejected with 422
    $cartId = Cart::query()->where('user_id', $customer->getKey())->where('is_active', true)->value('id');
    $category = new Category;
    $category->name = 'Limit Cat '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $rows = [];
    for ($i = 1; $i <= 99; $i++) {
        $p = new Product;
        $p->category_id = $category->getKey();
        $p->name = "Bulk Product {$i}";
        $p->sku = 'BULK-'.strtoupper(Str::random(10))."-{$i}";
        $p->is_active = true;
        $p->save();

        $rows[] = [
            'cart_id' => $cartId,
            'product_id' => $p->getKey(),
            'quantity' => 1,
        ];
    }
    DB::table('cart_items')->insert($rows);

    $product101 = createCartTestProduct(myrPrice: '12.00', stock: 5);

    $this->actingAs($customer, 'web')
        ->postJson('/api/cart/items', [
            'product_id' => (int) $product101->getKey(),
            'quantity' => 1,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');
});

test('archived, unpriced, and out-of-stock products are rejected on add or represented accurately in GET /api/cart', function () {
    $customer = createCartTestUser(['Customer'], 'MY');

    // Adding archived product / archived category / unpriced product -> 409 PRODUCT_UNAVAILABLE
    $archivedProd = createCartTestProduct(productActive: false, categoryActive: true, myrPrice: '10.00', stock: 5);
    $archivedCatProd = createCartTestProduct(productActive: true, categoryActive: false, myrPrice: '10.00', stock: 5);
    $unpricedProd = createCartTestProduct(productActive: true, categoryActive: true, myrPrice: null, stock: 5);

    foreach ([$archivedProd, $archivedCatProd, $unpricedProd] as $unavailable) {
        $this->actingAs($customer, 'web')
            ->postJson('/api/cart/items', [
                'product_id' => (int) $unavailable->getKey(),
                'quantity' => 1,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'PRODUCT_UNAVAILABLE');
    }

    // Add 4 initially eligible products, then archive product / archive category / drop price / zero stock
    $p1 = createCartTestProduct(myrPrice: '10.00', stock: 5);
    $p2 = createCartTestProduct(myrPrice: '20.00', stock: 5);
    $p3 = createCartTestProduct(myrPrice: '30.00', stock: 5);
    $p4 = createCartTestProduct(myrPrice: '40.00', stock: 0);

    foreach ([$p1, $p2, $p3, $p4] as $p) {
        $this->actingAs($customer, 'web')
            ->postJson('/api/cart/items', ['product_id' => (int) $p->getKey(), 'quantity' => 1])
            ->assertOk();
    }

    $p1->is_active = false;
    $p1->save();

    $p2->category->is_active = false;
    $p2->category->save();

    ProductPrice::query()->where('product_id', $p3->getKey())->delete();

    $cartResponse = $this->actingAs($customer, 'web')
        ->getJson('/api/cart')
        ->assertOk()
        ->assertJsonCount(4, 'data.items');

    $itemsByPid = collect($cartResponse->json('data.items'))->keyBy('product_id');

    expect($itemsByPid[(string) $p1->getKey()]['is_checkout_eligible'])->toBeFalse()
        ->and($itemsByPid[(string) $p1->getKey()]['reason'])->toBe('PRODUCT_ARCHIVED')
        ->and($itemsByPid[(string) $p1->getKey()])->not->toHaveKey('ineligibility_reason')
        ->and($itemsByPid[(string) $p1->getKey()]['product']['is_active'])->toBeFalse()
        ->and($itemsByPid[(string) $p2->getKey()]['is_checkout_eligible'])->toBeFalse()
        ->and($itemsByPid[(string) $p2->getKey()]['reason'])->toBe('CATEGORY_ARCHIVED')
        ->and($itemsByPid[(string) $p2->getKey()]['product']['category_is_active'])->toBeFalse()
        ->and($itemsByPid[(string) $p3->getKey()]['is_checkout_eligible'])->toBeFalse()
        ->and($itemsByPid[(string) $p3->getKey()]['reason'])->toBe('PRICE_UNAVAILABLE')
        ->and($itemsByPid[(string) $p3->getKey()]['current_unit_price'])->toBeNull()
        ->and($itemsByPid[(string) $p3->getKey()]['price_version'])->toBeNull()
        ->and($itemsByPid[(string) $p4->getKey()]['is_checkout_eligible'])->toBeFalse()
        ->and($itemsByPid[(string) $p4->getKey()]['reason'])->toBe('OUT_OF_STOCK')
        ->and($itemsByPid[(string) $p4->getKey()]['availability_status'])->toBe('OUT_OF_STOCK');
});

test('cart enforces Customer ownership (404 on foreign item) and denies non-Customer roles and Visitors', function () {
    $customerA = createCartTestUser(['Customer'], 'MY');
    $customerB = createCartTestUser(['Customer'], 'MY');
    $product = createCartTestProduct(myrPrice: '10.00', stock: 5);

    $itemAId = $this->actingAs($customerA, 'web')
        ->postJson('/api/cart/items', ['product_id' => (int) $product->getKey(), 'quantity' => 1])
        ->assertOk()
        ->json('data.items.0.id');

    // Customer B cannot update or delete Customer A's item -> 404
    $this->actingAs($customerB, 'sanctum')
        ->patchJson("/api/cart/items/{$itemAId}", ['quantity' => 2])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $this->actingAs($customerB, 'sanctum')
        ->deleteJson("/api/cart/items/{$itemAId}")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');
});

test('unauthenticated requests to cart endpoints return 401 UNAUTHENTICATED', function () {
    $this->getJson('/api/cart')->assertUnauthorized();
    $this->postJson('/api/cart/items', ['product_id' => 1, 'quantity' => 1])->assertUnauthorized();
    $this->patchJson('/api/cart/items/1', ['quantity' => 2])->assertUnauthorized();
    $this->deleteJson('/api/cart/items/1')->assertUnauthorized();
    $this->deleteJson('/api/cart/items')->assertUnauthorized();
});

test('non-customer roles are denied all cart endpoints with 403 FORBIDDEN', function (array $roles) {
    $user = createCartTestUser($roles, null);

    $this->actingAs($user, 'web')->getJson('/api/cart')->assertForbidden();
    $this->actingAs($user, 'web')->postJson('/api/cart/items', ['product_id' => 1, 'quantity' => 1])->assertForbidden();
    $this->actingAs($user, 'web')->patchJson('/api/cart/items/1', ['quantity' => 2])->assertForbidden();
    $this->actingAs($user, 'web')->deleteJson('/api/cart/items/1')->assertForbidden();
    $this->actingAs($user, 'web')->deleteJson('/api/cart/items')->assertForbidden();
})->with([
    'Admin' => [['Admin']],
    'Manager' => [['Manager']],
    'Admin + Manager' => [['Admin', 'Manager']],
    'Staff' => [['Staff']],
    'Viewer' => [['Viewer']],
    'Empty roles' => [[]],
    'Invalid Customer + Staff' => [['Customer', 'Staff']],
]);
