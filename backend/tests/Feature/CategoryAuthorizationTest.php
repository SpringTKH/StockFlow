<?php

use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use App\Support\RoleAbilityMap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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

function createCategoryAuthorizationTestUser(array $roleNames): User
{
    $user = User::query()->create([
        'name' => 'Category Authorization Test User',
        'email' => 'category-auth-'.Str::uuid().'@example.test',
        'password' => 'category-authorization-test-password',
    ]);

    $roleIds = Role::query()
        ->whereIn('role_name', $roleNames)
        ->orderBy('id')
        ->pluck('id')
        ->all();

    $user->roles()->sync($roleIds);

    return $user;
}

function createCategoryAuthorizationTestCategory(bool $isActive): Category
{
    $categoryId = DB::table('categories')->insertGetId([
        'name' => 'Category Authorization '.Str::uuid(),
        'is_active' => $isActive,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return Category::query()->findOrFail($categoryId);
}

test('category viewing follows role grants and customers see active categories only', function () {
    $activeCategory = createCategoryAuthorizationTestCategory(true);
    $archivedCategory = createCategoryAuthorizationTestCategory(false);

    foreach (['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'] as $roleName) {
        $user = createCategoryAuthorizationTestUser([$roleName]);
        $gate = Gate::forUser($user);

        expect($gate->allows('viewAny', Category::class))->toBeTrue()
            ->and($gate->allows('view', $activeCategory))->toBeTrue()
            ->and($gate->allows('view', $archivedCategory))
            ->toBe($roleName !== 'Customer');
    }
});

test('only Admin and Manager may manage categories and permanent deletion is denied', function () {
    $category = createCategoryAuthorizationTestCategory(true);

    foreach (['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'] as $roleName) {
        $gate = Gate::forUser(createCategoryAuthorizationTestUser([$roleName]));
        $canManage = in_array($roleName, ['Admin', 'Manager'], true);

        expect($gate->allows('create', Category::class))->toBe($canManage)
            ->and($gate->allows('update', $category))->toBe($canManage)
            ->and($gate->allows('archive', $category))->toBe($canManage)
            ->and($gate->allows('reactivate', $category))->toBe($canManage)
            ->and($gate->allows('delete', $category))->toBeFalse();
    }
});

test('category policy reads current role assignments from the database', function () {
    $archivedCategory = createCategoryAuthorizationTestCategory(false);
    $user = createCategoryAuthorizationTestUser(['Customer']);

    expect(Gate::forUser($user)->allows('view', $archivedCategory))->toBeFalse();

    $user->roles()->sync([
        Role::query()->where('role_name', 'Manager')->value('id'),
    ]);

    expect(Gate::forUser($user)->allows('view', $archivedCategory))->toBeTrue();
});

test('category collection scope filters Customer records and rejects invalid stored role sets', function () {
    $activeCategory = createCategoryAuthorizationTestCategory(true);
    $archivedCategory = createCategoryAuthorizationTestCategory(false);
    $customer = createCategoryAuthorizationTestUser(['Customer']);
    $viewer = createCategoryAuthorizationTestUser(['Viewer']);
    $invalidUser = createCategoryAuthorizationTestUser(['Admin', 'Staff']);
    $abilityMap = app(RoleAbilityMap::class);

    $customerCategoryIds = Category::query()
        ->visibleTo($customer, $abilityMap)
        ->orderBy('id')
        ->pluck('id')
        ->all();
    $viewerCategoryIds = Category::query()
        ->visibleTo($viewer, $abilityMap)
        ->orderBy('id')
        ->pluck('id')
        ->all();
    $invalidUserCategoryIds = Category::query()
        ->visibleTo($invalidUser, $abilityMap)
        ->pluck('id')
        ->all();

    expect($customerCategoryIds)->toBe([$activeCategory->getKey()])
        ->and($viewerCategoryIds)->toBe([
            $activeCategory->getKey(),
            $archivedCategory->getKey(),
        ])
        ->and($invalidUserCategoryIds)->toBe([]);
});
