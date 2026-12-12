<?php

use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    DB::beginTransaction();
});

afterEach(function () {
    DB::rollBack();
});

function createInventoryModelTestProduct(): Product
{
    $category = new Category;
    $category->name = 'Inventory Model Category '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->name = 'Inventory Model Product';
    $product->sku = 'INV-MODEL-'.Str::upper(Str::random(8));
    $product->category_id = $category->getKey();
    $product->is_active = true;
    $product->save();

    return $product;
}

test('inventory model maps to inventories table without timestamps and casts current_stock as integer', function () {
    $product = createInventoryModelTestProduct();

    $inventory = new Inventory;
    expect($inventory->getTable())->toBe('inventories')
        ->and($inventory->getKeyName())->toBe('id')
        ->and($inventory->usesTimestamps())->toBeFalse();

    $inventory->product_id = $product->getKey();
    $inventory->current_stock = 12;
    $inventory->save();

    $reloaded = Inventory::query()->findOrFail($inventory->getKey());

    expect($reloaded->getKey())->toBe($inventory->getKey())
        ->and($reloaded->product_id)->toBe($product->getKey())
        ->and($reloaded->current_stock)->toBe(12)
        ->and($reloaded->current_stock)->toBeInt();

    $this->assertDatabaseHas('inventories', [
        'id' => $inventory->getKey(),
        'product_id' => $product->getKey(),
        'current_stock' => 12,
    ]);
});

test('inventory uses database default stock of zero when current_stock is omitted', function () {
    $product = createInventoryModelTestProduct();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->save();

    $reloaded = $inventory->fresh();

    expect($reloaded)->not->toBeNull()
        ->and($reloaded->current_stock)->toBe(0)
        ->and($reloaded->current_stock)->toBeInt();
});

test('product has no inventory record by default and reading the relation does not create one', function () {
    $product = createInventoryModelTestProduct();

    expect($product->inventory())->toBeInstanceOf(HasOne::class)
        ->and($product->inventory)->toBeNull();

    $this->assertDatabaseMissing('inventories', [
        'product_id' => $product->getKey(),
    ]);
});

test('product and inventory relationships resolve in both directions including eager loading', function () {
    $product = createInventoryModelTestProduct();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = 25;
    $inventory->save();

    expect($product->inventory())->toBeInstanceOf(HasOne::class)
        ->and($inventory->product())->toBeInstanceOf(BelongsTo::class);

    $loadedProduct = Product::query()->with('inventory')->findOrFail($product->getKey());
    expect($loadedProduct->relationLoaded('inventory'))->toBeTrue()
        ->and($loadedProduct->inventory)->toBeInstanceOf(Inventory::class)
        ->and($loadedProduct->inventory->getKey())->toBe($inventory->getKey())
        ->and($loadedProduct->inventory->current_stock)->toBe(25);

    $loadedInventory = Inventory::query()->with('product')->findOrFail($inventory->getKey());
    expect($loadedInventory->relationLoaded('product'))->toBeTrue()
        ->and($loadedInventory->product)->toBeInstanceOf(Product::class)
        ->and($loadedInventory->product->getKey())->toBe($product->getKey())
        ->and($loadedInventory->product->sku)->toBe($product->sku);
});
