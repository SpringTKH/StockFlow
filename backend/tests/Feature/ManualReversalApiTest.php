<?php

use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Support\ManualReversalCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    DB::beginTransaction();

    foreach (['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'] as $roleName) {
        Role::query()->firstOrCreate(['role_name' => $roleName]);
    }
});

afterEach(function () {
    DB::rollBack();
});

function createManualReversalApiUser(array $roleNames, ?string $name = null): User
{
    $user = new User;
    $user->name = $name ?? 'Manual Reversal API User '.Str::random(5);
    $user->email = 'manual-rev-api-'.Str::uuid().'@example.test';
    $user->password = 'manual-rev-api-password';
    $user->account_country = in_array('Customer', $roleNames, true) ? 'MY' : 'SG';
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

function createManualReversalApiInventory(
    int $currentStock,
    bool $categoryActive = true,
    bool $productActive = true,
): array {
    $category = new Category;
    $category->name = 'Manual Rev API Category '.Str::uuid();
    $category->is_active = $categoryActive;
    $category->save();

    $product = new Product;
    $product->name = 'Manual Rev API Product '.Str::random(5);
    $product->sku = 'REV-API-'.Str::upper(Str::random(8));
    $product->description = 'Sensitive internal description';
    $product->category_id = $category->getKey();
    $product->is_active = $productActive;
    $product->save();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = $currentStock;
    $inventory->save();

    return [$product, $inventory];
}

function createManualReversalApiTransaction(
    Inventory $inventory,
    ?User $actor,
    string $transactionType,
    string $movementDirection,
    int $quantity,
    ?string $idempotencyKey = null,
    ?string $reason = 'Original entry',
): InventoryTransaction {
    $timestamp = CarbonImmutable::now('UTC');

    $tx = new InventoryTransaction;
    $tx->inventory_id = $inventory->getKey();
    $tx->user_id = $actor?->getKey();
    $tx->reference_number = sprintf('INV-%s-%06d', $timestamp->format('Ymd'), random_int(0, 999999));
    $tx->transaction_type = $transactionType;
    $tx->movement_direction = $movementDirection;
    $tx->quantity = $quantity;
    $tx->reason = $reason;
    $tx->idempotency_key = $idempotencyKey;
    $tx->created_at = Carbon::instance($timestamp);
    $tx->save();

    return $tx;
}

test('unauthenticated requests to production manual reversal endpoint return 401 UNAUTHENTICATED', function () {
    $this->postJson('/api/inventory/transactions/042/reverse', ['unexpected' => 'value'])
        ->assertUnauthorized()
        ->assertExactJson([
            'error' => [
                'code' => 'UNAUTHENTICATED',
                'message' => 'Authentication required.',
            ],
        ]);
});

test('roles without inventory.reverse_manual are denied with 403 FORBIDDEN before validation or database reads', function (array $roles) {
    $user = createManualReversalApiUser($roles);
    $txSelectCount = 0;

    DB::listen(function (QueryExecuted $query) use (&$txSelectCount): void {
        $sql = strtolower($query->sql);
        if (str_starts_with(ltrim($sql), 'select') && str_contains($sql, '`inventory_transactions`')) {
            $txSelectCount++;
        }
    });

    $this->actingAs($user, 'web')
        ->postJson('/api/inventory/transactions/042/reverse', ['unexpected' => 'value'])
        ->assertForbidden()
        ->assertExactJson([
            'error' => [
                'code' => 'FORBIDDEN',
                'message' => 'Forbidden.',
            ],
        ]);

    expect($txSelectCount)->toBe(0);
})->with([
    'Staff' => [['Staff']],
    'Viewer' => [['Viewer']],
    'Customer' => [['Customer']],
    'Empty role set' => [[]],
    'Staff + Viewer' => [['Staff', 'Viewer']],
    'Customer + Admin' => [['Customer', 'Admin']],
    'Non-canonical role' => [['SuperAdmin']],
]);

test('Admin, Manager, and Admin plus Manager can reverse eligible transactions and receive the exact response contract', function (
    array $roles,
    string $originalType,
    string $originalDirection,
    int $quantity,
    int $initialStock,
    string $expectedReversalDirection,
    int $expectedResultingStock,
) {
    $actor = createManualReversalApiUser($roles, 'Operations Reviewer');
    [$product, $inventory] = createManualReversalApiInventory($initialStock);
    $originalTx = createManualReversalApiTransaction(
        $inventory,
        $actor,
        $originalType,
        $originalDirection,
        $quantity,
        'orig-api-'.Str::uuid(),
    );
    $originalSnapshot = (array) DB::table('inventory_transactions')->where('id', $originalTx->getKey())->first();
    $secretKey = 'secret-rev-api-key-'.Str::uuid();

    $response = $this->actingAs($actor, 'web')
        ->postJson("/api/inventory/transactions/{$originalTx->getKey()}/reverse", [
            'reason' => '  Corrected wrong manual entry  ',
            'idempotency_key' => $secretKey,
        ])
        ->assertCreated();

    $data = $response->json('data');

    expect(array_keys($data))->toBe([
        'id',
        'inventory_id',
        'product_id',
        'product',
        'reference_number',
        'transaction_type',
        'movement_direction',
        'quantity',
        'reason',
        'performed_by',
        'order_id',
        'reversal_of_transaction_id',
        'restores_transaction_id',
        'created_at',
    ])
        ->and($data['id'])->toBeString()
        ->and($data['id'])->not->toBe((string) $originalTx->getKey())
        ->and($data['inventory_id'])->toBe((string) $inventory->getKey())
        ->and($data['product_id'])->toBe((string) $product->getKey())
        ->and($data['product'])->toBe([
            'id' => (string) $product->getKey(),
            'name' => $product->name,
            'sku' => $product->sku,
            'is_active' => true,
        ])
        ->and($data['reference_number'])->toMatch('/\AINV-\d{8}-\d{6}\z/')
        ->and($data['reference_number'])->not->toBe($originalTx->reference_number)
        ->and($data['transaction_type'])->toBe($originalType)
        ->and($data['movement_direction'])->toBe($expectedReversalDirection)
        ->and($data['quantity'])->toBe($quantity)
        ->and($data['reason'])->toBe('Corrected wrong manual entry')
        ->and($data['performed_by'])->toBe([
            'id' => (string) $actor->getKey(),
            'name' => 'Operations Reviewer',
        ])
        ->and($data['order_id'])->toBeNull()
        ->and($data['reversal_of_transaction_id'])->toBe((string) $originalTx->getKey())
        ->and($data['restores_transaction_id'])->toBeNull()
        ->and($data['created_at'])->toMatch('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/')
        ->and($data)->not->toHaveKey('idempotency_key')
        ->and($data)->not->toHaveKey('previous_stock')
        ->and($data)->not->toHaveKey('resulting_stock')
        ->and($data)->not->toHaveKey('current_stock')
        ->and($data)->not->toHaveKey('selling_price')
        ->and($data)->not->toHaveKey('cost_price')
        ->and($data['performed_by'])->not->toHaveKey('email')
        ->and($data['performed_by'])->not->toHaveKey('account_country')
        ->and($data['performed_by'])->not->toHaveKey('roles')
        ->and($data['product'])->not->toHaveKey('description')
        ->and($response->getContent())->not->toContain($secretKey);

    $this->assertDatabaseHas('inventories', [
        'id' => $inventory->getKey(),
        'current_stock' => $expectedResultingStock,
    ]);

    // Original transaction remains completely immutable.
    expect((array) DB::table('inventory_transactions')->where('id', $originalTx->getKey())->first())
        ->toBe($originalSnapshot);
})->with([
    'Admin reverses Stock In' => [['Admin'], 'Stock In', 'IN', 20, 50, 'OUT', 30],
    'Manager reverses Stock Out' => [['Manager'], 'Stock Out', 'OUT', 15, 40, 'IN', 55],
    'Admin + Manager reverses Stock Adjustment IN' => [['Admin', 'Manager'], 'Stock Adjustment', 'IN', 10, 30, 'OUT', 20],
    'Admin reverses Stock Adjustment OUT' => [['Admin'], 'Stock Adjustment', 'OUT', 8, 12, 'IN', 20],
]);

test('production manual reversal endpoint validates request body, path ID, non-JSON, unknown fields, and query-string injection with 422 VALIDATION_ERROR', function (
    string $uri,
    array $payload,
    string $expectedErrorKey,
) {
    $admin = createManualReversalApiUser(['Admin']);

    $this->actingAs($admin, 'web')
        ->postJson($uri, $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure([
            'error' => [
                'code',
                'message',
                'errors' => [$expectedErrorKey],
            ],
        ]);
})->with([
    'missing reason' => ['/api/inventory/transactions/42/reverse', ['idempotency_key' => 'k-val-1'], 'reason'],
    'empty reason' => ['/api/inventory/transactions/42/reverse', ['reason' => '', 'idempotency_key' => 'k-val-2'], 'reason'],
    'whitespace-only reason' => ['/api/inventory/transactions/42/reverse', ['reason' => " \t\n ", 'idempotency_key' => 'k-val-3'], 'reason'],
    'reason exceeding 500 characters' => ['/api/inventory/transactions/42/reverse', ['reason' => str_repeat('a', 501), 'idempotency_key' => 'k-val-4'], 'reason'],
    'missing idempotency_key' => ['/api/inventory/transactions/42/reverse', ['reason' => 'Valid reason'], 'idempotency_key'],
    'whitespace-only idempotency_key' => ['/api/inventory/transactions/42/reverse', ['reason' => 'Valid reason', 'idempotency_key' => '   '], 'idempotency_key'],
    'leading-space idempotency_key' => ['/api/inventory/transactions/42/reverse', ['reason' => 'Valid reason', 'idempotency_key' => ' key'], 'idempotency_key'],
    'trailing-space idempotency_key' => ['/api/inventory/transactions/42/reverse', ['reason' => 'Valid reason', 'idempotency_key' => 'key '], 'idempotency_key'],
    'non-ASCII idempotency_key' => ['/api/inventory/transactions/42/reverse', ['reason' => 'Valid reason', 'idempotency_key' => 'key-é'], 'idempotency_key'],
    'idempotency_key exceeding 128 characters' => ['/api/inventory/transactions/42/reverse', ['reason' => 'Valid reason', 'idempotency_key' => str_repeat('k', 129)], 'idempotency_key'],
    'unknown body field' => ['/api/inventory/transactions/42/reverse', ['reason' => 'Valid reason', 'idempotency_key' => 'k-val-5', 'extra' => true], 'extra'],
    'query string reason injection' => ['/api/inventory/transactions/42/reverse?reason=Injected', ['idempotency_key' => 'k-val-6'], 'reason'],
    'query string idempotency_key injection' => ['/api/inventory/transactions/42/reverse?idempotency_key=Injected', ['reason' => 'Valid reason'], 'idempotency_key'],
    'non-canonical zero transactionId' => ['/api/inventory/transactions/0/reverse', ['reason' => 'Valid reason', 'idempotency_key' => 'k-val-7'], 'transactionId'],
    'leading-zero transactionId' => ['/api/inventory/transactions/042/reverse', ['reason' => 'Valid reason', 'idempotency_key' => 'k-val-8'], 'transactionId'],
    'negative transactionId' => ['/api/inventory/transactions/-5/reverse', ['reason' => 'Valid reason', 'idempotency_key' => 'k-val-9'], 'transactionId'],
    'non-numeric transactionId' => ['/api/inventory/transactions/abc/reverse', ['reason' => 'Valid reason', 'idempotency_key' => 'k-val-10'], 'transactionId'],
    'overflow BIGINT transactionId' => ['/api/inventory/transactions/18446744073709551616/reverse', ['reason' => 'Valid reason', 'idempotency_key' => 'k-val-11'], 'transactionId'],
]);

test('production manual reversal endpoint rejects non-JSON requests and honors JSON reason over query string', function () {
    $admin = createManualReversalApiUser(['Admin']);
    [, $inventory] = createManualReversalApiInventory(30);
    $originalTx = createManualReversalApiTransaction($inventory, $admin, 'Stock In', 'IN', 5);

    $this->actingAs($admin, 'web')
        ->post("/api/inventory/transactions/{$originalTx->getKey()}/reverse", [
            'reason' => 'Form encoded reason',
            'idempotency_key' => 'non-json-key-001',
        ], [
            'Accept' => 'application/json',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure([
            'error' => ['code', 'message', 'errors' => ['body']],
        ]);

    $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/transactions/{$originalTx->getKey()}/reverse?reason=Query+Override", [
            'reason' => '  Authoritative JSON reason  ',
            'idempotency_key' => 'json-wins-key-001',
        ])
        ->assertCreated()
        ->assertJsonPath('data.reason', 'Authoritative JSON reason');
});

test('nonexistent valid canonical transaction ID returns 404 NOT_FOUND with transaction-specific message', function () {
    $admin = createManualReversalApiUser(['Admin']);

    $this->actingAs($admin, 'web')
        ->postJson('/api/inventory/transactions/999999999999999999/reverse', [
            'reason' => 'Missing transaction reversal',
            'idempotency_key' => 'missing-tx-key-001',
        ])
        ->assertNotFound()
        ->assertExactJson([
            'error' => [
                'code' => 'NOT_FOUND',
                'message' => 'The requested inventory transaction was not found.',
            ],
        ]);
});

test('ineligible system transactions, reversal of reversal, and already-reversed transactions map to exact 409 error codes', function () {
    $admin = createManualReversalApiUser(['Admin']);
    [, $inventory] = createManualReversalApiInventory(100);
    $salesDeduction = createManualReversalApiTransaction($inventory, null, 'Sales Deduction', 'OUT', 5);
    $cancellationRestoration = createManualReversalApiTransaction($inventory, null, 'Cancellation Restoration', 'IN', 5);
    $manualTx = createManualReversalApiTransaction($inventory, $admin, 'Stock In', 'IN', 10);

    $this->actingAs($admin, 'web');

    // System-generated Sales Deduction -> 409 REVERSAL_NOT_ALLOWED
    $this->postJson("/api/inventory/transactions/{$salesDeduction->getKey()}/reverse", [
        'reason' => 'Cannot reverse sales deduction',
        'idempotency_key' => 'err-sales-'.Str::uuid(),
    ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'REVERSAL_NOT_ALLOWED');

    // System-generated Cancellation Restoration -> 409 REVERSAL_NOT_ALLOWED
    $this->postJson("/api/inventory/transactions/{$cancellationRestoration->getKey()}/reverse", [
        'reason' => 'Cannot reverse cancellation restoration',
        'idempotency_key' => 'err-cancel-'.Str::uuid(),
    ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'REVERSAL_NOT_ALLOWED');

    // Reverse manualTx once -> 201 Created
    $firstReversal = $this->postJson("/api/inventory/transactions/{$manualTx->getKey()}/reverse", [
        'reason' => 'Initial manual reversal',
        'idempotency_key' => 'rev-first-api-'.Str::uuid(),
    ])->assertCreated();

    $reversalId = $firstReversal->json('data.id');

    // Reversal of a reversal -> 409 REVERSAL_NOT_ALLOWED
    $revOfRevKey = 'rev-of-rev-api-'.Str::uuid();
    $this->postJson("/api/inventory/transactions/{$reversalId}/reverse", [
        'reason' => 'Attempt to reverse reversal',
        'idempotency_key' => $revOfRevKey,
    ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'REVERSAL_NOT_ALLOWED');
    $this->assertDatabaseMissing('inventory_transactions', ['idempotency_key' => $revOfRevKey]);

    // Already reversed (with a new idempotency key) -> 409 ALREADY_REVERSED
    $secondKey = 'rev-second-api-'.Str::uuid();
    $this->postJson("/api/inventory/transactions/{$manualTx->getKey()}/reverse", [
        'reason' => 'Duplicate reversal attempt',
        'idempotency_key' => $secondKey,
    ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'ALREADY_REVERSED');
    $this->assertDatabaseMissing('inventory_transactions', ['idempotency_key' => $secondKey]);

    $this->assertDatabaseHas('inventories', [
        'id' => $inventory->getKey(),
        'current_stock' => 90,
    ]);
});

test('insufficient stock and stock capacity exceeded map to 409 errors, roll back cleanly, and allow retry with same key', function () {
    $admin = createManualReversalApiUser(['Admin']);
    [, $lowInventory] = createManualReversalApiInventory(10);
    $largeInTx = createManualReversalApiTransaction($lowInventory, $admin, 'Stock In', 'IN', 25);
    $retryKey = 'retry-after-409-'.Str::uuid();

    $this->actingAs($admin, 'web');

    // Insufficient stock -> 409 INSUFFICIENT_STOCK
    $this->postJson("/api/inventory/transactions/{$largeInTx->getKey()}/reverse", [
        'reason' => 'Stock too low right now',
        'idempotency_key' => $retryKey,
    ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');

    $this->assertDatabaseHas('inventories', [
        'id' => $lowInventory->getKey(),
        'current_stock' => 10,
    ]);
    $this->assertDatabaseMissing('inventory_transactions', ['idempotency_key' => $retryKey]);

    // Replenish stock and retry with the exact same idempotency_key -> 201 Created
    $lowInventory->current_stock = 30;
    $lowInventory->save();

    $this->postJson("/api/inventory/transactions/{$largeInTx->getKey()}/reverse", [
        'reason' => 'Stock too low right now',
        'idempotency_key' => $retryKey,
    ])
        ->assertCreated()
        ->assertJsonPath('data.reversal_of_transaction_id', (string) $largeInTx->getKey());

    $this->assertDatabaseHas('inventories', [
        'id' => $lowInventory->getKey(),
        'current_stock' => 5,
    ]);

    // Stock capacity exceeded -> 409 STOCK_CAPACITY_EXCEEDED
    [, $maxInventory] = createManualReversalApiInventory(ManualReversalCalculator::MAX_UNSIGNED_INT);
    $outTx = createManualReversalApiTransaction($maxInventory, $admin, 'Stock Out', 'OUT', 5);
    $overflowKey = 'overflow-api-'.Str::uuid();

    $this->postJson("/api/inventory/transactions/{$outTx->getKey()}/reverse", [
        'reason' => 'Would exceed max unsigned int',
        'idempotency_key' => $overflowKey,
    ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STOCK_CAPACITY_EXCEEDED');

    $this->assertDatabaseHas('inventories', [
        'id' => $maxInventory->getKey(),
        'current_stock' => ManualReversalCalculator::MAX_UNSIGNED_INT,
    ]);
    $this->assertDatabaseMissing('inventory_transactions', ['idempotency_key' => $overflowKey]);
});

test('same-key identical request returns 200 replay and same-key different request returns 409 IDEMPOTENCY_CONFLICT', function () {
    $admin = createManualReversalApiUser(['Admin'], 'Primary Admin');
    $manager = createManualReversalApiUser(['Manager'], 'Secondary Manager');
    [, $inventory] = createManualReversalApiInventory(80);
    $origKey = 'orig-tx-key-'.Str::uuid();
    $tx1 = createManualReversalApiTransaction($inventory, $admin, 'Stock In', 'IN', 10, $origKey);
    $tx2 = createManualReversalApiTransaction($inventory, $admin, 'Stock In', 'IN', 15, 'orig-tx-2-'.Str::uuid());
    $revKey = 'rev-replay-api-'.Str::uuid();

    // First reversal -> 201 Created
    $first = $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/transactions/{$tx1->getKey()}/reverse", [
            'reason' => 'Idempotent reversal reason',
            'idempotency_key' => $revKey,
        ])
        ->assertCreated();

    // Identical retry -> 200 OK with identical data payload and no additional stock change
    $replay = $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/transactions/{$tx1->getKey()}/reverse", [
            'reason' => '  Idempotent reversal reason  ',
            'idempotency_key' => $revKey,
        ])
        ->assertOk();

    expect($replay->json('data'))->toBe($first->json('data'));

    // Same key, different target transaction -> 409 IDEMPOTENCY_CONFLICT
    $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/transactions/{$tx2->getKey()}/reverse", [
            'reason' => 'Idempotent reversal reason',
            'idempotency_key' => $revKey,
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

    // Same key, different reason -> 409 IDEMPOTENCY_CONFLICT
    $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/transactions/{$tx1->getKey()}/reverse", [
            'reason' => 'Changed reversal reason',
            'idempotency_key' => $revKey,
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

    // Same key, different actor -> 409 IDEMPOTENCY_CONFLICT
    $this->actingAs($manager, 'sanctum')
        ->postJson("/api/inventory/transactions/{$tx1->getKey()}/reverse", [
            'reason' => 'Idempotent reversal reason',
            'idempotency_key' => $revKey,
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

    // Key previously used by original non-reversal transaction -> 409 IDEMPOTENCY_CONFLICT
    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/inventory/transactions/{$tx2->getKey()}/reverse", [
            'reason' => 'Original entry',
            'idempotency_key' => $origKey,
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

    $this->assertDatabaseHas('inventories', [
        'id' => $inventory->getKey(),
        'current_stock' => 70,
    ]);
    expect(DB::table('inventory_transactions')->where('idempotency_key', $revKey)->count())->toBe(1);
});

test('manual reversal integrates cleanly with inventory detail and transaction history endpoints including archived products', function () {
    $admin = createManualReversalApiUser(['Admin'], 'Audit Admin');
    [$product, $inventory] = createManualReversalApiInventory(
        currentStock: 25,
        categoryActive: false,
        productActive: false,
    );
    $originalTx = createManualReversalApiTransaction($inventory, $admin, 'Stock Adjustment', 'IN', 5);

    $this->actingAs($admin, 'web');

    $reversalResponse = $this->postJson("/api/inventory/transactions/{$originalTx->getKey()}/reverse", [
        'reason' => 'Audit correction on archived item',
        'idempotency_key' => 'rev-integration-'.Str::uuid(),
    ])->assertCreated();

    $reversalRef = $reversalResponse->json('data.reference_number');

    // Inventory show endpoint reflects updated stock and keeps existing route behavior intact.
    $this->getJson("/api/inventory/{$product->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.current_stock', 20)
        ->assertJsonPath('data.product.is_active', false);

    // Transaction History endpoint remains unaffected and shows the new reversal with linkage.
    $historyResponse = $this->getJson("/api/inventory/transactions?reference_number={$reversalRef}")
        ->assertOk();

    expect($historyResponse->json('meta.total'))->toBe(1)
        ->and($historyResponse->json('data.0'))->toBe($reversalResponse->json('data'));
});
