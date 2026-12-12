<?php

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\StockCapacityExceededException;
use App\Http\Resources\InventoryTransactionResource;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\User;
use App\Services\ManualReversalService;
use App\Services\StockAdjustmentService;
use App\Support\InventoryTransactionReferenceGenerator;
use App\Support\StockAdjustmentCalculator;
use App\Support\StockAdjustmentResult;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    DB::beginTransaction();
});

afterEach(function () {
    DB::rollBack();
});

function createStockAdjustmentServiceTestUser(): User
{
    $user = new User;
    $user->name = 'Stock Adj Service User';
    $user->email = 'stock-adj-svc-'.Str::uuid().'@example.test';
    $user->password = 'stock-adj-svc-password';
    $user->save();

    return $user;
}

function createStockAdjustmentServiceTestProduct(bool $isActive = true): Product
{
    $category = new Category;
    $category->name = 'Stock Adj Service Category '.Str::uuid();
    $category->is_active = $isActive;
    $category->save();

    $product = new Product;
    $product->name = 'Stock Adj Service Product';
    $product->sku = 'ADJ-SVC-'.Str::upper(Str::random(8));
    $product->category_id = $category->getKey();
    $product->is_active = $isActive;
    $product->save();

    return $product;
}

function createStockAdjustmentServiceTestInventory(Product $product, int $currentStock): Inventory
{
    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = $currentStock;
    $inventory->save();

    return $inventory;
}

test('positive and negative adjustments update existing inventory stock and persist matching inventory transactions with unique UTC references', function () {
    $actor = createStockAdjustmentServiceTestUser();
    $product = createStockAdjustmentServiceTestProduct();
    $inventory = createStockAdjustmentServiceTestInventory($product, 50);
    $service = app(StockAdjustmentService::class);
    $keyIn = 'adj-in-'.Str::uuid();
    $keyOut = 'adj-out-'.Str::uuid();

    $increase = $service->adjust($actor, (string) $product->getKey(), 15, '  Cycle count surplus  ', $keyIn);

    expect($increase)->toBeInstanceOf(StockAdjustmentResult::class)
        ->and($increase->replayed)->toBeFalse()
        ->and($increase->inventoryCreated)->toBeFalse()
        ->and($increase->inventory->getKey())->toBe($inventory->getKey())
        ->and($increase->inventory->current_stock)->toBe(65)
        ->and($increase->inventory->relationLoaded('product'))->toBeTrue()
        ->and($increase->calculation)->not->toBeNull()
        ->and($increase->calculation->movementDirection)->toBe('IN')
        ->and($increase->calculation->transactionQuantity)->toBe(15)
        ->and($increase->calculation->previousStock)->toBe(50)
        ->and($increase->calculation->resultingStock)->toBe(65)
        ->and($increase->transaction)->toBeInstanceOf(InventoryTransaction::class)
        ->and($increase->transaction->inventory_id)->toBe($inventory->getKey())
        ->and($increase->transaction->user_id)->toBe($actor->getKey())
        ->and($increase->transaction->transaction_type)->toBe('Stock Adjustment')
        ->and($increase->transaction->movement_direction)->toBe('IN')
        ->and($increase->transaction->quantity)->toBe(15)
        ->and($increase->transaction->reason)->toBe('Cycle count surplus')
        ->and($increase->transaction->idempotency_key)->toBe($keyIn)
        ->and($increase->transaction->created_at)->toBeInstanceOf(CarbonInterface::class)
        ->and($increase->transaction->reference_number)->toMatch('/\AINV-\d{8}-\d{6}\z/')
        ->and(substr($increase->transaction->reference_number, 4, 8))
        ->toBe($increase->transaction->created_at->copy()->utc()->format('Ymd'));

    $this->assertDatabaseHas('inventories', [
        'id' => $inventory->getKey(),
        'product_id' => $product->getKey(),
        'current_stock' => 65,
    ]);
    $this->assertDatabaseHas('inventory_transactions', [
        'id' => $increase->transaction->getKey(),
        'inventory_id' => $inventory->getKey(),
        'user_id' => $actor->getKey(),
        'reference_number' => $increase->transaction->reference_number,
        'transaction_type' => 'Stock Adjustment',
        'movement_direction' => 'IN',
        'quantity' => 15,
        'reason' => 'Cycle count surplus',
        'idempotency_key' => $keyIn,
    ]);

    $decrease = $service->adjust($actor, (string) $product->getKey(), -20, 'Damaged goods write-off', $keyOut);

    expect($decrease->replayed)->toBeFalse()
        ->and($decrease->inventoryCreated)->toBeFalse()
        ->and($decrease->inventory->current_stock)->toBe(45)
        ->and($decrease->transaction->transaction_type)->toBe('Stock Adjustment')
        ->and($decrease->transaction->movement_direction)->toBe('OUT')
        ->and($decrease->transaction->quantity)->toBe(20)
        ->and($decrease->transaction->reason)->toBe('Damaged goods write-off')
        ->and($decrease->transaction->idempotency_key)->toBe($keyOut)
        ->and($decrease->transaction->reference_number)->toMatch('/\AINV-\d{8}-\d{6}\z/')
        ->and($decrease->transaction->reference_number)->not->toBe($increase->transaction->reference_number);

    $this->assertDatabaseHas('inventories', [
        'id' => $inventory->getKey(),
        'current_stock' => 45,
    ]);
    $this->assertDatabaseHas('inventory_transactions', [
        'id' => $decrease->transaction->getKey(),
        'inventory_id' => $inventory->getKey(),
        'user_id' => $actor->getKey(),
        'movement_direction' => 'OUT',
        'quantity' => 20,
        'reason' => 'Damaged goods write-off',
        'idempotency_key' => $keyOut,
    ]);
});

