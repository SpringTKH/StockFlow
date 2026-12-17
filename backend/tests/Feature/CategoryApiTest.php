<?php

use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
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

function createCategoryApiTestUser(string|array $roleNames): User
{
    $user = User::query()->create([
        'name' => 'Category API Test User',
        'email' => 'category-api-'.Str::uuid().'@example.test',
        'password' => 'category-api-test-password',
    ]);

    $roleNames = is_array($roleNames) ? $roleNames : [$roleNames];
    $roleIds = Role::query()
        ->whereIn('role_name', $roleNames)
        ->orderBy('id')
        ->pluck('id')
        ->all();

    $user->roles()->sync($roleIds);

    return $user;
}

function createCategoryApiTestCategory(bool $isActive, ?string $name = null): Category
{
    $category = new Category;
    $category->name = $name ?? 'Category API '.Str::uuid();
    $category->is_active = $isActive;
    $category->save();

    return $category;
}

function findCategoryApiItem(array $items, int|string $categoryId): ?array
{
    foreach ($items as $item) {
        if ((string) $item['id'] === (string) $categoryId) {
            return $item;
        }
    }

    return null;
}

test('Visitors can list active Categories and view only active Category details', function () {
    $activeCategory = createCategoryApiTestCategory(true, 'Visitor-visible');
    $archivedCategory = createCategoryApiTestCategory(false, 'Visitor-hidden');

    $list = $this->getJson('/api/categories')->assertOk();
    $items = $list->json('data');

    expect(array_keys($list->json()))->toBe(['data']);

    expect(findCategoryApiItem($items, $activeCategory->getKey()))
        ->toBe(['id' => $activeCategory->getKey(), 'name' => 'Visitor-visible'])
        ->and(findCategoryApiItem($items, $archivedCategory->getKey()))
        ->toBeNull();

    $this->getJson("/api/categories/{$activeCategory->getKey()}")
        ->assertOk()
        ->assertExactJson([
            'data' => [
                'id' => $activeCategory->getKey(),
                'name' => 'Visitor-visible',
            ],
        ]);

    $this->getJson("/api/categories/{$archivedCategory->getKey()}")
        ->assertNotFound()
        ->assertExactJson([
            'error' => [
                'code' => 'NOT_FOUND',
                'message' => 'The requested category was not found.',
            ],
        ]);
});

test('Customers see active Categories only and receive public fields', function () {
    $activeCategory = createCategoryApiTestCategory(true, 'Customer-visible');
    $archivedCategory = createCategoryApiTestCategory(false, 'Customer-hidden');
    $customer = createCategoryApiTestUser('Customer');

    $list = $this->actingAs($customer, 'web')
        ->getJson('/api/categories')
        ->assertOk();
    $items = $list->json('data');

    expect(findCategoryApiItem($items, $activeCategory->getKey()))
        ->toBe(['id' => $activeCategory->getKey(), 'name' => 'Customer-visible'])
        ->and(findCategoryApiItem($items, $archivedCategory->getKey()))
        ->toBeNull();

    $this->actingAs($customer, 'web')
        ->getJson("/api/categories/{$activeCategory->getKey()}")
        ->assertOk()
        ->assertExactJson([
            'data' => [
                'id' => $activeCategory->getKey(),
                'name' => 'Customer-visible',
            ],
        ]);

    $this->actingAs($customer, 'web')
        ->getJson("/api/categories/{$archivedCategory->getKey()}")
        ->assertNotFound();
});

