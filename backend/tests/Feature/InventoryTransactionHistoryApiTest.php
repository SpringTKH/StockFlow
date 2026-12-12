<?php

use App\Http\Resources\InventoryTransactionResource;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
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

function createTxHistoryTestUser(array $roleNames, ?string $name = null): User
{
    $user = new User;
    $user->name = $name ?? 'Tx History User '.Str::random(5);
    $user->email = 'tx-history-'.Str::uuid().'@example.test';
    $user->password = 'tx-history-test-password';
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

function createTxHistoryTestProductAndInventory(
    bool $categoryActive = true,
    bool $productActive = true,
    int $currentStock = 25,
): array {
    $category = new Category;
    $category->name = 'Tx History Category '.Str::uuid();
    $category->is_active = $categoryActive;
    $category->save();

    $product = new Product;
    $product->name = 'Tx History Product '.Str::random(6);
    $product->sku = 'TX-HIST-'.Str::upper(Str::random(8));
    $product->description = 'Hidden product description';
    $product->category_id = $category->getKey();
    $product->image_reference = 'products/hidden.png';
    $product->is_active = $productActive;
    $product->save();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = $currentStock;
    $inventory->save();

    return [$product, $inventory];
}

function createTxHistoryRecord(
    Inventory $inventory,
    ?User $actor = null,
    string $transactionType = 'Stock Adjustment',
    string $movementDirection = 'IN',
    int $quantity = 5,
    ?string $reason = 'Test adjustment',
    ?string $referenceNumber = null,
    ?string $idempotencyKey = null,
    ?CarbonImmutable $createdAt = null,
    ?int $reversalOfTransactionId = null,
    ?int $restoresTransactionId = null,
): InventoryTransaction {
    $timestamp = $createdAt ?? CarbonImmutable::now('UTC');

    $transaction = new InventoryTransaction;
    $transaction->inventory_id = $inventory->getKey();
    $transaction->user_id = $actor?->getKey();
    $transaction->reference_number = $referenceNumber
        ?? sprintf('INV-%s-%06d', $timestamp->format('Ymd'), random_int(0, 999999));
    $transaction->transaction_type = $transactionType;
    $transaction->movement_direction = $movementDirection;
    $transaction->quantity = $quantity;
    $transaction->reason = $reason;
    $transaction->idempotency_key = $idempotencyKey;
    $transaction->reversal_of_transaction_id = $reversalOfTransactionId;
    $transaction->restores_transaction_id = $restoresTransactionId;
    $transaction->created_at = $timestamp;
    $transaction->save();

    return $transaction;
}

test('unauthenticated requests to transaction history return 401 UNAUTHENTICATED', function () {
    $this->getJson('/api/inventory/transactions')
        ->assertUnauthorized()
        ->assertExactJson([
            'error' => [
                'code' => 'UNAUTHENTICATED',
                'message' => 'Authentication required.',
            ],
        ]);

    $this->getJson('/api/inventory/transactions?product_id=invalid&unknown=1')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

test('roles with inventory.view ability can access transaction history', function (array $roles) {
    $actor = createTxHistoryTestUser(['Admin']);
    [, $inventory] = createTxHistoryTestProductAndInventory();
    $tx = createTxHistoryRecord($inventory, $actor);
    $viewer = createTxHistoryTestUser($roles);

    $response = $this->actingAs($viewer, 'web')
        ->getJson("/api/inventory/transactions?reference_number={$tx->reference_number}")
        ->assertOk();

    expect($response->json('meta.total'))->toBe(1)
        ->and($response->json('data.0.id'))->toBe((string) $tx->getKey());
})->with([
    'Admin' => [['Admin']],
    'Manager' => [['Manager']],
    'Admin + Manager' => [['Admin', 'Manager']],
    'Staff' => [['Staff']],
    'Viewer' => [['Viewer']],
]);

test('unauthorized roles are denied before query validation or transaction-history reads', function (array $roles) {
    $user = createTxHistoryTestUser($roles);
    $txSelectCount = 0;

    DB::listen(function (QueryExecuted $query) use (&$txSelectCount): void {
        $sql = strtolower($query->sql);
        if (str_starts_with(ltrim($sql), 'select') && str_contains($sql, '`inventory_transactions`')) {
            $txSelectCount++;
        }
    });

    $this->actingAs($user, 'web')
        ->getJson('/api/inventory/transactions?product_id=042&unknown_param=1&date_from=bad-date')
        ->assertForbidden()
        ->assertExactJson([
            'error' => [
                'code' => 'FORBIDDEN',
                'message' => 'Forbidden.',
            ],
        ]);

    expect($txSelectCount)->toBe(0);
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

test('transaction history accepts all valid query parameter formats including canonical max BIGINT product_id and all five transaction types', function (string $queryString) {
    $admin = createTxHistoryTestUser(['Admin']);

    $this->actingAs($admin, 'web')
        ->getJson("/api/inventory/transactions?{$queryString}")
        ->assertOk()
        ->assertJsonStructure([
            'data',
            'meta' => ['current_page', 'per_page', 'total', 'last_page'],
        ]);
})->with([
    'minimum canonical product_id' => ['product_id=1'],
    'max unsigned BIGINT product_id' => ['product_id=18446744073709551615'],
    'type Stock In' => ['transaction_type=Stock+In'],
    'type Stock Out' => ['transaction_type=Stock+Out'],
    'type Stock Adjustment' => ['transaction_type=Stock+Adjustment'],
    'type Sales Deduction' => ['transaction_type=Sales+Deduction'],
    'type Cancellation Restoration' => ['transaction_type=Cancellation+Restoration'],
    'direction IN' => ['movement_direction=IN'],
    'direction OUT' => ['movement_direction=OUT'],
    'valid reference number' => ['reference_number=INV-20261208-000123'],
    'leap-year reference number' => ['reference_number=INV-20240229-999999'],
    'valid UTC date range (single day)' => ['date_from=2026-12-08&date_to=2026-12-08'],
    'leap-year UTC date' => ['date_from=2024-02-29&date_to=2024-03-01'],
    'min per_page' => ['per_page=1'],
    'max per_page' => ['per_page=100'],
]);

test('transaction history rejects invalid query parameters, malformed IDs, invalid reference dates, inverted date ranges, and unknown parameters with 422 VALIDATION_ERROR', function (string $queryString, string $expectedErrorKey) {
    $admin = createTxHistoryTestUser(['Admin']);

    $this->actingAs($admin, 'web')
        ->getJson("/api/inventory/transactions?{$queryString}")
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
    'product_id zero' => ['product_id=0', 'product_id'],
    'product_id leading zeros zero' => ['product_id=000', 'product_id'],
    'product_id single leading zero' => ['product_id=042', 'product_id'],
    'product_id multiple leading zeros' => ['product_id=00042', 'product_id'],
    'product_id negative' => ['product_id=-5', 'product_id'],
    'product_id non-numeric' => ['product_id=abc', 'product_id'],
    'product_id decimal' => ['product_id=1.5', 'product_id'],
    'product_id BIGINT overflow' => ['product_id=18446744073709551616', 'product_id'],
    'product_id empty' => ['product_id=', 'product_id'],
    'invalid transaction_type' => ['transaction_type=Reversal', 'transaction_type'],
    'lowercase transaction_type' => ['transaction_type=stock+in', 'transaction_type'],
    'empty transaction_type' => ['transaction_type=', 'transaction_type'],
    'lowercase movement_direction' => ['movement_direction=in', 'movement_direction'],
    'invalid movement_direction' => ['movement_direction=BOTH', 'movement_direction'],
    'empty movement_direction' => ['movement_direction=', 'movement_direction'],
    'partial reference_number' => ['reference_number=INV-20261208', 'reference_number'],
    'lowercase reference_number' => ['reference_number=inv-20261208-000001', 'reference_number'],
    'short suffix reference_number' => ['reference_number=INV-20261208-12345', 'reference_number'],
    'non-leap Feb 29 reference_number' => ['reference_number=INV-20260229-000001', 'reference_number'],
    'Feb 30 reference_number' => ['reference_number=INV-20260230-000001', 'reference_number'],
    'month 13 reference_number' => ['reference_number=INV-20261301-000001', 'reference_number'],
    'month 00 reference_number' => ['reference_number=INV-20260010-000001', 'reference_number'],
    'empty reference_number' => ['reference_number=', 'reference_number'],
    'invalid date_from format' => ['date_from=2026-1-5', 'date_from'],
    'datetime string in date_from' => ['date_from=2026-12-08T00:00:00Z', 'date_from'],
    'impossible calendar date_from' => ['date_from=2026-02-29', 'date_from'],
    'impossible calendar date_to' => ['date_to=2026-04-31', 'date_to'],
    'date_from later than date_to' => ['date_from=2026-12-09&date_to=2026-12-08', 'date_to'],
    'per_page zero' => ['per_page=0', 'per_page'],
    'per_page negative' => ['per_page=-5', 'per_page'],
    'per_page above 100' => ['per_page=101', 'per_page'],
    'per_page non-integer' => ['per_page=abc', 'per_page'],
    'per_page empty' => ['per_page=', 'per_page'],
    'page zero' => ['page=0', 'page'],
    'page negative' => ['page=-1', 'page'],
    'page non-integer' => ['page=abc', 'page'],
    'page decimal' => ['page=1.5', 'page'],
    'page empty' => ['page=', 'page'],
    'unknown search parameter' => ['search=scanner', 'search'],
    'unknown sort parameter' => ['sort=asc', 'sort'],
    'unknown user_id parameter' => ['user_id=1', 'user_id'],
    'unknown order_id parameter' => ['order_id=1', 'order_id'],
]);

test('filters work independently and combine with AND, including full UTC day bounds and exact reference matching', function () {
    $actor = createTxHistoryTestUser(['Manager'], 'Warehouse Manager');
    [$productA, $inventoryA] = createTxHistoryTestProductAndInventory();
    [$productB, $inventoryB] = createTxHistoryTestProductAndInventory();

    // Use a dedicated historical UTC date window isolated from other rows.
    $beforeWindow = createTxHistoryRecord(
        $inventoryA,
        $actor,
        transactionType: 'Stock In',
        movementDirection: 'IN',
        quantity: 10,
        referenceNumber: 'INV-20210309-100001',
        createdAt: CarbonImmutable::parse('2021-03-09 23:59:59.999999', 'UTC'),
    );
    $startBoundary = createTxHistoryRecord(
        $inventoryA,
        $actor,
        transactionType: 'Stock Adjustment',
        movementDirection: 'OUT',
        quantity: 3,
        referenceNumber: 'INV-20210310-100002',
        createdAt: CarbonImmutable::parse('2021-03-10 00:00:00.000000', 'UTC'),
    );
    $endBoundary = createTxHistoryRecord(
        $inventoryA,
        $actor,
        transactionType: 'Stock Out',
        movementDirection: 'OUT',
        quantity: 4,
        referenceNumber: 'INV-20210311-100003',
        createdAt: CarbonImmutable::parse('2021-03-11 23:59:59.999999', 'UTC'),
    );
    $afterWindow = createTxHistoryRecord(
        $inventoryA,
        $actor,
        transactionType: 'Stock In',
        movementDirection: 'IN',
        quantity: 8,
        referenceNumber: 'INV-20210312-100004',
        createdAt: CarbonImmutable::parse('2021-03-12 00:00:00.000000', 'UTC'),
    );
    $otherProductTx = createTxHistoryRecord(
        $inventoryB,
        $actor,
        transactionType: 'Stock Adjustment',
        movementDirection: 'OUT',
        quantity: 2,
        referenceNumber: 'INV-20210310-100005',
        createdAt: CarbonImmutable::parse('2021-03-10 12:00:00.000000', 'UTC'),
    );

    $staff = createTxHistoryTestUser(['Staff']);
    $this->actingAs($staff, 'web');

    // product_id filter
    $byProduct = $this->getJson("/api/inventory/transactions?product_id={$productB->getKey()}")
        ->assertOk();
    expect(array_column($byProduct->json('data'), 'id'))->toBe([(string) $otherProductTx->getKey()]);

    // transaction_type filter scoped to date window
    $byType = $this->getJson('/api/inventory/transactions?date_from=2021-03-09&date_to=2021-03-12&transaction_type=Stock+Out')
        ->assertOk();
    expect(array_column($byType->json('data'), 'id'))->toBe([(string) $endBoundary->getKey()]);

    // movement_direction filter scoped to productA & window
    $byDirection = $this->getJson("/api/inventory/transactions?product_id={$productA->getKey()}&date_from=2021-03-09&date_to=2021-03-12&movement_direction=IN")
        ->assertOk();
    expect(array_column($byDirection->json('data'), 'id'))->toBe([
        (string) $afterWindow->getKey(),
        (string) $beforeWindow->getKey(),
    ]);

    // reference_number exact match (matching and non-matching valid reference)
    $byReference = $this->getJson('/api/inventory/transactions?reference_number=INV-20210310-100002')
        ->assertOk();
    expect(array_column($byReference->json('data'), 'id'))->toBe([(string) $startBoundary->getKey()]);

    $byMissingReference = $this->getJson('/api/inventory/transactions?reference_number=INV-20210310-999999')
        ->assertOk();
    expect($byMissingReference->json('data'))->toBe([])
        ->and($byMissingReference->json('meta.total'))->toBe(0);

    // date_from & date_to exact UTC microsecond boundaries (inclusive start & end, exclusive neighbors)
    $byDateWindow = $this->getJson("/api/inventory/transactions?product_id={$productA->getKey()}&date_from=2021-03-10&date_to=2021-03-11")
        ->assertOk();
    expect(array_column($byDateWindow->json('data'), 'id'))->toBe([
        (string) $endBoundary->getKey(),
        (string) $startBoundary->getKey(),
    ]);

    // Combined AND filters (product_id + transaction_type + movement_direction + date_from + date_to)
    $combined = $this->getJson(
        "/api/inventory/transactions?product_id={$productA->getKey()}&transaction_type=Stock+Adjustment&movement_direction=OUT&date_from=2021-03-10&date_to=2021-03-10"
    )->assertOk();
    expect(array_column($combined->json('data'), 'id'))->toBe([(string) $startBoundary->getKey()]);

    // Nonexistent valid product_id returns 200 with empty collection
    $nonexistentProduct = $this->getJson('/api/inventory/transactions?product_id=999999999999999999')
        ->assertOk();
    expect($nonexistentProduct->json())->toBe([
        'data' => [],
        'meta' => [
            'current_page' => 1,
            'per_page' => 20,
            'total' => 0,
            'last_page' => 1,
        ],
    ]);
});

test('results are ordered by created_at DESC then id DESC, support pagination, preserve out-of-range page, and avoid N+1 queries', function () {
    $actor = createTxHistoryTestUser(['Admin']);
    [$product, $inventory] = createTxHistoryTestProductAndInventory();

    // Two transactions sharing the exact same UTC microsecond timestamp to verify id DESC tie-breaker.
    $sameTimestamp = CarbonImmutable::parse('2022-05-15 10:00:00.123456', 'UTC');
    $older = createTxHistoryRecord($inventory, $actor, createdAt: CarbonImmutable::parse('2022-05-15 09:59:59.999999', 'UTC'));
    $tieLowerId = createTxHistoryRecord($inventory, $actor, createdAt: $sameTimestamp);
    $tieHigherId = createTxHistoryRecord($inventory, $actor, createdAt: $sameTimestamp);
    $newest = createTxHistoryRecord($inventory, $actor, createdAt: CarbonImmutable::parse('2022-05-15 10:00:00.123457', 'UTC'));

    // Add 20 more rows on the same product so total = 24 (> default per_page 20).
    for ($i = 1; $i <= 20; $i++) {
        createTxHistoryRecord(
            $inventory,
            $actor,
            createdAt: CarbonImmutable::parse('2022-05-14 08:00:00.000000', 'UTC')->addSeconds($i),
        );
    }

    $viewer = createTxHistoryTestUser(['Viewer']);
    $this->actingAs($viewer, 'web');

    $selectQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$selectQueries): void {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $selectQueries[] = $query->sql;
        }
    });

    $defaultPage = $this->getJson("/api/inventory/transactions?product_id={$product->getKey()}")
        ->assertOk();

    // Constant eager-loading query count (auth/role + count + txs + inventories + products + users)
    expect(count($selectQueries))->toBeLessThanOrEqual(8)
        ->and($defaultPage->json('meta'))->toBe([
            'current_page' => 1,
            'per_page' => 20,
            'total' => 24,
            'last_page' => 2,
        ])
        ->and(count($defaultPage->json('data')))->toBe(20)
        ->and(array_slice(array_column($defaultPage->json('data'), 'id'), 0, 4))->toBe([
            (string) $newest->getKey(),
            (string) $tieHigherId->getKey(),
            (string) $tieLowerId->getKey(),
            (string) $older->getKey(),
        ]);

    // Custom per_page and page 2
    $customPage = $this->getJson("/api/inventory/transactions?product_id={$product->getKey()}&page=2&per_page=5")
        ->assertOk();
    expect($customPage->json('meta'))->toBe([
        'current_page' => 2,
        'per_page' => 5,
        'total' => 24,
        'last_page' => 5,
    ])
        ->and(count($customPage->json('data')))->toBe(5);

    // Maximum per_page = 100
    $maxPage = $this->getJson("/api/inventory/transactions?product_id={$product->getKey()}&per_page=100")
        ->assertOk();
    expect($maxPage->json('meta.per_page'))->toBe(100)
        ->and(count($maxPage->json('data')))->toBe(24);

    // Page beyond last_page preserves requested current_page (does not reset to 1)
    $beyondLastPage = $this->getJson("/api/inventory/transactions?product_id={$product->getKey()}&page=9&per_page=10")
        ->assertOk();
    expect($beyondLastPage->json())->toBe([
        'data' => [],
        'meta' => [
            'current_page' => 9,
            'per_page' => 10,
            'total' => 24,
            'last_page' => 3,
        ],
    ]);
});

test('response serialization returns exact approved fields, UTC microsecond timestamps, nullable fields, BIGINT strings, and omits restricted data', function () {
    $actor = createTxHistoryTestUser(['Admin'], 'Operations Admin');
    [$product, $inventory] = createTxHistoryTestProductAndInventory(currentStock: 88);

    DB::table('product_prices')->insert([
        'product_id' => $product->getKey(),
        'currency_code' => 'MYR',
        'selling_price' => '150.00',
        'cost_price' => '75.00',
        'price_version' => 1,
    ]);

    $originalTx = createTxHistoryRecord(
        $inventory,
        $actor,
        transactionType: 'Stock Adjustment',
        movementDirection: 'IN',
        quantity: 12,
        reason: 'Cycle count adjustment',
        referenceNumber: 'INV-20230701-111111',
        idempotencyKey: 'secret-idempotency-key-001',
        createdAt: CarbonImmutable::parse('2023-07-01 05:06:07.123456', 'UTC'),
    );

    $reversalTx = createTxHistoryRecord(
        $inventory,
        null,
        transactionType: 'Stock Adjustment',
        movementDirection: 'OUT',
        quantity: 12,
        reason: null,
        referenceNumber: 'INV-20230701-222222',
        idempotencyKey: null,
        createdAt: CarbonImmutable::parse('2023-07-01 05:07:00.000000', 'UTC'),
        reversalOfTransactionId: (int) $originalTx->getKey(),
    );

    $viewer = createTxHistoryTestUser(['Viewer']);

    $response = $this->actingAs($viewer, 'web')
        ->getJson("/api/inventory/transactions?product_id={$product->getKey()}")
        ->assertOk();

    $items = $response->json('data');
    expect($items)->toHaveCount(2);

    // First item (newest): reversalTx with null performed_by and null reason
    $first = $items[0];
    expect(array_keys($first))->toBe([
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
        ->and($first['id'])->toBe((string) $reversalTx->getKey())
        ->and($first['inventory_id'])->toBe((string) $inventory->getKey())
        ->and($first['product_id'])->toBe((string) $product->getKey())
        ->and($first['product'])->toBe([
            'id' => (string) $product->getKey(),
            'name' => $product->name,
            'sku' => $product->sku,
            'is_active' => true,
        ])
        ->and($first['reference_number'])->toBe('INV-20230701-222222')
        ->and($first['transaction_type'])->toBe('Stock Adjustment')
        ->and($first['movement_direction'])->toBe('OUT')
        ->and($first['quantity'])->toBe(12)
        ->and($first['reason'])->toBeNull()
        ->and($first['performed_by'])->toBeNull()
        ->and($first['order_id'])->toBeNull()
        ->and($first['reversal_of_transaction_id'])->toBe((string) $originalTx->getKey())
        ->and($first['restores_transaction_id'])->toBeNull()
        ->and($first['created_at'])->toBe('2023-07-01T05:07:00.000000Z');

    // Second item: originalTx with populated performed_by and hidden idempotency_key
    $second = $items[1];
    expect($second['performed_by'])->toBe([
        'id' => (string) $actor->getKey(),
        'name' => 'Operations Admin',
    ])
        ->and($second['reason'])->toBe('Cycle count adjustment')
        ->and($second['created_at'])->toBe('2023-07-01T05:06:07.123456Z')
        ->and($second)->not->toHaveKey('idempotency_key')
        ->and($second)->not->toHaveKey('previous_stock')
        ->and($second)->not->toHaveKey('resulting_stock')
        ->and($second)->not->toHaveKey('current_stock')
        ->and($second)->not->toHaveKey('availability_status')
        ->and($second)->not->toHaveKey('available_stock')
        ->and($second)->not->toHaveKey('selling_price')
        ->and($second)->not->toHaveKey('selling_prices')
        ->and($second)->not->toHaveKey('cost_price')
        ->and($second)->not->toHaveKey('prices')
        ->and($second['performed_by'])->not->toHaveKey('email')
        ->and($second['performed_by'])->not->toHaveKey('account_country')
        ->and($second['performed_by'])->not->toHaveKey('roles')
        ->and($second['product'])->not->toHaveKey('description')
        ->and($second['product'])->not->toHaveKey('image_reference')
        ->and($second['product'])->not->toHaveKey('selling_prices')
        ->and($second['product'])->not->toHaveKey('cost_price')
        ->and($response->getContent())->not->toContain('secret-idempotency-key-001');

    // Direct Resource serialization check for large unsigned BIGINT IDs beyond JS MAX_SAFE_INTEGER
    $bigProduct = new Product;
    $bigProduct->setRawAttributes([
        'id' => '9007199254740995',
        'name' => 'BigInt Product',
        'sku' => 'BIG-001',
        'is_active' => 1,
    ], true);

    $bigInventory = new Inventory;
    $bigInventory->setRawAttributes([
        'id' => '9007199254740993',
        'product_id' => '9007199254740995',
        'current_stock' => 10,
    ], true);
    $bigInventory->setRelation('product', $bigProduct);

    $bigUser = new User;
    $bigUser->setRawAttributes([
        'id' => '9007199254740999',
        'name' => 'BigInt User',
    ], true);

    $bigTx = new InventoryTransaction;
    $bigTx->setRawAttributes([
        'id' => '9007199254741001',
        'inventory_id' => '9007199254740993',
        'user_id' => '9007199254740999',
        'order_id' => '18446744073709551615',
        'reference_number' => 'INV-20261208-000999',
        'transaction_type' => 'Cancellation Restoration',
        'movement_direction' => 'IN',
        'quantity' => 4,
        'reason' => null,
        'reversal_of_transaction_id' => null,
        'restores_transaction_id' => '18446744073709551614',
        'created_at' => '2026-12-08 11:22:33.040500',
    ], true);
    $bigTx->setRelation('inventory', $bigInventory);
    $bigTx->setRelation('user', $bigUser);

    $bigResponse = (new InventoryTransactionResource($bigTx))->response();
    expect($bigResponse->getContent())
        ->toContain('"id":"9007199254741001"')
        ->toContain('"inventory_id":"9007199254740993"')
        ->toContain('"product_id":"9007199254740995"')
        ->toContain('"order_id":"18446744073709551615"')
        ->toContain('"restores_transaction_id":"18446744073709551614"')
        ->toContain('"created_at":"2026-12-08T11:22:33.040500Z"');
});

test('transaction history is strictly read-only and preserves visibility for archived products and categories', function () {
    $actor = createTxHistoryTestUser(['Admin']);
    [$archivedProduct, $archivedInventory] = createTxHistoryTestProductAndInventory(
        categoryActive: false,
        productActive: false,
        currentStock: 17,
    );
    $archivedTx = createTxHistoryRecord($archivedInventory, $actor, quantity: 17, reason: 'Archived product audit');

    // Create a Product with NO inventory row to verify filtering by it does not create an inventory row.
    $category = new Category;
    $category->name = 'No Inventory Category '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $productWithoutInventory = new Product;
    $productWithoutInventory->name = 'Product Without Inventory';
    $productWithoutInventory->sku = 'NO-INV-'.Str::upper(Str::random(8));
    $productWithoutInventory->category_id = $category->getKey();
    $productWithoutInventory->is_active = true;
    $productWithoutInventory->save();

    $inventoryCountBefore = DB::table('inventories')->count();
    $txCountBefore = DB::table('inventory_transactions')->count();
    $inventoryRowBefore = (array) DB::table('inventories')->where('id', $archivedInventory->getKey())->first();
    $txRowBefore = (array) DB::table('inventory_transactions')->where('id', $archivedTx->getKey())->first();

    $manager = createTxHistoryTestUser(['Manager']);
    $this->actingAs($manager, 'web');

    // Archived product in archived category remains visible
    $archivedResponse = $this->getJson("/api/inventory/transactions?product_id={$archivedProduct->getKey()}")
        ->assertOk();
    expect($archivedResponse->json('data'))->toHaveCount(1)
        ->and($archivedResponse->json('data.0.id'))->toBe((string) $archivedTx->getKey())
        ->and($archivedResponse->json('data.0.product.is_active'))->toBeFalse();

    // Filtering by a Product with no Inventory returns 200 empty and creates no Inventory row
    $missingInvResponse = $this->getJson("/api/inventory/transactions?product_id={$productWithoutInventory->getKey()}")
        ->assertOk();
    expect($missingInvResponse->json('data'))->toBe([])
        ->and($missingInvResponse->json('meta.total'))->toBe(0);

    expect(DB::table('inventories')->count())->toBe($inventoryCountBefore)
        ->and(DB::table('inventory_transactions')->count())->toBe($txCountBefore)
        ->and((array) DB::table('inventories')->where('id', $archivedInventory->getKey())->first())->toBe($inventoryRowBefore)
        ->and((array) DB::table('inventory_transactions')->where('id', $archivedTx->getKey())->first())->toBe($txRowBefore);

    $this->assertDatabaseMissing('inventories', [
        'product_id' => $productWithoutInventory->getKey(),
    ]);
});
