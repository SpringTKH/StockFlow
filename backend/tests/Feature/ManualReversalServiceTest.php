<?php

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\ReversalNotAllowedException;
use App\Exceptions\StockCapacityExceededException;
use App\Exceptions\TransactionAlreadyReversedException;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\User;
use App\Services\ManualReversalService;
use App\Support\InventoryTransactionReferenceGenerator;
use App\Support\ManualReversalCalculator;
use App\Support\ManualReversalResult;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    DB::beginTransaction();
});

afterEach(function () {
    DB::rollBack();
});

function createManualReversalServiceTestUser(): User
{
    $user = new User;
    $user->name = 'Manual Reversal Service User';
    $user->email = 'manual-rev-svc-'.Str::uuid().'@example.test';
    $user->password = 'manual-rev-svc-password';
    $user->save();

    return $user;
}

function createManualReversalServiceTestInventory(int $currentStock): array
{
    $category = new Category;
    $category->name = 'Manual Rev Svc Category '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->name = 'Manual Rev Svc Product';
    $product->sku = 'REV-SVC-'.Str::upper(Str::random(8));
    $product->category_id = $category->getKey();
    $product->is_active = true;
    $product->save();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = $currentStock;
    $inventory->save();

    return [$product, $inventory];
}

function createOriginalTransactionForReversal(
    Inventory $inventory,
    ?User $actor,
    string $transactionType,
    string $movementDirection,
    int $quantity,
    ?string $idempotencyKey = null,
    ?string $referenceNumber = null,
): InventoryTransaction {
    $timestamp = CarbonImmutable::now('UTC');

    $tx = new InventoryTransaction;
    $tx->inventory_id = $inventory->getKey();
    $tx->user_id = $actor?->getKey();
    $tx->reference_number = $referenceNumber
        ?? sprintf('INV-%s-%06d', $timestamp->format('Ymd'), random_int(0, 999999));
    $tx->transaction_type = $transactionType;
    $tx->movement_direction = $movementDirection;
    $tx->quantity = $quantity;
    $tx->reason = 'Original transaction';
    $tx->idempotency_key = $idempotencyKey;
    $tx->created_at = Carbon::instance($timestamp);
    $tx->save();

    return $tx;
}

test('manual reversal reverses eligible Stock In, Stock Out, and Stock Adjustment transactions and preserves immutable original', function (
    string $originalType,
    string $originalDirection,
    int $quantity,
    int $initialStock,
    string $expectedReversalDirection,
    int $expectedResultingStock,
) {
    $actor = createManualReversalServiceTestUser();
    [$product, $inventory] = createManualReversalServiceTestInventory($initialStock);
    $originalTx = createOriginalTransactionForReversal(
        $inventory,
        $actor,
        $originalType,
        $originalDirection,
        $quantity,
        'orig-'.Str::uuid(),
    );
    $originalSnapshot = (array) DB::table('inventory_transactions')->where('id', $originalTx->getKey())->first();
    $key = 'rev-'.Str::uuid();

    $result = app(ManualReversalService::class)->reverse(
        $actor,
        (string) $originalTx->getKey(),
        '  Correction for erroneous entry  ',
        $key,
    );

    expect($result)->toBeInstanceOf(ManualReversalResult::class)
        ->and($result->replayed)->toBeFalse()
        ->and($result->product->getKey())->toBe($product->getKey())
        ->and($result->inventory->current_stock)->toBe($expectedResultingStock)
        ->and($result->inventory->relationLoaded('product'))->toBeTrue()
        ->and($result->calculation)->not->toBeNull()
        ->and($result->calculation->transactionType)->toBe($originalType)
        ->and($result->calculation->movementDirection)->toBe($expectedReversalDirection)
        ->and($result->calculation->quantity)->toBe($quantity)
        ->and($result->calculation->previousStock)->toBe($initialStock)
        ->and($result->calculation->resultingStock)->toBe($expectedResultingStock)
        ->and($result->reversalTransaction)->toBeInstanceOf(InventoryTransaction::class)
        ->and($result->reversalTransaction->getKey())->not->toBe($originalTx->getKey())
        ->and($result->reversalTransaction->inventory_id)->toBe($inventory->getKey())
        ->and($result->reversalTransaction->user_id)->toBe($actor->getKey())
        ->and($result->reversalTransaction->transaction_type)->toBe($originalType)
        ->and($result->reversalTransaction->movement_direction)->toBe($expectedReversalDirection)
        ->and($result->reversalTransaction->quantity)->toBe($quantity)
        ->and($result->reversalTransaction->reason)->toBe('Correction for erroneous entry')
        ->and($result->reversalTransaction->idempotency_key)->toBe($key)
        ->and($result->reversalTransaction->reversal_of_transaction_id)->toBe($originalTx->getKey())
        ->and($result->reversalTransaction->order_id)->toBeNull()
        ->and($result->reversalTransaction->restores_transaction_id)->toBeNull()
        ->and($result->reversalTransaction->created_at)->toBeInstanceOf(CarbonInterface::class)
        ->and($result->reversalTransaction->reference_number)->toMatch('/\AINV-\d{8}-\d{6}\z/')
        ->and($result->reversalTransaction->reference_number)->not->toBe($originalTx->reference_number);

    $this->assertDatabaseHas('inventories', [
        'id' => $inventory->getKey(),
        'current_stock' => $expectedResultingStock,
    ]);
    $this->assertDatabaseHas('inventory_transactions', [
        'id' => $result->reversalTransaction->getKey(),
        'inventory_id' => $inventory->getKey(),
        'user_id' => $actor->getKey(),
        'transaction_type' => $originalType,
        'movement_direction' => $expectedReversalDirection,
        'quantity' => $quantity,
        'reason' => 'Correction for erroneous entry',
        'idempotency_key' => $key,
        'reversal_of_transaction_id' => $originalTx->getKey(),
        'order_id' => null,
        'restores_transaction_id' => null,
    ]);

    // Original transaction must remain completely immutable.
    expect((array) DB::table('inventory_transactions')->where('id', $originalTx->getKey())->first())
        ->toBe($originalSnapshot);
})->with([
    'Stock In' => ['Stock In', 'IN', 20, 50, 'OUT', 30],
    'Stock Out' => ['Stock Out', 'OUT', 15, 40, 'IN', 55],
    'Stock Adjustment IN' => ['Stock Adjustment', 'IN', 10, 30, 'OUT', 20],
    'Stock Adjustment OUT' => ['Stock Adjustment', 'OUT', 8, 12, 'IN', 20],
]);

