<?php

use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Policies\InventoryPolicy;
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

function createInventoryAuthorizationTestUser(array $roleNames): User
{
    $user = User::query()->create([
        'name' => 'Inventory Authorization Test User',
        'email' => 'inventory-auth-'.Str::uuid().'@example.test',
        'password' => 'inventory-authorization-test-password',
    ]);

    $roleIds = [];

    foreach ($roleNames as $roleName) {
        $role = Role::query()->firstOrCreate(['role_name' => $roleName]);
        $roleIds[] = $role->getKey();
    }

    sort($roleIds);
    $user->roles()->sync($roleIds);

    return $user;
}

function createInventoryAuthorizationTestInventory(): Inventory
{
    $category = new Category;
    $category->name = 'Inventory Auth Category '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->name = 'Inventory Auth Product';
    $product->sku = 'INV-AUTH-'.Str::upper(Str::random(8));
    $product->category_id = $category->getKey();
    $product->is_active = true;
    $product->save();

    $inventory = new Inventory;
    $inventory->product_id = $product->getKey();
    $inventory->current_stock = 10;
    $inventory->save();

    return $inventory;
}

test('inventory policy is automatically discovered for the Inventory model', function () {
    expect(Gate::getPolicyFor(Inventory::class))->toBeInstanceOf(InventoryPolicy::class);
});

test('internal roles and valid Admin plus Manager combination are allowed to view inventory', function (array $roles) {
    $inventory = createInventoryAuthorizationTestInventory();
    $gate = Gate::forUser(createInventoryAuthorizationTestUser($roles));

    expect($gate->allows('viewAny', Inventory::class))->toBeTrue()
        ->and($gate->allows('view', $inventory))->toBeTrue();
})->with([
    'Admin' => [['Admin']],
    'Manager' => [['Manager']],
    'Staff' => [['Staff']],
    'Viewer' => [['Viewer']],
    'Admin + Manager' => [['Admin', 'Manager']],
]);

test('visitor, customer, and user without roles are denied inventory read access', function () {
    $inventory = createInventoryAuthorizationTestInventory();
    $visitorGate = Gate::forUser(null);
    $customerGate = Gate::forUser(createInventoryAuthorizationTestUser(['Customer']));
    $emptyRoleGate = Gate::forUser(createInventoryAuthorizationTestUser([]));

    expect($visitorGate->allows('viewAny', Inventory::class))->toBeFalse()
        ->and($visitorGate->allows('view', $inventory))->toBeFalse()
        ->and($customerGate->allows('viewAny', Inventory::class))->toBeFalse()
        ->and($customerGate->allows('view', $inventory))->toBeFalse()
        ->and($emptyRoleGate->allows('viewAny', Inventory::class))->toBeFalse()
        ->and($emptyRoleGate->allows('view', $inventory))->toBeFalse();
});

test('invalid role combinations and non-canonical roles are denied inventory read access', function (array $roles) {
    $inventory = createInventoryAuthorizationTestInventory();
    $gate = Gate::forUser(createInventoryAuthorizationTestUser($roles));

    expect($gate->allows('viewAny', Inventory::class))->toBeFalse()
        ->and($gate->allows('view', $inventory))->toBeFalse();
})->with([
    'Staff + Viewer' => [['Staff', 'Viewer']],
    'Admin + Staff' => [['Admin', 'Staff']],
    'Manager + Viewer' => [['Manager', 'Viewer']],
    'Customer + Admin' => [['Customer', 'Admin']],
    'Customer + Viewer' => [['Customer', 'Viewer']],
    'Admin + Manager + Staff' => [['Admin', 'Manager', 'Staff']],
    'Non-canonical role' => [['SuperAdmin']],
]);

test('inventory policy reads current role assignments from the database', function () {
    $inventory = createInventoryAuthorizationTestInventory();
    $user = createInventoryAuthorizationTestUser(['Customer']);
    $user->load('roles');

    expect(Gate::forUser($user)->allows('viewAny', Inventory::class))->toBeFalse()
        ->and(Gate::forUser($user)->allows('view', $inventory))->toBeFalse();

    $user->roles()->sync([
        Role::query()->where('role_name', 'Viewer')->value('id'),
    ]);

    expect(Gate::forUser($user)->allows('viewAny', Inventory::class))->toBeTrue()
        ->and(Gate::forUser($user)->allows('view', $inventory))->toBeTrue();

    $user->roles()->sync([]);

    expect(Gate::forUser($user)->allows('viewAny', Inventory::class))->toBeFalse()
        ->and(Gate::forUser($user)->allows('view', $inventory))->toBeFalse();
});
