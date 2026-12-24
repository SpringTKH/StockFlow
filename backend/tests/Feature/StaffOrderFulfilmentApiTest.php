<?php

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderAddressSnapshot;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Role;
use App\Models\SavedAddress;
use App\Models\User;
use Carbon\CarbonImmutable;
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

function createFulfilmentTestUser(array $roleNames, ?string $country = null): User
{
    $user = new User;
    $user->name = 'Fulfilment Test User';
    $user->email = 'fulfilment-'.Str::uuid().'@example.test';
    $user->password = 'fulfilment-test-password';
    $user->account_country = $country;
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

function createFulfilmentTestOrder(User $customer): Order
{
    $category = new Category;
    $category->name = 'Fulfilment Cat '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->category_id = $category->getKey();
    $product->name = 'Fulfilment Widget';
    $product->sku = 'FW-'.strtoupper(Str::random(10));
    $product->is_active = true;
    $product->save();

    $now = Carbon::instance(CarbonImmutable::now('UTC'));

    $order = new Order;
    $order->customer_id = $customer->getKey();
    $order->cancelled_by = null;
    $order->order_status = 'Processing';
    $order->payment_status = 'Paid';
    $order->order_currency = 'MYR';
    $order->subtotal = '120.00';
    $order->shipping_fee_snapshot = '0.00';
    $order->total = '120.00';
    $order->cancellation_reason = null;
    $order->created_at = $now;
    $order->updated_at = $now;
    $order->save();

    $item = new OrderItem;
    $item->order_id = $order->getKey();
    $item->product_id = $product->getKey();
    $item->quantity = 3;
    $item->product_name_snapshot = $product->name;
    $item->sku_snapshot = $product->sku;
    $item->unit_price_snapshot = '40.00';
    $item->currency_code = 'MYR';
    $item->save();

    $snapshot = new OrderAddressSnapshot;
    $snapshot->order_id = $order->getKey();
    $snapshot->recipient_full_name = 'Snapshot Recipient';
    $snapshot->contact_phone_number = '+60 11-2222 3333';
    $snapshot->address_line_1 = '99 Snapshot Street';
    $snapshot->address_line_2 = 'Floor 5';
    $snapshot->city_or_town = 'Petaling Jaya';
    $snapshot->state_or_province = 'Selangor';
    $snapshot->postal_code = '46000';
    $snapshot->country = 'MY';
    $snapshot->save();

    // Also create a different SavedAddress on the customer to prove fulfilment reads the immutable snapshot only.
    $saved = new SavedAddress;
    $saved->user_id = $customer->getKey();
    $saved->recipient_full_name = 'Private Saved Address Name';
    $saved->contact_phone_number = '+60 19-9999 8888';
    $saved->address_line_1 = '1 Private Saved Road';
    $saved->address_line_2 = null;
    $saved->city_or_town = 'Penang';
    $saved->state_or_province = 'Penang';
    $saved->postal_code = '10000';
    $saved->country = 'MY';
    $saved->is_default = true;
    $saved->save();

    return $order;
}

test('staff, admin, manager, and admin plus manager can view minimal fulfilment details from immutable address snapshot', function (array $roles) {
    $customer = createFulfilmentTestUser(['Customer'], 'MY');
    $order = createFulfilmentTestOrder($customer);
    $actor = createFulfilmentTestUser($roles);

    $response = $this->actingAs($actor, 'web')
        ->getJson("/api/staff/orders/{$order->getKey()}/fulfilment")
        ->assertOk();

    $data = $response->json('data');

    // Exact minimal top-level keys only (no customer PII, totals, payment status, or saved addresses)
    expect(array_keys($data))->toBe(['order_id', 'order_status', 'shipping_address', 'items'])
        ->and($data['order_id'])->toBe((string) $order->getKey())
        ->and($data['order_status'])->toBe('Processing')
        ->and($data['shipping_address'])->toBe([
            'recipient_full_name' => 'Snapshot Recipient',
            'contact_phone_number' => '+60 11-2222 3333',
            'address_line_1' => '99 Snapshot Street',
            'address_line_2' => 'Floor 5',
            'city_or_town' => 'Petaling Jaya',
            'state_or_province' => 'Selangor',
            'postal_code' => '46000',
            'country' => 'MY',
        ])
        ->and($data['items'])->toHaveCount(1)
        ->and($data['items'][0]['product_name_snapshot'])->toBe('Fulfilment Widget')
        ->and($data['items'][0]['sku_snapshot'])->toStartWith('FW-')
        ->and($data['items'][0]['quantity'])->toBe(3);

    // Ensure no customer PII or saved address leaked anywhere in JSON payload
    $rawBody = $response->getContent();
    expect($rawBody)->not->toContain($customer->email)
        ->and($rawBody)->not->toContain('Private Saved Address Name')
        ->and($rawBody)->not->toContain('customer_id')
        ->and($rawBody)->not->toContain('payment_status')
        ->and($rawBody)->not->toContain('subtotal');
})->with([
    'Staff' => [['Staff']],
    'Admin' => [['Admin']],
    'Manager' => [['Manager']],
    'Admin + Manager' => [['Admin', 'Manager']],
]);

test('viewer, customer (including order owner), empty-role, and invalid role combinations are denied staff fulfilment endpoint', function (array $roles, bool $isOwner) {
    $customer = createFulfilmentTestUser(['Customer'], 'MY');
    $order = createFulfilmentTestOrder($customer);
    $actor = $isOwner ? $customer : createFulfilmentTestUser($roles);

    $this->actingAs($actor, 'web')
        ->getJson("/api/staff/orders/{$order->getKey()}/fulfilment")
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
})->with([
    'Viewer' => [['Viewer'], false],
    'Order owner Customer' => [['Customer'], true],
    'Other Customer' => [['Customer'], false],
    'Empty roles' => [[], false],
    'Staff + Viewer invalid combo' => [['Staff', 'Viewer'], false],
    'Customer + Staff invalid combo' => [['Customer', 'Staff'], false],
]);

test('staff fulfilment returns 401 for unauthenticated, 404 for non-existent order, and 422 for malformed orderId or unknown query params', function () {
    $this->getJson('/api/staff/orders/1/fulfilment')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    $staff = createFulfilmentTestUser(['Staff']);

    $this->actingAs($staff, 'web')
        ->getJson('/api/staff/orders/99999999999999/fulfilment')
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $this->actingAs($staff, 'web')
        ->getJson('/api/staff/orders/042/fulfilment')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    $this->actingAs($staff, 'web')
        ->getJson('/api/staff/orders/1/fulfilment?extra=1')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');
});
