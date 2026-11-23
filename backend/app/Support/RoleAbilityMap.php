<?php

namespace App\Support;

final class RoleAbilityMap
{
    private const ROLE_GRANTS = [
        'user.roles.replace' => ['Admin'],
        'account_country.update_own' => ['Customer'],
        'products.view' => ['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'],
        'products.create' => ['Admin', 'Manager'],
        'products.update' => ['Admin', 'Manager'],
        'manage_prices' => ['Admin', 'Manager'],
        'products.archive' => ['Admin', 'Manager'],
        'products.reactivate' => ['Admin', 'Manager'],
        'products.view_selling_price' => ['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'],
        'products.view_cost_price' => ['Admin', 'Manager'],
        'products.view_sku' => ['Admin', 'Manager', 'Staff', 'Viewer'],
        'categories.view' => ['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'],
        'categories.manage' => ['Admin', 'Manager'],
        'inventory.view' => ['Admin', 'Manager', 'Staff', 'Viewer'],
        'inventory.stock_in' => ['Admin', 'Manager', 'Staff'],
        'inventory.stock_out' => ['Admin', 'Manager', 'Staff'],
        'inventory.adjust' => ['Admin', 'Manager'],
        'inventory.reverse_manual' => ['Admin', 'Manager'],
        'carts.view' => ['Customer'],
        'carts.add_item' => ['Customer'],
        'carts.update_item' => ['Customer'],
        'carts.remove_item' => ['Customer'],
        'carts.clear_items' => ['Customer'],
        'orders.view' => ['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'],
        'orders.create' => ['Customer'],
        'orders.cancel' => ['Admin', 'Manager', 'Staff', 'Customer'],
        'orders.advance_status' => ['Admin', 'Manager'],
        'orders.view_fulfillment' => ['Admin', 'Manager', 'Staff', 'Customer'],
        'payment_attempts.view' => ['Admin', 'Manager', 'Staff', 'Customer'],
        'payment_attempts.process_own' => ['Customer'],
        'saved_addresses.view_own' => ['Customer'],
        'saved_addresses.manage_own' => ['Customer'],
        'saved_addresses.use_at_checkout' => ['Customer'],
    ];

    public function __construct(
        private readonly RoleSetRules $roleSetRules,
    ) {}

    /**
     * @param  list<mixed>  $assignedRoleNames
     */
    public function allows(array $assignedRoleNames, string $ability): bool
    {
        $grantedRoles = self::ROLE_GRANTS[$ability] ?? [];

        if ($grantedRoles === []) {
            return false;
        }

        return array_intersect(
            $this->roleSetRules->effectiveRoleNames($assignedRoleNames),
            $grantedRoles,
        ) !== [];
    }
}
