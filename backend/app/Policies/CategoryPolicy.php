<?php

namespace App\Policies;

use App\Models\Category;
use App\Models\User;
use App\Support\RoleAbilityMap;

class CategoryPolicy
{
    public function __construct(
        private readonly RoleAbilityMap $roleAbilityMap,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->hasAbility($user, 'categories.view');
    }

    public function view(User $user, Category $category): bool
    {
        $roleNames = $user->roles()->pluck('role_name')->all();

        return $this->roleAbilityMap->allows($roleNames, 'categories.view')
            && (! in_array('Customer', $roleNames, true) || (bool) $category->is_active);
    }

    public function create(User $user): bool
    {
        return $this->hasAbility($user, 'categories.manage');
    }

    public function update(User $user, Category $category): bool
    {
        return $this->hasAbility($user, 'categories.manage');
    }

    public function archive(User $user, Category $category): bool
    {
        return $this->hasAbility($user, 'categories.manage');
    }

    public function reactivate(User $user, Category $category): bool
    {
        return $this->hasAbility($user, 'categories.manage');
    }

    public function delete(User $user, Category $category): bool
    {
        return false;
    }

    private function hasAbility(User $user, string $ability): bool
    {
        return $this->roleAbilityMap->allows(
            $user->roles()->pluck('role_name')->all(),
            $ability,
        );
    }
}
