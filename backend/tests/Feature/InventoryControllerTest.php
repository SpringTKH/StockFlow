<?php

use App\Http\Controllers\InventoryController;
use App\Http\Resources\InventoryResource;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    DB::beginTransaction();
});

afterEach(function () {
    DB::rollBack();
});

function createInventoryControllerTestCategory(bool $isActive = true): Category
{
    $category = new Category;
    $category->name = 'Inventory Ctrl Category '.Str::uuid();
    $category->is_active = $isActive;
    $category->save();

    return $category;
}

function createInventoryControllerTestProduct(Category $category, bool $isActive = true): Product
{
    $product = new Product;
    $product->name = 'Inventory Ctrl Product '.Str::random(6);
    $product->sku = 'INV-CTRL-'.Str::upper(Str::random(8));
    $product->category_id = $category->getKey();
    $product->is_active = $isActive;
    $product->save();

    return $product;
}

function createInventoryControllerTestRecord(Product $product, int $currentStock): Inventory
{
    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = $currentStock;
    $inventory->save();

    return $inventory;
}

test('inventory resource returns exact agreed fields and preserves large unsigned BIGINT IDs as decimal strings', function () {
    $product = new Product;
    $product->setRawAttributes([
        'id' => '9007199254740995',
        'name' => 'Large ID Product',
        'sku' => 'LARGE-ID-001',
        'is_active' => 0,
    ], true);

    $inventory = new Inventory;
    $inventory->setRawAttributes([
        'id' => '9007199254740993',
        'product_id' => '9007199254740995',
        'current_stock' => 42,
    ], true);
    $inventory->setRelation('product', $product);

    $response = (new InventoryResource($inventory))->response();
    $payload = $response->getData(true);

    expect($payload)->toHaveKey('data')
        ->and(array_keys($payload['data']))->toBe([
            'id',
            'product_id',
            'product',
            'current_stock',
        ])
        ->and(array_keys($payload['data']['product']))->toBe([
            'id',
            'name',
            'sku',
            'is_active',
        ])
        ->and($payload['data']['id'])->toBe('9007199254740993')
        ->and($payload['data']['product_id'])->toBe('9007199254740995')
        ->and($payload['data']['product'])->toBe([
            'id' => '9007199254740995',
            'name' => 'Large ID Product',
            'sku' => 'LARGE-ID-001',
            'is_active' => false,
        ])
        ->and($payload['data']['current_stock'])->toBe(42)
        ->and($payload['data']['current_stock'])->toBeInt()
        ->and($response->getContent())->toContain('"id":"9007199254740993"')
        ->and($response->getContent())->toContain('"product_id":"9007199254740995"');
});

test('inventory controller index lists existing inventories only, includes archived products, orders by product_id ascending, and avoids N+1 queries', function () {
    $activeCategory = createInventoryControllerTestCategory(true);
    $archivedCategory = createInventoryControllerTestCategory(false);

    $productWithoutInventory = createInventoryControllerTestProduct($activeCategory, true);
    $activeProduct = createInventoryControllerTestProduct($activeCategory, true);
    $archivedProduct = createInventoryControllerTestProduct($archivedCategory, false);

    // Insert in reverse product_id order to verify ordering by product_id ascending.
    $archivedInventory = createInventoryControllerTestRecord($archivedProduct, 0);
    $activeInventory = createInventoryControllerTestRecord($activeProduct, 15);

    $selectQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$selectQueries): void {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $selectQueries[] = $query->sql;
        }
    });

    $controller = new InventoryController;
    $response = $controller->index(Request::create('/api/inventory', 'GET', ['per_page' => 100]));
    $payload = $response->getData(true);

    expect($response->getStatusCode())->toBe(200)
        ->and($payload)->toHaveKeys(['data', 'meta'])
        ->and($payload['meta']['current_page'])->toBe(1)
        ->and($payload['meta']['per_page'])->toBe(100)
        ->and(count($selectQueries))->toBeLessThanOrEqual(3);

    $itemsByProductId = collect($payload['data'])->keyBy('product_id');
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
            'current_stock' => 15,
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

    $productIds = array_column($payload['data'], 'product_id');
    $activePosition = array_search((string) $activeProduct->getKey(), $productIds, true);
    $archivedPosition = array_search((string) $archivedProduct->getKey(), $productIds, true);
    expect($activePosition)->toBeLessThan($archivedPosition);
});