test('exact depletion to zero is accepted on existing inventory including archived products', function () {
    $actor = createStockAdjustmentServiceTestUser();
    $product = createStockAdjustmentServiceTestProduct(isActive: false);
    $inventory = createStockAdjustmentServiceTestInventory($product, 30);
    $service = app(StockAdjustmentService::class);

    $result = $service->adjust($actor, (string) $product->getKey(), -30, 'Full write-off', 'adj-zero-'.Str::uuid());

    expect($result->inventoryCreated)->toBeFalse()
        ->and($result->inventory->current_stock)->toBe(0)
        ->and($result->transaction->movement_direction)->toBe('OUT')
        ->and($result->transaction->quantity)->toBe(30);

    $this->assertDatabaseHas('inventories', [
        'id' => $inventory->getKey(),
        'current_stock' => 0,
    ]);
});

test('insufficient stock and capacity overflow leave existing inventory and transactions unchanged', function () {
    $actor = createStockAdjustmentServiceTestUser();
    $product = createStockAdjustmentServiceTestProduct();
    $inventory = createStockAdjustmentServiceTestInventory($product, 50);
    $service = app(StockAdjustmentService::class);
    $insufficientKey = 'adj-insufficient-'.Str::uuid();

    expect(fn () => $service->adjust($actor, (string) $product->getKey(), -60, 'Over-deduction', $insufficientKey))
        ->toThrow(InsufficientStockException::class);

    $this->assertDatabaseHas('inventories', [
        'id' => $inventory->getKey(),
        'current_stock' => 50,
    ]);
    $this->assertDatabaseMissing('inventory_transactions', [
        'idempotency_key' => $insufficientKey,
    ]);

    $maxProduct = createStockAdjustmentServiceTestProduct();
    $maxInventory = createStockAdjustmentServiceTestInventory($maxProduct, StockAdjustmentCalculator::MAX_UNSIGNED_INT);
    $overflowKey = 'adj-overflow-'.Str::uuid();

    expect(fn () => $service->adjust($actor, (string) $maxProduct->getKey(), 1, 'Capacity overflow', $overflowKey))
        ->toThrow(StockCapacityExceededException::class, 'Stock adjustment would exceed maximum supported inventory capacity.');

    $this->assertDatabaseHas('inventories', [
        'id' => $maxInventory->getKey(),
        'current_stock' => StockAdjustmentCalculator::MAX_UNSIGNED_INT,
    ]);
    $this->assertDatabaseMissing('inventory_transactions', [
        'idempotency_key' => $overflowKey,
    ]);
});

