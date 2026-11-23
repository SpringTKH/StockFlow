<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->getKey(),
            'name' => $this->name,
            'email' => $this->email,
            'account_country' => $this->account_country,
            'default_currency' => config("country_currency.{$this->account_country}"),
            'roles' => $this->roles->pluck('role_name')->values(),
        ];
    }
}
