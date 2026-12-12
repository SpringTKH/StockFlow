<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Support\RoleSetRules;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    /**
     * @param  list<string>|null  $effectiveRoles
     */
    public function __construct(
        mixed $resource,
        private readonly ?array $effectiveRoles = null,
        private readonly bool $includeDetails = false,
    ) {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $roles = $this->resolveEffectiveRoles($request);
        $isViewer = $roles === ['Viewer'];
        $isCustomer = $roles === ['Customer'];
        $isAdminOrManager = in_array('Admin', $roles, true) || in_array('Manager', $roles, true);
        $isStaff = $roles === ['Staff'];

        $rawId = $this->resource->getAttributes()[$this->resource->getKeyName()] ?? $this->getKey();
        $rawCustomerId = $this->resource->getAttributes()['customer_id'] ?? $this->customer_id;
        $rawCancelledBy = $this->resource->getAttributes()['cancelled_by'] ?? $this->cancelled_by;

        $canViewActorIds = $isAdminOrManager || $isStaff || $isCustomer;

        $fields = [
            'id' => (string) $rawId,
        ];

        if ($canViewActorIds) {
            $fields['customer_id'] = (string) $rawCustomerId;
            $fields['cancelled_by'] = $rawCancelledBy !== null ? (string) $rawCancelledBy : null;
        }

        $fields['order_status'] = $this->order_status;
        $fields['payment_status'] = $this->payment_status;
        $fields['order_currency'] = $this->order_currency;
        $fields['subtotal'] = (string) $this->subtotal;
        $fields['shipping_fee_snapshot'] = (string) $this->shipping_fee_snapshot;
        $fields['total'] = (string) $this->total;
        $fields['cancellation_reason'] = $this->cancellation_reason;
        $fields['created_at'] = $this->created_at->copy()->utc()->format('Y-m-d\TH:i:s.u\Z');
        $fields['updated_at'] = $this->updated_at->copy()->utc()->format('Y-m-d\TH:i:s.u\Z');

        if (! $this->includeDetails || $isViewer) {
            return $fields;
        }

        if ($isAdminOrManager || $isStaff || $isCustomer) {
            $includeSku = $isAdminOrManager || $isStaff;
            $fields['items'] = $this->items
                ->map(fn ($item): array => (new OrderItemResource($item, $includeSku))->resolve($request))
                ->values()
                ->all();
        }

        if ($isAdminOrManager || $isCustomer) {
            $fields['shipping_address'] = $this->addressSnapshot !== null
                ? (new OrderAddressSnapshotResource($this->addressSnapshot))->resolve($request)
                : null;
        }

        return $fields;
    }

    /**
     * @return list<string>
     */
    private function resolveEffectiveRoles(Request $request): array
    {
        if ($this->effectiveRoles !== null) {
            return $this->effectiveRoles;
        }

        $user = $request->user();
        if (! $user instanceof User) {
            return [];
        }

        return app(RoleSetRules::class)->effectiveRoleNames(
            $user->roles()->pluck('role_name')->all(),
        );
    }
}