test('positive adjustment against missing inventory creates inventory and transaction while negative adjustment rejects without creating either', function () {
    $actor = createStockAdjustmentServiceTestUser();
    $missingPositiveProduct = createStockAdjustmentServiceTestProduct();
    $missingNegativeProduct = createStockAdjustmentServiceTestProduct();
    $service = app(StockAdjustmentService::class);
    $negativeKey = 'adj-missing-neg-'.Str::uuid();
    $positiveKey = 'adj-missing-pos-'.Str::uuid();

    expect(fn () => $service->adjust($actor, (string) $missingNegativeProduct->getKey(), -5, 'Write-off without stock', $negativeKey))
        ->toThrow(InsufficientStockException::class);

    $this->assertDatabaseMissing('inventories', [
        'product_id' => $missingNegativeProduct->getKey(),
    ]);
    $this->assertDatabaseMissing('inventory_transactions', [
        'idempotency_key' => $negativeKey,
    ]);

    $created = $service->adjust($actor, (string) $missingPositiveProduct->getKey(), 18, 'First stock adjustment', $positiveKey);

    expect($created->inventoryCreated)->toBeTrue()
        ->and($created->replayed)->toBeFalse()
        ->and($created->inventory->product_id)->toBe($missingPositiveProduct->getKey())
        ->and($created->inventory->current_stock)->toBe(18)
        ->and($created->transaction->inventory_id)->toBe($created->inventory->getKey())
        ->and($created->transaction->movement_direction)->toBe('IN')
        ->and($created->transaction->quantity)->toBe(18)
        ->and($created->transaction->idempotency_key)->toBe($positiveKey);

    $this->assertDatabaseHas('inventories', [
        'id' => $created->inventory->getKey(),
        'product_id' => $missingPositiveProduct->getKey(),
        'current_stock' => 18,
    ]);
    $this->assertDatabaseHas('inventory_transactions', [
        'id' => $created->transaction->getKey(),
        'inventory_id' => $created->inventory->getKey(),
        'idempotency_key' => $positiveKey,
    ]);
});

test('nonexistent product throws ModelNotFoundException and non-canonical product ID throws InvalidArgumentException without mutating tables', function () {
    $actor = createStockAdjustmentServiceTestUser();
    $inventoryCountBefore = DB::table('inventories')->count();
    $txCountBefore = DB::table('inventory_transactions')->count();
    $service = app(StockAdjustmentService::class);

    expect(fn () => $service->adjust($actor, '999999999999999999', 5, 'Missing product', 'adj-404-'.Str::uuid()))
        ->toThrow(ModelNotFoundException::class);

    expect(fn () => $service->adjust($actor, '042', 5, 'Leading zero ID', 'adj-422-'.Str::uuid()))
        ->toThrow(InvalidArgumentException::class);

    expect(DB::table('inventories')->count())->toBe($inventoryCountBefore)
        ->and(DB::table('inventory_transactions')->count())->toBe($txCountBefore);
});

test('stock adjustment locks product and inventory rows with FOR UPDATE before writing stock and transaction', function () {
    $actor = createStockAdjustmentServiceTestUser();
    $product = createStockAdjustmentServiceTestProduct();
    createStockAdjustmentServiceTestInventory($product, 25);
    $sqlLog = [];

    DB::listen(function (QueryExecuted $query) use (&$sqlLog): void {
        $sqlLog[] = strtolower($query->sql);
    });

    app(StockAdjustmentService::class)->adjust(
        $actor,
        (string) $product->getKey(),
        5,
        'Lock verification',
        'adj-lock-'.Str::uuid(),
    );

    $productLockIndex = null;
    $inventoryLockIndex = null;
    $inventoryUpdateIndex = null;
    $txInsertIndex = null;

    foreach ($sqlLog as $index => $sql) {
        if ($productLockIndex === null && str_contains($sql, 'from `products`') && str_contains($sql, 'for update')) {
            $productLockIndex = $index;
        }
        if ($inventoryLockIndex === null && str_contains($sql, 'from `inventories`') && str_contains($sql, 'for update')) {
            $inventoryLockIndex = $index;
        }
        if ($inventoryUpdateIndex === null && str_starts_with(ltrim($sql), 'update `inventories`')) {
            $inventoryUpdateIndex = $index;
        }
        if ($txInsertIndex === null && str_starts_with(ltrim($sql), 'insert into `inventory_transactions`')) {
            $txInsertIndex = $index;
        }
    }

    expect($productLockIndex)->not->toBeNull()
        ->and($inventoryLockIndex)->not->toBeNull()
        ->and($inventoryUpdateIndex)->not->toBeNull()
        ->and($txInsertIndex)->not->toBeNull()
        ->and($productLockIndex)->toBeLessThan($inventoryLockIndex)
        ->and($inventoryLockIndex)->toBeLessThan($inventoryUpdateIndex)
        ->and($inventoryUpdateIndex)->toBeLessThan($txInsertIndex);
});

