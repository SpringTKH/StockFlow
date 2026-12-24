<?php

use App\Models\Role;
use App\Models\SavedAddress;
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

function createSavedAddressTestUser(array $roleNames, ?string $country = 'MY'): User
{
    $user = new User;
    $user->name = 'Saved Address Test User';
    $user->email = 'saved-addr-'.Str::uuid().'@example.test';
    $user->password = 'saved-address-test-password';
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

function validSavedAddressPayload(array $overrides = []): array
{
    return array_merge([
        'recipient_full_name' => '  Alice Tan  ',
        'contact_phone_number' => ' +60 12-345 6789 ',
        'address_line_1' => '  88 Jalan Bukit Bintang  ',
        'address_line_2' => '  Unit 12-03  ',
        'city_or_town' => '  Kuala Lumpur  ',
        'state_or_province' => '  Wilayah Persekutuan  ',
        'postal_code' => ' 55100 ',
        'country' => 'MY',
    ], $overrides);
}

test('customer can create, list, update, designate default, switch default, and delete non-default saved addresses', function () {
    $customer = createSavedAddressTestUser(['Customer'], 'MY');

    // Create first MY address (not default on create)
    $create1 = $this->actingAs($customer, 'web')
        ->postJson('/api/saved-addresses', validSavedAddressPayload())
        ->assertCreated()
        ->assertJsonPath('data.recipient_full_name', 'Alice Tan')
        ->assertJsonPath('data.contact_phone_number', '+60 12-345 6789')
        ->assertJsonPath('data.address_line_1', '88 Jalan Bukit Bintang')
        ->assertJsonPath('data.address_line_2', 'Unit 12-03')
        ->assertJsonPath('data.city_or_town', 'Kuala Lumpur')
        ->assertJsonPath('data.state_or_province', 'Wilayah Persekutuan')
        ->assertJsonPath('data.postal_code', '55100')
        ->assertJsonPath('data.country', 'MY')
        ->assertJsonPath('data.is_default', false);

    $addr1Id = $create1->json('data.id');
    expect($addr1Id)->toBeString();

    // Create second MY address with blank address_line_2 normalized to null
    $create2 = $this->actingAs($customer, 'web')
        ->postJson('/api/saved-addresses', validSavedAddressPayload([
            'recipient_full_name' => 'Bob Lim',
            'address_line_2' => '   ',
            'postal_code' => '50450',
        ]))
        ->assertCreated()
        ->assertJsonPath('data.address_line_2', null)
        ->assertJsonPath('data.is_default', false);

    $addr2Id = $create2->json('data.id');

    // Designate addr1 as default
    $this->actingAs($customer, 'web')
        ->patchJson("/api/saved-addresses/{$addr1Id}/default")
        ->assertOk()
        ->assertJsonPath('data.id', $addr1Id)
        ->assertJsonPath('data.is_default', true);

    // List shows default first
    $this->actingAs($customer, 'web')
        ->getJson('/api/saved-addresses')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $addr1Id)
        ->assertJsonPath('data.0.is_default', true)
        ->assertJsonPath('data.1.id', $addr2Id)
        ->assertJsonPath('data.1.is_default', false);

    // Deleting current Default -> 409 DEFAULT_ADDRESS_REQUIRED (does NOT auto-promote addr2)
    $this->actingAs($customer, 'web')
        ->deleteJson("/api/saved-addresses/{$addr1Id}")
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'DEFAULT_ADDRESS_REQUIRED');

    expect(SavedAddress::query()->find($addr1Id)?->is_default)->toBeTrue()
        ->and(SavedAddress::query()->find($addr2Id)?->is_default)->toBeFalse();

    // Switch default to addr2 atomically
    $this->actingAs($customer, 'web')
        ->patchJson("/api/saved-addresses/{$addr2Id}/default")
        ->assertOk()
        ->assertJsonPath('data.id', $addr2Id)
        ->assertJsonPath('data.is_default', true);

    expect(SavedAddress::query()->find($addr1Id)?->is_default)->toBeFalse()
        ->and(SavedAddress::query()->find($addr2Id)?->is_default)->toBeTrue();

    // Update addr1 (now non-default) including changing its country to SG
    $this->actingAs($customer, 'web')
        ->putJson("/api/saved-addresses/{$addr1Id}", validSavedAddressPayload([
            'recipient_full_name' => 'Alice Updated',
            'country' => 'SG',
            'postal_code' => '018956',
        ]))
        ->assertOk()
        ->assertJsonPath('data.recipient_full_name', 'Alice Updated')
        ->assertJsonPath('data.country', 'SG')
        ->assertJsonPath('data.is_default', false);

    // Now delete non-default addr1 -> 204 No Content
    $this->actingAs($customer, 'web')
        ->deleteJson("/api/saved-addresses/{$addr1Id}")
        ->assertNoContent();

    expect(SavedAddress::query()->find($addr1Id))->toBeNull();
});