test('users with invalid role sets receive only visitor-visible Category reads', function () {
    $activeCategory = createCategoryApiTestCategory(true, 'Invalid-role-visible');
    $archivedCategory = createCategoryApiTestCategory(false, 'Invalid-role-hidden');

    $visitorList = $this->getJson('/api/categories')->assertOk();
    $visitorDetail = $this->getJson("/api/categories/{$activeCategory->getKey()}")
        ->assertOk();
    $this->getJson("/api/categories/{$archivedCategory->getKey()}")
        ->assertNotFound();

    $user = createCategoryApiTestUser(['Admin', 'Staff']);

    $this->actingAs($user, 'web')
        ->getJson('/api/categories')
        ->assertOk()
        ->assertExactJson($visitorList->json());
    $this->actingAs($user, 'web')
        ->getJson("/api/categories/{$activeCategory->getKey()}")
        ->assertOk()
        ->assertExactJson($visitorDetail->json());
    $this->actingAs($user, 'web')
        ->getJson("/api/categories/{$archivedCategory->getKey()}")
        ->assertNotFound();

    $this->actingAs($user, 'web')
        ->postJson('/api/categories', ['name' => 'Forbidden Category'])
        ->assertForbidden();
    $this->actingAs($user, 'web')
        ->putJson("/api/categories/{$activeCategory->getKey()}", ['name' => 'Changed'])
        ->assertForbidden();
    $this->actingAs($user, 'web')
        ->patchJson("/api/categories/{$activeCategory->getKey()}/archive")
        ->assertForbidden();
    $this->actingAs($user, 'web')
        ->patchJson("/api/categories/{$archivedCategory->getKey()}/reactivate")
        ->assertForbidden();

    expect($activeCategory->fresh()->name)->toBe('Invalid-role-visible')
        ->and($activeCategory->fresh()->is_active)->toBeTrue()
        ->and($archivedCategory->fresh()->name)->toBe('Invalid-role-hidden')
        ->and($archivedCategory->fresh()->is_active)->toBeFalse();
});

test('authenticated users without roles receive Visitor reads and 403 for Category writes', function () {
    $activeCategory = createCategoryApiTestCategory(true, 'Empty-role-visible');
    $archivedCategory = createCategoryApiTestCategory(false, 'Empty-role-hidden');
    $user = createCategoryApiTestUser([]);
    $requestedName = 'Forbidden empty-role Category '.Str::uuid();

    $list = $this->actingAs($user, 'web')
        ->getJson('/api/categories')
        ->assertOk();

    expect(findCategoryApiItem($list->json('data'), $activeCategory->getKey()))
        ->toBe(['id' => $activeCategory->getKey(), 'name' => 'Empty-role-visible'])
        ->and(findCategoryApiItem($list->json('data'), $archivedCategory->getKey()))
        ->toBeNull();

    $this->actingAs($user, 'web')
        ->getJson("/api/categories/{$activeCategory->getKey()}")
        ->assertExactJson([
            'data' => [
                'id' => $activeCategory->getKey(),
                'name' => 'Empty-role-visible',
            ],
        ]);
    $this->actingAs($user, 'web')
        ->getJson("/api/categories/{$archivedCategory->getKey()}")
        ->assertNotFound();
    $this->actingAs($user, 'web')
        ->postJson('/api/categories', ['name' => $requestedName])
        ->assertForbidden()
        ->assertExactJson([
            'error' => [
                'code' => 'FORBIDDEN',
                'message' => 'Forbidden.',
            ],
        ]);

    expect($user->fresh()->roles()->exists())->toBeFalse()
        ->and(Category::query()->where('name', $requestedName)->exists())->toBeFalse();
});

test('internal roles see archived Categories and receive only internal fields', function (string $roleName) {
    $activeCategory = createCategoryApiTestCategory(true, 'Internal-active');
    $archivedCategory = createCategoryApiTestCategory(false, 'Internal-archived');
    $user = createCategoryApiTestUser($roleName);

    $list = $this->actingAs($user, 'web')
        ->getJson('/api/categories')
        ->assertOk();
    $items = $list->json('data');

    expect(findCategoryApiItem($items, $activeCategory->getKey()))
        ->toBe([
            'id' => $activeCategory->getKey(),
            'name' => 'Internal-active',
            'is_active' => true,
        ])
        ->and(findCategoryApiItem($items, $archivedCategory->getKey()))
        ->toBe([
            'id' => $archivedCategory->getKey(),
            'name' => 'Internal-archived',
            'is_active' => false,
        ]);

    $this->actingAs($user, 'web')
        ->getJson("/api/categories/{$archivedCategory->getKey()}")
        ->assertOk()
        ->assertExactJson([
            'data' => [
                'id' => $archivedCategory->getKey(),
                'name' => 'Internal-archived',
                'is_active' => false,
            ],
        ]);
})->with(['Admin', 'Manager', 'Staff', 'Viewer']);

