<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InventoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'product_id' => (string) $this->product_id,
            'product' => [
                'id' => (string) $this->product->getKey(),
                'name' => $this->product->name,
                'sku' => $this->product->sku,
                'is_active' => (bool) $this->product->is_active,
            ],
            'current_stock' => (int) $this->current_stock,
        ];
    }
}
