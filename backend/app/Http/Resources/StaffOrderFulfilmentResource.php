<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StaffOrderFulfilmentResource extends JsonResource
{
    /**
     * Minimal fulfilment view for Staff / Admin / Manager (API-08 / REQUIREMENTS.md §4 L518-527).
     *
     * Strictly excludes Customer Account Profile, Email, Account Country, Saved Address list,
     * Payment Status, monetary order totals, and cancellation actor metadata.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $rawId = $this->resource->getAttributes()[$this->resource->getKeyName()] ?? $this->getKey();

        return [
            'order_id' => (string) $rawId,
            'order_status' => $this->order_status,
            'shipping_address' => $this->addressSnapshot !== null
                ? (new OrderAddressSnapshotResource($this->addressSnapshot))->resolve($request)
                : null,
            'items' => $this->items
                ->map(fn ($item): array => (new OrderItemResource($item, includeSku: true))->resolve($request))
                ->values()
                ->all(),
        ];
    }
}
