<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderItemResource extends JsonResource
{
    public function __construct(
        mixed $resource,
        private readonly bool $includeSku = false,
    ) {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $rawId = $this->resource->getAttributes()[$this->resource->getKeyName()] ?? $this->getKey();
        $rawProductId = $this->resource->getAttributes()['product_id'] ?? $this->product_id;

        $fields = [
            'id' => (string) $rawId,
            'product_id' => (string) $rawProductId,
            'product_name_snapshot' => $this->product_name_snapshot,
        ];

        if ($this->includeSku) {
            $fields['sku_snapshot'] = $this->sku_snapshot;
        }

        $fields['quantity'] = (int) $this->quantity;
        $fields['unit_price_snapshot'] = (string) $this->unit_price_snapshot;
        $fields['currency_code'] = $this->currency_code;

        return $fields;
    }
}
