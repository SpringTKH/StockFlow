<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderAddressSnapshotResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'recipient_full_name' => $this->recipient_full_name,
            'contact_phone_number' => $this->contact_phone_number,
            'address_line_1' => $this->address_line_1,
            'address_line_2' => $this->address_line_2,
            'city_or_town' => $this->city_or_town,
            'state_or_province' => $this->state_or_province,
            'postal_code' => $this->postal_code,
            'country' => $this->country,
        ];
    }
}
