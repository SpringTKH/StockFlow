<?php

use App\Http\Resources\ProductResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    DB::beginTransaction();

    foreach (['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'] as $roleName) {
        Role::query()->firstOrCreate(['role_name' => $roleName]);
    }

    foreach ([
        'MYR' => 'Malaysian Ringgit',
        'SGD' => 'Singapore Dollar',
        'USD' => 'US Dollar',
    ] as $code => $name) {
        DB::table('currencies')->insertOrIgnore([
            'currency_code' => $code,
            'currency_name' => $name,
        ]);
    }
});

afterEach(function () {
    DB::rollBack();
});

function createProductTestUser(string|array $roleNames, ?string $country = null): User
{
    $roleNames = is_array($roleNames) ? $roleNames : [$roleNames];
    $user = new User;
    $user->name = 'Product API Test User';
    $user->email = 'product-'.Str::uuid().'@example.test';
    $user->password = 'product-api-test-password';
    $user->account_country = $country;
    $user->save();
    $user->roles()->sync(
        Role::query()->whereIn('role_name', $roleNames)->pluck('id')->all()
    );

    return $user;
}

function createProductTestCategory(bool $active = true): Category
{
    $category = new Category;
    $category->name = 'Category '.Str::uuid();
    $category->is_active = $active;
    $category->save();

    return $category;
}

