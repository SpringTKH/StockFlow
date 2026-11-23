<?php

namespace App\Support;

final class RoleSetRules
{
    public const ROLE_ORDER = [
        'Admin',
        'Manager',
        'Staff',
        'Viewer',
        'Customer',
    ];

    public function isCanonicalRoleName(mixed $roleName): bool
    {
        return is_string($roleName) && in_array($roleName, self::ROLE_ORDER, true);
    }

    public function containsDuplicateRoleNames(array $roleNames): bool
    {
        $seen = [];

        foreach ($roleNames as $roleName) {
            if (! is_string($roleName)) {
                continue;
            }

            if (isset($seen[$roleName])) {
                return true;
            }

            $seen[$roleName] = true;
        }

        return false;
    }

    public function isValidRoleSet(array $roleNames): bool
    {
        if (! array_is_list($roleNames) || $this->containsDuplicateRoleNames($roleNames)) {
            return false;
        }

        foreach ($roleNames as $roleName) {
            if (! $this->isCanonicalRoleName($roleName)) {
                return false;
            }
        }

        if (count($roleNames) <= 1) {
            return true;
        }

        if (in_array('Customer', $roleNames, true)) {
            return false;
        }

        return $this->orderedRoleNames($roleNames) === ['Admin', 'Manager'];
    }

    public function effectiveRoleNames(array $storedRoleNames): array
    {
        if (! $this->isValidRoleSet($storedRoleNames)) {
            return [];
        }

        return $this->orderedRoleNames($storedRoleNames);
    }

    public function orderedRoleNames(array $roleNames): array
    {
        $ordered = [];

        foreach (self::ROLE_ORDER as $canonicalRoleName) {
            foreach ($roleNames as $roleName) {
                if ($roleName === $canonicalRoleName) {
                    $ordered[] = $roleName;
                }
            }
        }

        foreach ($roleNames as $roleName) {
            if (! $this->isCanonicalRoleName($roleName)) {
                $ordered[] = $roleName;
            }
        }

        return $ordered;
    }
}
