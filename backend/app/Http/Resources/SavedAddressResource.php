<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SavedAddressResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $rawId = $this->resource->getAttributes()[$this->resource->getKeyName()] ?? $this->getKey();

        return [
            'id' => (string) $rawId,
            'recipient_full_name' => $this->recipient_full_name,
            'contact_phone_number' => $this->contact_phone_number,
            'address_line_1' => $this->address_line_1,
            'address_line_2' => $this->address_line_2,
            'city_or_town' => $this->city_or_town,
            'state_or_province' => $this->state_or_province,
            'postal_code' => $this->postal_code,
            'country' => $this->country,
            'is_default' => (bool) $this->is_default,
            'created_at' => $this->created_at?->copy()->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'updated_at' => $this->updated_at?->copy()->utc()->format('Y-m-d\TH:i:s.u\Z'),
        ];
    }
}
