<?php

use App\Http\Requests\StockAdjustmentRequest;
use App\Models\Inventory;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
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
    // without registering a placeholder production route in routes/api.php before Step 3.
    Route::middleware(['api', 'auth:sanctum'])
        ->post('/api/inventory/{productId}/adjustments', function (StockAdjustmentRequest $request) {
            return response()->json([
                'data' => [
                    'product_id' => $request->productId(),
                    'validated' => $request->validated(),
                ],
            ]);
        })
        ->can('adjust', Inventory::class);
});

afterEach(function () {
    DB::rollBack();
});

function createStockAdjustmentContractTestUser(array $roleNames): User
{
    $user = new User;
    $user->name = 'Stock Adjustment Test User';
    $user->email = 'stock-adjust-'.Str::uuid().'@example.test';
    $user->password = 'stock-adjustment-test-password';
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

function validStockAdjustmentPayload(array $overrides = []): array
{
    return array_merge([
        'quantity' => 10,
        'reason' => 'Cycle count reconciliation',
        'idempotency_key' => 'adj-'.Str::uuid(),
    ], $overrides);
}

test('inventory policy adjust allows Admin, Manager, and Admin plus Manager only', function (array $roles) {
    $user = createStockAdjustmentContractTestUser($roles);

    expect(Gate::forUser($user)->allows('adjust', Inventory::class))->toBeTrue();

    $this->actingAs($user, 'web')
        ->postJson('/api/inventory/42/adjustments', validStockAdjustmentPayload())
        ->assertOk()
        ->assertJsonPath('data.product_id', '42')
        ->assertJsonPath('data.validated.quantity', 10);
})->with([
    'Admin' => [['Admin']],
    'Manager' => [['Manager']],
    'Admin + Manager' => [['Admin', 'Manager']],
]);

test('visitor and unauthenticated requests are denied stock adjustment access', function () {
    expect(Gate::forUser(null)->allows('adjust', Inventory::class))->toBeFalse();

    $this->postJson('/api/inventory/42/adjustments', validStockAdjustmentPayload())
        ->assertUnauthorized()
        ->assertExactJson([
            'error' => [
                'code' => 'UNAUTHENTICATED',
                'message' => 'Authentication required.',
            ],
        ]);
});

test('staff, viewer, customer, empty-role, and invalid role combinations are denied stock adjustment access', function (array $roles) {
    $user = createStockAdjustmentContractTestUser($roles);

    expect(Gate::forUser($user)->allows('adjust', Inventory::class))->toBeFalse();

    $this->actingAs($user, 'web')
        ->postJson('/api/inventory/not-a-number/adjustments', ['quantity' => 0])
        ->assertForbidden()
        ->assertExactJson([
            'error' => [
                'code' => 'FORBIDDEN',
                'message' => 'Forbidden.',
            ],
        ]);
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

test('inventory policy adjust reads current role assignments from the database', function () {
    $user = createStockAdjustmentContractTestUser(['Staff']);
    $user->load('roles');

    expect(Gate::forUser($user)->allows('adjust', Inventory::class))->toBeFalse();

    $user->roles()->sync([
        Role::query()->where('role_name', 'Manager')->value('id'),
    ]);

    expect(Gate::forUser($user)->allows('adjust', Inventory::class))->toBeTrue();
});

test('stock adjustment accepts valid positive and negative integer quantities, boundary lengths, and large unsigned BIGINT product IDs without mutating inventory tables', function (string $productId, array $payload, array $expectedValidated) {
    $inventoryCountBefore = DB::table('inventories')->count();
    $transactionCountBefore = DB::table('inventory_transactions')->count();
    $admin = createStockAdjustmentContractTestUser(['Admin']);

    $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/{$productId}/adjustments", $payload)
        ->assertOk()
        ->assertExactJson([
            'data' => [
                'product_id' => $productId,
                'validated' => $expectedValidated,
            ],
        ]);

    expect(DB::table('inventories')->count())->toBe($inventoryCountBefore)
        ->and(DB::table('inventory_transactions')->count())->toBe($transactionCountBefore);
})->with([
    'minimum canonical product ID 1' => [
        '1',
        [
            'quantity' => 1,
            'reason' => 'Single unit adjustment',
            'idempotency_key' => 'adj-min-id-001',
        ],
        [
            'quantity' => 1,
            'reason' => 'Single unit adjustment',
            'idempotency_key' => 'adj-min-id-001',
        ],
    ],
    'positive quantity with trimmed reason' => [
        '42',
        [
            'quantity' => 15,
            'reason' => '  Cycle count found extra units  ',
            'idempotency_key' => 'adj-positive-001',
        ],
        [
            'quantity' => 15,
            'reason' => 'Cycle count found extra units',
            'idempotency_key' => 'adj-positive-001',
        ],
    ],
    'negative quantity' => [
        '42',
        [
            'quantity' => -7,
            'reason' => 'Damaged during inspection',
            'idempotency_key' => 'adj-negative-001',
        ],
        [
            'quantity' => -7,
            'reason' => 'Damaged during inspection',
            'idempotency_key' => 'adj-negative-001',
        ],
    ],
    'max unsigned int positive quantity with max 500-char reason and 128-char ASCII key' => [
        '9007199254740993',
        [
            'quantity' => 4294967295,
            'reason' => str_repeat('a', 500),
            'idempotency_key' => str_repeat('K', 128),
        ],
        [
            'quantity' => 4294967295,
            'reason' => str_repeat('a', 500),
            'idempotency_key' => str_repeat('K', 128),
        ],
    ],
    'max unsigned int negative quantity with max unsigned BIGINT product ID' => [
        '18446744073709551615',
        [
            'quantity' => -4294967295,
            'reason' => 'Maximum negative schema-bound adjustment',
            'idempotency_key' => 'adj-bigint-max-001',
        ],
        [
            'quantity' => -4294967295,
            'reason' => 'Maximum negative schema-bound adjustment',
            'idempotency_key' => 'adj-bigint-max-001',
        ],
    ],
]);

test('stock adjustment rejects invalid quantity, reason, idempotency_key, and unknown fields with 422 VALIDATION_ERROR', function (array $payload, string $expectedErrorField) {
    $manager = createStockAdjustmentContractTestUser(['Manager']);

    $this->actingAs($manager, 'web')
        ->postJson('/api/inventory/42/adjustments', $payload)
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
    'zero quantity' => [validStockAdjustmentPayload(['quantity' => 0]), 'quantity'],
    'missing quantity' => [array_diff_key(validStockAdjustmentPayload(), ['quantity' => true]), 'quantity'],
    'null quantity' => [validStockAdjustmentPayload(['quantity' => null]), 'quantity'],
    'decimal quantity' => [validStockAdjustmentPayload(['quantity' => 1.5]), 'quantity'],
    'negative decimal quantity' => [validStockAdjustmentPayload(['quantity' => -2.25]), 'quantity'],
    'numeric string quantity' => [validStockAdjustmentPayload(['quantity' => '5']), 'quantity'],
    'negative numeric string quantity' => [validStockAdjustmentPayload(['quantity' => '-5']), 'quantity'],
    'non-numeric string quantity' => [validStockAdjustmentPayload(['quantity' => 'abc']), 'quantity'],
    'boolean quantity' => [validStockAdjustmentPayload(['quantity' => true]), 'quantity'],
    'quantity above INT UNSIGNED max' => [validStockAdjustmentPayload(['quantity' => 4294967296]), 'quantity'],
    'quantity below negative INT UNSIGNED max' => [validStockAdjustmentPayload(['quantity' => -4294967296]), 'quantity'],
    'missing reason' => [array_diff_key(validStockAdjustmentPayload(), ['reason' => true]), 'reason'],
    'null reason' => [validStockAdjustmentPayload(['reason' => null]), 'reason'],
    'whitespace-only reason' => [validStockAdjustmentPayload(['reason' => "   \t\n  "]), 'reason'],
    'unicode whitespace-only reason' => [validStockAdjustmentPayload(['reason' => "\u{00A0}\u{00A0}"]), 'reason'],
    'reason exceeding 500 characters' => [validStockAdjustmentPayload(['reason' => str_repeat('r', 501)]), 'reason'],
    'non-string reason' => [validStockAdjustmentPayload(['reason' => 12345]), 'reason'],
    'missing idempotency_key' => [array_diff_key(validStockAdjustmentPayload(), ['idempotency_key' => true]), 'idempotency_key'],
    'null idempotency_key' => [validStockAdjustmentPayload(['idempotency_key' => null]), 'idempotency_key'],
    'whitespace-only idempotency_key' => [validStockAdjustmentPayload(['idempotency_key' => '   ']), 'idempotency_key'],
    'tab-and-newline-only idempotency_key' => [validStockAdjustmentPayload(['idempotency_key' => "\t\n"]), 'idempotency_key'],
    'leading space idempotency_key' => [validStockAdjustmentPayload(['idempotency_key' => ' adj-key-001']), 'idempotency_key'],
    'trailing space idempotency_key' => [validStockAdjustmentPayload(['idempotency_key' => 'adj-key-001 ']), 'idempotency_key'],
    'leading and trailing spaces idempotency_key' => [validStockAdjustmentPayload(['idempotency_key' => '  adj-key-001  ']), 'idempotency_key'],
    'leading tab idempotency_key' => [validStockAdjustmentPayload(['idempotency_key' => "\tadj-key-001"]), 'idempotency_key'],
    'trailing newline idempotency_key' => [validStockAdjustmentPayload(['idempotency_key' => "adj-key-001\n"]), 'idempotency_key'],
    'idempotency_key exceeding 128 characters' => [validStockAdjustmentPayload(['idempotency_key' => str_repeat('x', 129)]), 'idempotency_key'],
    'non-ASCII accented idempotency_key' => [validStockAdjustmentPayload(['idempotency_key' => 'key-café']), 'idempotency_key'],
    'non-ASCII emoji idempotency_key' => [validStockAdjustmentPayload(['idempotency_key' => 'key-🔑']), 'idempotency_key'],
    'non-string idempotency_key' => [validStockAdjustmentPayload(['idempotency_key' => 98765]), 'idempotency_key'],
    'unknown extra field' => [validStockAdjustmentPayload(['unexpected' => 'value']), 'unexpected'],
    'unknown movement_direction field' => [validStockAdjustmentPayload(['movement_direction' => 'IN']), 'movement_direction'],
    'unknown productId body field' => [validStockAdjustmentPayload(['productId' => '42']), 'productId'],
]);

test('stock adjustment rejects float-encoded whole-number quantity in raw JSON', function () {
    $admin = createStockAdjustmentContractTestUser(['Admin']);
    $rawJson = '{"quantity":5.0,"reason":"Cycle count","idempotency_key":"raw-float-001"}';

    $this->actingAs($admin, 'web')
        ->call(
            'POST',
            '/api/inventory/42/adjustments',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ],
            $rawJson,
        )
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure([
            'error' => [
                'code',
                'message',
                'errors' => ['quantity'],
            ],
        ]);
});

test('stock adjustment rejects malformed or out-of-range productId with 422 VALIDATION_ERROR', function (string $malformedProductId) {
    $admin = createStockAdjustmentContractTestUser(['Admin']);

    $this->actingAs($admin, 'web')
        ->postJson("/api/inventory/{$malformedProductId}/adjustments", validStockAdjustmentPayload())
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure([
            'error' => [
                'code',
                'message',
                'errors' => ['productId'],
            ],
        ]);
})->with([
    'non-numeric' => ['not-a-number'],
    'negative' => ['-42'],
    'zero' => ['0'],
    'leading zeros zero' => ['000'],
    'single leading zero' => ['042'],
    'multiple leading zeros' => ['00042'],
    'decimal' => ['1.5'],
    'alphanumeric' => ['12abc'],
    'exceeds unsigned BIGINT max' => ['18446744073709551616'],
]);

test('middleware preserves idempotency_key verbatim while still trimming other fields', function () {
    Route::middleware(['api'])->post('/api/_test/trim-strings-probe', function (Request $request) {
        return response()->json([
            'idempotency_key' => $request->input('idempotency_key'),
            'other_field' => $request->input('other_field'),
        ]);
    });

    $this->postJson('/api/_test/trim-strings-probe', [
        'idempotency_key' => '  raw-key-with-spaces  ',
        'other_field' => '  should-be-trimmed  ',
    ])
        ->assertOk()
        ->assertExactJson([
            'idempotency_key' => '  raw-key-with-spaces  ',
            'other_field' => 'should-be-trimmed',
        ]);

    $admin = createStockAdjustmentContractTestUser(['Admin']);
    $exactValidKey = 'Stock-Adj_Key 2026:01';

    $this->actingAs($admin, 'web')
        ->postJson('/api/inventory/42/adjustments', [
            'quantity' => -10,
            'reason' => '  Damaged goods write-off  ',
            'idempotency_key' => $exactValidKey,
        ])
        ->assertOk()
        ->assertExactJson([
            'data' => [
                'product_id' => '42',
                'validated' => [
                    'quantity' => -10,
                    'reason' => 'Damaged goods write-off',
                    'idempotency_key' => $exactValidKey,
                ],
            ],
        ]);
});

test('stock adjustment rejects non-JSON request bodies with 422 VALIDATION_ERROR', function () {
    $admin = createStockAdjustmentContractTestUser(['Admin']);

    $this->actingAs($admin, 'web')
        ->withHeaders(['Accept' => 'application/json'])
        ->post('/api/inventory/42/adjustments', validStockAdjustmentPayload())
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

test('stock adjustment rejects malformed JSON, JSON arrays, and JSON scalar bodies with 422 VALIDATION_ERROR', function (string $rawBody) {
    $admin = createStockAdjustmentContractTestUser(['Admin']);

    $this->actingAs($admin, 'web')
        ->call(
            'POST',
            '/api/inventory/42/adjustments',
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
    'malformed JSON' => ['{"quantity":'],
    'JSON array' => ['[10, "Cycle count", "adj-array-key"]'],
    'JSON integer scalar' => ['123'],
    'JSON string scalar' => ['"hello"'],
    'JSON boolean scalar' => ['true'],
    'JSON null scalar' => ['null'],
]);

test('query string parameters cannot satisfy missing JSON body reason or idempotency_key', function () {
    $admin = createStockAdjustmentContractTestUser(['Admin']);

    $this->actingAs($admin, 'web')
        ->postJson('/api/inventory/42/adjustments?reason=Injected+from+query', [
            'quantity' => 5,
            'idempotency_key' => 'adj-query-reason-test',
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

    $this->actingAs($admin, 'web')
        ->postJson('/api/inventory/42/adjustments?idempotency_key=injected-query-key', [
            'quantity' => 5,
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
});

test('JSON body reason takes precedence over conflicting query string reason and is trimmed', function () {
    $admin = createStockAdjustmentContractTestUser(['Admin']);

    $this->actingAs($admin, 'web')
        ->postJson('/api/inventory/42/adjustments?reason=Query+override&idempotency_key=query-override-key', [
            'quantity' => 5,
            'reason' => '  JSON body reason wins  ',
            'idempotency_key' => 'json-body-key-wins',
        ])
        ->assertOk()
        ->assertExactJson([
            'data' => [
                'product_id' => '42',
                'validated' => [
                    'quantity' => 5,
                    'reason' => 'JSON body reason wins',
                    'idempotency_key' => 'json-body-key-wins',
                ],
            ],
        ]);
});
