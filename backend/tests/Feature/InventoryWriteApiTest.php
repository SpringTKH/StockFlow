<?php

use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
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
});

afterEach(function () {
    DB::rollBack();
});

function createInventoryWriteTestUser(array $roleNames): User
{
    $user = new User;
    $user->name = 'Inventory Write Test User';
    $user->email = 'inv-write-'.Str::uuid().'@example.test';
    $user->password = 'inventory-write-test-password';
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

function createInventoryWriteTestProduct(?int $initialStock = null): Product
{
    $category = new Category;
    $category->name = 'InvWrite Cat '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->category_id = $category->getKey();
    $product->name = 'InvWrite Product '.Str::random(6);
    $product->sku = 'IW-'.strtoupper(Str::random(10));
    $product->is_active = true;
    $product->save();

    if ($initialStock !== null) {
        $inventory = new Inventory;
        $inventory->product_id = $product->getKey();
        $inventory->current_stock = $initialStock;
        $inventory->save();
    }

    return $product;
}

test('production stock adjustment route persists positive and negative adjustments and replays idempotently', function () {
    $admin = createInventoryWriteTestUser(['Admin']);
    $product = createInventoryWriteTestProduct(null);
    $productId = (string) $product->getKey();
    $key1 = 'prod-adj-'.Str::uuid();

    $createResponse = $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/{$productId}/adjustments", [
            'quantity' => 25,
            'reason' => '  Initial stock count  ',
            'idempotency_key' => $key1,
        ]);

    $createResponse->assertCreated()
        ->assertJsonPath('data.inventory.product_id', $productId)
        ->assertJsonPath('data.inventory.current_stock', 25)
        ->assertJsonPath('data.transaction.transaction_type', 'Stock Adjustment')
        ->assertJsonPath('data.transaction.movement_direction', 'IN')
        ->assertJsonPath('data.transaction.quantity', 25)
        ->assertJsonPath('data.transaction.reason', 'Initial stock count')
        ->assertJsonPath('data.transaction.performed_by.id', (string) $admin->getKey())
        ->assertJsonPath('data.transaction.order_id', null)
        ->assertJsonPath('data.transaction.reversal_of_transaction_id', null)
        ->assertJsonPath('data.transaction.restores_transaction_id', null);

    $txId = $createResponse->json('data.transaction.id');
    expect($createResponse->json('data.transaction.reference_number'))
        ->toMatch('/\AINV-\d{8}-\d{6}\z/');

    // Replay same logical request -> 200 OK without duplicating transaction or mutating stock
    $replayResponse = $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/{$productId}/adjustments", [
            'quantity' => 25,
            'reason' => 'Initial stock count',
            'idempotency_key' => $key1,
        ]);

    $replayResponse->assertOk()
        ->assertJsonPath('data.inventory.current_stock', 25)
        ->assertJsonPath('data.transaction.id', $txId);

    expect(InventoryTransaction::query()->where('idempotency_key', $key1)->count())->toBe(1);

    // Negative adjustment succeeds
    $key2 = 'prod-adj-neg-'.Str::uuid();
    $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/{$productId}/adjustments", [
            'quantity' => -10,
            'reason' => 'Damaged units write-off',
            'idempotency_key' => $key2,
        ])
        ->assertCreated()
        ->assertJsonPath('data.inventory.current_stock', 15)
        ->assertJsonPath('data.transaction.movement_direction', 'OUT')
        ->assertJsonPath('data.transaction.quantity', 10);

    // Negative adjustment exceeding stock -> 409 INSUFFICIENT_STOCK
    $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/{$productId}/adjustments", [
            'quantity' => -16,
            'reason' => 'Too much write-off',
            'idempotency_key' => 'prod-adj-insuff-'.Str::uuid(),
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');

    // Non-existent product -> 404 NOT_FOUND
    $this->actingAs($admin, 'web')
        ->postJson('/api/inventory/99999999999999/adjustments', [
            'quantity' => 5,
            'reason' => 'Missing product',
            'idempotency_key' => 'prod-adj-missing-'.Str::uuid(),
        ])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');
});

test('stock adjustment production route enforces Admin and Manager authorization only', function (array $roles, bool $allowed) {
    $user = createInventoryWriteTestUser($roles);
    $product = createInventoryWriteTestProduct(10);

    $response = $this->actingAs($user, 'web')
        ->postJson("/api/inventory/{$product->getKey()}/adjustments", [
            'quantity' => 5,
            'reason' => 'Auth check',
            'idempotency_key' => 'adj-auth-'.Str::uuid(),
        ]);

    if ($allowed) {
        $response->assertCreated();
    } else {
        $response->assertForbidden()
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }
})->with([
    'Admin' => [['Admin'], true],
    'Manager' => [['Manager'], true],
    'Admin + Manager' => [['Admin', 'Manager'], true],
    'Staff' => [['Staff'], false],
    'Viewer' => [['Viewer'], false],
    'Customer' => [['Customer'], false],
    'Empty role' => [[], false],
    'Invalid Admin + Staff' => [['Admin', 'Staff'], false],
]);