test('inventory controller index supports default and custom pagination and rejects invalid or unknown query parameters', function () {
    $category = createInventoryControllerTestCategory(true);

    for ($i = 0; $i < 22; $i++) {
        $product = createInventoryControllerTestProduct($category, true);
        createInventoryControllerTestRecord($product, $i);
    }

    $controller = new InventoryController;

    $defaultPage = $controller->index(Request::create('/api/inventory', 'GET'))->getData(true);
    expect($defaultPage['meta']['current_page'])->toBe(1)
        ->and($defaultPage['meta']['per_page'])->toBe(20)
        ->and(count($defaultPage['data']))->toBe(20)
        ->and($defaultPage['meta']['total'])->toBeGreaterThanOrEqual(22)
        ->and($defaultPage['meta']['last_page'])->toBeGreaterThanOrEqual(2);

    $secondPage = $controller->index(Request::create('/api/inventory', 'GET', ['page' => 2, 'per_page' => 5]))->getData(true);
    expect($secondPage['meta']['current_page'])->toBe(2)
        ->and($secondPage['meta']['per_page'])->toBe(5)
        ->and(count($secondPage['data']))->toBe(5);

    foreach ([
        ['search' => 'widget'],
        ['is_active' => '1'],
        ['per_page' => 0],
        ['per_page' => 101],
        ['page' => 0],
        ['page' => 'abc'],
    ] as $invalidQuery) {
        expect(fn () => $controller->index(Request::create('/api/inventory', 'GET', $invalidQuery)))
            ->toThrow(ValidationException::class);
    }
});

test('inventory controller show returns active and archived product inventory using loaded relations', function () {
    $archivedCategory = createInventoryControllerTestCategory(false);
    $archivedProduct = createInventoryControllerTestProduct($archivedCategory, false);
    $inventory = createInventoryControllerTestRecord($archivedProduct, 8);

    $selectQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$selectQueries): void {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $selectQueries[] = $query->sql;
        }
    });

    $controller = new InventoryController;
    $response = $controller->show(
        Request::create("/api/inventory/{$archivedProduct->getKey()}", 'GET'),
        (string) $archivedProduct->getKey(),
    );

    expect($response->getStatusCode())->toBe(200)
        ->and(count($selectQueries))->toBe(2)
        ->and($response->getData(true))->toBe([
            'data' => [
                'id' => (string) $inventory->getKey(),
                'product_id' => (string) $archivedProduct->getKey(),
                'product' => [
                    'id' => (string) $archivedProduct->getKey(),
                    'name' => $archivedProduct->name,
                    'sku' => $archivedProduct->sku,
                    'is_active' => false,
                ],
                'current_stock' => 8,
            ],
        ]);
});

test('inventory controller show returns 404 NOT_FOUND for missing inventory, nonexistent product, or invalid strict BIGINT ID without creating rows', function () {
    $category = createInventoryControllerTestCategory(true);
    $productWithoutInventory = createInventoryControllerTestProduct($category, true);
    $inventoryCountBefore = DB::table('inventories')->count();

    $controller = new InventoryController;

    foreach ([
        (string) $productWithoutInventory->getKey(),
        '999999999999999999',
        '18446744073709551616',
        'not-a-number',
        '-5',
        '12abc',
    ] as $productId) {
        $response = $controller->show(
            Request::create("/api/inventory/{$productId}", 'GET'),
            $productId,
        );

        expect($response->getStatusCode())->toBe(404)
            ->and($response->getData(true))->toBe([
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
