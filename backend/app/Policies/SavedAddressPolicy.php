<?php

namespace App\Policies;

use App\Models\SavedAddress;
use App\Models\User;
use App\Support\RoleAbilityMap;

class SavedAddressPolicy
{
    public function __construct(
        private readonly RoleAbilityMap $roleAbilityMap,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->hasAbility($user, 'saved_addresses.view_own');
    }

    public function view(User $user, SavedAddress $savedAddress): bool
    {
        return $this->hasAbility($user, 'saved_addresses.view_own')
            && $this->isOwner($user, $savedAddress);
    }

    public function create(User $user): bool
    {
        return $this->hasAbility($user, 'saved_addresses.manage_own');
    }

    public function update(User $user, SavedAddress $savedAddress): bool
    {
        return $this->hasAbility($user, 'saved_addresses.manage_own')
            && $this->isOwner($user, $savedAddress);
    }

    public function delete(User $user, SavedAddress $savedAddress): bool
    {
        return $this->hasAbility($user, 'saved_addresses.manage_own')
            && $this->isOwner($user, $savedAddress);
    }

    public function setDefault(User $user, SavedAddress $savedAddress): bool
    {
        return $this->hasAbility($user, 'saved_addresses.manage_own')
            && $this->isOwner($user, $savedAddress);
    }

    private function hasAbility(User $user, string $ability): bool
    {
        return $this->roleAbilityMap->allows(
            $user->roles()->pluck('role_name')->all(),
            $ability,
        );
    }

    private function isOwner(User $user, SavedAddress $savedAddress): bool
    {
        $userId = $user->getAttributes()[$user->getKeyName()] ?? $user->getKey();
        $ownerId = $savedAddress->getAttributes()['user_id'] ?? $savedAddress->user_id;

        if ($userId === null || $ownerId === null || $userId === '' || $ownerId === '') {
            return false;
        }

        return (string) $ownerId === (string) $userId;
    }
}
