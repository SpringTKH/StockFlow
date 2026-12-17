<?php

use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    DB::beginTransaction();
});

afterEach(function () {
    DB::rollBack();
});

function createInventoryTransactionModelTestUser(): User
{
    $user = new User;
    $user->name = 'Inventory Tx Model User';
    $user->email = 'inventory-tx-model-'.Str::uuid().'@example.test';
    $user->password = 'inventory-tx-model-password';
    $user->save();

    return $user;
}

function createInventoryTransactionModelTestInventory(int $currentStock = 20): Inventory
{
    $category = new Category;
    $category->name = 'Inventory Tx Model Category '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->name = 'Inventory Tx Model Product';
    $product->sku = 'INV-TX-'.Str::upper(Str::random(8));
    $product->category_id = $category->getKey();
    $product->is_active = true;
    $product->save();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = $currentStock;
    $inventory->save();

    return $inventory;
}

function createInventoryTransactionRecord(
    Inventory $inventory,
    ?User $user = null,
    string $transactionType = 'Stock In',
    string $direction = 'IN',
    int $quantity = 5,
    ?CarbonInterface $createdAt = null,
): InventoryTransaction {
    $transaction = new InventoryTransaction;
    $transaction->inventory_id = $inventory->getKey();
    $transaction->user_id = $user?->getKey();
    $transaction->reference_number = 'INV-20261208-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT);
    $transaction->transaction_type = $transactionType;
    $transaction->movement_direction = $direction;
    $transaction->quantity = $quantity;
    $transaction->reason = 'Model relationship test';

    if ($createdAt !== null) {
        $transaction->created_at = Carbon::instance($createdAt);
    }

    $transaction->save();

    return $transaction;
}

test('inventory transaction model maps to inventory_transactions table with created_at only and mass-assignment protection', function () {
    $model = new InventoryTransaction;

    expect($model->getTable())->toBe('inventory_transactions')
        ->and($model->getKeyName())->toBe('id')
        ->and($model->usesTimestamps())->toBeTrue()
        ->and($model->getCreatedAtColumn())->toBe('created_at')
        ->and($model->getUpdatedAtColumn())->toBeNull()
        ->and($model->getDateFormat())->toBe('Y-m-d H:i:s.u')
        ->and($model->getFillable())->toBe([])
        ->and($model->getGuarded())->toBe(['*']);
});

test('inventory transaction persists created_at with microsecond precision without updated_at and casts quantity as integer', function () {
    $inventory = createInventoryTransactionModelTestInventory();
    $user = createInventoryTransactionModelTestUser();
    $explicitCreatedAt = CarbonImmutable::parse('2026-12-08 04:15:30.123456', 'UTC');

    $autoTimestampTx = createInventoryTransactionRecord($inventory, $user, quantity: 7);
    $explicitTimestampTx = createInventoryTransactionRecord(
        $inventory,
        $user,
        transactionType: 'Stock Out',
        direction: 'OUT',
        quantity: 3,
        createdAt: $explicitCreatedAt,
    );

    $reloadedAuto = InventoryTransaction::query()->findOrFail($autoTimestampTx->getKey());
    $reloadedExplicit = InventoryTransaction::query()->findOrFail($explicitTimestampTx->getKey());

    expect($reloadedAuto->created_at)->toBeInstanceOf(CarbonInterface::class)
        ->and($reloadedAuto->quantity)->toBe(7)
        ->and($reloadedAuto->quantity)->toBeInt()
        ->and($reloadedExplicit->created_at)->toBeInstanceOf(CarbonInterface::class)
        ->and($reloadedExplicit->created_at->format('Y-m-d H:i:s.u'))->toBe('2026-12-08 04:15:30.123456')
        ->and($reloadedExplicit->quantity)->toBe(3);

    $this->assertDatabaseHas('inventory_transactions', [
        'id' => $explicitTimestampTx->getKey(),
        'inventory_id' => $inventory->getKey(),
        'user_id' => $user->getKey(),
        'transaction_type' => 'Stock Out',
        'movement_direction' => 'OUT',
        'quantity' => 3,
        'created_at' => '2026-12-08 04:15:30.123456',
    ]);
});