test('only Admin and Manager can modify Categories', function (string $roleName, bool $canManage) {
    $category = createCategoryApiTestCategory(true);
    $archivedCategory = createCategoryApiTestCategory(false);
    $user = createCategoryApiTestUser($roleName);

    $this->postJson('/api/categories', ['name' => 'Unauthenticated'])
        ->assertUnauthorized();
    $this->patchJson("/api/categories/{$category->getKey()}/archive")
        ->assertUnauthorized();

    $response = $this->actingAs($user, 'web')
        ->postJson('/api/categories', ['name' => 'Permission check']);

    if ($canManage) {
        $response->assertCreated();
    } else {
        $response->assertForbidden()
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }

    $this->actingAs($user, 'web')
        ->putJson("/api/categories/{$category->getKey()}", ['name' => 'Permission update'])
        ->assertStatus($canManage ? 200 : 403);

    $this->actingAs($user, 'web')
        ->patchJson("/api/categories/{$category->getKey()}/archive")
        ->assertStatus($canManage ? 200 : 403);

    $this->actingAs($user, 'web')
        ->patchJson("/api/categories/{$archivedCategory->getKey()}/reactivate")
        ->assertStatus($canManage ? 200 : 403);
})->with([
    'Admin' => ['Admin', true],
    'Manager' => ['Manager', true],
    'Staff' => ['Staff', false],
    'Viewer' => ['Viewer', false],
    'Customer' => ['Customer', false],
]);

test('unapproved role combinations cannot manage Categories', function () {
    $user = createCategoryApiTestUser(['Admin', 'Staff']);
    $category = createCategoryApiTestCategory(true);
    $archivedCategory = createCategoryApiTestCategory(false);

    $this->actingAs($user, 'web')
        ->postJson('/api/categories', ['name' => 'Invalid role set'])
        ->assertForbidden();
    $this->actingAs($user, 'web')
        ->putJson("/api/categories/{$category->getKey()}", ['name' => 'Changed'])
        ->assertForbidden();
    $this->actingAs($user, 'web')
        ->patchJson("/api/categories/{$category->getKey()}/archive")
        ->assertForbidden();
    $this->actingAs($user, 'web')
        ->patchJson("/api/categories/{$archivedCategory->getKey()}/reactivate")
        ->assertForbidden();

    expect($category->fresh()->is_active)->toBeTrue()
        ->and($archivedCategory->fresh()->is_active)->toBeFalse();
});

test('creating a Category trims the name and defaults it to Active', function () {
    $admin = createCategoryApiTestUser('Admin');

    $response = $this->actingAs($admin, 'web')
        ->postJson('/api/categories', ['name' => '  Office Supplies  '])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Office Supplies')
        ->assertJsonPath('data.is_active', true);

    expect(Category::query()->findOrFail($response->json('data.id'))->name)
        ->toBe('Office Supplies');
});

test('Category name validation enforces the approved 255-character storage limit', function () {
    $admin = createCategoryApiTestUser('Admin');

    $this->actingAs($admin, 'web')
        ->postJson('/api/categories', ['name' => str_repeat('N', 255)])
        ->assertCreated();

    $this->actingAs($admin, 'web')
        ->postJson('/api/categories', ['name' => str_repeat('M', 256)])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonPath('error.errors.name.0', 'The name field must not be greater than 255 characters.');
});

test('duplicate Active Category names return the common 409 conflict envelope', function () {
    createCategoryApiTestCategory(true, 'Electronics');
    $admin = createCategoryApiTestUser('Admin');

    $this->actingAs($admin, 'web')
        ->postJson('/api/categories', ['name' => ' electronics '])
        ->assertConflict()
        ->assertExactJson([
            'error' => [
                'code' => 'CONFLICT',
                'message' => 'An active Category already uses this name.',
            ],
        ]);
});