test('reference number unique collision retries safely and preserves stock update and single transaction', function () {
    $actor = createStockAdjustmentServiceTestUser();
    $product = createStockAdjustmentServiceTestProduct();
    $inventory = createStockAdjustmentServiceTestInventory($product, 20);
    $collidingReference = 'INV-20261208-000111';
    $nextReference = 'INV-20261208-000222';

    $existingTx = new InventoryTransaction;
    $existingTx->inventory_id = $inventory->getKey();
    $existingTx->user_id = $actor->getKey();
    $existingTx->reference_number = $collidingReference;
    $existingTx->transaction_type = 'Stock Adjustment';
    $existingTx->movement_direction = 'IN';
    $existingTx->quantity = 1;
    $existingTx->reason = 'Pre-existing reference';
    $existingTx->idempotency_key = 'preexisting-ref-'.Str::uuid();
    $existingTx->save();

    $candidates = [$collidingReference, $nextReference];
    $attemptIndex = 0;

    $service = new StockAdjustmentService(
        new StockAdjustmentCalculator,
        new InventoryTransactionReferenceGenerator(function () use ($candidates, &$attemptIndex): string {
            return $candidates[$attemptIndex++];
        }),
    );

    $key = 'adj-ref-collision-'.Str::uuid();
    $result = $service->adjust($actor, (string) $product->getKey(), 10, 'Recovers from collision', $key);

    expect($attemptIndex)->toBe(2)
        ->and($result->inventory->current_stock)->toBe(30)
        ->and($result->transaction->reference_number)->toBe($nextReference)
        ->and(InventoryTransaction::query()->where('idempotency_key', $key)->count())->toBe(1);

    $this->assertDatabaseHas('inventories', [
        'id' => $inventory->getKey(),
        'current_stock' => 30,
    ]);
});

