<?php

namespace App\Policies;

use App\Models\User;
use App\Support\RoleAbilityMap;

class UserPolicy
{
    public function __construct(
        private readonly RoleAbilityMap $roleAbilityMap,
    ) {}

    public function replaceRoles(User $actor, ?User $target = null): bool
    {
        return $this->roleAbilityMap->allows(
            $actor->roles()->pluck('role_name')->all(),
            'user.roles.replace',
        );
    }
}
