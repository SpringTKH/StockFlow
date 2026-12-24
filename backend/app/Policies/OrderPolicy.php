<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;
use App\Support\RoleAbilityMap;

class OrderPolicy
{
    public function __construct(
        private readonly RoleAbilityMap $roleAbilityMap,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->hasAbility($user, 'orders.view');
    }

    public function view(User $user, Order $order): bool
    {
        return $this->allowsOrderAccess($user, $order, 'orders.view');
    }

    public function create(User $user): bool
    {
        return $this->hasAbility($user, 'orders.create');
    }

    public function advanceStatus(User $user, ?Order $order = null): bool
    {
        return $this->hasAbility($user, 'orders.advance_status');
    }

    public function cancel(User $user, ?Order $order = null): bool
    {
        if ($order === null) {
            return $this->hasAbility($user, 'orders.cancel');
        }

        return $this->allowsOrderAccess($user, $order, 'orders.cancel');
    }

    public function viewFulfillment(User $user, Order $order): bool
    {
        return $this->allowsOrderAccess($user, $order, 'orders.view_fulfillment');
    }

    public function viewStaffFulfillment(User $user, ?Order $order = null): bool
    {
        $roleNames = $user->roles()->pluck('role_name')->all();

        if (! $this->roleAbilityMap->allows($roleNames, 'orders.view_fulfillment')) {
            return false;
        }

        // Staff fulfilment endpoint is restricted to internal fulfilment roles (Staff, Admin, Manager).
        return ! in_array('Customer', $roleNames, true);
    }

    private function hasAbility(User $user, string $ability): bool
    {
        return $this->roleAbilityMap->allows(
            $user->roles()->pluck('role_name')->all(),
            $ability,
        );
    }

    private function allowsOrderAccess(User $user, Order $order, string $ability): bool
    {
        $roleNames = $user->roles()->pluck('role_name')->all();

        if (! $this->roleAbilityMap->allows($roleNames, $ability)) {
            return false;
        }

        if (in_array('Customer', $roleNames, true)) {
            return $this->isOrderOwner($user, $order);
        }

        return true;
    }

    private function isOrderOwner(User $user, Order $order): bool
    {
        $userId = $user->getAttributes()[$user->getKeyName()] ?? null;
        $customerId = $order->getAttributes()['customer_id'] ?? null;

        if ($userId === null || $customerId === null || $userId === '' || $customerId === '') {
            return false;
        }

        return (string) $customerId === (string) $userId;
    }
}