test('Active Category name uniqueness is case-insensitive and accent-sensitive', function () {
    createCategoryApiTestCategory(true, 'Cafe');
    $admin = createCategoryApiTestUser('Admin');

    $this->actingAs($admin, 'web')
        ->postJson('/api/categories', ['name' => 'CAFE'])
        ->assertConflict();

    $this->actingAs($admin, 'web')
        ->postJson('/api/categories', ['name' => 'Café'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Café');
});

test('Archived names can be reused and Archived Categories can be renamed without reactivation', function () {
    $archivedCategory = createCategoryApiTestCategory(false, 'Reusable name');
    createCategoryApiTestCategory(true, 'Taken Active name');
    $admin = createCategoryApiTestUser('Admin');

    $this->actingAs($admin, 'web')
        ->postJson('/api/categories', ['name' => 'Reusable name'])
        ->assertCreated();

    $this->actingAs($admin, 'web')
        ->putJson("/api/categories/{$archivedCategory->getKey()}", [
            'name' => 'Taken Active name',
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Taken Active name')
        ->assertJsonPath('data.is_active', false);

    $this->actingAs($admin, 'web')
        ->patchJson("/api/categories/{$archivedCategory->getKey()}/reactivate")
        ->assertConflict();

    expect($archivedCategory->fresh()->is_active)->toBeFalse();
});

test('updates allow an unchanged Active name and reject an Active duplicate', function () {
    $category = createCategoryApiTestCategory(true, 'Original name');
    createCategoryApiTestCategory(true, 'Other name');
    $admin = createCategoryApiTestUser('Admin');

    $this->actingAs($admin, 'web')
        ->putJson("/api/categories/{$category->getKey()}", ['name' => 'Original name'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Original name');

    $this->actingAs($admin, 'web')
        ->putJson("/api/categories/{$category->getKey()}", ['name' => 'Other name'])
        ->assertConflict();

    expect($category->fresh()->name)->toBe('Original name');
});

test('Archive and Reactivate are idempotent and archiving leaves Products unchanged', function () {
    $category = createCategoryApiTestCategory(true);
    $productId = DB::table('products')->insertGetId([
        'category_id' => $category->getKey(),
        'name' => 'Category lifecycle product',
        'sku' => 'CAT-'.strtoupper(Str::random(10)),
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $admin = createCategoryApiTestUser('Admin');

    $this->actingAs($admin, 'web')
        ->patchJson("/api/categories/{$category->getKey()}/archive")
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    $archivedUpdatedAt = $category->fresh()->updated_at;

    $this->actingAs($admin, 'web')
        ->patchJson("/api/categories/{$category->getKey()}/archive")
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    expect($category->fresh()->updated_at->equalTo($archivedUpdatedAt))->toBeTrue();
    $this->assertDatabaseHas('products', [
        'id' => $productId,
        'category_id' => $category->getKey(),
        'is_active' => 1,
    ]);

    $this->actingAs($admin, 'web')
        ->patchJson("/api/categories/{$category->getKey()}/reactivate")
        ->assertOk()
        ->assertJsonPath('data.is_active', true);

    $activeUpdatedAt = $category->fresh()->updated_at;

    $this->actingAs($admin, 'web')
        ->patchJson("/api/categories/{$category->getKey()}/reactivate")
        ->assertOk()
        ->assertJsonPath('data.is_active', true);

    expect($category->fresh()->updated_at->equalTo($activeUpdatedAt))->toBeTrue();
});

test('a competing database unique violation becomes the same conflict response', function () {
    $admin = createCategoryApiTestUser('Admin');
    $name = 'Concurrent '.Str::uuid();
    $competitorInserted = false;

    DB::listen(function (QueryExecuted $query) use (&$competitorInserted, $name): void {
        if ($competitorInserted
            || ! str_contains($query->sql, 'active_category_name')
            || ! str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            return;
        }

        $competitorInserted = true;

        DB::table('categories')->insert([
            'name' => $name,
            'is_active' => true,
        ]);
    });

    $this->actingAs($admin, 'web')
        ->postJson('/api/categories', ['name' => $name])
        ->assertConflict()
        ->assertExactJson([
            'error' => [
                'code' => 'CONFLICT',
                'message' => 'An active Category already uses this name.',
            ],
        ]);

    expect($competitorInserted)->toBeTrue()
        ->and(Category::query()->where('name', $name)->exists())->toBeFalse();
});

test('malformed and nonexistent Category IDs share the generic Category not found response', function () {
    $malformed = $this->getJson('/api/categories/not-a-category');
    $nonexistent = $this->getJson('/api/categories/999999999');

    $expected = [
        'error' => [
            'code' => 'NOT_FOUND',
            'message' => 'The requested category was not found.',
        ],
    ];

    $malformed->assertNotFound()->assertExactJson($expected);
    $nonexistent->assertNotFound()->assertExactJson($expected);
});

test('Category requests reject unknown fields and empty names', function () {
    $admin = createCategoryApiTestUser('Admin');
    $category = createCategoryApiTestCategory(true);

    $this->actingAs($admin, 'web')
        ->postJson('/api/categories', [
            'name' => 'Valid name',
            'is_active' => false,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonPath('error.errors.is_active.0', 'Unknown request field.');

    $this->actingAs($admin, 'web')
        ->postJson('/api/categories', ['name' => '   '])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonPath('error.errors.name.0', 'The name field is required.');

    $this->actingAs($admin, 'web')
        ->putJson("/api/categories/{$category->getKey()}", [])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonPath('error.errors.name.0', 'The name field is required.');
});

test('lifecycle endpoints accept empty bodies and reject unknown request fields', function () {
    $activeCategory = createCategoryApiTestCategory(true);
    $archivedCategory = createCategoryApiTestCategory(false);
    $admin = createCategoryApiTestUser('Admin');

    $this->actingAs($admin, 'web')
        ->patchJson("/api/categories/{$activeCategory->getKey()}/archive", [
            'is_active' => false,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');
    expect($activeCategory->fresh()->is_active)->toBeTrue();

    $this->actingAs($admin, 'web')
        ->patchJson("/api/categories/{$archivedCategory->getKey()}/reactivate", [
            'name' => 'Not accepted',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');
    expect($archivedCategory->fresh()->is_active)->toBeFalse();

    $this->actingAs($admin, 'web')
        ->patchJson("/api/categories/{$activeCategory->getKey()}/archive")
        ->assertOk()
        ->assertJsonStructure(['data' => ['id', 'name', 'is_active']]);
});

test('Category-specific 404 handling leaves non-Category API 404 responses unchanged', function () {
    $this->getJson('/api/not-a-category-endpoint')
        ->assertNotFound()
        ->assertExactJson([
            'error' => [
                'code' => 'NOT_FOUND',
                'message' => 'The requested user was not found.',
            ],
        ]);
});

test('category list does not execute per-item role queries for authenticated users and still reflects live role changes', function () {
    $actor = createCategoryApiTestUser('Admin');
    for ($i = 0; $i < 10; $i++) {
        createCategoryApiTestCategory($i % 2 === 0);
    }

    $roleQueriesFirst = 0;
    $tracking = true;
    DB::listen(function (QueryExecuted $query) use (&$roleQueriesFirst, &$tracking): void {
        if ($tracking && str_contains(strtolower($query->sql), '`user_role`')) {
            $roleQueriesFirst++;
        }
    });

    $firstResponse = $this->actingAs($actor, 'web')
        ->getJson('/api/categories')
        ->assertOk();
    $tracking = false;

    expect(count($firstResponse->json('data')))->toBeGreaterThanOrEqual(10)
        ->and($roleQueriesFirst)->toBeLessThanOrEqual(3);

    // Demote to Customer in DB and verify next request reads live roles without stale cross-request cache
    $customerRoleId = Role::query()->where('role_name', 'Customer')->value('id');
    $actor->roles()->sync([$customerRoleId]);

    $secondResponse = $this->actingAs($actor, 'web')
        ->getJson('/api/categories')
        ->assertOk()
        ->json('data');

    expect($secondResponse)->not->toBeEmpty();
    foreach ($secondResponse as $categoryItem) {
        expect($categoryItem)->not->toHaveKey('is_active');
    }
});

test('category mutations ignore query string parameters and require JSON body fields', function () {
    $admin = createCategoryApiTestUser('Admin');
    $category = createCategoryApiTestCategory(true, 'Existing Body Category');

    $this->actingAs($admin, 'web')
        ->postJson('/api/categories?name=QueryInjectedCreate', [])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['errors' => ['name']]]);

    $this->actingAs($admin, 'web')
        ->putJson("/api/categories/{$category->getKey()}?name=QueryInjectedUpdate", [])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['errors' => ['name']]]);

    $this->actingAs($admin, 'web')
        ->putJson("/api/categories/{$category->getKey()}?name=QueryOverride", ['name' => '  Authoritative Body Name  '])
        ->assertOk()
        ->assertJsonPath('data.name', 'Authoritative Body Name');
});
