<?php

namespace App\Policies;

use App\Models\Product;
use App\Models\User;
use App\Support\RoleAbilityMap;

class ProductPolicy
{
    public function __construct(private readonly RoleAbilityMap $roleAbilityMap) {}

    public function viewAny(User $user): bool
    {
        return $this->hasAbility($user, 'products.view');
    }

    public function view(User $user, Product $product): bool
    {
        return $this->hasAbility($user, 'products.view');
    }

    public function create(User $user): bool
    {
        return $this->hasAbility($user, 'products.create');
    }

    public function update(User $user, Product $product): bool
    {
        return $this->hasAbility($user, 'products.update');
    }

    public function managePrices(User $user, Product $product): bool
    {
        return $this->hasAbility($user, 'manage_prices');
    }

    public function archive(User $user, Product $product): bool
    {
        return $this->hasAbility($user, 'products.archive');
    }

    public function reactivate(User $user, Product $product): bool
    {
        return $this->hasAbility($user, 'products.reactivate');
    }

    private function hasAbility(User $user, string $ability): bool
    {
        return $this->roleAbilityMap->allows(
            $user->roles()->pluck('role_name')->all(),
            $ability,
        );
    }
}