test('manual reversal locks original transaction, then product, then inventory before mutating stock and inserting reversal', function () {
    $actor = createManualReversalServiceTestUser();
    [, $inventory] = createManualReversalServiceTestInventory(50);
    $originalTx = createOriginalTransactionForReversal($inventory, $actor, 'Stock In', 'IN', 10);
    $sqlLog = [];

    DB::listen(function (QueryExecuted $query) use (&$sqlLog): void {
        $sqlLog[] = strtolower($query->sql);
    });

    app(ManualReversalService::class)->reverse(
        $actor,
        (string) $originalTx->getKey(),
        'Lock ordering test',
        'rev-lock-'.Str::uuid(),
    );

    $txLockIndex = null;
    $productLockIndex = null;
    $inventoryLockIndex = null;
    $inventoryUpdateIndex = null;
    $txInsertIndex = null;

    foreach ($sqlLog as $index => $sql) {
        if ($txLockIndex === null && str_contains($sql, 'from `inventory_transactions`') && str_contains($sql, 'for update')) {
            $txLockIndex = $index;
        }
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

    expect($txLockIndex)->not->toBeNull()
        ->and($productLockIndex)->not->toBeNull()
        ->and($inventoryLockIndex)->not->toBeNull()
        ->and($inventoryUpdateIndex)->not->toBeNull()
        ->and($txInsertIndex)->not->toBeNull()
        ->and($txLockIndex)->toBeLessThan($productLockIndex)
        ->and($productLockIndex)->toBeLessThan($inventoryLockIndex)
        ->and($inventoryLockIndex)->toBeLessThan($inventoryUpdateIndex)
        ->and($inventoryUpdateIndex)->toBeLessThan($txInsertIndex);
});

test('reference number unique collision retries safely during reversal without corrupting stock', function () {
    $actor = createManualReversalServiceTestUser();
    [, $inventory] = createManualReversalServiceTestInventory(50);
    $collidingRef = 'INV-20261209-000111';
    $nextRef = 'INV-20261209-000222';
    $originalTx = createOriginalTransactionForReversal($inventory, $actor, 'Stock In', 'IN', 10, referenceNumber: $collidingRef);

    $candidates = [$collidingRef, $nextRef];
    $attempt = 0;

    $service = new ManualReversalService(
        new ManualReversalCalculator,
        new InventoryTransactionReferenceGenerator(function () use ($candidates, &$attempt): string {
            return $candidates[$attempt++];
        }),
    );

    $result = $service->reverse($actor, (string) $originalTx->getKey(), 'Collision recovery', 'rev-col-'.Str::uuid());

    expect($attempt)->toBe(2)
        ->and($result->inventory->current_stock)->toBe(40)
        ->and($result->reversalTransaction->reference_number)->toBe($nextRef);
});

test('idempotent replay returns the original committed reversal without mutating inventory or invoking callback again', function () {
    $actor = createManualReversalServiceTestUser();
    [, $inventory] = createManualReversalServiceTestInventory(20);
    $originalTx = createOriginalTransactionForReversal($inventory, $actor, 'Stock In', 'IN', 20);
    $service = app(ManualReversalService::class);
    $key = 'Rev-Replay-Key-'.Str::uuid();

    $first = $service->reverse($actor, (string) $originalTx->getKey(), 'Exact depletion reversal', $key);
    expect($first->replayed)->toBeFalse()
        ->and($first->inventory->current_stock)->toBe(0);

    $callbackCalled = false;
    $replay = $service->reverse(
        $actor,
        (string) $originalTx->getKey(),
        '  Exact depletion reversal  ',
        $key,
        static function () use (&$callbackCalled): void {
            $callbackCalled = true;
        },
    );

    expect($replay->replayed)->toBeTrue()
        ->and($replay->calculation)->toBeNull()
        ->and($callbackCalled)->toBeFalse()
        ->and($replay->reversalTransaction->getKey())->toBe($first->reversalTransaction->getKey())
        ->and($replay->reversalTransaction->reference_number)->toBe($first->reversalTransaction->reference_number)
        ->and($replay->inventory->current_stock)->toBe(0)
        ->and(InventoryTransaction::query()->where('idempotency_key', $key)->count())->toBe(1);
});

test('reusing an idempotency key for a different transaction, actor, reason, or non-reversal operation throws IdempotencyConflictException', function () {
    $actorA = createManualReversalServiceTestUser();
    $actorB = createManualReversalServiceTestUser();
    [, $inventory] = createManualReversalServiceTestInventory(80);
    $origKey = 'orig-stock-in-'.Str::uuid();
    $originalTx1 = createOriginalTransactionForReversal($inventory, $actorA, 'Stock In', 'IN', 10, $origKey);
    $originalTx2 = createOriginalTransactionForReversal($inventory, $actorA, 'Stock In', 'IN', 15, 'orig-2-'.Str::uuid());
    $service = app(ManualReversalService::class);
    $revKey = 'rev-conflict-'.Str::uuid();

    $service->reverse($actorA, (string) $originalTx1->getKey(), 'Original reversal reason', $revKey);

    // Different target transaction
    expect(fn () => $service->reverse($actorA, (string) $originalTx2->getKey(), 'Original reversal reason', $revKey))
        ->toThrow(IdempotencyConflictException::class);

    // Different actor
    expect(fn () => $service->reverse($actorB, (string) $originalTx1->getKey(), 'Original reversal reason', $revKey))
        ->toThrow(IdempotencyConflictException::class);

    // Different reason
    expect(fn () => $service->reverse($actorA, (string) $originalTx1->getKey(), 'Different reversal reason', $revKey))
        ->toThrow(IdempotencyConflictException::class);

    // Key already committed by a non-reversal operation (Stock In) must NOT replay as a reversal
    expect(fn () => $service->reverse($actorA, (string) $originalTx2->getKey(), 'Original transaction', $origKey))
        ->toThrow(IdempotencyConflictException::class);

    $this->assertDatabaseHas('inventories', ['id' => $inventory->getKey(), 'current_stock' => 70]);
    expect(InventoryTransaction::query()->where('idempotency_key', $revKey)->count())->toBe(1);
});

test('already-reversed transactions, reversal-of-reversal, system transactions, and missing transactions are rejected without mutation', function () {
    $actor = createManualReversalServiceTestUser();
    [, $inventory] = createManualReversalServiceTestInventory(100);
    $originalTx = createOriginalTransactionForReversal($inventory, $actor, 'Stock In', 'IN', 10);
    $salesDeduction = createOriginalTransactionForReversal($inventory, null, 'Sales Deduction', 'OUT', 5);
    $cancellationRestoration = createOriginalTransactionForReversal($inventory, null, 'Cancellation Restoration', 'IN', 5);
    $service = app(ManualReversalService::class);

    $firstReversal = $service->reverse($actor, (string) $originalTx->getKey(), 'First reversal', 'rev-first-'.Str::uuid());

    // Already reversed (different idempotency key)
    $secondKey = 'rev-second-'.Str::uuid();
    expect(fn () => $service->reverse($actor, (string) $originalTx->getKey(), 'Second reversal', $secondKey))
        ->toThrow(TransactionAlreadyReversedException::class);
    $this->assertDatabaseMissing('inventory_transactions', ['idempotency_key' => $secondKey]);

    // Reversal of a reversal
    $revOfRevKey = 'rev-of-rev-'.Str::uuid();
    expect(fn () => $service->reverse($actor, (string) $firstReversal->reversalTransaction->getKey(), 'Reverse the reversal', $revOfRevKey))
        ->toThrow(ReversalNotAllowedException::class);
    $this->assertDatabaseMissing('inventory_transactions', ['idempotency_key' => $revOfRevKey]);

    // System-generated transactions
    expect(fn () => $service->reverse($actor, (string) $salesDeduction->getKey(), 'Cannot reverse sales', 'rev-sales-'.Str::uuid()))
        ->toThrow(ReversalNotAllowedException::class);
    expect(fn () => $service->reverse($actor, (string) $cancellationRestoration->getKey(), 'Cannot reverse restoration', 'rev-restore-'.Str::uuid()))
        ->toThrow(ReversalNotAllowedException::class);

    // Nonexistent & non-canonical transaction ID
    expect(fn () => $service->reverse($actor, '999999999999999999', 'Missing tx', 'rev-404-'.Str::uuid()))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => $service->reverse($actor, '042', 'Non-canonical tx', 'rev-422-'.Str::uuid()))
        ->toThrow(InvalidArgumentException::class);

    $this->assertDatabaseHas('inventories', ['id' => $inventory->getKey(), 'current_stock' => 90]);
});

