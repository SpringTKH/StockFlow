<?php

namespace App\Policies;

use App\Models\User;
use App\Support\RoleAbilityMap;

class CartPolicy
{
    public function __construct(
        private readonly RoleAbilityMap $roleAbilityMap,
    ) {}

    public function view(User $user): bool
    {
        return $this->hasAbility($user, 'carts.view');
    }

    public function addItem(User $user): bool
    {
        return $this->hasAbility($user, 'carts.add_item');
    }

    public function updateItem(User $user): bool
    {
        return $this->hasAbility($user, 'carts.update_item');
    }

    public function removeItem(User $user): bool
    {
        return $this->hasAbility($user, 'carts.remove_item');
    }

    public function clearItems(User $user): bool
    {
        return $this->hasAbility($user, 'carts.clear_items');
    }

    private function hasAbility(User $user, string $ability): bool
    {
        return $this->roleAbilityMap->allows(
            $user->roles()->pluck('role_name')->all(),
            $ability,
        );
    }
}