test('transaction persistence failure and reference generation failure roll back both existing stock updates and first-time inventory creation', function () {
    $actor = createStockAdjustmentServiceTestUser();
    $existingProduct = createStockAdjustmentServiceTestProduct();
    $existingInventory = createStockAdjustmentServiceTestInventory($existingProduct, 40);
    $missingProduct = createStockAdjustmentServiceTestProduct();

    // 1. Reference generator exception rolls back both existing update and first-time insert.
    $failingGeneratorService = new StockAdjustmentService(
        new StockAdjustmentCalculator,
        new InventoryTransactionReferenceGenerator(function (): string {
            throw new RuntimeException('Reference generator unavailable.');
        }),
    );

    $refFailExistingKey = 'adj-ref-fail-existing-'.Str::uuid();
    expect(fn () => $failingGeneratorService->adjust($actor, (string) $existingProduct->getKey(), 10, 'Should roll back update', $refFailExistingKey))
        ->toThrow(RuntimeException::class, 'Reference generator unavailable.');

    $this->assertDatabaseHas('inventories', [
        'id' => $existingInventory->getKey(),
        'current_stock' => 40,
    ]);
    $this->assertDatabaseMissing('inventory_transactions', [
        'idempotency_key' => $refFailExistingKey,
    ]);

    $refFailMissingKey = 'adj-ref-fail-missing-'.Str::uuid();
    expect(fn () => $failingGeneratorService->adjust($actor, (string) $missingProduct->getKey(), 12, 'Should roll back insert', $refFailMissingKey))
        ->toThrow(RuntimeException::class, 'Reference generator unavailable.');

    $this->assertDatabaseMissing('inventories', [
        'product_id' => $missingProduct->getKey(),
    ]);
    $this->assertDatabaseMissing('inventory_transactions', [
        'idempotency_key' => $refFailMissingKey,
    ]);

    // 2. Callback failure after stock + transaction persistence rolls back both tables atomically.
    $service = app(StockAdjustmentService::class);
    $callbackFailExistingKey = 'adj-cb-fail-existing-'.Str::uuid();

    expect(fn () => $service->adjust(
        $actor,
        (string) $existingProduct->getKey(),
        10,
        'Should roll back update and tx',
        $callbackFailExistingKey,
        static function (StockAdjustmentResult $result): void {
            expect($result->inventory->current_stock)->toBe(50)
                ->and($result->transaction->getKey())->not->toBeNull();
            throw new RuntimeException('Simulated post-persistence failure.');
        },
    ))->toThrow(RuntimeException::class, 'Simulated post-persistence failure.');

    $this->assertDatabaseHas('inventories', [
        'id' => $existingInventory->getKey(),
        'current_stock' => 40,
    ]);
    $this->assertDatabaseMissing('inventory_transactions', [
        'idempotency_key' => $callbackFailExistingKey,
    ]);

    $callbackFailMissingKey = 'adj-cb-fail-missing-'.Str::uuid();

    expect(fn () => $service->adjust(
        $actor,
        (string) $missingProduct->getKey(),
        12,
        'Should roll back new inventory and tx',
        $callbackFailMissingKey,
        static function (StockAdjustmentResult $result): void {
            expect($result->inventoryCreated)->toBeTrue()
                ->and($result->inventory->current_stock)->toBe(12)
                ->and($result->transaction->getKey())->not->toBeNull();
            throw new RuntimeException('Simulated post-persistence failure on new row.');
        },
    ))->toThrow(RuntimeException::class, 'Simulated post-persistence failure on new row.');

    $this->assertDatabaseMissing('inventories', [
        'product_id' => $missingProduct->getKey(),
    ]);
    $this->assertDatabaseMissing('inventory_transactions', [
        'idempotency_key' => $callbackFailMissingKey,
    ]);
});

test('repeating the same idempotency key and logical request replays the original transaction without double mutation', function () {
    $actor = createStockAdjustmentServiceTestUser();
    $product = createStockAdjustmentServiceTestProduct();
    $inventory = createStockAdjustmentServiceTestInventory($product, 50);
    $service = app(StockAdjustmentService::class);
    $key = 'Adj-Replay-Key-'.Str::uuid();

    $first = $service->adjust($actor, (string) $product->getKey(), -50, 'Full write-off', $key);

    expect($first->replayed)->toBeFalse()
        ->and($first->inventory->current_stock)->toBe(0);

    $callbackCalled = false;
    $replay = $service->adjust(
        $actor,
        (string) $product->getKey(),
        -50,
        '  Full write-off  ',
        $key,
        static function () use (&$callbackCalled): void {
            $callbackCalled = true;
        },
    );

    expect($replay->replayed)->toBeTrue()
        ->and($replay->inventoryCreated)->toBeFalse()
        ->and($replay->calculation)->toBeNull()
        ->and($callbackCalled)->toBeFalse()
        ->and($replay->transaction->getKey())->toBe($first->transaction->getKey())
        ->and($replay->transaction->reference_number)->toBe($first->transaction->reference_number)
        ->and($replay->inventory->current_stock)->toBe(0)
        ->and(InventoryTransaction::query()->where('idempotency_key', $key)->count())->toBe(1);

    // Case-sensitive idempotency key check: lowercased variant is treated as a distinct key.
    $distinctCaseKey = strtolower($key);
    $distinctResult = $service->adjust($actor, (string) $product->getKey(), 5, 'Distinct case key', $distinctCaseKey);

    expect($distinctResult->replayed)->toBeFalse()
        ->and($distinctResult->inventory->current_stock)->toBe(5)
        ->and($distinctResult->transaction->idempotency_key)->toBe($distinctCaseKey);
});