test('saved address enforces BR-16 country match on default designation and default update', function () {
    $customer = createSavedAddressTestUser(['Customer'], 'MY');

    // Customer can save an SG address (non-default)
    $sgAddrId = $this->actingAs($customer, 'web')
        ->postJson('/api/saved-addresses', validSavedAddressPayload([
            'country' => 'SG',
            'postal_code' => '018956',
        ]))
        ->assertCreated()
        ->json('data.id');

    // Attempting to designate SG address as default while account_country is MY -> 409 ADDRESS_COUNTRY_MISMATCH
    $this->actingAs($customer, 'web')
        ->patchJson("/api/saved-addresses/{$sgAddrId}/default")
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'ADDRESS_COUNTRY_MISMATCH');

    expect(SavedAddress::query()->find($sgAddrId)?->is_default)->toBeFalse();

    // Create MY address, set as default, then try to PUT its country to US -> 409 ADDRESS_COUNTRY_MISMATCH
    $myAddrId = $this->actingAs($customer, 'web')
        ->postJson('/api/saved-addresses', validSavedAddressPayload(['country' => 'MY']))
        ->assertCreated()
        ->json('data.id');

    $this->actingAs($customer, 'web')
        ->patchJson("/api/saved-addresses/{$myAddrId}/default")
        ->assertOk();

    $this->actingAs($customer, 'web')
        ->putJson("/api/saved-addresses/{$myAddrId}", validSavedAddressPayload(['country' => 'US']))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'ADDRESS_COUNTRY_MISMATCH');

    expect(SavedAddress::query()->find($myAddrId)?->country)->toBe('MY');
});

test('saved address enforces BR-15 field validation, phone regex, ASCII postal code, uppercase country, and unknown fields', function (array $payload, string $expectedErrorField) {
    $customer = createSavedAddressTestUser(['Customer'], 'MY');

    $this->actingAs($customer, 'web')
        ->postJson('/api/saved-addresses', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['code', 'message', 'errors' => [$expectedErrorField]]]);
})->with([
    'blank recipient_full_name' => [validSavedAddressPayload(['recipient_full_name' => '   ']), 'recipient_full_name'],
    'recipient_full_name over 255' => [validSavedAddressPayload(['recipient_full_name' => str_repeat('A', 256)]), 'recipient_full_name'],
    'phone too short (<6)' => [validSavedAddressPayload(['contact_phone_number' => '12345']), 'contact_phone_number'],
    'phone over 32' => [validSavedAddressPayload(['contact_phone_number' => str_repeat('1', 33)]), 'contact_phone_number'],
    'phone with letters' => [validSavedAddressPayload(['contact_phone_number' => '+60-CALL-ME']), 'contact_phone_number'],
    'blank address_line_1' => [validSavedAddressPayload(['address_line_1' => '']), 'address_line_1'],
    'address_line_2 over 255' => [validSavedAddressPayload(['address_line_2' => str_repeat('B', 256)]), 'address_line_2'],
    'city_or_town over 150' => [validSavedAddressPayload(['city_or_town' => str_repeat('C', 151)]), 'city_or_town'],
    'state_or_province over 150' => [validSavedAddressPayload(['state_or_province' => str_repeat('S', 151)]), 'state_or_province'],
    'postal_code non-ASCII' => [validSavedAddressPayload(['postal_code' => '55100é']), 'postal_code'],
    'postal_code over 32' => [validSavedAddressPayload(['postal_code' => str_repeat('9', 33)]), 'postal_code'],
    'lowercase country' => [validSavedAddressPayload(['country' => 'my']), 'country'],
    'unsupported country' => [validSavedAddressPayload(['country' => 'JP']), 'country'],
    'forbidden is_default field in POST' => [validSavedAddressPayload(['is_default' => true]), 'is_default'],
    'unknown extra field' => [validSavedAddressPayload(['user_id' => 1]), 'user_id'],
]);

