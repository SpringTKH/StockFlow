<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\SavedAddress;
use App\Models\User;
use App\Services\AccountCountryService;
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

function createAccountCountryTestUser(array $roleNames, ?string $country = 'MY'): User
{
    $user = new User;
    $user->name = 'Account Country User';
    $user->email = 'acct-country-'.Str::uuid().'@example.test';
    $user->password = 'account-country-test-password';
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

function createAccountCountrySavedAddress(User $user, string $country, bool $isDefault, string $label = 'Addr'): SavedAddress
{
    $address = new SavedAddress;
    $address->user_id = $user->getKey();
    $address->recipient_full_name = $label.' Recipient';
    $address->contact_phone_number = '+60 12-345 6789';
    $address->address_line_1 = '10 '.$label.' Street';
    $address->address_line_2 = null;
    $address->city_or_town = $country === 'SG' ? 'Singapore' : ($country === 'US' ? 'Austin' : 'Kuala Lumpur');
    $address->state_or_province = $country === 'SG' ? 'Central' : ($country === 'US' ? 'Texas' : 'Wilayah Persekutuan');
    $address->postal_code = $country === 'SG' ? '018956' : ($country === 'US' ? '73301' : '50450');
    $address->country = $country;
    $address->is_default = $isDefault;
    $address->save();

    return $address;
}

test('customer can transition MY to SG and back SG to MY atomically with a matching new default_address_id', function () {
    $customer = createAccountCountryTestUser(['Customer'], 'MY');
    $myAddr = createAccountCountrySavedAddress($customer, 'MY', true, 'MY Home');
    $sgAddr = createAccountCountrySavedAddress($customer, 'SG', false, 'SG Office');

    // 1. MY -> SG using integer default_address_id
    $this->actingAs($customer, 'web')
        ->patchJson('/api/me/account-country', [
            'account_country' => 'SG',
            'default_address_id' => (int) $sgAddr->getKey(),
        ])
        ->assertOk()
        ->assertJsonPath('data.id', $customer->getKey())
        ->assertJsonPath('data.account_country', 'SG')
        ->assertJsonPath('data.default_currency', 'SGD')
        ->assertJsonPath('data.cart_cleared', false)
        ->assertJsonPath('data.default_address.id', (string) $sgAddr->getKey())
        ->assertJsonPath('data.default_address.country', 'SG')
        ->assertJsonPath('data.default_address.is_default', true);

    expect($customer->fresh()->account_country)->toBe('SG')
        ->and($myAddr->fresh()->is_default)->toBeFalse()
        ->and($myAddr->fresh()->country)->toBe('MY')
        ->and($sgAddr->fresh()->is_default)->toBeTrue()
        ->and($sgAddr->fresh()->country)->toBe('SG')
        ->and(SavedAddress::query()->where('user_id', $customer->getKey())->where('is_default', true)->count())->toBe(1);

    // 2. SG -> MY using canonical decimal string default_address_id
    $this->actingAs($customer, 'web')
        ->patchJson('/api/me/account-country', [
            'account_country' => 'MY',
            'default_address_id' => (string) $myAddr->getKey(),
        ])
        ->assertOk()
        ->assertJsonPath('data.account_country', 'MY')
        ->assertJsonPath('data.default_currency', 'MYR')
        ->assertJsonPath('data.default_address.id', (string) $myAddr->getKey())
        ->assertJsonPath('data.default_address.country', 'MY')
        ->assertJsonPath('data.default_address.is_default', true);

    expect($customer->fresh()->account_country)->toBe('MY')
        ->and($myAddr->fresh()->is_default)->toBeTrue()
        ->and($sgAddr->fresh()->is_default)->toBeFalse()
        ->and(SavedAddress::query()->where('user_id', $customer->getKey())->where('is_default', true)->count())->toBe(1);
});

test('country transition clears active cart items atomically when derived currency changes and preserves active cart', function () {
    $customer = createAccountCountryTestUser(['Customer'], 'MY');
    $myAddr = createAccountCountrySavedAddress($customer, 'MY', true, 'MY');
    $sgAddr = createAccountCountrySavedAddress($customer, 'SG', false, 'SG');

    $category = new Category;
    $category->name = 'AcctCountry Cat '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->category_id = $category->getKey();
    $product->name = 'AcctCountry Prod';
    $product->sku = 'AC-'.strtoupper(Str::random(10));
    $product->is_active = true;
    $product->save();

    $cartId = DB::table('carts')->insertGetId([
        'user_id' => $customer->getKey(),
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('cart_items')->insert([
        'cart_id' => $cartId,
        'product_id' => $product->getKey(),
        'quantity' => 2,
    ]);

    // Same country (MY -> MY) without default_address_id: cart NOT cleared, existing Default preserved
    $this->actingAs($customer, 'web')
        ->patchJson('/api/me/account-country', ['account_country' => 'MY'])
        ->assertOk()
        ->assertJsonPath('data.cart_cleared', false)
        ->assertJsonPath('data.default_address.id', (string) $myAddr->getKey());

    expect(DB::table('cart_items')->where('cart_id', $cartId)->count())->toBe(1);

    // Different currency (MY -> SG) with SG default_address_id: cart cleared atomically, cart stays active
    $this->actingAs($customer, 'web')
        ->patchJson('/api/me/account-country', [
            'account_country' => 'SG',
            'default_address_id' => (int) $sgAddr->getKey(),
        ])
        ->assertOk()
        ->assertJsonPath('data.account_country', 'SG')
        ->assertJsonPath('data.default_currency', 'SGD')
        ->assertJsonPath('data.cart_cleared', true)
        ->assertJsonPath('data.default_address.id', (string) $sgAddr->getKey());

    expect(DB::table('cart_items')->where('cart_id', $cartId)->count())->toBe(0)
        ->and((bool) DB::table('carts')->where('id', $cartId)->value('is_active'))->toBeTrue()
        ->and($myAddr->fresh()->is_default)->toBeFalse()
        ->and($sgAddr->fresh()->is_default)->toBeTrue();
});

test('same-country update preserves normal behavior without requiring default_address_id and optionally switches default', function () {
    $customer = createAccountCountryTestUser(['Customer'], 'MY');

    // No saved addresses at all: same-country MY -> MY succeeds with default_address = null
    $this->actingAs($customer, 'web')
        ->patchJson('/api/me/account-country', ['account_country' => 'MY'])
        ->assertOk()
        ->assertJsonPath('data.account_country', 'MY')
        ->assertJsonPath('data.default_currency', 'MYR')
        ->assertJsonPath('data.default_address', null)
        ->assertJsonPath('data.cart_cleared', false);

    // With two MY addresses: omitting default_address_id preserves current Default
    $myAddr1 = createAccountCountrySavedAddress($customer, 'MY', true, 'MY One');
    $myAddr2 = createAccountCountrySavedAddress($customer, 'MY', false, 'MY Two');

    $this->actingAs($customer, 'web')
        ->patchJson('/api/me/account-country', ['account_country' => 'MY'])
        ->assertOk()
        ->assertJsonPath('data.default_address.id', (string) $myAddr1->getKey());

    expect($myAddr1->fresh()->is_default)->toBeTrue()
        ->and($myAddr2->fresh()->is_default)->toBeFalse();

    // Optionally supplying default_address_id on same-country switches Default atomically
    $this->actingAs($customer, 'web')
        ->patchJson('/api/me/account-country', [
            'account_country' => 'MY',
            'default_address_id' => (int) $myAddr2->getKey(),
        ])
        ->assertOk()
        ->assertJsonPath('data.default_address.id', (string) $myAddr2->getKey());

    expect($myAddr1->fresh()->is_default)->toBeFalse()
        ->and($myAddr2->fresh()->is_default)->toBeTrue();
});

test('missing or null default_address_id during a country transition returns 422 VALIDATION_ERROR without mutating state', function () {
    $customer = createAccountCountryTestUser(['Customer'], 'MY');
    $myAddr = createAccountCountrySavedAddress($customer, 'MY', true, 'MY Default');

    // Omitted default_address_id
    $this->actingAs($customer, 'web')
        ->patchJson('/api/me/account-country', ['account_country' => 'SG'])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['errors' => ['default_address_id']]]);

    // Explicit null default_address_id
    $this->actingAs($customer, 'web')
        ->patchJson('/api/me/account-country', [
            'account_country' => 'SG',
            'default_address_id' => null,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['errors' => ['default_address_id']]]);

    expect($customer->fresh()->account_country)->toBe('MY')
        ->and($myAddr->fresh()->is_default)->toBeTrue();
});

test('target address belonging to another user or non-existent target address returns 404 NOT_FOUND without mutating state', function () {
    $customerA = createAccountCountryTestUser(['Customer'], 'MY');
    $customerB = createAccountCountryTestUser(['Customer'], 'SG');

    $myAddrA = createAccountCountrySavedAddress($customerA, 'MY', true, 'Customer A MY');
    $sgAddrB = createAccountCountrySavedAddress($customerB, 'SG', true, 'Customer B SG');

    // Cross-user target address -> 404 NOT_FOUND
    $this->actingAs($customerA, 'web')
        ->patchJson('/api/me/account-country', [
            'account_country' => 'SG',
            'default_address_id' => (int) $sgAddrB->getKey(),
        ])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    // Non-existent target address -> 404 NOT_FOUND
    $this->actingAs($customerA, 'web')
        ->patchJson('/api/me/account-country', [
            'account_country' => 'SG',
            'default_address_id' => '99999999999999',
        ])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    expect($customerA->fresh()->account_country)->toBe('MY')
        ->and($myAddrA->fresh()->is_default)->toBeTrue()
        ->and($sgAddrB->fresh()->is_default)->toBeTrue();
});

test('target address country mismatch returns 409 ADDRESS_COUNTRY_MISMATCH without mutating state', function () {
    $customer = createAccountCountryTestUser(['Customer'], 'MY');
    $myAddr = createAccountCountrySavedAddress($customer, 'MY', true, 'MY Default');
    $usAddr = createAccountCountrySavedAddress($customer, 'US', false, 'US Non-Default');

    // Request SG transition but pass a US address
    $this->actingAs($customer, 'web')
        ->patchJson('/api/me/account-country', [
            'account_country' => 'SG',
            'default_address_id' => (int) $usAddr->getKey(),
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'ADDRESS_COUNTRY_MISMATCH');

    expect($customer->fresh()->account_country)->toBe('MY')
        ->and($myAddr->fresh()->is_default)->toBeTrue()
        ->and($usAddr->fresh()->is_default)->toBeFalse();
});

test('transaction rolls back completely when a later failure occurs inside AccountCountryService::update', function () {
    $customer = createAccountCountryTestUser(['Customer'], 'MY');
    $myAddr = createAccountCountrySavedAddress($customer, 'MY', true, 'MY Default');
    $sgAddr = createAccountCountrySavedAddress($customer, 'SG', false, 'SG Target');

    $category = new Category;
    $category->name = 'Rollback Cat '.Str::uuid();
    $category->is_active = true;
    $category->save();

    $product = new Product;
    $product->category_id = $category->getKey();
    $product->name = 'Rollback Prod';
    $product->sku = 'RB-'.strtoupper(Str::random(10));
    $product->is_active = true;
    $product->save();

    $cartId = DB::table('carts')->insertGetId([
        'user_id' => $customer->getKey(),
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('cart_items')->insert([
        'cart_id' => $cartId,
        'product_id' => $product->getKey(),
        'quantity' => 3,
    ]);

    expect(function () use ($customer, $sgAddr): void {
        app(AccountCountryService::class)->update(
            $customer,
            'SG',
            (string) $sgAddr->getKey(),
            static function (): void {
                throw new RuntimeException('Simulated post-update failure before commit');
            },
        );
    })->toThrow(RuntimeException::class, 'Simulated post-update failure before commit');

    // Every single mutation (account_country, old/new default flags, and cart_items deletion) rolled back cleanly
    expect($customer->fresh()->account_country)->toBe('MY')
        ->and($myAddr->fresh()->is_default)->toBeTrue()
        ->and($sgAddr->fresh()->is_default)->toBeFalse()
        ->and(DB::table('cart_items')->where('cart_id', $cartId)->count())->toBe(1);
});

test('account_country rejects invalid codes, malformed default_address_id, and unknown fields with 422 VALIDATION_ERROR', function (array $payload) {
    $customer = createAccountCountryTestUser(['Customer'], 'MY');

    $this->actingAs($customer, 'web')
        ->patchJson('/api/me/account-country', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    expect($customer->fresh()->account_country)->toBe('MY');
})->with([
    'lowercase my' => [['account_country' => 'my']],
    'lowercase sg' => [['account_country' => 'sg']],
    'mixed case Us' => [['account_country' => 'Us']],
    'full country name' => [['account_country' => 'Singapore']],
    'unsupported alpha-2' => [['account_country' => 'GB']],
    'empty string' => [['account_country' => '']],
    'missing field' => [[]],
    'unknown extra field' => [['account_country' => 'MY', 'extra' => true]],
    'legacy country field name' => [['country' => 'SG']],
    'zero default_address_id' => [['account_country' => 'SG', 'default_address_id' => 0]],
    'negative default_address_id' => [['account_country' => 'SG', 'default_address_id' => -5]],
    'float default_address_id' => [['account_country' => 'SG', 'default_address_id' => 12.5]],
    'boolean default_address_id' => [['account_country' => 'SG', 'default_address_id' => true]],
    'leading zero string default_address_id' => [['account_country' => 'SG', 'default_address_id' => '042']],
    'non-numeric string default_address_id' => [['account_country' => 'SG', 'default_address_id' => 'abc']],
    'BIGINT overflow default_address_id' => [['account_country' => 'SG', 'default_address_id' => '18446744073709551616']],
]);

test('account_country requires authentication and Customer role only', function (array $roles) {
    $user = createAccountCountryTestUser($roles, null);

    $this->actingAs($user, 'web')
        ->patchJson('/api/me/account-country', ['account_country' => 'SG'])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');
})->with([
    'Admin' => [['Admin']],
    'Manager' => [['Manager']],
    'Admin + Manager' => [['Admin', 'Manager']],
    'Staff' => [['Staff']],
    'Viewer' => [['Viewer']],
    'Empty roles' => [[]],
    'Invalid Customer + Admin' => [['Customer', 'Admin']],
]);

test('unauthenticated request to PATCH /api/me/account-country returns 401 UNAUTHENTICATED', function () {
    $this->patchJson('/api/me/account-country', ['account_country' => 'SG'])
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});