test('inventory has many inventory transactions and each transaction belongs to its inventory', function () {
    $inventory = createInventoryTransactionModelTestInventory();
    $otherInventory = createInventoryTransactionModelTestInventory();
    $user = createInventoryTransactionModelTestUser();

    $firstTx = createInventoryTransactionRecord($inventory, $user, quantity: 10);
    $secondTx = createInventoryTransactionRecord($inventory, $user, transactionType: 'Stock Adjustment', direction: 'OUT', quantity: 2);
    createInventoryTransactionRecord($otherInventory, $user, quantity: 4);

    expect($inventory->transactions())->toBeInstanceOf(HasMany::class)
        ->and($firstTx->inventory())->toBeInstanceOf(BelongsTo::class);

    $loadedInventory = Inventory::query()->with('transactions')->findOrFail($inventory->getKey());
    expect($loadedInventory->relationLoaded('transactions'))->toBeTrue()
        ->and($loadedInventory->transactions)->toHaveCount(2)
        ->and($loadedInventory->transactions->pluck('id')->sort()->values()->all())
        ->toBe([$firstTx->getKey(), $secondTx->getKey()]);

    $loadedTx = InventoryTransaction::query()->with('inventory')->findOrFail($firstTx->getKey());
    expect($loadedTx->relationLoaded('inventory'))->toBeTrue()
        ->and($loadedTx->inventory)->toBeInstanceOf(Inventory::class)
        ->and($loadedTx->inventory->getKey())->toBe($inventory->getKey())
        ->and($loadedTx->inventory->current_stock)->toBe(20);
});

test('user has many inventory transactions and transaction user relationship supports nullable user_id', function () {
    $inventory = createInventoryTransactionModelTestInventory();
    $user = createInventoryTransactionModelTestUser();
    $otherUser = createInventoryTransactionModelTestUser();

    $firstUserTx = createInventoryTransactionRecord($inventory, $user, quantity: 6);
    $secondUserTx = createInventoryTransactionRecord($inventory, $user, transactionType: 'Stock Out', direction: 'OUT', quantity: 1);
    createInventoryTransactionRecord($inventory, $otherUser, quantity: 3);
    $systemTx = createInventoryTransactionRecord($inventory, null, transactionType: 'Sales Deduction', direction: 'OUT', quantity: 2);

    expect($user->inventoryTransactions())->toBeInstanceOf(HasMany::class)
        ->and($firstUserTx->user())->toBeInstanceOf(BelongsTo::class);

    $loadedUser = User::query()->with('inventoryTransactions')->findOrFail($user->getKey());
    expect($loadedUser->relationLoaded('inventoryTransactions'))->toBeTrue()
        ->and($loadedUser->inventoryTransactions)->toHaveCount(2)
        ->and($loadedUser->inventoryTransactions->pluck('id')->sort()->values()->all())
        ->toBe([$firstUserTx->getKey(), $secondUserTx->getKey()]);

    $loadedUserTx = InventoryTransaction::query()->with('user')->findOrFail($firstUserTx->getKey());
    expect($loadedUserTx->relationLoaded('user'))->toBeTrue()
        ->and($loadedUserTx->user)->toBeInstanceOf(User::class)
        ->and($loadedUserTx->user->getKey())->toBe($user->getKey());

    $loadedSystemTx = InventoryTransaction::query()->with('user')->findOrFail($systemTx->getKey());
    expect($loadedSystemTx->user_id)->toBeNull()
        ->and($loadedSystemTx->user)->toBeNull();
});

test('inventory transaction preserves unsigned BIGINT identifiers without unsafe integer casts', function () {
    $model = new InventoryTransaction;
    $casts = $model->getCasts();

    foreach ([
        'inventory_id',
        'user_id',
        'order_id',
        'reversal_of_transaction_id',
        'restores_transaction_id',
    ] as $foreignKey) {
        expect($casts)->not->toHaveKey($foreignKey);
    }

    $model->setRawAttributes([
        'id' => '18446744073709551615',
        'inventory_id' => '9007199254740993',
        'user_id' => '9007199254740995',
        'order_id' => '9007199254740997',
        'reversal_of_transaction_id' => '9007199254740999',
        'restores_transaction_id' => null,
        'quantity' => '15',
        'created_at' => '2026-12-08 04:20:00.654321',
    ], true);

    expect((string) $model->getRawOriginal('id'))->toBe('18446744073709551615')
        ->and($model->inventory_id)->toBe('9007199254740993')
        ->and($model->user_id)->toBe('9007199254740995')
        ->and($model->order_id)->toBe('9007199254740997')
        ->and($model->reversal_of_transaction_id)->toBe('9007199254740999')
        ->and($model->quantity)->toBe(15)
        ->and($model->quantity)->toBeInt();
});