test('saved address isolates ownership and never exposes another customer address via ID manipulation', function () {
    $customerA = createSavedAddressTestUser(['Customer'], 'MY');
    $customerB = createSavedAddressTestUser(['Customer'], 'MY');

    $addrAId = $this->actingAs($customerA, 'web')
        ->postJson('/api/saved-addresses', validSavedAddressPayload())
        ->assertCreated()
        ->json('data.id');

    // Customer B sees empty list
    $this->actingAs($customerB, 'sanctum')
        ->getJson('/api/saved-addresses')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    // Customer B cannot PUT, PATCH default, or DELETE Customer A's address -> 404 NOT_FOUND
    $this->actingAs($customerB, 'sanctum')
        ->putJson("/api/saved-addresses/{$addrAId}", validSavedAddressPayload(['recipient_full_name' => 'Hijack']))
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $this->actingAs($customerB, 'sanctum')
        ->patchJson("/api/saved-addresses/{$addrAId}/default")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    $this->actingAs($customerB, 'sanctum')
        ->deleteJson("/api/saved-addresses/{$addrAId}")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');

    expect(SavedAddress::query()->find($addrAId)?->recipient_full_name)->toBe('Alice Tan');
});

test('non-customer roles are denied all saved address endpoints with 403 FORBIDDEN and unauthenticated receives 401', function (array $roles) {
    $user = createSavedAddressTestUser($roles, null);

    $this->actingAs($user, 'web')->getJson('/api/saved-addresses')->assertForbidden();
    $this->actingAs($user, 'web')->postJson('/api/saved-addresses', validSavedAddressPayload())->assertForbidden();
    $this->actingAs($user, 'web')->putJson('/api/saved-addresses/1', validSavedAddressPayload())->assertForbidden();
    $this->actingAs($user, 'web')->patchJson('/api/saved-addresses/1/default')->assertForbidden();
    $this->actingAs($user, 'web')->deleteJson('/api/saved-addresses/1')->assertForbidden();
})->with([
    'Admin' => [['Admin']],
    'Manager' => [['Manager']],
    'Admin + Manager' => [['Admin', 'Manager']],
    'Staff' => [['Staff']],
    'Viewer' => [['Viewer']],
    'Empty roles' => [[]],
    'Invalid Customer + Manager' => [['Customer', 'Manager']],
]);

test('unauthenticated requests to saved addresses return 401 UNAUTHENTICATED and malformed addressId returns 422', function () {
    $this->getJson('/api/saved-addresses')->assertUnauthorized();
    $this->postJson('/api/saved-addresses', validSavedAddressPayload())->assertUnauthorized();

    $customer = createSavedAddressTestUser(['Customer'], 'MY');
    $this->actingAs($customer, 'web')
        ->patchJson('/api/saved-addresses/042/default')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    $this->actingAs($customer, 'web')
        ->deleteJson('/api/saved-addresses/not-a-number')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');
});