test('reusing an idempotency key with a different product, quantity, reason, user, or transaction type throws IdempotencyConflictException without mutating stock', function () {
    $actorA = createStockAdjustmentServiceTestUser();
    $actorB = createStockAdjustmentServiceTestUser();
    $productA = createStockAdjustmentServiceTestProduct();
    $productB = createStockAdjustmentServiceTestProduct();
    $inventoryA = createStockAdjustmentServiceTestInventory($productA, 50);
    $inventoryB = createStockAdjustmentServiceTestInventory($productB, 25);
    $service = app(StockAdjustmentService::class);
    $key = 'adj-conflict-'.Str::uuid();

    $service->adjust($actorA, (string) $productA->getKey(), 10, 'Original reason', $key);

    // Different product
    expect(fn () => $service->adjust($actorA, (string) $productB->getKey(), 10, 'Original reason', $key))
        ->toThrow(IdempotencyConflictException::class);

    // Different signed quantity (opposite sign)
    expect(fn () => $service->adjust($actorA, (string) $productA->getKey(), -10, 'Original reason', $key))
        ->toThrow(IdempotencyConflictException::class);

    // Different magnitude
    expect(fn () => $service->adjust($actorA, (string) $productA->getKey(), 12, 'Original reason', $key))
        ->toThrow(IdempotencyConflictException::class);

    // Different reason
    expect(fn () => $service->adjust($actorA, (string) $productA->getKey(), 10, 'Different reason', $key))
        ->toThrow(IdempotencyConflictException::class);

    // Different user
    expect(fn () => $service->adjust($actorB, (string) $productA->getKey(), 10, 'Original reason', $key))
        ->toThrow(IdempotencyConflictException::class);

    // Existing key belonging to a non-adjustment transaction type (Stock In)
    $stockInKey = 'stock-in-key-'.Str::uuid();
    $stockInTx = new InventoryTransaction;
    $stockInTx->inventory_id = $inventoryA->getKey();
    $stockInTx->user_id = $actorA->getKey();
    $stockInTx->reference_number = 'INV-20261208-'.str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
    $stockInTx->transaction_type = 'Stock In';
    $stockInTx->movement_direction = 'IN';
    $stockInTx->quantity = 10;
    $stockInTx->reason = 'Original reason';
    $stockInTx->idempotency_key = $stockInKey;
    $stockInTx->save();

    expect(fn () => $service->adjust($actorA, (string) $productA->getKey(), 10, 'Original reason', $stockInKey))
        ->toThrow(IdempotencyConflictException::class);

    $this->assertDatabaseHas('inventories', ['id' => $inventoryA->getKey(), 'current_stock' => 60]);
    $this->assertDatabaseHas('inventories', ['id' => $inventoryB->getKey(), 'current_stock' => 25]);
    expect(InventoryTransaction::query()->where('idempotency_key', $key)->count())->toBe(1);
});

test('a rolled-back adjustment does not reserve its idempotency key and can be retried successfully', function () {
    $actor = createStockAdjustmentServiceTestUser();
    $product = createStockAdjustmentServiceTestProduct();
    $inventory = createStockAdjustmentServiceTestInventory($product, 10);
    $service = app(StockAdjustmentService::class);
    $retryKey = 'adj-retry-after-rollback-'.Str::uuid();

    // First attempt fails with InsufficientStockException (rolls back)
    expect(fn () => $service->adjust($actor, (string) $product->getKey(), -20, 'Needs replenishment first', $retryKey))
        ->toThrow(InsufficientStockException::class);

    $this->assertDatabaseMissing('inventory_transactions', [
        'idempotency_key' => $retryKey,
    ]);

    // Replenish stock, then retry with the exact same idempotency_key
    $service->adjust($actor, (string) $product->getKey(), 30, 'Replenish before retry', 'adj-replenish-'.Str::uuid());

    $retried = $service->adjust($actor, (string) $product->getKey(), -20, 'Needs replenishment first', $retryKey);

    expect($retried->replayed)->toBeFalse()
        ->and($retried->inventory->current_stock)->toBe(20)
        ->and($retried->transaction->idempotency_key)->toBe($retryKey);

    $this->assertDatabaseHas('inventories', [
        'id' => $inventory->getKey(),
        'current_stock' => 20,
    ]);
    $this->assertDatabaseHas('inventory_transactions', [
        'id' => $retried->transaction->getKey(),
        'idempotency_key' => $retryKey,
        'movement_direction' => 'OUT',
        'quantity' => 20,
    ]);
});

