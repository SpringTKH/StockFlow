<?php

namespace App\Policies;

use App\Models\Inventory;
use App\Models\User;
use App\Support\RoleAbilityMap;

class InventoryPolicy
{
    public function __construct(
        private readonly RoleAbilityMap $roleAbilityMap,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->hasAbility($user, 'inventory.view');
    }

    public function view(User $user, Inventory $inventory): bool
    {
        return $this->hasAbility($user, 'inventory.view');
    }

    public function adjust(User $user): bool
    {
        return $this->hasAbility($user, 'inventory.adjust');
    }

    public function stockIn(User $user): bool
    {
        return $this->hasAbility($user, 'inventory.stock_in');
    }

    public function stockOut(User $user): bool
    {
        return $this->hasAbility($user, 'inventory.stock_out');
    }

    public function reverseManual(User $user): bool
    {
        return $this->hasAbility($user, 'inventory.reverse_manual');
    }

    private function hasAbility(User $user, string $ability): bool
    {
        return $this->roleAbilityMap->allows(
            $user->roles()->pluck('role_name')->all(),
            $ability,
        );
    }
}
