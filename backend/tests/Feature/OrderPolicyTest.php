<?php

use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use App\Policies\OrderPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

beforeEach(function () {
    DB::beginTransaction();

    foreach (['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'] as $roleName) {
        Role::query()->firstOrCreate(['role_name' => $roleName]);
    }

    DB::table('currencies')->insertOrIgnore([
        ['currency_code' => 'MYR', 'currency_name' => 'Malaysian Ringgit'],
    ]);
});

afterEach(function () {
    DB::rollBack();
});

function createOrderPolicyTestUser(array $roleNames): User
{
    $user = new User;
    $user->name = 'Order Policy User';
    $user->email = 'order-policy-'.Str::uuid().'@example.test';
    $user->password = 'order-policy-test-password';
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

function createOrderPolicyTestOrder(User $customer): Order
{
    $order = new Order;
    $order->customer_id = $customer->getKey();
    $order->order_status = 'Pending';
    $order->payment_status = 'Unpaid';
    $order->order_currency = 'MYR';
    $order->subtotal = '50.00';
    $order->shipping_fee_snapshot = '0.00';
    $order->total = '50.00';
    $order->save();

    return $order;
}

test('order policy is automatically discovered for the Order model', function () {
    expect(Gate::getPolicyFor(Order::class))->toBeInstanceOf(OrderPolicy::class);
});

test('Admin, Manager, and Admin plus Manager are granted all OrderPolicy abilities across orders', function (array $roles) {
    $owner = createOrderPolicyTestUser(['Customer']);
    $order = createOrderPolicyTestOrder($owner);
    $gate = Gate::forUser(createOrderPolicyTestUser($roles));

    expect($gate->allows('viewAny', Order::class))->toBeTrue()
        ->and($gate->allows('view', $order))->toBeTrue()
        ->and($gate->allows('advanceStatus', $order))->toBeTrue()
        ->and($gate->allows('cancel', $order))->toBeTrue()
        ->and($gate->allows('viewFulfillment', $order))->toBeTrue();
})->with([
    'Admin' => [['Admin']],
    'Manager' => [['Manager']],
    'Admin + Manager' => [['Admin', 'Manager']],
]);

test('Staff can view orders, cancel orders, and viewFulfillment, but cannot advanceStatus', function () {
    $owner = createOrderPolicyTestUser(['Customer']);
    $order = createOrderPolicyTestOrder($owner);
    $gate = Gate::forUser(createOrderPolicyTestUser(['Staff']));

    expect($gate->allows('viewAny', Order::class))->toBeTrue()
        ->and($gate->allows('view', $order))->toBeTrue()
        ->and($gate->allows('advanceStatus', $order))->toBeFalse()
        ->and($gate->allows('cancel', $order))->toBeTrue()
        ->and($gate->allows('viewFulfillment', $order))->toBeTrue();
});

test('Viewer can viewAny and view orders only, and is denied advanceStatus, cancel, and viewFulfillment', function () {
    $owner = createOrderPolicyTestUser(['Customer']);
    $order = createOrderPolicyTestOrder($owner);
    $gate = Gate::forUser(createOrderPolicyTestUser(['Viewer']));

    expect($gate->allows('viewAny', Order::class))->toBeTrue()
        ->and($gate->allows('view', $order))->toBeTrue()
        ->and($gate->allows('advanceStatus', $order))->toBeFalse()
        ->and($gate->allows('cancel', $order))->toBeFalse()
        ->and($gate->allows('viewFulfillment', $order))->toBeFalse();
});

test('Customer is authorized for own orders on view, cancel, and viewFulfillment, denied on another customer order, and always denied advanceStatus', function () {
    $customerA = createOrderPolicyTestUser(['Customer']);
    $customerB = createOrderPolicyTestUser(['Customer']);
    $orderA = createOrderPolicyTestOrder($customerA);
    $orderB = createOrderPolicyTestOrder($customerB);
    $gateA = Gate::forUser($customerA);

    expect($gateA->allows('viewAny', Order::class))->toBeTrue()
        ->and($gateA->allows('view', $orderA))->toBeTrue()
        ->and($gateA->allows('cancel', $orderA))->toBeTrue()
        ->and($gateA->allows('viewFulfillment', $orderA))->toBeTrue()
        ->and($gateA->allows('advanceStatus', $orderA))->toBeFalse()
        ->and($gateA->allows('view', $orderB))->toBeFalse()
        ->and($gateA->allows('cancel', $orderB))->toBeFalse()
        ->and($gateA->allows('viewFulfillment', $orderB))->toBeFalse()
        ->and($gateA->allows('advanceStatus', $orderB))->toBeFalse();
});

test('Customer ownership check compares large unsigned BIGINT identifiers safely without lossy integer conversion', function () {
    $policy = app(OrderPolicy::class);

    $bigCustomer = new User;
    $bigCustomer->setRawAttributes([
        'id' => '18446744073709551615',
    ], true);

    $ownBigOrder = new Order;
    $ownBigOrder->setRawAttributes([
        'customer_id' => '18446744073709551615',
    ], true);

    $otherBigOrder = new Order;
    $otherBigOrder->setRawAttributes([
        'customer_id' => '18446744073709551614',
    ], true);

    $missingOwnerOrder = new Order;

    $isOrderOwner = new ReflectionMethod($policy, 'isOrderOwner');

    expect($isOrderOwner->invoke($policy, $bigCustomer, $ownBigOrder))->toBeTrue()
        ->and($isOrderOwner->invoke($policy, $bigCustomer, $otherBigOrder))->toBeFalse()
        ->and($isOrderOwner->invoke($policy, $bigCustomer, $missingOwnerOrder))->toBeFalse();
});

test('visitor, empty role set, invalid role combinations, and non-canonical roles are denied all OrderPolicy abilities', function (?array $roles) {
    $owner = createOrderPolicyTestUser(['Customer']);
    $order = createOrderPolicyTestOrder($owner);
    $gate = $roles === null
        ? Gate::forUser(null)
        : Gate::forUser(createOrderPolicyTestUser($roles));

    expect($gate->allows('viewAny', Order::class))->toBeFalse()
        ->and($gate->allows('view', $order))->toBeFalse()
        ->and($gate->allows('advanceStatus', $order))->toBeFalse()
        ->and($gate->allows('cancel', $order))->toBeFalse()
        ->and($gate->allows('viewFulfillment', $order))->toBeFalse();
})->with([
    'Visitor / unauthenticated' => [null],
    'Empty role set' => [[]],
    'Staff + Viewer' => [['Staff', 'Viewer']],
    'Admin + Staff' => [['Admin', 'Staff']],
    'Manager + Viewer' => [['Manager', 'Viewer']],
    'Customer + Admin' => [['Customer', 'Admin']],
    'Customer + Manager' => [['Customer', 'Manager']],
    'Customer + Staff' => [['Customer', 'Staff']],
    'Customer + Viewer' => [['Customer', 'Viewer']],
    'Admin + Manager + Staff' => [['Admin', 'Manager', 'Staff']],
    'Non-canonical role' => [['SuperAdmin']],
]);

test('order policy reads current database role assignments dynamically rather than stale loaded roles', function () {
    $owner = createOrderPolicyTestUser(['Customer']);
    $order = createOrderPolicyTestOrder($owner);
    $actor = createOrderPolicyTestUser(['Viewer']);
    $actor->load('roles');

    expect(Gate::forUser($actor)->allows('advanceStatus', $order))->toBeFalse()
        ->and(Gate::forUser($actor)->allows('cancel', $order))->toBeFalse()
        ->and(Gate::forUser($actor)->allows('viewFulfillment', $order))->toBeFalse();

    $actor->roles()->sync([
        Role::query()->where('role_name', 'Manager')->value('id'),
    ]);

    expect(Gate::forUser($actor)->allows('advanceStatus', $order))->toBeTrue()
        ->and(Gate::forUser($actor)->allows('cancel', $order))->toBeTrue()
        ->and(Gate::forUser($actor)->allows('viewFulfillment', $order))->toBeTrue();

    $actor->roles()->sync([]);

    expect(Gate::forUser($actor)->allows('viewAny', Order::class))->toBeFalse()
        ->and(Gate::forUser($actor)->allows('view', $order))->toBeFalse()
        ->and(Gate::forUser($actor)->allows('advanceStatus', $order))->toBeFalse();
});
