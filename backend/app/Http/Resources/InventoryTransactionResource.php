<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InventoryTransactionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'inventory_id' => (string) $this->inventory_id,
            'product_id' => (string) $this->inventory->product_id,
            'product' => [
                'id' => (string) $this->inventory->product->getKey(),
                'name' => $this->inventory->product->name,
                'sku' => $this->inventory->product->sku,
                'is_active' => (bool) $this->inventory->product->is_active,
            ],
            'reference_number' => $this->reference_number,
            'transaction_type' => $this->transaction_type,
            'movement_direction' => $this->movement_direction,
            'quantity' => (int) $this->quantity,
            'reason' => $this->reason,
            'performed_by' => $this->user !== null
                ? [
                    'id' => (string) $this->user->getKey(),
                    'name' => $this->user->name,
                ]
                : null,
            'order_id' => $this->order_id !== null ? (string) $this->order_id : null,
            'reversal_of_transaction_id' => $this->reversal_of_transaction_id !== null
                ? (string) $this->reversal_of_transaction_id
                : null,
            'restores_transaction_id' => $this->restores_transaction_id !== null
                ? (string) $this->restores_transaction_id
                : null,
            'created_at' => $this->created_at->copy()->utc()->format('Y-m-d\TH:i:s.u\Z'),
        ];
    }
}
