<?php

use App\Support\RoleSetRules;

test('each canonical role is valid by itself', function (string $roleName) {
    expect((new RoleSetRules)->isValidRoleSet([$roleName]))->toBeTrue();
})->with([
    'Admin',
    'Manager',
    'Staff',
    'Viewer',
    'Customer',
]);

test('Admin and Manager is an approved combination', function () {
    expect((new RoleSetRules)->isValidRoleSet(['Manager', 'Admin']))->toBeTrue();
});

test('Staff and Viewer is prohibited', function () {
    expect((new RoleSetRules)->isValidRoleSet(['Staff', 'Viewer']))->toBeFalse();
});

test('Customer cannot be combined with an internal role', function (string $internalRole) {
    expect((new RoleSetRules)->isValidRoleSet(['Customer', $internalRole]))->toBeFalse();
})->with([
    'Admin',
    'Manager',
    'Staff',
    'Viewer',
]);

test('unapproved role combinations are rejected', function (array $roleNames) {
    expect((new RoleSetRules)->isValidRoleSet($roleNames))->toBeFalse();
})->with([
    [['Admin', 'Staff']],
    [['Admin', 'Viewer']],
    [['Manager', 'Staff']],
    [['Manager', 'Viewer']],
    [['Admin', 'Manager', 'Staff']],
]);

test('an empty role set is valid', function () {
    expect((new RoleSetRules)->isValidRoleSet([]))->toBeTrue();
});

test('duplicate role names are detected and invalidate the set', function () {
    $rules = new RoleSetRules;

    expect($rules->containsDuplicateRoleNames(['Admin', 'Admin']))->toBeTrue()
        ->and($rules->isValidRoleSet(['Admin', 'Admin']))->toBeFalse();
});

test('only canonical role names are recognized', function () {
    $rules = new RoleSetRules;

    expect($rules->isCanonicalRoleName('Admin'))->toBeTrue()
        ->and($rules->isCanonicalRoleName('admin'))->toBeFalse()
        ->and($rules->isCanonicalRoleName('Owner'))->toBeFalse()
        ->and($rules->isCanonicalRoleName(null))->toBeFalse()
        ->and($rules->isValidRoleSet(['Owner']))->toBeFalse();
});

test('role names are ordered canonically without discarding unknown values', function () {
    $rules = new RoleSetRules;

    expect($rules->orderedRoleNames([
        'Customer',
        'Viewer',
        'Admin',
        'Staff',
        'Manager',
    ]))->toBe([
        'Admin',
        'Manager',
        'Staff',
        'Viewer',
        'Customer',
    ]);

    expect($rules->orderedRoleNames(['Viewer', 'Other']))->toBe(['Viewer', 'Other']);
});

test('invalid stored role combinations provide no effective role names', function () {
    $rules = new RoleSetRules;

    expect($rules->effectiveRoleNames(['Staff', 'Viewer']))->toBe([]);
});

test('a valid complete replacement is accepted for an invalid legacy set', function () {
    $rules = new RoleSetRules;
    $invalidStoredSet = ['Manager', 'Staff'];
    $proposedReplacement = ['Admin', 'Manager'];

    expect($rules->isValidRoleSet($invalidStoredSet))->toBeFalse()
        ->and($rules->effectiveRoleNames($invalidStoredSet))->toBe([])
        ->and($rules->isValidRoleSet($proposedReplacement))->toBeTrue()
        ->and($rules->effectiveRoleNames($proposedReplacement))->toBe(['Admin', 'Manager']);
});