test('reusing an idempotency key committed by a manual reversal of a stock adjustment throws IdempotencyConflictException', function () {
    $actor = createStockAdjustmentServiceTestUser();
    $product = createStockAdjustmentServiceTestProduct();
    $inventory = createStockAdjustmentServiceTestInventory($product, 50);
    $adjustmentService = app(StockAdjustmentService::class);
    $reversalService = app(ManualReversalService::class);

    $originalKey = 'adj-orig-for-reversal-'.Str::uuid();
    $reversalKey = 'rev-key-reused-in-adj-'.Str::uuid();
    $reversalReason = 'Correction for miscounted adjustment';

    $original = $adjustmentService->adjust(
        $actor,
        (string) $product->getKey(),
        10,
        'Initial cycle count adjustment',
        $originalKey,
    );

    $reversal = $reversalService->reverse(
        $actor,
        (string) $original->transaction->getKey(),
        $reversalReason,
        $reversalKey,
    );

    expect($reversal->reversalTransaction->transaction_type)->toBe('Stock Adjustment')
        ->and($reversal->reversalTransaction->movement_direction)->toBe('OUT')
        ->and($reversal->reversalTransaction->quantity)->toBe(10)
        ->and((string) $reversal->reversalTransaction->reversal_of_transaction_id)->toBe((string) $original->transaction->getKey())
        ->and($reversal->inventory->current_stock)->toBe(50);

    // Call StockAdjustmentService with the same idempotency_key and payload matching the reversal row's fields
    expect(fn () => $adjustmentService->adjust(
        $actor,
        (string) $product->getKey(),
        -10,
        $reversalReason,
        $reversalKey,
    ))->toThrow(IdempotencyConflictException::class);

    $this->assertDatabaseHas('inventories', [
        'id' => $inventory->getKey(),
        'current_stock' => 50,
    ]);
    expect(InventoryTransaction::query()->where('idempotency_key', $reversalKey)->count())->toBe(1)
        ->and(InventoryTransaction::query()->where('inventory_id', $inventory->getKey())->count())->toBe(2);
});

test('replayed stock adjustment pre-populates user relation so resource serialization executes zero extra queries', function () {
    $actor = createStockAdjustmentServiceTestUser();
    $product = createStockAdjustmentServiceTestProduct();
    createStockAdjustmentServiceTestInventory($product, 25);
    $service = app(StockAdjustmentService::class);
    $key = 'adj-replay-user-relation-'.Str::uuid();

    $first = $service->adjust($actor, (string) $product->getKey(), 5, 'Count reconciliation', $key);
    $replay = $service->adjust($actor, (string) $product->getKey(), 5, 'Count reconciliation', $key);

    expect($replay->replayed)->toBeTrue()
        ->and($replay->transaction->relationLoaded('user'))->toBeTrue()
        ->and($replay->transaction->relationLoaded('inventory'))->toBeTrue()
        ->and($replay->transaction->inventory->relationLoaded('product'))->toBeTrue();

    $queriesDuringSerialization = [];
    DB::listen(function (QueryExecuted $query) use (&$queriesDuringSerialization): void {
        $queriesDuringSerialization[] = $query->sql;
    });

    $serialized = (new InventoryTransactionResource($replay->transaction))
        ->response()
        ->getData(true);

    expect($queriesDuringSerialization)->toBe([])
        ->and($serialized['data']['id'])->toBe((string) $first->transaction->getKey())
        ->and($serialized['data']['performed_by'])->toBe([
            'id' => (string) $actor->getKey(),
            'name' => $actor->name,
        ]);
});