test('insufficient stock, capacity overflow, and persistence failures roll back cleanly and allow retry with the same idempotency key', function () {
    $actor = createManualReversalServiceTestUser();
    [, $lowInventory] = createManualReversalServiceTestInventory(10);
    $largeInTx = createOriginalTransactionForReversal($lowInventory, $actor, 'Stock In', 'IN', 25);
    $service = app(ManualReversalService::class);
    $insufficientKey = 'rev-insufficient-'.Str::uuid();

    // Insufficient stock rollback
    expect(fn () => $service->reverse($actor, (string) $largeInTx->getKey(), 'Too little stock', $insufficientKey))
        ->toThrow(InsufficientStockException::class);

    $this->assertDatabaseHas('inventories', ['id' => $lowInventory->getKey(), 'current_stock' => 10]);
    $this->assertDatabaseMissing('inventory_transactions', ['idempotency_key' => $insufficientKey]);

    // Replenish stock directly in test fixture and retry with the SAME idempotency key -> succeeds
    $lowInventory->current_stock = 30;
    $lowInventory->save();

    $retried = $service->reverse($actor, (string) $largeInTx->getKey(), 'Too little stock', $insufficientKey);
    expect($retried->replayed)->toBeFalse()
        ->and($retried->inventory->current_stock)->toBe(5)
        ->and($retried->reversalTransaction->idempotency_key)->toBe($insufficientKey);

    // Capacity overflow rollback
    [, $maxInventory] = createManualReversalServiceTestInventory(ManualReversalCalculator::MAX_UNSIGNED_INT);
    $outTx = createOriginalTransactionForReversal($maxInventory, $actor, 'Stock Out', 'OUT', 5);
    $overflowKey = 'rev-overflow-'.Str::uuid();

    expect(fn () => $service->reverse($actor, (string) $outTx->getKey(), 'Capacity overflow', $overflowKey))
        ->toThrow(StockCapacityExceededException::class);

    $this->assertDatabaseHas('inventories', [
        'id' => $maxInventory->getKey(),
        'current_stock' => ManualReversalCalculator::MAX_UNSIGNED_INT,
    ]);
    $this->assertDatabaseMissing('inventory_transactions', ['idempotency_key' => $overflowKey]);

    // Simulated persistence failure after inventory update rolls back both tables, and retry with same key succeeds
    [, $rollbackInventory] = createManualReversalServiceTestInventory(40);
    $rollbackOriginal = createOriginalTransactionForReversal($rollbackInventory, $actor, 'Stock In', 'IN', 12);
    $rollbackKey = 'rev-rollback-retry-'.Str::uuid();

    expect(fn () => $service->reverse(
        $actor,
        (string) $rollbackOriginal->getKey(),
        'Should roll back',
        $rollbackKey,
        static function (ManualReversalResult $result): void {
            expect($result->inventory->current_stock)->toBe(28)
                ->and($result->reversalTransaction->getKey())->not->toBeNull();
            throw new RuntimeException('Simulated post-persistence failure.');
        },
    ))->toThrow(RuntimeException::class, 'Simulated post-persistence failure.');

    $this->assertDatabaseHas('inventories', ['id' => $rollbackInventory->getKey(), 'current_stock' => 40]);
    $this->assertDatabaseMissing('inventory_transactions', ['idempotency_key' => $rollbackKey]);
    $this->assertDatabaseMissing('inventory_transactions', ['reversal_of_transaction_id' => $rollbackOriginal->getKey()]);

    // Retry with the exact same idempotency key succeeds cleanly after rollback
    $afterRollback = $service->reverse($actor, (string) $rollbackOriginal->getKey(), 'Should roll back', $rollbackKey);
    expect($afterRollback->replayed)->toBeFalse()
        ->and($afterRollback->inventory->current_stock)->toBe(28)
        ->and($afterRollback->reversalTransaction->idempotency_key)->toBe($rollbackKey);
});
