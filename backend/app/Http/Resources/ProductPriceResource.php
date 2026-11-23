<?php

namespace App\Http\Resources;

use App\Models\ProductPrice;
use App\Models\User;
use App\Support\RoleAbilityMap;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductPriceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $canViewCost = $user instanceof User
            && app(RoleAbilityMap::class)->allows(
                $user->roles()->pluck('role_name')->all(),
                'products.view_cost_price',
            );

        return self::fieldsFor($this->resource, $canViewCost);
    }

    public static function fieldsFor(ProductPrice $price, bool $includeCost = false): array
    {
        $fields = [
            'currency_code' => $price->currency_code,
            'selling_price' => $price->selling_price,
            'price_version' => (int) $price->price_version,
        ];

        if ($includeCost) {
            $fields['cost_price'] = $price->cost_price;
        }

        return $fields;
    }
}
