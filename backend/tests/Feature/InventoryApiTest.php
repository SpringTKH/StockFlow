<?php

use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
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
        'currency_code' => 'MYR',
        'currency_name' => 'Malaysian Ringgit',
    ]);
});

afterEach(function () {
    DB::rollBack();
});

function createInventoryApiTestUser(array $roleNames): User
{
    $user = new User;
    $user->name = 'Inventory API Test User';
    $user->email = 'inventory-api-'.Str::uuid().'@example.test';
    $user->password = 'inventory-api-test-password';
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

function createInventoryApiTestCategory(bool $isActive = true): Category
{
    $category = new Category;
    $category->name = 'Inventory API Category '.Str::uuid();
    $category->is_active = $isActive;
    $category->save();

    return $category;
}

function createInventoryApiTestProduct(Category $category, bool $isActive = true): Product
{
    $product = new Product;
    $product->name = 'Inventory API Product '.Str::random(6);
    $product->sku = 'INV-API-'.Str::upper(Str::random(8));
    $product->description = 'Internal product description';
    $product->category_id = $category->getKey();
    $product->image_reference = 'products/sample.png';
    $product->is_active = $isActive;
    $product->save();

    return $product;
}

function createInventoryApiTestRecord(Product $product, int $currentStock): Inventory
{
    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = $currentStock;
    $inventory->save();

    return $inventory;
}

test('unauthenticated requests to inventory endpoints return 401 UNAUTHENTICATED', function () {
    $category = createInventoryApiTestCategory();
    $product = createInventoryApiTestProduct($category);
    createInventoryApiTestRecord($product, 10);

    $this->getJson('/api/inventory')
        ->assertUnauthorized()
        ->assertExactJson([
            'error' => [
                'code' => 'UNAUTHENTICATED',
                'message' => 'Authentication required.',
            ],
        ]);

    $this->getJson("/api/inventory/{$product->getKey()}")
        ->assertUnauthorized()
        ->assertExactJson([
            'error' => [
                'code' => 'UNAUTHENTICATED',
                'message' => 'Authentication required.',
            ],
        ]);

    $this->getJson('/api/inventory/999999999999999999')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

test('roles with inventory.view ability can read both inventory endpoints', function (array $roles) {
    $category = createInventoryApiTestCategory();
    $product = createInventoryApiTestProduct($category);
    $inventory = createInventoryApiTestRecord($product, 14);
    $user = createInventoryApiTestUser($roles);

    $listResponse = $this->actingAs($user, 'web')
        ->getJson('/api/inventory?per_page=100')
        ->assertOk();

    $itemsByProductId = collect($listResponse->json('data'))->keyBy('product_id');
    expect($itemsByProductId->get((string) $product->getKey()))->toBe([
        'id' => (string) $inventory->getKey(),
        'product_id' => (string) $product->getKey(),
        'product' => [
            'id' => (string) $product->getKey(),
            'name' => $product->name,
            'sku' => $product->sku,
            'is_active' => true,
        ],
        'current_stock' => 14,
    ]);

    $this->actingAs($user, 'web')
        ->getJson("/api/inventory/{$product->getKey()}")
        ->assertOk()
        ->assertExactJson([
            'data' => [
                'id' => (string) $inventory->getKey(),
                'product_id' => (string) $product->getKey(),
                'product' => [
                    'id' => (string) $product->getKey(),
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'is_active' => true,
                ],
                'current_stock' => 14,
            ],
        ]);
})->with([
    'Admin' => [['Admin']],
    'Manager' => [['Manager']],
    'Staff' => [['Staff']],
    'Viewer' => [['Viewer']],
    'Admin + Manager' => [['Admin', 'Manager']],
]);

test('users without inventory.view ability are denied access to both inventory endpoints', function (array $roles) {
    $category = createInventoryApiTestCategory();
    $product = createInventoryApiTestProduct($category);
    createInventoryApiTestRecord($product, 9);
    $user = createInventoryApiTestUser($roles);

    $this->actingAs($user, 'web')
        ->getJson('/api/inventory')
        ->assertForbidden()
        ->assertExactJson([
            'error' => [
                'code' => 'FORBIDDEN',
                'message' => 'Forbidden.',
            ],
        ]);

    $this->actingAs($user, 'web')
        ->getJson("/api/inventory/{$product->getKey()}")
        ->assertForbidden()
        ->assertExactJson([
            'error' => [
                'code' => 'FORBIDDEN',
                'message' => 'Forbidden.',
            ],
        ]);
})->with([
    'Customer' => [['Customer']],
    'No roles' => [[]],
    'Staff + Viewer' => [['Staff', 'Viewer']],
    'Admin + Staff' => [['Admin', 'Staff']],
    'Manager + Viewer' => [['Manager', 'Viewer']],
    'Customer + Admin' => [['Customer', 'Admin']],
    'Customer + Viewer' => [['Customer', 'Viewer']],
    'Admin + Manager + Staff' => [['Admin', 'Manager', 'Staff']],
    'Non-canonical role' => [['SuperAdmin']],
]);

test('authorization runs before resource lookup on individual inventory endpoint', function (array $roles) {
    $category = createInventoryApiTestCategory();
    $productWithInventory = createInventoryApiTestProduct($category);
    createInventoryApiTestRecord($productWithInventory, 5);
    $productWithoutInventory = createInventoryApiTestProduct($category);
    $user = createInventoryApiTestUser($roles);

    foreach ([
        (string) $productWithInventory->getKey(),
        (string) $productWithoutInventory->getKey(),
        '999999999999999999',
        'not-a-number',
    ] as $productId) {
        $this->actingAs($user, 'web')
            ->getJson("/api/inventory/{$productId}")
            ->assertForbidden()
            ->assertExactJson([
                'error' => [
                    'code' => 'FORBIDDEN',
                    'message' => 'Forbidden.',
                ],
            ]);
    }
})->with([
    'Customer' => [['Customer']],
    'No roles' => [[]],
    'Invalid combination (Staff + Viewer)' => [['Staff', 'Viewer']],
]);

test('inventory list returns existing records only, includes archived products, orders by product_id ascending, and stays read-only', function () {
    $activeCategory = createInventoryApiTestCategory(true);
    $archivedCategory = createInventoryApiTestCategory(false);

    $productWithoutInventory = createInventoryApiTestProduct($activeCategory, true);
    $activeProduct = createInventoryApiTestProduct($activeCategory, true);
    $archivedProduct = createInventoryApiTestProduct($archivedCategory, false);

    // Insert out of product_id order to verify ascending product_id ordering.
    $archivedInventory = createInventoryApiTestRecord($archivedProduct, 0);
    $activeInventory = createInventoryApiTestRecord($activeProduct, 23);

    $inventoryCountBefore = DB::table('inventories')->count();
    $viewer = createInventoryApiTestUser(['Viewer']);

    $response = $this->actingAs($viewer, 'web')
        ->getJson('/api/inventory?per_page=100')
        ->assertOk();

    $data = $response->json('data');
    $itemsByProductId = collect($data)->keyBy('product_id');

    expect($itemsByProductId->has((string) $productWithoutInventory->getKey()))->toBeFalse()
        ->and($itemsByProductId->get((string) $activeProduct->getKey()))->toBe([
            'id' => (string) $activeInventory->getKey(),
            'product_id' => (string) $activeProduct->getKey(),
            'product' => [
                'id' => (string) $activeProduct->getKey(),
                'name' => $activeProduct->name,
                'sku' => $activeProduct->sku,
                'is_active' => true,
            ],
            'current_stock' => 23,
        ])
        ->and($itemsByProductId->get((string) $archivedProduct->getKey()))->toBe([
            'id' => (string) $archivedInventory->getKey(),
            'product_id' => (string) $archivedProduct->getKey(),
            'product' => [
                'id' => (string) $archivedProduct->getKey(),
                'name' => $archivedProduct->name,
                'sku' => $archivedProduct->sku,
                'is_active' => false,
            ],
            'current_stock' => 0,
        ]);

    $productIds = array_column($data, 'product_id');
    $activePosition = array_search((string) $activeProduct->getKey(), $productIds, true);
    $archivedPosition = array_search((string) $archivedProduct->getKey(), $productIds, true);

    expect($activePosition)->toBeLessThan($archivedPosition)
        ->and(DB::table('inventories')->count())->toBe($inventoryCountBefore);

    $this->assertDatabaseMissing('inventories', [
        'product_id' => $productWithoutInventory->getKey(),
    ]);
});

test('inventory detail returns active and archived products and does not modify inventory rows', function () {
    $archivedCategory = createInventoryApiTestCategory(false);
    $archivedProduct = createInventoryApiTestProduct($archivedCategory, false);
    $inventory = createInventoryApiTestRecord($archivedProduct, 6);
    $inventoryBefore = (array) DB::table('inventories')->where('id', $inventory->getKey())->first();
    $staff = createInventoryApiTestUser(['Staff']);

    $this->actingAs($staff, 'web')
        ->getJson("/api/inventory/{$archivedProduct->getKey()}")
        ->assertOk()
        ->assertExactJson([
            'data' => [
                'id' => (string) $inventory->getKey(),
                'product_id' => (string) $archivedProduct->getKey(),
                'product' => [
                    'id' => (string) $archivedProduct->getKey(),
                    'name' => $archivedProduct->name,
                    'sku' => $archivedProduct->sku,
                    'is_active' => false,
                ],
                'current_stock' => 6,
            ],
        ]);

    expect((array) DB::table('inventories')->where('id', $inventory->getKey())->first())
        ->toBe($inventoryBefore);
});

test('inventory detail returns 404 NOT_FOUND for missing inventory, nonexistent product, and invalid product IDs without creating rows', function () {
    $category = createInventoryApiTestCategory();
    $productWithoutInventory = createInventoryApiTestProduct($category);
    $inventoryCountBefore = DB::table('inventories')->count();
    $admin = createInventoryApiTestUser(['Admin']);

    foreach ([
        (string) $productWithoutInventory->getKey(),
        '999999999999999999',
        '18446744073709551616',
        'not-a-number',
        '-5',
        '12abc',
    ] as $productId) {
        $this->actingAs($admin, 'web')
            ->getJson("/api/inventory/{$productId}")
            ->assertNotFound()
            ->assertExactJson([
                'error' => [
                    'code' => 'NOT_FOUND',
                    'message' => 'The requested inventory record was not found.',
                ],
            ]);
    }

    expect(DB::table('inventories')->count())->toBe($inventoryCountBefore);
    $this->assertDatabaseMissing('inventories', [
        'product_id' => $productWithoutInventory->getKey(),
    ]);
});

test('inventory list validates pagination and rejects unknown query parameters with 422 VALIDATION_ERROR', function () {
    $category = createInventoryApiTestCategory();

    for ($i = 0; $i < 22; $i++) {
        $product = createInventoryApiTestProduct($category);
        createInventoryApiTestRecord($product, $i);
    }

    $manager = createInventoryApiTestUser(['Manager']);

    $defaultResponse = $this->actingAs($manager, 'web')
        ->getJson('/api/inventory')
        ->assertOk();

    expect(array_keys($defaultResponse->json()))->toBe(['data', 'meta'])
        ->and(array_keys($defaultResponse->json('meta')))->toBe([
            'current_page',
            'per_page',
            'total',
            'last_page',
        ])
        ->and($defaultResponse->json('meta.current_page'))->toBe(1)
        ->and($defaultResponse->json('meta.per_page'))->toBe(20)
        ->and(count($defaultResponse->json('data')))->toBe(20)
        ->and($defaultResponse->json('meta.total'))->toBeGreaterThanOrEqual(22)
        ->and($defaultResponse->json('meta.last_page'))->toBeGreaterThanOrEqual(2);

    $pageTwo = $this->actingAs($manager, 'web')
        ->getJson('/api/inventory?page=2&per_page=5')
        ->assertOk();

    expect($pageTwo->json('meta.current_page'))->toBe(2)
        ->and($pageTwo->json('meta.per_page'))->toBe(5)
        ->and(count($pageTwo->json('data')))->toBe(5);

    $minPerPage = $this->actingAs($manager, 'web')
        ->getJson('/api/inventory?per_page=1')
        ->assertOk();
    expect($minPerPage->json('meta.per_page'))->toBe(1)
        ->and(count($minPerPage->json('data')))->toBe(1);

    $maxPerPage = $this->actingAs($manager, 'web')
        ->getJson('/api/inventory?per_page=100')
        ->assertOk();
    expect($maxPerPage->json('meta.per_page'))->toBe(100);

    foreach ([
        '/api/inventory?per_page=0',
        '/api/inventory?per_page=101',
        '/api/inventory?per_page=-1',
        '/api/inventory?per_page=abc',
        '/api/inventory?page=0',
        '/api/inventory?page=-1',
        '/api/inventory?page=abc',
        '/api/inventory?search=widget',
        '/api/inventory?is_active=1',
        '/api/inventory?page=1&sort=desc',
    ] as $invalidUrl) {
        $this->actingAs($manager, 'web')
            ->getJson($invalidUrl)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure([
                'error' => ['code', 'message', 'errors'],
            ]);
    }
});

test('inventory responses strictly match the agreed contract and never expose prices, transactions, or customer availability fields', function () {
    $category = createInventoryApiTestCategory();
    $product = createInventoryApiTestProduct($category);
    $inventory = createInventoryApiTestRecord($product, 11);

    DB::table('product_prices')->insert([
        'product_id' => $product->getKey(),
        'currency_code' => 'MYR',
        'selling_price' => '99.90',
        'cost_price' => '45.00',
        'price_version' => 1,
    ]);

    DB::table('inventory_transactions')->insert([
        'inventory_id' => $inventory->getKey(),
        'reference_number' => Str::upper(Str::random(19)),
        'transaction_type' => 'Stock In',
        'movement_direction' => 'IN',
        'quantity' => 11,
        'created_at' => now(),
    ]);

    $admin = createInventoryApiTestUser(['Admin']);

    $detailResponse = $this->actingAs($admin, 'web')
        ->getJson("/api/inventory/{$product->getKey()}")
        ->assertOk();

    $detailData = $detailResponse->json('data');
    $listResponse = $this->actingAs($admin, 'web')
        ->getJson('/api/inventory?per_page=100')
        ->assertOk();
    $listItem = collect($listResponse->json('data'))
        ->firstWhere('product_id', (string) $product->getKey());

    foreach ([$detailData, $listItem] as $record) {
        expect($record)->not->toBeNull()
            ->and(array_keys($record))->toBe([
                'id',
                'product_id',
                'product',
                'current_stock',
            ])
            ->and(array_keys($record['product']))->toBe([
                'id',
                'name',
                'sku',
                'is_active',
            ])
            ->and($record['id'])->toBeString()
            ->and($record['product_id'])->toBeString()
            ->and($record['product']['id'])->toBeString()
            ->and($record['product']['is_active'])->toBeBool()
            ->and($record['current_stock'])->toBeInt()
            ->and($record)->not->toHaveKey('selling_price')
            ->and($record)->not->toHaveKey('selling_prices')
            ->and($record)->not->toHaveKey('cost_price')
            ->and($record)->not->toHaveKey('prices')
            ->and($record)->not->toHaveKey('inventory_transactions')
            ->and($record)->not->toHaveKey('transactions')
            ->and($record)->not->toHaveKey('availability_status')
            ->and($record)->not->toHaveKey('available_stock')
            ->and($record['product'])->not->toHaveKey('description')
            ->and($record['product'])->not->toHaveKey('category')
            ->and($record['product'])->not->toHaveKey('category_id')
            ->and($record['product'])->not->toHaveKey('image_reference')
            ->and($record['product'])->not->toHaveKey('selling_prices')
            ->and($record['product'])->not->toHaveKey('cost_price');
    }

    $expectedIdJson = '"id":"'.$inventory->getKey().'"';
    $expectedProductIdJson = '"product_id":"'.$product->getKey().'"';
    expect($detailResponse->getContent())->toContain($expectedIdJson)
        ->and($detailResponse->getContent())->toContain($expectedProductIdJson);
});
