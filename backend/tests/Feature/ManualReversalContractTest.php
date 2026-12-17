<?php

use App\Http\Requests\ReverseInventoryTransactionRequest;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

beforeEach(function () {
    DB::beginTransaction();

    foreach (['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'] as $roleName) {
        Role::query()->firstOrCreate(['role_name' => $roleName]);
    }

    // Test-scoped route harness verifying Sanctum + Policy + FormRequest + API error envelope
    // without exposing an incomplete production reversal endpoint in routes/api.php.
    Route::middleware(['api', 'auth:sanctum'])
        ->post('/api/inventory/transactions/{transactionId}/reverse', function (ReverseInventoryTransactionRequest $request) {
            return response()->json([
                'data' => [
                    'transaction_id' => $request->transactionId(),
                    'validated' => $request->validated(),
                ],
            ]);
        })
        ->can('reverseManual', Inventory::class);
});

afterEach(function () {
    DB::rollBack();
});

function createManualReversalContractTestUser(array $roleNames): User
{
    $user = new User;
    $user->name = 'Manual Reversal Test User';
    $user->email = 'manual-reversal-'.Str::uuid().'@example.test';
    $user->password = 'manual-reversal-test-password';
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

function validManualReversalPayload(array $overrides = []): array
{
    return array_merge([
        'reason' => 'Incorrect stock receipt quantity',
        'idempotency_key' => 'rev-'.Str::uuid(),
    ], $overrides);
}

test('inventory policy reverseManual allows Admin, Manager, and Admin plus Manager only', function (array $roles) {
    $user = createManualReversalContractTestUser($roles);

    expect(Gate::forUser($user)->allows('reverseManual', Inventory::class))->toBeTrue();

    $this->actingAs($user, 'web')
        ->postJson('/api/inventory/transactions/42/reverse', validManualReversalPayload())
        ->assertOk()
        ->assertJsonPath('data.transaction_id', '42');
})->with([
    'Admin' => [['Admin']],
    'Manager' => [['Manager']],
    'Admin + Manager' => [['Admin', 'Manager']],
]);

test('visitor and unauthenticated requests are denied manual reversal access', function () {
    expect(Gate::forUser(null)->allows('reverseManual', Inventory::class))->toBeFalse();

    $this->postJson('/api/inventory/transactions/42/reverse', validManualReversalPayload())
        ->assertUnauthorized()
        ->assertExactJson([
            'error' => [
                'code' => 'UNAUTHENTICATED',
                'message' => 'Authentication required.',
            ],
        ]);
});

test('staff, viewer, customer, empty-role, and invalid role combinations are denied before validation or transaction reads', function (array $roles) {
    $user = createManualReversalContractTestUser($roles);
    $txSelectCount = 0;

    DB::listen(function (QueryExecuted $query) use (&$txSelectCount): void {
        $sql = strtolower($query->sql);
        if (str_starts_with(ltrim($sql), 'select') && str_contains($sql, '`inventory_transactions`')) {
            $txSelectCount++;
        }
    });

    expect(Gate::forUser($user)->allows('reverseManual', Inventory::class))->toBeFalse();

    $this->actingAs($user, 'web')
        ->postJson('/api/inventory/transactions/042/reverse', ['unexpected' => 'field'])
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
    'No roles' => [[]],
    'Staff + Viewer' => [['Staff', 'Viewer']],
    'Admin + Staff' => [['Admin', 'Staff']],
    'Manager + Viewer' => [['Manager', 'Viewer']],
    'Customer + Admin' => [['Customer', 'Admin']],
    'Customer + Manager' => [['Customer', 'Manager']],
    'Admin + Manager + Staff' => [['Admin', 'Manager', 'Staff']],
    'Non-canonical role' => [['SuperAdmin']],
]);

test('inventory policy reverseManual reads current role assignments from the database', function () {
    $user = createManualReversalContractTestUser(['Staff']);
    $user->load('roles');

    expect(Gate::forUser($user)->allows('reverseManual', Inventory::class))->toBeFalse();

    $user->roles()->sync([
        Role::query()->where('role_name', 'Admin')->value('id'),
    ]);

    expect(Gate::forUser($user)->allows('reverseManual', Inventory::class))->toBeTrue();
});

test('manual reversal accepts valid canonical transaction IDs, trimmed reason, verbatim ASCII idempotency_key, and mutates nothing', function (string $transactionId, array $payload, array $expectedValidated) {
    $admin = createManualReversalContractTestUser(['Admin']);

    $category = new Category;
    $category->name = 'Reversal Contract Category '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->name = 'Reversal Contract Product';
    $product->sku = 'REV-CTR-'.Str::upper(Str::random(8));
    $product->category_id = $category->getKey();
    $product->is_active = true;
    $product->save();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = 30;
    $inventory->save();

    $originalTx = new InventoryTransaction;
    $originalTx->inventory_id = $inventory->getKey();
    $originalTx->user_id = $admin->getKey();
    $originalTx->reference_number = 'INV-20261209-'.str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $originalTx->transaction_type = 'Stock In';
    $originalTx->movement_direction = 'IN';
    $originalTx->quantity = 30;
    $originalTx->reason = 'Initial receipt';
    $originalTx->idempotency_key = 'orig-'.Str::uuid();
    $originalTx->save();

    $inventoryCountBefore = DB::table('inventories')->count();
    $txCountBefore = DB::table('inventory_transactions')->count();
    $inventoryRowBefore = (array) DB::table('inventories')->where('id', $inventory->getKey())->first();
    $txRowBefore = (array) DB::table('inventory_transactions')->where('id', $originalTx->getKey())->first();

    $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/transactions/{$transactionId}/reverse", $payload)
        ->assertOk()
        ->assertExactJson([
            'data' => [
                'transaction_id' => $transactionId,
                'validated' => $expectedValidated,
            ],
        ]);

    expect(DB::table('inventories')->count())->toBe($inventoryCountBefore)
        ->and(DB::table('inventory_transactions')->count())->toBe($txCountBefore)
        ->and((array) DB::table('inventories')->where('id', $inventory->getKey())->first())->toBe($inventoryRowBefore)
        ->and((array) DB::table('inventory_transactions')->where('id', $originalTx->getKey())->first())->toBe($txRowBefore);
})->with([
    'minimum canonical ID 1 with trimmed reason' => [
        '1',
        [
            'reason' => '  Incorrect stock receipt quantity  ',
            'idempotency_key' => 'Rev-Key_2026:01 value',
        ],
        [
            'reason' => 'Incorrect stock receipt quantity',
            'idempotency_key' => 'Rev-Key_2026:01 value',
        ],
    ],
    'standard canonical ID 42' => [
        '42',
        [
            'reason' => 'Wrong SKU adjusted',
            'idempotency_key' => 'reverse-transaction-unique-key',
        ],
        [
            'reason' => 'Wrong SKU adjusted',
            'idempotency_key' => 'reverse-transaction-unique-key',
        ],
    ],
    'unsafe-for-JS BIGINT with 500-char reason and 128-char ASCII key' => [
        '9007199254740993',
        [
            'reason' => str_repeat('r', 500),
            'idempotency_key' => str_repeat('R', 128),
        ],
        [
            'reason' => str_repeat('r', 500),
            'idempotency_key' => str_repeat('R', 128),
        ],
    ],
    'maximum unsigned BIGINT 18446744073709551615' => [
        '18446744073709551615',
        [
            'reason' => 'Max BIGINT reversal contract test',
            'idempotency_key' => 'rev-bigint-max-001',
        ],
        [
            'reason' => 'Max BIGINT reversal contract test',
            'idempotency_key' => 'rev-bigint-max-001',
        ],
    ],
]);

test('manual reversal rejects invalid reason, idempotency_key, and unknown body fields with 422 VALIDATION_ERROR', function (array $payload, string $expectedErrorField) {
    $manager = createManualReversalContractTestUser(['Manager']);

    $this->actingAs($manager, 'web')
        ->postJson('/api/inventory/transactions/42/reverse', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure([
            'error' => [
                'code',
                'message',
                'errors' => [$expectedErrorField],
            ],
        ]);
})->with([
    'missing reason' => [array_diff_key(validManualReversalPayload(), ['reason' => true]), 'reason'],
    'null reason' => [validManualReversalPayload(['reason' => null]), 'reason'],
    'non-string reason' => [validManualReversalPayload(['reason' => 12345]), 'reason'],
    'empty reason' => [validManualReversalPayload(['reason' => '']), 'reason'],
    'whitespace-only reason' => [validManualReversalPayload(['reason' => "   \t\n  "]), 'reason'],
    'unicode whitespace-only reason' => [validManualReversalPayload(['reason' => "\u{00A0}\u{00A0}"]), 'reason'],
    'reason exceeding 500 characters' => [validManualReversalPayload(['reason' => str_repeat('a', 501)]), 'reason'],
    'missing idempotency_key' => [array_diff_key(validManualReversalPayload(), ['idempotency_key' => true]), 'idempotency_key'],
    'null idempotency_key' => [validManualReversalPayload(['idempotency_key' => null]), 'idempotency_key'],
    'empty idempotency_key' => [validManualReversalPayload(['idempotency_key' => '']), 'idempotency_key'],
    'whitespace-only idempotency_key' => [validManualReversalPayload(['idempotency_key' => '   ']), 'idempotency_key'],
    'tab-and-newline-only idempotency_key' => [validManualReversalPayload(['idempotency_key' => "\t\n"]), 'idempotency_key'],
    'leading space idempotency_key' => [validManualReversalPayload(['idempotency_key' => ' rev-key-001']), 'idempotency_key'],
    'trailing space idempotency_key' => [validManualReversalPayload(['idempotency_key' => 'rev-key-001 ']), 'idempotency_key'],
    'leading and trailing spaces idempotency_key' => [validManualReversalPayload(['idempotency_key' => '  rev-key-001  ']), 'idempotency_key'],
    'leading tab idempotency_key' => [validManualReversalPayload(['idempotency_key' => "\trev-key-001"]), 'idempotency_key'],
    'trailing newline idempotency_key' => [validManualReversalPayload(['idempotency_key' => "rev-key-001\n"]), 'idempotency_key'],
    'idempotency_key exceeding 128 characters' => [validManualReversalPayload(['idempotency_key' => str_repeat('x', 129)]), 'idempotency_key'],
    'non-ASCII accented idempotency_key' => [validManualReversalPayload(['idempotency_key' => 'rev-café']), 'idempotency_key'],
    'non-ASCII emoji idempotency_key' => [validManualReversalPayload(['idempotency_key' => 'rev-🔑']), 'idempotency_key'],
    'non-string idempotency_key' => [validManualReversalPayload(['idempotency_key' => 98765]), 'idempotency_key'],
    'unknown quantity field' => [validManualReversalPayload(['quantity' => 5]), 'quantity'],
    'unknown transactionId body field' => [validManualReversalPayload(['transactionId' => '42']), 'transactionId'],
    'unknown transaction_id body field' => [validManualReversalPayload(['transaction_id' => '42']), 'transaction_id'],
    'unknown extra field' => [validManualReversalPayload(['unexpected' => 'value']), 'unexpected'],
]);

test('manual reversal rejects malformed or out-of-range transactionId path parameters with 422 VALIDATION_ERROR', function (string $malformedTransactionId) {
    $admin = createManualReversalContractTestUser(['Admin']);

    $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/transactions/{$malformedTransactionId}/reverse", validManualReversalPayload())
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure([
            'error' => [
                'code',
                'message',
                'errors' => ['transactionId'],
            ],
        ]);
})->with([
    'zero' => ['0'],
    'multiple zeros' => ['000'],
    'single leading zero' => ['042'],
    'multiple leading zeros' => ['00042'],
    'negative' => ['-42'],
    'decimal' => ['1.5'],
    'non-numeric' => ['not-a-number'],
    'alphanumeric' => ['12abc'],
    'exceeds unsigned BIGINT max' => ['18446744073709551616'],
]);

test('manual reversal rejects non-JSON request bodies with 422 VALIDATION_ERROR', function () {
    $admin = createManualReversalContractTestUser(['Admin']);

    $this->actingAs($admin, 'web')
        ->post('/api/inventory/transactions/42/reverse', validManualReversalPayload(), [
            'Accept' => 'application/json',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure([
            'error' => [
                'code',
                'message',
                'errors' => ['body'],
            ],
        ]);
});

test('query string reason cannot satisfy missing JSON body reason and JSON body reason takes precedence over query string', function () {
    $admin = createManualReversalContractTestUser(['Admin']);

    // 1. Missing JSON body reason with ?reason=Injected must still fail with 422 VALIDATION_ERROR.
    $this->actingAs($admin, 'web')
        ->postJson('/api/inventory/transactions/42/reverse?reason=Injected', [
            'idempotency_key' => 'rev-query-injection-001',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure([
            'error' => [
                'code',
                'message',
                'errors' => ['reason'],
            ],
        ]);

    // 2. Missing JSON body idempotency_key with ?idempotency_key=Injected must still fail with 422 VALIDATION_ERROR.
    $this->actingAs($admin, 'web')
        ->postJson('/api/inventory/transactions/42/reverse?idempotency_key=Injected', [
            'reason' => 'Valid JSON body reason',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure([
            'error' => [
                'code',
                'message',
                'errors' => ['idempotency_key'],
            ],
        ]);

    // 3. JSON body reason takes precedence over a different query string reason and is trimmed properly.
    $this->actingAs($admin, 'web')
        ->postJson('/api/inventory/transactions/42/reverse?reason=Query+String+Override', [
            'reason' => '  Authoritative JSON reason  ',
            'idempotency_key' => 'rev-query-precedence-001',
        ])
        ->assertOk()
        ->assertExactJson([
            'data' => [
                'transaction_id' => '42',
                'validated' => [
                    'reason' => 'Authoritative JSON reason',
                    'idempotency_key' => 'rev-query-precedence-001',
                ],
            ],
        ]);
});

test('manual reversal rejects empty, malformed, array, and scalar JSON bodies with 422 errors.body', function (string $rawBody) {
    $admin = createManualReversalContractTestUser(['Admin']);

    $this->actingAs($admin, 'web')
        ->call(
            'POST',
            '/api/inventory/transactions/42/reverse',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ],
            $rawBody,
        )
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure([
            'error' => [
                'code',
                'message',
                'errors' => ['body'],
            ],
        ]);
})->with([
    'empty body' => [''],
    'malformed JSON' => ['{"reason":'],
    'JSON array' => ['["Correction reason", "rev-array-key"]'],
    'JSON integer scalar' => ['123'],
    'JSON string scalar' => ['"hello"'],
    'JSON boolean scalar' => ['true'],
    'JSON null scalar' => ['null'],
]);
