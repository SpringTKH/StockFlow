<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;
use App\Support\RoleAbilityMap;

class PaymentAttemptPolicy
{
    public function __construct(
        private readonly RoleAbilityMap $roleAbilityMap,
    ) {}

    public function viewForOrder(User $user, ?Order $order = null): bool
    {
        $roleNames = $user->roles()->pluck('role_name')->all();

        if (! $this->roleAbilityMap->allows($roleNames, 'payment_attempts.view')) {
            return false;
        }

        if ($order !== null && in_array('Customer', $roleNames, true)) {
            return $this->isOrderOwner($user, $order);
        }

        return true;
    }

    public function processForOrder(User $user, ?Order $order = null): bool
    {
        $roleNames = $user->roles()->pluck('role_name')->all();

        if (! $this->roleAbilityMap->allows($roleNames, 'payment_attempts.process_own')) {
            return false;
        }

        if ($order !== null) {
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