test('stock in creates missing inventory row and persists compliant Stock In transaction', function () {
    $staff = createInventoryWriteTestUser(['Staff']);
    $product = createInventoryWriteTestProduct(null);
    $productId = (string) $product->getKey();
    $key = 'stock-in-create-'.Str::uuid();

    expect(Inventory::query()->where('product_id', $product->getKey())->exists())->toBeFalse();

    $response = $this->actingAs($staff, 'web')
        ->postJson("/api/inventory/{$productId}/stock-in", [
            'quantity' => 40,
            'reason' => '  Supplier shipment PO-88  ',
            'idempotency_key' => $key,
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.inventory.product_id', $productId)
        ->assertJsonPath('data.inventory.current_stock', 40)
        ->assertJsonPath('data.transaction.transaction_type', 'Stock In')
        ->assertJsonPath('data.transaction.movement_direction', 'IN')
        ->assertJsonPath('data.transaction.quantity', 40)
        ->assertJsonPath('data.transaction.reason', 'Supplier shipment PO-88')
        ->assertJsonPath('data.transaction.performed_by.id', (string) $staff->getKey())
        ->assertJsonPath('data.transaction.order_id', null)
        ->assertJsonPath('data.transaction.reversal_of_transaction_id', null)
        ->assertJsonPath('data.transaction.restores_transaction_id', null);

    expect($response->json('data.transaction.reference_number'))
        ->toMatch('/\AINV-\d{8}-\d{6}\z/');

    // Increment existing row
    $this->actingAs($staff, 'web')
        ->postJson("/api/inventory/{$productId}/stock-in", [
            'quantity' => 15,
            'reason' => 'Second pallet received',
            'idempotency_key' => 'stock-in-inc-'.Str::uuid(),
        ])
        ->assertCreated()
        ->assertJsonPath('data.inventory.current_stock', 55);
});

test('stock out decrements inventory and rejects negative inventory or absent inventory row with 409 INSUFFICIENT_STOCK', function () {
    $staff = createInventoryWriteTestUser(['Staff']);

    // Product with absent Inventory row -> 409 INSUFFICIENT_STOCK and no row created
    $productNoInv = createInventoryWriteTestProduct(null);
    $this->actingAs($staff, 'web')
        ->postJson("/api/inventory/{$productNoInv->getKey()}/stock-out", [
            'quantity' => 1,
            'reason' => 'Attempt dispatch without stock',
            'idempotency_key' => 'stock-out-absent-'.Str::uuid(),
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');

    expect(Inventory::query()->where('product_id', $productNoInv->getKey())->exists())->toBeFalse();

    // Non-existent Product -> 404 NOT_FOUND
    $this->actingAs($staff, 'web')
        ->postJson('/api/inventory/99999999999998/stock-out', [
            'quantity' => 1,
            'reason' => 'Missing product',
            'idempotency_key' => 'stock-out-404-'.Str::uuid(),
        ])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    // Product with stock -> valid decrement
    $product = createInventoryWriteTestProduct(30);
    $productId = (string) $product->getKey();
    $key = 'stock-out-ok-'.Str::uuid();

    $this->actingAs($staff, 'web')
        ->postJson("/api/inventory/{$productId}/stock-out", [
            'quantity' => 12,
            'reason' => '  Sample display units  ',
            'idempotency_key' => $key,
        ])
        ->assertCreated()
        ->assertJsonPath('data.inventory.current_stock', 18)
        ->assertJsonPath('data.transaction.transaction_type', 'Stock Out')
        ->assertJsonPath('data.transaction.movement_direction', 'OUT')
        ->assertJsonPath('data.transaction.quantity', 12)
        ->assertJsonPath('data.transaction.reason', 'Sample display units')
        ->assertJsonPath('data.transaction.performed_by.id', (string) $staff->getKey())
        ->assertJsonPath('data.transaction.order_id', null)
        ->assertJsonPath('data.transaction.reversal_of_transaction_id', null)
        ->assertJsonPath('data.transaction.restores_transaction_id', null);

    // Attempt decrement exceeding remaining stock (18) -> 409 INSUFFICIENT_STOCK
    $this->actingAs($staff, 'web')
        ->postJson("/api/inventory/{$productId}/stock-out", [
            'quantity' => 19,
            'reason' => 'Exceeds remaining stock',
            'idempotency_key' => 'stock-out-neg-'.Str::uuid(),
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');

    expect(Inventory::query()->where('product_id', $product->getKey())->value('current_stock'))->toBe(18);
});

test('stock in and stock out enforce Admin, Manager, and Staff authorization and deny others', function (array $roles, bool $allowed) {
    $user = createInventoryWriteTestUser($roles);
    $product = createInventoryWriteTestProduct(20);

    $inResponse = $this->actingAs($user, 'web')
        ->postJson("/api/inventory/{$product->getKey()}/stock-in", [
            'quantity' => 5,
            'reason' => 'Auth stock in',
            'idempotency_key' => 'si-auth-'.Str::uuid(),
        ]);

    $outResponse = $this->actingAs($user, 'web')
        ->postJson("/api/inventory/{$product->getKey()}/stock-out", [
            'quantity' => 5,
            'reason' => 'Auth stock out',
            'idempotency_key' => 'so-auth-'.Str::uuid(),
        ]);

    if ($allowed) {
        $inResponse->assertCreated();
        $outResponse->assertCreated();
    } else {
        $inResponse->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
        $outResponse->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
    }
})->with([
    'Admin' => [['Admin'], true],
    'Manager' => [['Manager'], true],
    'Admin + Manager' => [['Admin', 'Manager'], true],
    'Staff' => [['Staff'], true],
    'Viewer' => [['Viewer'], false],
    'Customer' => [['Customer'], false],
    'Empty role' => [[], false],
    'Invalid Staff + Viewer' => [['Staff', 'Viewer'], false],
]);

test('unauthenticated requests to inventory write endpoints return 401 UNAUTHENTICATED', function (string $suffix) {
    $this->postJson("/api/inventory/1/{$suffix}", [
        'quantity' => 5,
        'reason' => 'Unauth attempt',
        'idempotency_key' => 'unauth-'.Str::uuid(),
    ])
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
})->with(['adjustments', 'stock-in', 'stock-out']);

test('stock in and stock out replay identical logical requests and reject conflicting or cross-operation idempotency key reuse', function () {
    $staff = createInventoryWriteTestUser(['Staff']);
    $admin = createInventoryWriteTestUser(['Admin']);
    $product1 = createInventoryWriteTestProduct(20);
    $product2 = createInventoryWriteTestProduct(20);
    $keyIn = 'idemp-in-'.Str::uuid();

    $first = $this->actingAs($staff, 'web')
        ->postJson("/api/inventory/{$product1->getKey()}/stock-in", [
            'quantity' => 10,
            'reason' => 'Inbound delivery',
            'idempotency_key' => $keyIn,
        ])
        ->assertCreated();

    $txId = $first->json('data.transaction.id');

    // Exact replay -> 200 OK, no stock change, no new transaction
    $this->actingAs($staff, 'web')
        ->postJson("/api/inventory/{$product1->getKey()}/stock-in", [
            'quantity' => 10,
            'reason' => '  Inbound delivery  ',
            'idempotency_key' => $keyIn,
        ])
        ->assertOk()
        ->assertJsonPath('data.inventory.current_stock', 30)
        ->assertJsonPath('data.transaction.id', $txId);

    // Different quantity -> 409 IDEMPOTENCY_CONFLICT
    $this->actingAs($staff, 'web')
        ->postJson("/api/inventory/{$product1->getKey()}/stock-in", [
            'quantity' => 11,
            'reason' => 'Inbound delivery',
            'idempotency_key' => $keyIn,
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

    // Different product -> 409 IDEMPOTENCY_CONFLICT
    $this->actingAs($staff, 'web')
        ->postJson("/api/inventory/{$product2->getKey()}/stock-in", [
            'quantity' => 10,
            'reason' => 'Inbound delivery',
            'idempotency_key' => $keyIn,
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

    // Cross-operation collision: Stock In key reused on Stock Out -> 409 IDEMPOTENCY_CONFLICT
    $this->actingAs($staff, 'web')
        ->postJson("/api/inventory/{$product1->getKey()}/stock-out", [
            'quantity' => 10,
            'reason' => 'Inbound delivery',
            'idempotency_key' => $keyIn,
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

    // Cross-operation collision: Stock In key reused on Stock Adjustment -> 409 IDEMPOTENCY_CONFLICT
    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/inventory/{$product1->getKey()}/adjustments", [
            'quantity' => 10,
            'reason' => 'Inbound delivery',
            'idempotency_key' => $keyIn,
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
});

test('Stock In and Stock Out transactions are compatible with ManualReversalService and reversal keys are not misclassified (D-1 guard)', function () {
    $admin = createInventoryWriteTestUser(['Admin']);
    $product = createInventoryWriteTestProduct(20);
    $productId = (string) $product->getKey();

    // 1. Stock In (+15 -> 35)
    $stockInRes = $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/{$productId}/stock-in", [
            'quantity' => 15,
            'reason' => 'Supplier shipment',
            'idempotency_key' => 'rev-compat-in-'.Str::uuid(),
        ])
        ->assertCreated();

    $stockInTxId = $stockInRes->json('data.transaction.id');

    // Reverse Stock In -> retains type 'Stock In', direction 'OUT', stock returns to 20
    $revInKey = 'rev-key-for-in-'.Str::uuid();
    $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/transactions/{$stockInTxId}/reverse", [
            'reason' => 'Duplicate supplier entry',
            'idempotency_key' => $revInKey,
        ])
        ->assertCreated()
        ->assertJsonPath('data.transaction_type', 'Stock In')
        ->assertJsonPath('data.movement_direction', 'OUT')
        ->assertJsonPath('data.quantity', 15)
        ->assertJsonPath('data.reversal_of_transaction_id', $stockInTxId);

    expect(Inventory::query()->where('product_id', $product->getKey())->value('current_stock'))->toBe(20);

    // D-1 guard check: reusing reversal's idempotency_key on Stock Out (same direction OUT, qty 15, reason, actor, product)
    // and on Stock In (same type Stock In, qty 15, reason, actor, product) MUST return 409 IDEMPOTENCY_CONFLICT
    $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/{$productId}/stock-in", [
            'quantity' => 15,
            'reason' => 'Duplicate supplier entry',
            'idempotency_key' => $revInKey,
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

    $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/{$productId}/stock-out", [
            'quantity' => 15,
            'reason' => 'Duplicate supplier entry',
            'idempotency_key' => $revInKey,
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

    // 2. Stock Out (-8 -> 12)
    $stockOutRes = $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/{$productId}/stock-out", [
            'quantity' => 8,
            'reason' => 'Warehouse transfer',
            'idempotency_key' => 'rev-compat-out-'.Str::uuid(),
        ])
        ->assertCreated();

    $stockOutTxId = $stockOutRes->json('data.transaction.id');

    // Reverse Stock Out -> retains type 'Stock Out', direction 'IN', stock returns to 20
    $revOutKey = 'rev-key-for-out-'.Str::uuid();
    $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/transactions/{$stockOutTxId}/reverse", [
            'reason' => 'Cancelled warehouse transfer',
            'idempotency_key' => $revOutKey,
        ])
        ->assertCreated()
        ->assertJsonPath('data.transaction_type', 'Stock Out')
        ->assertJsonPath('data.movement_direction', 'IN')
        ->assertJsonPath('data.quantity', 8)
        ->assertJsonPath('data.reversal_of_transaction_id', $stockOutTxId);

    expect(Inventory::query()->where('product_id', $product->getKey())->value('current_stock'))->toBe(20);

    // D-1 guard check for Stock Out reversal key
    $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/{$productId}/stock-out", [
            'quantity' => 8,
            'reason' => 'Cancelled warehouse transfer',
            'idempotency_key' => $revOutKey,
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

    $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/{$productId}/stock-in", [
            'quantity' => 8,
            'reason' => 'Cancelled warehouse transfer',
            'idempotency_key' => $revOutKey,
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
});

test('stock in and stock out reject invalid quantities, unknown fields, malformed productId, and query-string spoofing', function () {
    $staff = createInventoryWriteTestUser(['Staff']);
    $product = createInventoryWriteTestProduct(10);
    $pid = (string) $product->getKey();

    foreach ([0, -5, 1.5, '5', true, 4294967296] as $invalidQty) {
        $this->actingAs($staff, 'web')
            ->postJson("/api/inventory/{$pid}/stock-in", [
                'quantity' => $invalidQty,
                'reason' => 'Valid reason',
                'idempotency_key' => 'invalid-qty-'.Str::uuid(),
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
    }

    // Unknown field rejected
    $this->actingAs($staff, 'web')
        ->postJson("/api/inventory/{$pid}/stock-out", [
            'quantity' => 2,
            'reason' => 'Valid reason',
            'idempotency_key' => 'unknown-field-'.Str::uuid(),
            'extra' => 'forbidden',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    // Leading-zero productId rejected
    $this->actingAs($staff, 'web')
        ->postJson("/api/inventory/0{$pid}/stock-in", [
            'quantity' => 2,
            'reason' => 'Valid reason',
            'idempotency_key' => 'leading-zero-'.Str::uuid(),
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    // Query string cannot satisfy missing body reason
    $this->actingAs($staff, 'web')
        ->postJson("/api/inventory/{$pid}/stock-in?reason=Injected", [
            'quantity' => 2,
            'idempotency_key' => 'qs-spoof-'.Str::uuid(),
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');
});