function createProductTestProduct(
    Category $category,
    bool $active = true,
    ?string $sku = null,
): int {
    return DB::table('products')->insertGetId([
        'category_id' => $category->getKey(),
        'name' => 'Product '.Str::uuid(),
        'sku' => $sku ?? 'SKU-'.Str::upper(Str::random(12)),
        'description' => 'Product description',
        'image_reference' => 'products/test/main.webp',
        'is_active' => $active,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function productTestUpdatePayload(int $categoryId): array
{
    return [
        'name' => 'Updated product',
        'description' => null,
        'category_id' => $categoryId,
        'image_reference' => null,
    ];
}

function withProductSkuMigrationProbe(bool $legacyIndex, Closure $test): void
{
    $connectionName = 'product_sku_migration_probe';
    $configuration = config('database.connections.mysql');
    if ($configuration['database'] !== 'stockflow_test'
        || ($configuration['url'] !== null && $configuration['url'] !== '')) {
        throw new RuntimeException('Unsafe SKU migration probe configuration.');
    }

    config(["database.connections.{$connectionName}" => $configuration]);
    $probe = DB::connection($connectionName);
    if ($probe->selectOne('SELECT DATABASE() AS database_name')->database_name !== 'stockflow_test') {
        throw new RuntimeException('Unsafe SKU migration probe database.');
    }

    $originalConnection = DB::getDefaultConnection();
    DB::setDefaultConnection($connectionName);
    try {
        $unique = $legacyIndex ? ', UNIQUE KEY products_sku_unique (sku)' : '';
        DB::statement("CREATE TEMPORARY TABLE products (id BIGINT UNSIGNED NOT NULL PRIMARY KEY, category_id BIGINT UNSIGNED NOT NULL, sku VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_as_ci NOT NULL{$unique}) ENGINE=InnoDB");
        $test();
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::disconnect($connectionName);
    }
}

test('Product resource serializes BIGINT ids as exact decimal strings', function () {
    $expectedId = '9007199254740993';
    $category = new Category;
    $category->setRawAttributes([
        'id' => 1,
        'name' => 'Product API Test Category',
    ], true);
    $product = new Product;
    $product->setRawAttributes([
        'id' => 9007199254740993,
        'name' => 'Large ID Product',
        'description' => null,
        'image_reference' => null,
    ], true);
    $product->setRelation('category', $category);
    $product->setRelation('prices', collect());

    $data = (new ProductResource($product))->toArray(Request::create('/api/products', 'GET'));

    expect($data['id'])->toBe($expectedId)
        ->and(json_encode($data, JSON_THROW_ON_ERROR))
        ->toContain('"id":"9007199254740993"');
});

test('visitors and customers only see eligible active catalogue products', function () {
    $activeCategory = createProductTestCategory(true);
    $archivedCategory = createProductTestCategory(false);
    $visibleId = createProductTestProduct($activeCategory);
    $archivedProductId = createProductTestProduct($activeCategory, false);
    $archivedCategoryProductId = createProductTestProduct($archivedCategory);

    $visitor = $this->getJson('/api/products')->assertOk();
    $visitorItems = collect($visitor->json('data'));
    expect($visitorItems->pluck('id')->all())->toContain((string) $visibleId)
        ->and($visitorItems->pluck('id')->all())->not->toContain((string) $archivedProductId)
        ->and($visitorItems->pluck('id')->all())->not->toContain((string) $archivedCategoryProductId);

    $visitorItem = $visitorItems->firstWhere('id', (string) $visibleId);
    expect(array_keys($visitorItem))->toBe(['id', 'name', 'description', 'category', 'image_reference'])
        ->and($visitorItem)->not->toHaveKey('sku')
        ->and($visitorItem)->not->toHaveKey('selling_prices')
        ->and($visitorItem)->not->toHaveKey('selling_price')
        ->and($visitorItem)->not->toHaveKey('cost_price')
        ->and($visitorItem)->not->toHaveKey('price_version')
        ->and($visitorItem)->not->toHaveKey('is_active');

    $customer = createProductTestUser('Customer', 'MY');
    DB::table('product_prices')->insert([
        'product_id' => $visibleId,
        'currency_code' => 'MYR',
        'selling_price' => 12.50,
        'cost_price' => 8.25,
        'price_version' => 1,
    ]);
    DB::table('product_prices')->insert([
        'product_id' => $visibleId,
        'currency_code' => 'USD',
        'selling_price' => 4.00,
        'cost_price' => 2.50,
        'price_version' => 1,
    ]);

    $customerResponse = $this->actingAs($customer, 'web')
        ->getJson('/api/products')
        ->assertOk();
    $customerItem = collect($customerResponse->json('data'))->firstWhere('id', (string) $visibleId);
    expect($customerItem['selling_price']['currency_code'])->toBe('MYR')
        ->and($customerItem['selling_price']['selling_price'])->toBe('12.50')
        ->and(array_keys($customerItem['selling_price']))->toBe(['currency_code', 'selling_price', 'price_version'])
        ->and($customerItem['availability_status'])->toBe('OUT_OF_STOCK')
        ->and($customerItem)->not->toHaveKey('sku')
        ->and($customerItem)->not->toHaveKey('selling_prices')
        ->and($customerItem)->not->toHaveKey('cost_price')
        ->and($customerItem)->not->toHaveKey('price_version');
});

test('customer without a matching country price does not see the product', function () {
    $category = createProductTestCategory();
    $productId = createProductTestProduct($category);
    $customer = createProductTestUser('Customer', 'SG');

    DB::table('product_prices')->insert([
        'product_id' => $productId,
        'currency_code' => 'MYR',
        'selling_price' => 10,
        'cost_price' => 5,
        'price_version' => 1,
    ]);

    $this->actingAs($customer, 'web')
        ->getJson('/api/products')
        ->assertOk()
        ->assertJsonMissing(['id' => (string) $productId]);
});

test('internal roles see lifecycle states and approved field allowlists', function (string $roleName) {
    $category = createProductTestCategory();
    $activeId = createProductTestProduct($category);
    $archivedId = createProductTestProduct($category, false);
    DB::table('product_prices')->insert([
        'product_id' => $activeId,
        'currency_code' => 'MYR',
        'selling_price' => 15,
        'cost_price' => 9,
        'price_version' => 1,
    ]);
    $user = createProductTestUser($roleName);

    $response = $this->actingAs($user, 'web')
        ->getJson('/api/products')
        ->assertOk();
    $items = collect($response->json('data'));
    expect($items->pluck('id')->all())->toContain((string) $activeId)
        ->and($items->pluck('id')->all())->toContain((string) $archivedId);

    $item = $items->firstWhere('id', (string) $activeId);
    expect($item)->toHaveKeys(['sku', 'selling_prices', 'is_active'])
        ->and($item)->not->toHaveKey('cost_price');
    if (in_array($roleName, ['Admin', 'Manager'], true)) {
        expect($item['selling_prices'][0])->toHaveKey('cost_price');
    } else {
        expect($item['selling_prices'][0])->not->toHaveKey('cost_price');
    }
})->with(['Admin', 'Manager', 'Staff', 'Viewer']);

test('admin and manager can manage products while read-only roles cannot', function (string $roleName, bool $allowed) {
    $category = createProductTestCategory();
    $productId = createProductTestProduct($category);
    $user = createProductTestUser($roleName);

    $response = $this->actingAs($user, 'web')
        ->postJson('/api/products', [
            'name' => 'Created Product',
            'description' => null,
            'sku' => 'NEW-'.Str::upper(Str::random(8)),
            'category_id' => $category->getKey(),
            'image_reference' => null,
        ]);
    expect($response->status())->toBe($allowed ? 201 : 403);

    $this->actingAs($user, 'web')
        ->patchJson("/api/products/{$productId}/archive")
        ->assertStatus($allowed ? 200 : 403);
})->with([
    'Admin' => ['Admin', true],
    'Manager' => ['Manager', true],
    'Staff' => ['Staff', false],
    'Viewer' => ['Viewer', false],
    'Customer' => ['Customer', false],
]);

test('product creation validates and trims approved fields', function () {
    $category = createProductTestCategory();
    $admin = createProductTestUser('Admin');

    $this->actingAs($admin, 'web')
        ->postJson('/api/products', [
            'name' => '  Office Stapler  ',
            'description' => null,
            'sku' => '  ITEM-001  ',
            'category_id' => $category->getKey(),
            'image_reference' => 'products/123/main.webp',
        ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Office Stapler')
        ->assertJsonPath('data.sku', 'ITEM-001');

    $this->actingAs($admin, 'web')
        ->postJson('/api/products', [
            'name' => 'Duplicate SKU',
            'description' => null,
            'sku' => 'item-001',
            'category_id' => $category->getKey(),
            'image_reference' => null,
        ])
        ->assertConflict()
        ->assertJsonPath('error.code', 'CONFLICT');
});

test('creating a product does not create or alter inventory records', function () {
    $category = createProductTestCategory();
    $existingId = createProductTestProduct($category);
    $inventoryId = DB::table('inventories')->insertGetId([
        'product_id' => $existingId,
        'current_stock' => 7,
    ]);

    $response = $this->actingAs(createProductTestUser('Admin'), 'web')
        ->postJson('/api/products', [
            'name' => 'Inventory boundary',
            'sku' => 'BOUNDARY-'.Str::upper(Str::random(8)),
            'category_id' => $category->getKey(),
        ])
        ->assertCreated();

    $this->assertDatabaseMissing('inventories', ['product_id' => $response->json('data.id')]);
    $this->assertDatabaseHas('inventories', [
        'id' => $inventoryId,
        'product_id' => $existingId,
        'current_stock' => 7,
    ]);
});

test('update is full replacement, immutable SKU is rejected, and prices remain unchanged', function () {
    $category = createProductTestCategory();
    $sku = 'IMMUTABLE-'.Str::random(8);
    $productId = createProductTestProduct($category, sku: $sku);
    DB::table('product_prices')->insert([
        'product_id' => $productId,
        'currency_code' => 'MYR',
        'selling_price' => 20,
        'cost_price' => 12,
        'price_version' => 1,
    ]);
    $admin = createProductTestUser('Admin');

    $this->actingAs($admin, 'web')
        ->putJson("/api/products/{$productId}", [
            'name' => 'Updated',
            'description' => null,
            'category_id' => $category->getKey(),
            'image_reference' => null,
            'sku' => 'CHANGED',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    $this->assertDatabaseHas('products', ['id' => $productId, 'sku' => $sku]);

    $this->actingAs($admin, 'web')
        ->putJson("/api/products/{$productId}", [
            'name' => 'Updated',
            'description' => null,
            'category_id' => $category->getKey(),
            'image_reference' => null,
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Updated');

    expect(DB::table('product_prices')->where('product_id', $productId)->value('selling_price'))
        ->toBe('20.00');
    $this->assertDatabaseHas('products', ['id' => $productId, 'sku' => $sku]);
});

test('archive and reactivate preserve records and enforce category state', function () {
    $activeCategory = createProductTestCategory();
    $archivedCategory = createProductTestCategory(false);
    $productId = createProductTestProduct($activeCategory);
    $inactiveCategoryProductId = createProductTestProduct($archivedCategory, false);
    $admin = createProductTestUser('Admin');

    $this->actingAs($admin, 'web')
        ->patchJson("/api/products/{$productId}/archive")
        ->assertOk()
        ->assertJsonPath('data.is_active', false);
    $this->actingAs($admin, 'web')
        ->patchJson("/api/products/{$productId}/archive")
        ->assertOk();

    $this->actingAs($admin, 'web')
        ->patchJson("/api/products/{$productId}/reactivate")
        ->assertOk()
        ->assertJsonPath('data.is_active', true);

    $this->actingAs($admin, 'web')
        ->patchJson("/api/products/{$inactiveCategoryProductId}/reactivate")
        ->assertConflict()
        ->assertJsonPath('error.code', 'CONFLICT');
    expect((bool) DB::table('products')->where('id', $inactiveCategoryProductId)->value('is_active'))->toBeFalse();
});

test('malformed and nonexistent ids share product not-found and lifecycle bodies are strict', function () {
    $category = createProductTestCategory();
    $productId = createProductTestProduct($category);
    $admin = createProductTestUser('Admin');

    foreach (['not-a-product', '999999999'] as $id) {
        $this->getJson("/api/products/{$id}")
            ->assertNotFound()
            ->assertExactJson([
                'error' => [
                    'code' => 'NOT_FOUND',
                    'message' => 'The requested product was not found.',
                ],
            ]);
    }

    $this->actingAs($admin, 'web')
        ->patchJson("/api/products/{$productId}/archive", ['is_active' => false])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');
});

test('public details apply category and currency visibility and exact field allowlists', function () {
    $category = createProductTestCategory();
    $archivedCategory = createProductTestCategory(false);
    $id = createProductTestProduct($category);
    $archivedId = createProductTestProduct($category, false);
    $hiddenCategoryId = createProductTestProduct($archivedCategory);
    $unpricedId = createProductTestProduct($category);
    DB::table('product_prices')->insert([
        ['product_id' => $id, 'currency_code' => 'MYR', 'selling_price' => 12, 'cost_price' => 7, 'price_version' => 1],
        ['product_id' => $id, 'currency_code' => 'USD', 'selling_price' => 3, 'cost_price' => 2, 'price_version' => 1],
    ]);

    $visitor = $this->getJson("/api/products/{$id}")->assertOk()->json('data');
    expect(array_keys($visitor))->toBe(['id', 'name', 'description', 'category', 'image_reference']);
    $this->getJson("/api/products/{$archivedId}")->assertNotFound();
    $this->getJson("/api/products/{$hiddenCategoryId}")->assertNotFound();

    $customer = createProductTestUser('Customer', 'MY');
    $customerItem = $this->actingAs($customer, 'web')->getJson("/api/products/{$id}")
        ->assertOk()->json('data');
    expect(array_keys($customerItem))->toBe([
        'id',
        'name',
        'description',
        'category',
        'image_reference',
        'selling_price',
        'availability_status',
    ])
        ->and($customerItem['selling_price'])->toBe(['currency_code' => 'MYR', 'selling_price' => '12.00', 'price_version' => 1])
        ->and($customerItem['availability_status'])->toBe('OUT_OF_STOCK');
    $this->getJson("/api/products/{$archivedId}")->assertNotFound();
    $this->getJson("/api/products/{$hiddenCategoryId}")->assertNotFound();
    $this->getJson("/api/products/{$unpricedId}")->assertNotFound();
});

test('customer catalogue and price endpoints use only the Account Country currency', function (string $country, string $currency) {
    $category = createProductTestCategory();
    $productId = createProductTestProduct($category);
    foreach ([
        'MYR' => ['100.00', '60.00'],
        'SGD' => ['80.00', '45.00'],
        'USD' => ['25.00', '15.00'],
    ] as $priceCurrency => [$sellingPrice, $costPrice]) {
        DB::table('product_prices')->insert([
            'product_id' => $productId,
            'currency_code' => $priceCurrency,
            'selling_price' => $sellingPrice,
            'cost_price' => $costPrice,
            'price_version' => 1,
        ]);
    }

    $customer = createProductTestUser('Customer', $country);
    $listItem = collect($this->actingAs($customer, 'web')->getJson('/api/products')->assertOk()->json('data'))
        ->firstWhere('id', (string) $productId);
    $expectedSellingPrice = [
        'MYR' => '100.00',
        'SGD' => '80.00',
        'USD' => '25.00',
    ][$currency];
    expect($listItem['selling_price'])->toBe([
        'currency_code' => $currency,
        'selling_price' => $expectedSellingPrice,
        'price_version' => 1,
    ]);

    $details = $this->getJson("/api/products/{$productId}?currency=USD")->assertOk()->json('data');
    expect($details['selling_price'])->toBe($listItem['selling_price'])
        ->and($details)->not->toHaveKey('sku')
        ->and($details)->not->toHaveKey('selling_prices')
        ->and($details)->not->toHaveKey('cost_price');

    $prices = $this->getJson("/api/products/{$productId}/prices?currency=USD")
        ->assertOk()
        ->json('data');
    expect($prices)->toBe([[
        'currency_code' => $currency,
        'selling_price' => $expectedSellingPrice,
        'price_version' => 1,
    ]]);
})->with([
    'Malaysia' => ['MY', 'MYR'],
    'Singapore' => ['SG', 'SGD'],
    'United States' => ['US', 'USD'],
]);

test('category archive and reactivation change the customer catalogue without changing products', function () {
    $category = createProductTestCategory();
    $activeId = createProductTestProduct($category);
    $archivedId = createProductTestProduct($category, false);
    foreach ([$activeId, $archivedId] as $productId) {
        DB::table('product_prices')->insert([
            'product_id' => $productId,
            'currency_code' => 'MYR',
            'selling_price' => '10.00',
            'cost_price' => '5.00',
            'price_version' => 1,
        ]);
    }
    $productsBefore = DB::table('products')->whereIn('id', [$activeId, $archivedId])
        ->orderBy('id')->get()->toArray();
    $customer = createProductTestUser('Customer', 'MY');
    $manager = createProductTestUser('Manager');

    $initial = $this->actingAs($customer, 'web')->getJson('/api/products')->assertOk()->json('data');
    expect(collect($initial)->pluck('id')->all())->toContain((string) $activeId)->not->toContain((string) $archivedId);
    $this->getJson("/api/categories/{$category->getKey()}")->assertOk();
    $initialCategories = $this->getJson('/api/categories')->assertOk()->json('data');
    expect(collect($initialCategories)->pluck('id')->all())->toContain($category->getKey());

    $this->actingAs($manager, 'web')
        ->patchJson("/api/categories/{$category->getKey()}/archive")
        ->assertOk()->assertJsonPath('data.is_active', false);
    $this->assertDatabaseHas('categories', ['id' => $category->getKey(), 'is_active' => 0]);
    $this->getJson("/api/products/{$activeId}")->assertOk()->assertJsonPath('data.is_active', true);

    $hidden = $this->actingAs($customer, 'web')->getJson('/api/products')->assertOk()->json('data');
    expect(collect($hidden)->pluck('id')->all())->not->toContain((string) $activeId, (string) $archivedId);
    $hiddenCategories = $this->getJson('/api/categories')->assertOk()->json('data');
    expect(collect($hiddenCategories)->pluck('id')->all())->not->toContain($category->getKey());
    $this->getJson("/api/categories/{$category->getKey()}")->assertNotFound();
    $this->getJson("/api/products/{$activeId}")->assertNotFound();
    expect(DB::table('products')->whereIn('id', [$activeId, $archivedId])->orderBy('id')->get()->toArray())
        ->toEqual($productsBefore);

    $this->actingAs($manager, 'web')
        ->patchJson("/api/categories/{$category->getKey()}/reactivate")
        ->assertOk()->assertJsonPath('data.is_active', true);
    $this->assertDatabaseHas('categories', ['id' => $category->getKey(), 'is_active' => 1]);
    $visible = $this->actingAs($customer, 'web')->getJson('/api/products')->assertOk()->json('data');
    $item = collect($visible)->firstWhere('id', (string) $activeId);
    $visibleCategories = $this->getJson('/api/categories')->assertOk()->json('data');
    expect(collect($visibleCategories)->pluck('id')->all())->toContain($category->getKey());
    expect(collect($visible)->pluck('id')->all())->toContain((string) $activeId)->not->toContain((string) $archivedId)
        ->and($item['selling_price'])->toBe([
            'currency_code' => 'MYR', 'selling_price' => '10.00', 'price_version' => 1,
        ])
        ->and(array_keys($item))->toBe([
            'id', 'name', 'description', 'category', 'image_reference', 'selling_price', 'availability_status',
        ]);
    $this->getJson("/api/products/{$activeId}")->assertOk()->assertJsonPath('data.selling_price', [
        'currency_code' => 'MYR', 'selling_price' => '10.00', 'price_version' => 1,
    ]);
    $this->getJson("/api/products/{$archivedId}")->assertNotFound();
    expect(DB::table('products')->whereIn('id', [$activeId, $archivedId])->orderBy('id')->get()->toArray())
        ->toEqual($productsBefore);
});

test('product archive hides the customer catalogue item but preserves sku inventory and history', function () {
    $category = createProductTestCategory();
    $sku = 'ARCHIVE-'.Str::upper(Str::random(8));
    $id = createProductTestProduct($category, sku: $sku);
    DB::table('product_prices')->insert([
        'product_id' => $id, 'currency_code' => 'MYR', 'selling_price' => '10.00',
        'cost_price' => '5.00', 'price_version' => 1,
    ]);
    $inventoryId = DB::table('inventories')->insertGetId(['product_id' => $id, 'current_stock' => 7]);
    $transactionId = DB::table('inventory_transactions')->insertGetId([
        'inventory_id' => $inventoryId,
        'reference_number' => Str::upper(Str::random(19)),
        'transaction_type' => 'Stock In',
        'movement_direction' => 'IN',
        'quantity' => 7,
        'created_at' => now(),
    ]);
    $inventoryBefore = DB::table('inventories')->where('id', $inventoryId)->first();
    $historyBefore = DB::table('inventory_transactions')->where('id', $transactionId)->first();
    $customer = createProductTestUser('Customer', 'MY');
    $admin = createProductTestUser('Admin');

    $this->actingAs($customer, 'web')->getJson("/api/products/{$id}")->assertOk();
    $this->actingAs($admin, 'web')->patchJson("/api/products/{$id}/archive")
        ->assertOk()->assertJsonPath('data.is_active', false);
    $this->getJson("/api/products/{$id}")->assertOk()
        ->assertJsonPath('data.sku', $sku)->assertJsonPath('data.is_active', false);
    $this->postJson('/api/products', [
        'name' => 'Reserved SKU', 'sku' => strtolower($sku), 'category_id' => $category->getKey(),
    ])->assertConflict()->assertJsonPath('error.code', 'CONFLICT');

    $list = $this->actingAs($customer, 'web')->getJson('/api/products')->assertOk()->json('data');
    expect(collect($list)->pluck('id')->all())->not->toContain((string) $id);
    $this->getJson("/api/products/{$id}")->assertNotFound();
    $this->assertDatabaseHas('products', ['id' => $id, 'sku' => $sku, 'is_active' => 0]);
    expect(DB::table('inventories')->where('id', $inventoryId)->first())->toEqual($inventoryBefore)
        ->and(DB::table('inventory_transactions')->where('id', $transactionId)->first())->toEqual($historyBefore);
});

test('staff product creation denial leaves product inventory and price records unchanged', function () {
    $category = createProductTestCategory();
    $sku = 'STAFF-DENIED-'.Str::upper(Str::random(8));
    $inventoryCount = DB::table('inventories')->count();
    $priceCount = DB::table('product_prices')->count();

    $this->actingAs(createProductTestUser('Staff'), 'web')
        ->postJson('/api/products', ['name' => 'Denied Product', 'sku' => $sku, 'category_id' => $category->getKey()])
        ->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');

    $this->assertDatabaseMissing('products', ['sku' => $sku]);
    expect(DB::table('inventories')->count())->toBe($inventoryCount)
        ->and(DB::table('product_prices')->count())->toBe($priceCount);
});

test('manager price update is visible to customer without internal price fields', function () {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    DB::table('product_prices')->insert([
        ['product_id' => $id, 'currency_code' => 'MYR', 'selling_price' => '10.00', 'cost_price' => '5.00', 'price_version' => 1],
        ['product_id' => $id, 'currency_code' => 'USD', 'selling_price' => '3.00', 'cost_price' => '2.00', 'price_version' => 1],
    ]);
    $this->assertDatabaseHas('product_prices', [
        'product_id' => $id, 'currency_code' => 'MYR', 'selling_price' => '10.00',
        'cost_price' => '5.00', 'price_version' => 1,
    ]);

    $this->actingAs(createProductTestUser('Manager'), 'web')
        ->putJson("/api/products/{$id}/prices/MYR", ['selling_price' => '12.00', 'cost_price' => '5.00'])
        ->assertOk()->assertJsonPath('data.selling_price', '12.00')
        ->assertJsonPath('data.cost_price', '5.00')->assertJsonPath('data.price_version', 2);
    $this->assertDatabaseHas('product_prices', [
        'product_id' => $id, 'currency_code' => 'MYR', 'selling_price' => '12.00',
        'cost_price' => '5.00', 'price_version' => 2,
    ]);
    $this->assertDatabaseHas('product_prices', [
        'product_id' => $id, 'currency_code' => 'USD', 'selling_price' => '3.00',
        'cost_price' => '2.00', 'price_version' => 1,
    ]);

    $customer = createProductTestUser('Customer', 'MY');
    $list = $this->actingAs($customer, 'web')->getJson('/api/products')->assertOk()->json('data');
    $item = collect($list)->firstWhere('id', (string) $id);
    $details = $this->getJson("/api/products/{$id}")->assertOk()->json('data');
    $prices = $this->getJson("/api/products/{$id}/prices")->assertOk()->json('data');
    $expectedPrice = ['currency_code' => 'MYR', 'selling_price' => '12.00', 'price_version' => 2];

    expect($item['selling_price'])->toBe($expectedPrice)
        ->and($details['selling_price'])->toBe($expectedPrice)
        ->and($prices)->toBe([$expectedPrice])
        ->and(array_keys($item))->toBe(['id', 'name', 'description', 'category', 'image_reference', 'selling_price', 'availability_status'])
        ->and(array_keys($details))->toBe(['id', 'name', 'description', 'category', 'image_reference', 'selling_price', 'availability_status'])
        ->and(array_keys($details['category']))->toBe(['id', 'name']);
});

test('customer catalogue list and direct details enforce the same active and priced eligibility', function () {
    $activeCategory = createProductTestCategory();
    $archivedCategory = createProductTestCategory(false);
    $eligibleId = createProductTestProduct($activeCategory);
    $archivedProductId = createProductTestProduct($activeCategory, false);
    $archivedCategoryProductId = createProductTestProduct($archivedCategory);
    $unpricedId = createProductTestProduct($activeCategory);
    foreach ([$eligibleId, $archivedProductId, $archivedCategoryProductId] as $productId) {
        DB::table('product_prices')->insert([
            'product_id' => $productId,
            'currency_code' => 'MYR',
            'selling_price' => '10.00',
            'cost_price' => '5.00',
            'price_version' => 1,
        ]);
    }

    $customer = createProductTestUser('Customer', 'MY');
    $listedIds = collect($this->actingAs($customer, 'web')->getJson('/api/products')->assertOk()->json('data'))
        ->pluck('id')
        ->all();
    expect($listedIds)->toContain((string) $eligibleId)
        ->and($listedIds)->not->toContain((string) $archivedProductId)
        ->and($listedIds)->not->toContain((string) $archivedCategoryProductId)
        ->and($listedIds)->not->toContain((string) $unpricedId);

    $this->getJson("/api/products/{$eligibleId}")->assertOk();
    foreach ([$archivedProductId, $archivedCategoryProductId, $unpricedId] as $ineligibleId) {
        $this->getJson("/api/products/{$ineligibleId}")->assertNotFound();
    }
});

test('customer catalogue availability uses current stock and treats zero or missing inventory as out of stock', function () {
    $category = createProductTestCategory();
    $inStockId = createProductTestProduct($category);
    $zeroStockId = createProductTestProduct($category);
    $missingInventoryId = createProductTestProduct($category);

    foreach ([$inStockId, $zeroStockId, $missingInventoryId] as $productId) {
        DB::table('product_prices')->insert([
            'product_id' => $productId,
            'currency_code' => 'MYR',
            'selling_price' => '10.00',
            'cost_price' => '5.00',
            'price_version' => 1,
        ]);
    }

    $inStockInventoryId = DB::table('inventories')->insertGetId([
        'product_id' => $inStockId,
        'current_stock' => 5,
    ]);
    DB::table('inventories')->insert([
        'product_id' => $zeroStockId,
        'current_stock' => 0,
    ]);
    $transactionId = DB::table('inventory_transactions')->insertGetId([
        'inventory_id' => $inStockInventoryId,
        'reference_number' => Str::upper(Str::random(19)),
        'transaction_type' => 'Stock In',
        'movement_direction' => 'IN',
        'quantity' => 5,
        'created_at' => now(),
    ]);

    $inventoryStateBefore = DB::table('inventories')
        ->whereIn('product_id', [$inStockId, $zeroStockId, $missingInventoryId])
        ->orderBy('product_id')
        ->get(['product_id', 'current_stock'])
        ->map(fn ($inventory) => (array) $inventory)
        ->all();
    $transactionStateBefore = (array) DB::table('inventory_transactions')
        ->where('id', $transactionId)
        ->firstOrFail();
    $customer = createProductTestUser('Customer', 'MY');
    $trackInventoryReads = true;
    $inventoryReadCount = 0;
    DB::listen(function (QueryExecuted $query) use (&$trackInventoryReads, &$inventoryReadCount): void {
        if ($trackInventoryReads
            && str_starts_with(strtolower(ltrim($query->sql)), 'select')
            && str_contains(strtolower($query->sql), '`inventories`')) {
            $inventoryReadCount++;
        }
    });

    $list = $this->actingAs($customer, 'web')->getJson('/api/products')->assertOk()->json('data');
    $trackInventoryReads = false;
    $listItems = collect($list)->keyBy(fn (array $item) => (string) $item['id']);
    $expectedStatuses = [
        $inStockId => 'IN_STOCK',
        $zeroStockId => 'OUT_OF_STOCK',
        $missingInventoryId => 'OUT_OF_STOCK',
    ];

    expect($inventoryReadCount)->toBe(1);
    foreach ($expectedStatuses as $productId => $status) {
        $item = $listItems->get((string) $productId);
        expect($item)->not->toBeNull()
            ->and(array_keys($item))->toBe([
                'id',
                'name',
                'description',
                'category',
                'image_reference',
                'selling_price',
                'availability_status',
            ])
            ->and($item['availability_status'])->toBe($status)
            ->and($item)->not->toHaveKey('sku')
            ->and($item)->not->toHaveKey('cost_price')
            ->and($item)->not->toHaveKey('current_stock')
            ->and($item)->not->toHaveKey('available_stock')
            ->and($item)->not->toHaveKey('inventory_transactions');

        $details = $this->getJson("/api/products/{$productId}")->assertOk()->json('data');
        expect($details['availability_status'])->toBe($status)
            ->and($details['selling_price'])->toBe($item['selling_price']);
    }

    expect(DB::table('inventories')
        ->whereIn('product_id', [$inStockId, $zeroStockId, $missingInventoryId])
        ->orderBy('product_id')
        ->get(['product_id', 'current_stock'])
        ->map(fn ($inventory) => (array) $inventory)
        ->all())->toBe($inventoryStateBefore)
        ->and((array) DB::table('inventory_transactions')->where('id', $transactionId)->first())
        ->toBe($transactionStateBefore);
    $this->assertDatabaseMissing('inventories', ['product_id' => $missingInventoryId]);
});

test('customers with null or unsupported Account Country have no catalogue or price visibility', function (?string $country) {
    $category = createProductTestCategory();
    $productId = createProductTestProduct($category);
    DB::table('product_prices')->insert([
        'product_id' => $productId,
        'currency_code' => 'MYR',
        'selling_price' => '10.00',
        'cost_price' => '5.00',
        'price_version' => 1,
    ]);
    $customer = createProductTestUser('Customer', $country);

    $this->actingAs($customer, 'web')
        ->getJson('/api/products')
        ->assertOk()
        ->assertJsonPath('data', []);
    $this->getJson("/api/products/{$productId}")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');
    $this->getJson("/api/products/{$productId}/prices")
        ->assertOk()
        ->assertExactJson(['data' => []]);
})->with([
    'null Account Country' => [null],
    'unsupported Account Country' => ['ZZ'],
]);

test('internal details include only approved fields in each lifecycle state', function (string $role) {
    $category = createProductTestCategory(false);
    $id = createProductTestProduct($category, false);
    DB::table('product_prices')->insert([
        'product_id' => $id, 'currency_code' => 'MYR', 'selling_price' => 10, 'cost_price' => 5, 'price_version' => 1,
    ]);
    $user = createProductTestUser($role);
    $item = $this->actingAs($user, 'web')->getJson("/api/products/{$id}")->assertOk()->json('data');

    expect(array_keys($item))->toBe(['id', 'name', 'description', 'category', 'image_reference', 'sku', 'selling_prices', 'is_active'])
        ->and($item['is_active'])->toBeFalse()
        ->and(array_keys($item['selling_prices'][0]))->toBe(
            in_array($role, ['Admin', 'Manager'], true)
                ? ['currency_code', 'selling_price', 'price_version', 'cost_price']
                : ['currency_code', 'selling_price', 'price_version']
        );
})->with(['Admin', 'Manager', 'Staff', 'Viewer']);

test('invalid role sets receive only visitor-visible product and price reads', function () {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    $archivedProductId = createProductTestProduct($category, false);
    $archivedCategory = createProductTestCategory(false);
    $archivedCategoryProductId = createProductTestProduct($archivedCategory);
    DB::table('product_prices')->insert([
        'product_id' => $id,
        'currency_code' => 'MYR',
        'selling_price' => '10.00',
        'cost_price' => '5.00',
        'price_version' => 1,
    ]);

    $visitorList = $this->getJson('/api/products')->assertOk();
    $visitorDetail = $this->getJson("/api/products/{$id}")->assertOk();
    $visitorPrices = $this->getJson("/api/products/{$id}/prices")
        ->assertOk()
        ->assertExactJson(['data' => []]);
    $this->getJson("/api/products/{$archivedProductId}")->assertNotFound();
    $this->getJson("/api/products/{$archivedCategoryProductId}")->assertNotFound();

    $user = createProductTestUser(['Admin', 'Staff']);

    $this->actingAs($user, 'web')
        ->getJson('/api/products')
        ->assertOk()
        ->assertExactJson($visitorList->json());
    $this->actingAs($user, 'web')
        ->getJson("/api/products/{$id}")
        ->assertOk()
        ->assertExactJson($visitorDetail->json());
    $this->actingAs($user, 'web')
        ->getJson("/api/products/{$id}/prices")
        ->assertOk()
        ->assertExactJson($visitorPrices->json());
    $this->actingAs($user, 'web')
        ->getJson("/api/products/{$archivedProductId}")
        ->assertNotFound();
    $this->actingAs($user, 'web')
        ->getJson("/api/products/{$archivedCategoryProductId}")
        ->assertNotFound();

    $this->actingAs($user, 'web')
        ->postJson('/api/products', [
            'name' => 'Forbidden Product',
            'sku' => 'FORBIDDEN-'.Str::random(8),
            'category_id' => $category->getKey(),
        ])
        ->assertForbidden();
    $this->actingAs($user, 'web')
        ->putJson("/api/products/{$id}", productTestUpdatePayload($category->getKey()))
        ->assertForbidden();
    $this->actingAs($user, 'web')
        ->patchJson("/api/products/{$id}/archive")
        ->assertForbidden();
    $this->actingAs($user, 'web')
        ->patchJson("/api/products/{$archivedProductId}/reactivate")
        ->assertForbidden();
    $this->actingAs($user, 'web')
        ->putJson("/api/products/{$id}/prices/MYR", [
            'selling_price' => '11.00',
            'cost_price' => '6.00',
        ])
        ->assertForbidden();

    expect((bool) DB::table('products')->where('id', $id)->value('is_active'))->toBeTrue();
    $this->assertDatabaseHas('product_prices', [
        'product_id' => $id,
        'currency_code' => 'MYR',
        'selling_price' => '10.00',
        'cost_price' => '5.00',
        'price_version' => 1,
    ]);
});

test('visitor and read only roles cannot mutate products', function (?string $role) {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    $payload = productTestUpdatePayload($category->getKey());
    if ($role !== null) {
        $this->actingAs(createProductTestUser($role), 'web');
    }
    $status = $role === null ? 401 : 403;
    $this->postJson('/api/products', [...$payload, 'sku' => 'FORBIDDEN-'.Str::random(8)])->assertStatus($status);
    $this->putJson("/api/products/{$id}", $payload)->assertStatus($status);
    $this->patchJson("/api/products/{$id}/archive")->assertStatus($status);
    $this->patchJson("/api/products/{$id}/reactivate")->assertStatus($status);
    $this->assertDatabaseHas('products', ['id' => $id, 'is_active' => 1, 'description' => 'Product description']);
})->with([null, 'Customer', 'Staff', 'Viewer']);

test('full replacement requires every updateable field and supports null clearing', function () {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    $payload = productTestUpdatePayload($category->getKey());
    $this->actingAs(createProductTestUser('Admin'), 'web');
    foreach (array_keys($payload) as $field) {
        $missing = $payload;
        unset($missing[$field]);
        $this->putJson("/api/products/{$id}", $missing)
            ->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_ERROR');
    }
    $this->assertDatabaseHas('products', ['id' => $id, 'description' => 'Product description']);
    $this->putJson("/api/products/{$id}", $payload)->assertOk()
        ->assertJsonPath('data.description', null)
        ->assertJsonPath('data.image_reference', null);
});

test('sku validation accepts trimmed ascii without a printable restriction', function () {
    $category = createProductTestCategory();
    $this->actingAs(createProductTestUser('Admin'), 'web');
    $base = ['name' => 'SKU test', 'category_id' => $category->getKey()];
    $this->postJson('/api/products', [...$base, 'sku' => "  A\tB  "])
        ->assertCreated()->assertJsonPath('data.sku', "A\tB");
    $this->postJson('/api/products', [...$base, 'sku' => "\0C\x7F"])
        ->assertCreated()->assertJsonPath('data.sku', "\0C\x7F");
    $this->postJson('/api/products', [...$base, 'sku' => "\0"])
        ->assertCreated()->assertJsonPath('data.sku', "\0");
    $this->postJson('/api/products', [...$base, 'sku' => str_repeat('X', 64)])->assertCreated();
    foreach (['', str_repeat('X', 65), "ABC\u{00E9}"] as $invalid) {
        $this->postJson('/api/products', [...$base, 'sku' => $invalid])->assertUnprocessable();
    }
    $this->postJson('/api/products', [...$base, 'sku' => "a\tb"])->assertConflict();
});

test('sku case-only duplicates conflict in either direction', function (string $first, string $second) {
    $category = createProductTestCategory();
    $this->actingAs(createProductTestUser('Admin'), 'web');
    $payload = ['name' => 'Case test', 'category_id' => $category->getKey()];

    $created = $this->postJson('/api/products', [...$payload, 'sku' => $first])
        ->assertCreated()->assertJsonPath('data.sku', $first);
    $this->postJson('/api/products', [...$payload, 'sku' => $second])
        ->assertConflict()->assertJsonPath('error.code', 'CONFLICT');

    expect(DB::table('products')->where('id', $created->json('data.id'))->value('sku'))->toBe($first);
})->with([
    'upper then lower' => ['ABC', 'abc'],
    'lower then upper' => ['abc', 'ABC'],
]);

test('sku keys distinguish control bytes while folding letter case', function () {
    $category = createProductTestCategory();
    $this->actingAs(createProductTestUser('Admin'), 'web');
    $payload = ['name' => 'Control test', 'category_id' => $category->getKey()];

    foreach (['AB', "A\x01B", "A\x7FB", "A\0B"] as $sku) {
        $created = $this->postJson('/api/products', [...$payload, 'sku' => $sku])
            ->assertCreated()->assertJsonPath('data.sku', $sku);
        $stored = DB::table('products')->where('id', $created->json('data.id'))->first(['sku', 'sku_key']);
        expect($stored->sku)->toBe($sku)
            ->and($stored->sku_key)->toBe(strtr($sku, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'));
        $this->postJson('/api/products', [...$payload, 'sku' => strtr($sku, 'AB', 'ab')])
            ->assertConflict()->assertJsonPath('error.code', 'CONFLICT');
    }
});

test('archived product sku remains reserved case insensitively', function () {
    $category = createProductTestCategory();
    $sku = 'ARCHIVE-'.Str::random(8);
    $id = createProductTestProduct($category, sku: $sku);
    $this->actingAs(createProductTestUser('Admin'), 'web');

    $this->patchJson("/api/products/{$id}/archive")->assertOk();
    $this->postJson('/api/products', [
        'name' => 'Archived SKU duplicate',
        'category_id' => $category->getKey(),
        'sku' => strtolower($sku),
    ])->assertConflict()->assertJsonPath('error.code', 'CONFLICT');

    $this->assertDatabaseHas('products', ['id' => $id, 'sku' => $sku, 'is_active' => false]);
});

test('sku unique index rejects direct case-folded duplicates', function () {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category, sku: "Mixed\0SKU");
    $stored = DB::table('products')->where('id', $id)->first(['sku', 'sku_key']);
    expect($stored->sku)->toBe("Mixed\0SKU")->and($stored->sku_key)->toBe("mixed\0sku");

    try {
        createProductTestProduct($category, sku: "mIXED\0sku");
        $this->fail('The SKU key unique index accepted a case-only duplicate.');
    } catch (QueryException $exception) {
        expect((int) $exception->errorInfo[1])->toBe(1062)
            ->and($exception->errorInfo[2])->toContain('products_sku_key_unique');
    }
});

test('sku duplicate appearing after the lookup returns a conflict', function () {
    $category = createProductTestCategory();
    $this->actingAs(createProductTestUser('Admin'), 'web');
    $sku = 'RACE-'.Str::random(8);

    Product::creating(function (Product $product): void {
        DB::table('products')->insert([
            'category_id' => $product->category_id,
            'name' => 'Competing Product',
            'sku' => strtolower($product->sku),
            'is_active' => true,
        ]);
    });

    try {
        $this->postJson('/api/products', ['name' => 'Race test', 'category_id' => $category->getKey(), 'sku' => $sku])
            ->assertConflict()->assertJsonPath('error.code', 'CONFLICT');
        $this->assertDatabaseMissing('products', ['sku' => $sku]);
    } finally {
        Product::flushEventListeners();
    }
});

test('unrelated duplicate database keys are not reported as sku conflicts', function () {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    $this->actingAs(createProductTestUser('Admin'), 'web');

    Product::creating(function (Product $product) use ($id): void {
        $product->id = $id;
    });

    try {
        $this->postJson('/api/products', [
            'name' => 'Unrelated key conflict',
            'category_id' => $category->getKey(),
            'sku' => 'OTHER-'.Str::random(8),
        ])->assertStatus(500)->assertJsonPath('error.code', 'INTERNAL_ERROR');
    } finally {
        Product::flushEventListeners();
    }
});

test('sku migration preserves compatible product identity and related references', function () {
    withProductSkuMigrationProbe(true, function (): void {
        DB::statement('CREATE TEMPORARY TABLE sku_probe_references (product_id BIGINT UNSIGNED NOT NULL)');
        DB::table('products')->insert(['id' => 17, 'category_id' => 42, 'sku' => "Mixed\0SKU"]);
        DB::table('sku_probe_references')->insert(['product_id' => 17]);

        $migration = require database_path('migrations'.DIRECTORY_SEPARATOR.'2026_11_21_070000_add_product_sku_binary_key.php');
        $migration->up();

        $product = DB::table('products')->where('id', 17)->first();
        expect((int) $product->category_id)->toBe(42)
            ->and($product->sku)->toBe("Mixed\0SKU")
            ->and($product->sku_key)->toBe("mixed\0sku")
            ->and((int) DB::table('sku_probe_references')->value('product_id'))->toBe(17);
        $indexes = collect(DB::select('SHOW INDEX FROM products'))->pluck('Key_name')->all();
        expect($indexes)->toContain('products_sku_key_unique')->not->toContain('products_sku_unique');
    });
});

test('sku migration preserves existing skus with edge and internal NUL bytes', function (string $sku) {
    withProductSkuMigrationProbe(true, function () use ($sku): void {
        DB::table('products')->insert(['id' => 17, 'category_id' => 42, 'sku' => $sku]);

        $migration = require database_path('migrations'.DIRECTORY_SEPARATOR.'2026_11_21_070000_add_product_sku_binary_key.php');
        $migration->up();

        $product = DB::table('products')->where('id', 17)->first(['sku', 'sku_key']);
        expect($product->sku)->toBe($sku)
            ->and($product->sku_key)->toBe(strtr($sku, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'));
    });
})->with([
    'leading NUL' => "\0ABC",
    'trailing NUL' => "ABC\0",
    'internal NUL' => "A\0B",
    'one NUL' => "\0",
    '64 NULs' => str_repeat("\0", 64),
]);

test('sku migration refuses incompatible existing product values', function () {
    withProductSkuMigrationProbe(true, function (): void {
        DB::table('products')->insert(['id' => 41, 'category_id' => 42, 'sku' => ' padded ']);
        $migration = require database_path('migrations'.DIRECTORY_SEPARATOR.'2026_11_21_070000_add_product_sku_binary_key.php');

        expect(fn () => $migration->up())->toThrow(RuntimeException::class, '"id":41');
        expect(DB::table('products')->where('id', 41)->value('sku'))->toBe(' padded ');
        expect(collect(DB::select('SHOW INDEX FROM products'))->pluck('Key_name')->all())
            ->toContain('products_sku_unique')->not->toContain('products_sku_key_unique');
    });
});

test('sku migration reports binary case-fold collisions before changing schema', function () {
    withProductSkuMigrationProbe(false, function (): void {
        DB::table('products')->insert([
            ['id' => 51, 'category_id' => 42, 'sku' => 'ABC'],
            ['id' => 52, 'category_id' => 42, 'sku' => 'abc'],
        ]);
        $migration = require database_path('migrations'.DIRECTORY_SEPARATOR.'2026_11_21_070000_add_product_sku_binary_key.php');

        try {
            $migration->up();
            $this->fail('The SKU migration accepted a binary case-fold collision.');
        } catch (RuntimeException $exception) {
            expect($exception->getMessage())->toContain('"id":51', '"sku":"ABC"', '"id":52', '"sku":"abc"');
        }

        expect(DB::table('products')->count())->toBe(2)
            ->and(collect(DB::select('SHOW COLUMNS FROM products'))->pluck('Field')->all())->not->toContain('sku_key');
    });
});

test('sku rollback preflight reports old collation conflicts without executing rollback', function () {
    withProductSkuMigrationProbe(false, function (): void {
        DB::table('products')->insert([
            ['id' => 61, 'category_id' => 42, 'sku' => 'AB'],
            ['id' => 62, 'category_id' => 42, 'sku' => "A\0B"],
        ]);
        $migration = require database_path('migrations'.DIRECTORY_SEPARATOR.'2026_11_21_070000_add_product_sku_binary_key.php');
        $preflight = new ReflectionMethod($migration, 'assertNoCollisions');

        try {
            $preflight->invoke($migration, false);
            $this->fail('The old collation collision was not detected.');
        } catch (RuntimeException $exception) {
            expect($exception->getMessage())->toContain('"id":61', '"sku":"AB"', '"id":62', '"sku":"A\\u0000B"');
        }

        expect(DB::table('products')->count())->toBe(2);
    });
});

$asciiControls = implode('', array_map('chr', range(0, 31)))."\x7F";

test('sku boundary accepts and persists valid ascii', function (string $input, string $expected) {
    $category = createProductTestCategory();
    $this->actingAs(createProductTestUser('Admin'), 'web');

    $response = $this->postJson('/api/products', [
        'name' => 'SKU boundary',
        'category_id' => $category->getKey(),
        'sku' => $input,
    ])->assertCreated()->assertJsonPath('data.sku', $expected);

    expect(DB::table('products')->where('id', $response->json('data.id'))->value('sku'))
        ->toBe($expected);
})->with([
    'one ascii character' => ['A', 'A'],
    '64 ascii characters' => [str_repeat('X', 64), str_repeat('X', 64)],
    'one NUL character' => ["\0", "\0"],
    '64 NUL characters' => [str_repeat("\0", 64), str_repeat("\0", 64)],
    'whitespace around a NUL-containing SKU' => [" \t\0A\0 \n", "\0A\0"],
    'all ASCII controls with interior whitespace' => [$asciiControls, $asciiControls],
    'whitespace around non-whitespace controls' => [" \t\x01\x1C\x1F\x7F\r\n", "\x01\x1C\x1F\x7F"],
]);

test('sku boundary rejects invalid values without creating a product', function (string $sku) {
    $category = createProductTestCategory();
    $this->actingAs(createProductTestUser('Admin'), 'web');

    $this->postJson('/api/products', [
        'name' => 'SKU boundary',
        'category_id' => $category->getKey(),
        'sku' => $sku,
    ])->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('sku', 'error.errors');

    expect(DB::table('products')->where('category_id', $category->getKey())->count())->toBe(0);
})->with([
    '65 ascii characters' => str_repeat('X', 65),
    '65 NUL characters' => str_repeat("\0", 65),
    'mixed NUL and ascii beyond 64 characters' => str_repeat("\0", 64).'A',
    'whitespace only' => " \t\n ",
    'ASCII whitespace controls only' => "\t\n\v\f\r",
]);

test('product creation trim exemption does not prevent middleware trimming on product updates', function () {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    $payload = productTestUpdatePayload($category->getKey());
    $payload['description'] = '  Existing behavior  ';

    $this->actingAs(createProductTestUser('Admin'), 'web')
        ->putJson("/api/products/{$id}", $payload)
        ->assertOk()
        ->assertJsonPath('data.description', 'Existing behavior');

    $this->assertDatabaseHas('products', [
        'id' => $id,
        'description' => 'Existing behavior',
    ]);
});

test('the removed validation diagnostic endpoint is not available', function () {
    $this->postJson('/api/validation-test', [
        'name' => 'Example', 'sku' => 'Example', 'price' => 1,
    ])->assertNotFound();
});

test('admin and manager can update and reactivate products', function (string $role) {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category, false);
    $this->actingAs(createProductTestUser($role), 'web');
    $this->putJson("/api/products/{$id}", productTestUpdatePayload($category->getKey()))->assertOk();
    $this->patchJson("/api/products/{$id}/reactivate")->assertOk()->assertJsonPath('data.is_active', true);
})->with(['Admin', 'Manager']);

test('description supports 65535 multibyte characters and rejects longer text', function () {
    $category = createProductTestCategory();
    $description = str_repeat("\u{1F4E6}", 65535);
    $this->actingAs(createProductTestUser('Admin'), 'web');
    $response = $this->postJson('/api/products', [
        'name' => 'Long description',
        'sku' => 'LONG-'.Str::random(10),
        'category_id' => $category->getKey(),
        'description' => $description,
    ])->assertCreated();
    expect(DB::table('products')->where('id', $response->json('data.id'))->value('description'))->toBe($description);
    $this->postJson('/api/products', [
        'name' => 'Too long',
        'sku' => 'LONG-'.Str::random(10),
        'category_id' => $category->getKey(),
        'description' => $description.'x',
    ])->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_ERROR');
});

test('category update distinguishes retention from reassignment', function () {
    $archived = createProductTestCategory(false);
    $otherArchived = createProductTestCategory(false);
    $active = createProductTestCategory();
    $id = createProductTestProduct($archived);
    $this->actingAs(createProductTestUser('Admin'), 'web');

    $this->postJson('/api/products', [
        'name' => 'Archived category', 'sku' => 'CAT-'.Str::random(10), 'category_id' => $archived->getKey(),
    ])->assertUnprocessable();
    $this->putJson("/api/products/{$id}", productTestUpdatePayload($archived->getKey()))->assertOk();
    $this->putJson("/api/products/{$id}", productTestUpdatePayload($otherArchived->getKey()))->assertUnprocessable();
    $this->assertDatabaseHas('products', ['id' => $id, 'category_id' => $archived->getKey()]);
    $this->putJson("/api/products/{$id}", productTestUpdatePayload($active->getKey()))->assertOk();
    $this->assertDatabaseHas('products', ['id' => $id, 'category_id' => $active->getKey()]);
});

test('reactivation is idempotent including when an active products category is archived', function () {
    $active = createProductTestCategory();
    $archived = createProductTestCategory(false);
    $inactiveId = createProductTestProduct($active, false);
    $activeId = createProductTestProduct($archived);
    $this->actingAs(createProductTestUser('Admin'), 'web');
    $this->patchJson("/api/products/{$inactiveId}/reactivate")->assertOk();
    $this->patchJson("/api/products/{$inactiveId}/reactivate")->assertOk();
    $this->patchJson("/api/products/{$activeId}/reactivate")->assertOk();
    $this->patchJson("/api/products/{$activeId}/reactivate", ['unexpected' => true])->assertUnprocessable();
});

test('image storage keys reject absolute and traversal paths on create and update', function (string $key) {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    $this->actingAs(createProductTestUser('Admin'), 'web');
    $this->postJson('/api/products', [
        'name' => 'Image test', 'sku' => 'IMG-'.Str::random(10), 'category_id' => $category->getKey(), 'image_reference' => $key,
    ])->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_ERROR');
    $this->putJson("/api/products/{$id}", [...productTestUpdatePayload($category->getKey()), 'image_reference' => $key])
        ->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_ERROR');
})->with([
    '/absolute.webp',
    'C:\\absolute.webp',
    'https://example.test/a.webp',
    'http://example.test/a.webp',
    'https:example.test/a.webp',
    'http:example.test/a.webp',
    'data:image/png;base64,abc',
    'DaTa:image/png;base64,abc',
    'javascript:alert(1)',
    'JaVaScRiPt:alert(1)',
    '../outside.webp',
    'products/../../outside.webp',
    'products\\..\\..\\outside.webp',
    '%252e%252e%252foutside.webp',
]);

test('valid image keys and null are accepted on create and update', function () {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    $this->actingAs(createProductTestUser('Admin'), 'web');
    $this->postJson('/api/products', [
        'name' => 'Image key test',
        'sku' => 'IMG-'.Str::upper(Str::random(10)),
        'category_id' => $category->getKey(),
        'description' => null,
        'image_reference' => 'products/example.png',
    ])->assertCreated()->assertJsonPath('data.image_reference', 'products/example.png');
    $this->postJson('/api/products', [
        'name' => 'Image key null test',
        'sku' => 'IMG-'.Str::upper(Str::random(10)),
        'category_id' => $category->getKey(),
        'description' => null,
        'image_reference' => null,
    ])->assertCreated()->assertJsonPath('data.image_reference', null);
    $this->putJson("/api/products/{$id}", [...productTestUpdatePayload($category->getKey()), 'image_reference' => 'products/2026/example-image.webp'])
        ->assertOk()->assertJsonPath('data.image_reference', 'products/2026/example-image.webp');
    $this->putJson("/api/products/{$id}", productTestUpdatePayload($category->getKey()))
        ->assertOk()->assertJsonPath('data.image_reference', null);
    $this->putJson("/api/products/{$id}", [...productTestUpdatePayload($category->getKey()), 'image_reference' => 'p/'.str_repeat('a', 510)])
        ->assertOk();
    $this->putJson("/api/products/{$id}", [...productTestUpdatePayload($category->getKey()), 'image_reference' => 'p/'.str_repeat('a', 511)])
        ->assertUnprocessable();
});

test('malformed and nonexistent ids have the same 404 for every product detail route', function () {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    $this->actingAs(createProductTestUser('Admin'), 'web');
    $expected = ['error' => ['code' => 'NOT_FOUND', 'message' => 'The requested product was not found.']];
    foreach ([$id.'abc', $id.'.0', $id.'e0', '18446744073709551616', '999999999999999999'] as $badId) {
        $this->getJson("/api/products/{$badId}")->assertNotFound()->assertExactJson($expected);
        $this->putJson("/api/products/{$badId}", productTestUpdatePayload($category->getKey()))->assertNotFound()->assertExactJson($expected);
        $this->patchJson("/api/products/{$badId}/archive")->assertNotFound()->assertExactJson($expected);
        $this->patchJson("/api/products/{$badId}/reactivate")->assertNotFound()->assertExactJson($expected);
    }
    $this->assertDatabaseHas('products', ['id' => $id, 'is_active' => 1]);
});

test('pagination enforces default and maximum sizes with ascending ids', function () {
    $category = createProductTestCategory();
    for ($i = 0; $i < 105; $i++) {
        createProductTestProduct($category);
    }
    $response = $this->getJson('/api/products')->assertOk();
    expect($response->json('meta.per_page'))->toBe(20)
        ->and(count($response->json('data')))->toBe(20);
    $ids = array_column($response->json('data'), 'id');
    $sorted = $ids;
    sort($sorted);
    expect($ids)->toBe($sorted);
    $secondPage = $this->getJson('/api/products?page=2')->assertOk()->json('data');
    expect(array_intersect($ids, array_column($secondPage, 'id')))->toBe([]);
    $maximum = $this->getJson('/api/products?per_page=100')->assertOk()->assertJsonPath('meta.per_page', 100);
    expect(count($maximum->json('data')))->toBe(100);
    $this->getJson('/api/products?per_page=101')->assertUnprocessable();
    $this->getJson('/api/products?per_page=0')->assertUnprocessable();
});

test('product list rejects single and multiple unknown query parameters with 422 VALIDATION_ERROR', function () {
    $category = createProductTestCategory();
    createProductTestProduct($category);

    $this->getJson('/api/products?page=1&per_page=20')->assertOk();

    $this->getJson('/api/products?unknown=1')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonPath('error.errors.unknown.0', 'Unknown request field.');

    $this->getJson('/api/products?page=1&foo=bar&baz=qux')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonPath('error.errors.foo.0', 'Unknown request field.')
        ->assertJsonPath('error.errors.baz.0', 'Unknown request field.');
});

test('update and archive preserve inventory prices and historical inventory transactions', function () {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    $inventoryId = DB::table('inventories')->insertGetId(['product_id' => $id, 'current_stock' => 7]);
    $transactionId = DB::table('inventory_transactions')->insertGetId([
        'inventory_id' => $inventoryId, 'reference_number' => Str::upper(Str::random(19)),
        'transaction_type' => 'Stock In', 'movement_direction' => 'IN', 'quantity' => 7, 'created_at' => now(),
    ]);
    DB::table('product_prices')->insert([
        'product_id' => $id, 'currency_code' => 'MYR', 'selling_price' => 20, 'cost_price' => 12, 'price_version' => 1,
    ]);
    $this->actingAs(createProductTestUser('Admin'), 'web');
    $this->putJson("/api/products/{$id}", productTestUpdatePayload($category->getKey()))->assertOk();
    $this->patchJson("/api/products/{$id}/archive")->assertOk();
    $this->patchJson("/api/categories/{$category->getKey()}/archive")->assertOk();
    $this->assertDatabaseHas('products', ['id' => $id, 'is_active' => 0]);
    $this->assertDatabaseHas('inventories', ['id' => $inventoryId, 'product_id' => $id, 'current_stock' => 7]);
    $this->assertDatabaseHas('inventory_transactions', ['id' => $transactionId, 'inventory_id' => $inventoryId, 'quantity' => 7]);
    $this->assertDatabaseHas('product_prices', ['product_id' => $id, 'currency_code' => 'MYR', 'selling_price' => 20, 'cost_price' => 12, 'price_version' => 1]);
});

test('product writes recheck locked category state after request validation', function () {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category, false);
    $this->actingAs(createProductTestUser('Admin'), 'web');
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });
    $this->patchJson("/api/products/{$id}/reactivate")->assertOk();
    $locks = collect($queries)->filter(fn (string $sql) => str_contains($sql, 'for update'))->values()->all();
    expect($locks)->toHaveCount(2)
        ->and($locks[0])->toContain('products')
        ->and($locks[1])->toContain('categories');
});

test('category state is checked after validation at the locked write boundary', function (string $operation) {
    $source = createProductTestCategory();
    $target = createProductTestCategory();
    $id = createProductTestProduct($operation === 'reactivate' ? $target : $source, $operation !== 'reactivate');
    $this->actingAs(createProductTestUser('Admin'), 'web');
    $archivedBetweenChecks = false;
    $lockedTables = [];
    DB::listen(function (QueryExecuted $query) use ($operation, $target, &$archivedBetweenChecks, &$lockedTables): void {
        $sql = strtolower($query->sql);
        if (str_contains($sql, 'for update')) {
            if (str_contains($sql, '`products`')) {
                $lockedTables[] = 'products';
            } elseif (str_contains($sql, '`categories`')) {
                $lockedTables[] = 'categories';
            }
        }
        $boundaryReached = $operation === 'reactivate'
            ? str_contains($sql, 'products') && str_contains($sql, 'for update')
            : str_contains($sql, 'categories') && str_contains($sql, 'count(*)');
        if (! $archivedBetweenChecks && $boundaryReached) {
            $archivedBetweenChecks = true;
            DB::table('categories')->where('id', $target->getKey())->update(['is_active' => false]);
        }
    });

    if ($operation === 'create') {
        $sku = 'RACE-'.Str::random(10);
        $this->postJson('/api/products', ['name' => 'Race', 'sku' => $sku, 'category_id' => $target->getKey()])
            ->assertUnprocessable();
        $this->assertDatabaseMissing('products', ['sku' => $sku]);
    } elseif ($operation === 'update') {
        $this->putJson("/api/products/{$id}", productTestUpdatePayload($target->getKey()))->assertUnprocessable();
        $this->assertDatabaseHas('products', ['id' => $id, 'category_id' => $source->getKey()]);
    } else {
        $this->patchJson("/api/products/{$id}/reactivate")->assertConflict();
        $this->assertDatabaseHas('products', ['id' => $id, 'is_active' => 0]);
    }

    expect($archivedBetweenChecks)->toBeTrue()
        ->and($lockedTables)->toBe($operation === 'create' ? ['categories'] : ['products', 'categories']);
})->with(['create', 'update', 'reactivate']);

test('product price get applies role and customer currency visibility', function (string $role) {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    DB::table('currencies')->insertOrIgnore([
        'currency_code' => 'EUR',
        'currency_name' => 'Euro',
    ]);
    DB::table('product_prices')->insert([
        ['product_id' => $id, 'currency_code' => 'MYR', 'selling_price' => '100.00', 'cost_price' => '60.00', 'price_version' => 3],
        ['product_id' => $id, 'currency_code' => 'SGD', 'selling_price' => '80.00', 'cost_price' => '45.00', 'price_version' => 4],
        ['product_id' => $id, 'currency_code' => 'USD', 'selling_price' => '25.50', 'cost_price' => '15.25', 'price_version' => 2],
        ['product_id' => $id, 'currency_code' => 'EUR', 'selling_price' => '23.00', 'cost_price' => '11.00', 'price_version' => 1],
    ]);

    $user = createProductTestUser($role, $role === 'Customer' ? 'MY' : null);
    $response = $this->actingAs($user, 'web')
        ->getJson("/api/products/{$id}/prices")
        ->assertOk();
    $data = $response->json('data');

    if ($role === 'Customer') {
        expect($data)->toBe([
            [
                'currency_code' => 'MYR',
                'selling_price' => '100.00',
                'price_version' => 3,
            ],
        ]);
    } else {
        expect(array_column($data, 'currency_code'))->toBe(['MYR', 'SGD', 'USD']);
        foreach ($data as $record) {
            if (in_array($role, ['Admin', 'Manager'], true)) {
                expect(array_keys($record))->toBe(['currency_code', 'selling_price', 'price_version', 'cost_price']);
            } else {
                expect(array_keys($record))->toBe(['currency_code', 'selling_price', 'price_version']);
            }
        }
    }

    $product = collect($this->getJson('/api/products')->assertOk()->json('data'))
        ->firstWhere('id', (string) $id);
    if ($role === 'Customer') {
        expect($product['selling_price']['currency_code'])->toBe('MYR');
    } else {
        $visibleCurrencies = array_column($product['selling_prices'], 'currency_code');
        sort($visibleCurrencies);
        expect($visibleCurrencies)->toBe(['MYR', 'SGD', 'USD']);
    }
})->with(['Admin', 'Manager', 'Staff', 'Viewer', 'Customer']);

test('visitor price get returns no price data and customer null country gets an empty collection', function () {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    DB::table('product_prices')->insert([
        'product_id' => $id,
        'currency_code' => 'MYR',
        'selling_price' => '100.00',
        'cost_price' => '60.00',
        'price_version' => 1,
    ]);

    $this->getJson("/api/products/{$id}/prices")
        ->assertOk()
        ->assertExactJson(['data' => []]);

    $customer = createProductTestUser('Customer', null);
    $this->actingAs($customer, 'web')
        ->getJson("/api/products/{$id}/prices")
        ->assertOk()
        ->assertExactJson(['data' => []]);
});

test('product price get rejects malformed and nonexistent product ids', function (?string $id) {
    $value = $id === null ? '999999999' : $id;
    $this->getJson("/api/products/{$value}/prices")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');
})->with([null, '1abc', '1e0', '1.0', '-1']);

test('admin and manager can create and replace product prices', function (string $role) {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    $this->actingAs(createProductTestUser($role), 'web');

    $this->putJson("/api/products/{$id}/prices/MYR", [
        'selling_price' => '100.00',
        'cost_price' => '60.00',
    ])->assertCreated()
        ->assertJsonPath('data.currency_code', 'MYR')
        ->assertJsonPath('data.selling_price', '100.00')
        ->assertJsonPath('data.cost_price', '60.00')
        ->assertJsonPath('data.price_version', 1);

    $this->putJson("/api/products/{$id}/prices/MYR", [
        'selling_price' => '100.00',
        'cost_price' => '65.50',
    ])->assertOk()
        ->assertJsonPath('data.cost_price', '65.50')
        ->assertJsonPath('data.price_version', 1);

    expect(DB::table('product_prices')
        ->where('product_id', $id)
        ->where('currency_code', 'MYR')
        ->count())->toBe(1);
})->with(['Admin', 'Manager']);

test('the database rejects a duplicate product and currency price record', function () {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    $price = [
        'product_id' => $id,
        'currency_code' => 'MYR',
        'selling_price' => '10.00',
        'cost_price' => '5.00',
        'price_version' => 1,
    ];
    DB::table('product_prices')->insert($price);

    try {
        DB::table('product_prices')->insert($price);
        $this->fail('The Product/Currency unique constraint accepted a duplicate.');
    } catch (QueryException $exception) {
        expect((int) ($exception->errorInfo[1] ?? 0))->toBe(1062);
    }

    expect(DB::table('product_prices')->where('product_id', $id)->where('currency_code', 'MYR')->count())
        ->toBe(1);
    $this->assertDatabaseHas('product_prices', $price);
});

test('product price put role authorization is enforced', function (?string $role) {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    if ($role !== null) {
        $this->actingAs(createProductTestUser($role), 'web');
    }

    $status = $role === null ? 401 : 403;
    $this->putJson("/api/products/{$id}/prices/MYR", [
        'selling_price' => '100.00',
        'cost_price' => '60.00',
    ])->assertStatus($status);

    $this->assertDatabaseMissing('product_prices', [
        'product_id' => $id,
        'currency_code' => 'MYR',
    ]);
})->with([null, 'Staff', 'Viewer', 'Customer']);

test('product price put validates currencies and decimal payloads', function (string $currency, array $payload) {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    $this->actingAs(createProductTestUser('Admin'), 'web');

    $this->putJson("/api/products/{$id}/prices/{$currency}", $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    $this->assertDatabaseMissing('product_prices', ['product_id' => $id]);
})->with([
    'lowercase currency' => ['myr', ['selling_price' => '100.00', 'cost_price' => '60.00']],
    'mixed case currency' => ['Myr', ['selling_price' => '100.00', 'cost_price' => '60.00']],
    'unsupported currency' => ['EUR', ['selling_price' => '100.00', 'cost_price' => '60.00']],
    'missing selling price' => ['MYR', ['cost_price' => '60.00']],
    'missing cost price' => ['MYR', ['selling_price' => '100.00']],
    'negative selling price' => ['MYR', ['selling_price' => '-1.00', 'cost_price' => '60.00']],
    'negative cost price' => ['MYR', ['selling_price' => '100.00', 'cost_price' => '-1.00']],
    'more than two decimal places' => ['MYR', ['selling_price' => '100.000', 'cost_price' => '60.00']],
    'decimal capacity exceeded' => ['MYR', ['selling_price' => '10000000000.00', 'cost_price' => '60.00']],
    'numeric value instead of decimal string' => ['MYR', ['selling_price' => 100.00, 'cost_price' => '60.00']],
    'unknown field' => ['MYR', ['selling_price' => '100.00', 'cost_price' => '60.00', 'price_version' => 9]],
]);

test('product price put accepts zero and normalizes decimal strings', function () {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    $this->actingAs(createProductTestUser('Admin'), 'web');

    $this->putJson("/api/products/{$id}/prices/SGD", [
        'selling_price' => '0',
        'cost_price' => '001.5',
    ])->assertCreated()
        ->assertJsonPath('data.selling_price', '0.00')
        ->assertJsonPath('data.cost_price', '1.50');

    $this->putJson("/api/products/{$id}/prices/USD", [
        'selling_price' => '9999999999.99',
        'cost_price' => '9999999999.99',
    ])->assertCreated()
        ->assertJsonPath('data.selling_price', '9999999999.99')
        ->assertJsonPath('data.cost_price', '9999999999.99');
});

test('invalid product price updates leave the existing record unchanged', function (array $payload) {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    $this->actingAs(createProductTestUser('Admin'), 'web');

    $this->putJson("/api/products/{$id}/prices/MYR", [
        'selling_price' => '100.00',
        'cost_price' => '60.00',
    ])->assertCreated();

    $this->putJson("/api/products/{$id}/prices/MYR", $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    $this->assertDatabaseHas('product_prices', [
        'product_id' => $id,
        'currency_code' => 'MYR',
        'selling_price' => '100.00',
        'cost_price' => '60.00',
        'price_version' => 1,
    ]);
})->with([
    'empty selling price' => [['selling_price' => '', 'cost_price' => '55.00']],
    'null selling price' => [['selling_price' => null, 'cost_price' => '55.00']],
    'empty cost price' => [['selling_price' => '90.00', 'cost_price' => '']],
    'null cost price' => [['selling_price' => '90.00', 'cost_price' => null]],
    'invalid numeric string' => [['selling_price' => '12x', 'cost_price' => '55.00']],
    'exponent string' => [['selling_price' => '1e2', 'cost_price' => '55.00']],
    'more than two decimals' => [['selling_price' => '90.001', 'cost_price' => '55.00']],
    'negative value' => [['selling_price' => '-90.00', 'cost_price' => '55.00']],
    'above decimal maximum' => [['selling_price' => '10000000000.00', 'cost_price' => '55.00']],
    'JSON number' => [['selling_price' => 90.00, 'cost_price' => '55.00']],
    'unknown field' => [[
        'selling_price' => '90.00',
        'cost_price' => '55.00',
        'unexpected' => 'value',
    ]],
]);

test('failed product price update rolls back selling price cost price and version together', function () {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    $this->actingAs(createProductTestUser('Admin'), 'web');
    $this->putJson("/api/products/{$id}/prices/MYR", [
        'selling_price' => '100.00',
        'cost_price' => '60.00',
    ])->assertCreated();

    $updateExecuted = false;
    DB::listen(function (QueryExecuted $query) use (&$updateExecuted): void {
        if (! $updateExecuted && str_contains(strtolower($query->sql), 'update `product_prices`')) {
            $updateExecuted = true;
            throw new RuntimeException('Controlled failure after the Price update query.');
        }
    });

    $this->putJson("/api/products/{$id}/prices/MYR", [
        'selling_price' => '90.00',
        'cost_price' => '50.00',
    ])->assertInternalServerError();

    expect($updateExecuted)->toBeTrue();
    $this->assertDatabaseHas('product_prices', [
        'product_id' => $id,
        'currency_code' => 'MYR',
        'selling_price' => '100.00',
        'cost_price' => '60.00',
        'price_version' => 1,
    ]);
});

test('product price put returns 404 for missing product and malformed id', function (?string $id) {
    $this->actingAs(createProductTestUser('Admin'), 'web');
    $value = $id === null ? '999999999' : $id;
    $this->putJson("/api/products/{$value}/prices/MYR", [
        'selling_price' => '100.00',
        'cost_price' => '60.00',
    ])->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');
})->with([null, '1abc', '1e0', '1.0', '-1']);

test('product price version follows actual selling price changes independently per currency', function () {
    $category = createProductTestCategory();
    $id = createProductTestProduct($category);
    $this->actingAs(createProductTestUser('Admin'), 'web');

    $this->putJson("/api/products/{$id}/prices/MYR", [
        'selling_price' => '100.00',
        'cost_price' => '60.00',
    ])->assertCreated()->assertJsonPath('data.price_version', 1);

    $this->putJson("/api/products/{$id}/prices/MYR", [
        'selling_price' => '100',
        'cost_price' => '55.00',
    ])->assertOk()->assertJsonPath('data.price_version', 1);

    $this->putJson("/api/products/{$id}/prices/MYR", [
        'selling_price' => '100.00',
        'cost_price' => '55.00',
    ])->assertOk()->assertJsonPath('data.price_version', 1);

    $this->putJson("/api/products/{$id}/prices/MYR", [
        'selling_price' => '90.00',
        'cost_price' => '55.00',
    ])->assertOk()->assertJsonPath('data.price_version', 2);

    $this->putJson("/api/products/{$id}/prices/MYR", [
        'selling_price' => '100.00',
        'cost_price' => '55.00',
    ])->assertOk()->assertJsonPath('data.price_version', 3);

    $this->putJson("/api/products/{$id}/prices/USD", [
        'selling_price' => '30.00',
        'cost_price' => '20.00',
    ])->assertCreated()->assertJsonPath('data.price_version', 1);

    $this->assertDatabaseHas('product_prices', [
        'product_id' => $id,
        'currency_code' => 'MYR',
        'selling_price' => '100.00',
        'cost_price' => '55.00',
        'price_version' => 3,
    ]);
    $this->assertDatabaseHas('product_prices', [
        'product_id' => $id,
        'currency_code' => 'USD',
        'price_version' => 1,
    ]);
});

test('product list does not execute per-item role queries for authenticated users and still reflects live role changes', function () {
    $category = createProductTestCategory(true);
    for ($i = 0; $i < 10; $i++) {
        $productId = createProductTestProduct($category, true);
        DB::table('product_prices')->insert([
            'product_id' => $productId,
            'currency_code' => 'MYR',
            'selling_price' => '20.00',
            'cost_price' => '10.00',
            'price_version' => 1,
        ]);
    }
    $actor = createProductTestUser('Admin', 'MY');

    $roleQueries = 0;
    $tracking = true;
    DB::listen(function (QueryExecuted $query) use (&$roleQueries, &$tracking): void {
        if ($tracking && str_contains(strtolower($query->sql), '`user_role`')) {
            $roleQueries++;
        }
    });

    $firstResponse = $this->actingAs($actor, 'web')
        ->getJson('/api/products?per_page=10')
        ->assertOk()
        ->json('data');
    $tracking = false;

    expect($firstResponse)->toHaveCount(10)
        ->and($roleQueries)->toBeLessThanOrEqual(3)
        ->and($firstResponse[0])->toHaveKey('sku')
        ->and($firstResponse[0]['selling_prices'][0])->toHaveKey('cost_price');

    // Demote to Customer in DB and confirm next request immediately omits SKU and cost_price
    $customerRoleId = Role::query()->where('role_name', 'Customer')->value('id');
    $actor->roles()->sync([$customerRoleId]);

    $secondResponse = $this->actingAs($actor, 'web')
        ->getJson('/api/products?per_page=10')
        ->assertOk()
        ->json('data');

    expect($secondResponse)->toHaveCount(10)
        ->and($secondResponse[0])->not->toHaveKey('sku')
        ->and($secondResponse[0])->not->toHaveKey('selling_prices')
        ->and($secondResponse[0])->toHaveKey('availability_status');
});

test('product and price mutations ignore query string parameters and require body fields', function () {
    $admin = createProductTestUser('Admin');
    $category = createProductTestCategory(true);
    $productId = createProductTestProduct($category, true);

    $this->actingAs($admin, 'web')
        ->postJson("/api/products?name=QueryName&sku=QRY-SKU-1&category_id={$category->getKey()}", [])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['errors' => ['name', 'sku', 'category_id']]]);

    $this->actingAs($admin, 'web')
        ->putJson("/api/products/{$productId}?name=QueryUpdated&category_id={$category->getKey()}&description=abc&image_reference=a.png", [])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['errors' => ['name', 'category_id', 'description', 'image_reference']]]);

    $this->actingAs($admin, 'web')
        ->putJson("/api/products/{$productId}/prices/MYR?selling_price=50.00&cost_price=20.00", [])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['errors' => ['selling_price', 'cost_price']]]);

    $this->actingAs($admin, 'web')
        ->putJson("/api/products/{$productId}/prices/MYR?selling_price=999.00", [
            'selling_price' => '45.00',
            'cost_price' => '22.00',
        ])
        ->assertCreated()
        ->assertJsonPath('data.selling_price', '45.00')
        ->assertJsonPath('data.cost_price', '22.00');
});
