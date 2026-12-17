<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Support\RoleAbilityMap;
use App\Support\RoleSetRules;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;

class ProductResource extends JsonResource
{
    /**
     * @param  list<string>|null  $effectiveRoles
     */
    public function __construct(
        mixed $resource,
        private readonly ?array $effectiveRoles = null,
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        $fields = [
            'id' => (string) $this->getKey(),
            'name' => $this->name,
            'description' => $this->description,
            'category' => [
                'id' => $this->category->getKey(),
                'name' => $this->category->name,
            ],
            'image_reference' => $this->image_reference,
        ];
        $prices = $this->prices->whereIn(
            'currency_code',
            array_values(config('country_currency', [])),
        );

        $user = $request->user();
        if (! $user instanceof User) {
            return $fields;
        }

        $effectiveRoles = $this->effectiveRoles ?? app(RoleSetRules::class)->effectiveRoleNames(
            $user->roles()->pluck('role_name')->all(),
        );
        $roleAbilityMap = app(RoleAbilityMap::class);

        if (in_array('Customer', $effectiveRoles, true)) {
            $currency = config("country_currency.{$user->account_country}");
            $price = $prices
                ->first(fn ($record) => $record->currency_code === $currency);
            if ($price && $roleAbilityMap->allows($effectiveRoles, 'products.view_selling_price')) {
                $fields['selling_price'] = [
                    'currency_code' => $price->currency_code,
                    'selling_price' => $price->selling_price,
                    'price_version' => (int) $price->price_version,
                ];
            }

            $availabilityStatus = $this->resource->getAttribute('catalogue_availability_status');
            if (! in_array($availabilityStatus, ['IN_STOCK', 'OUT_OF_STOCK'], true)) {
                throw new LogicException('Customer catalogue availability status was not loaded.');
            }
            $fields['availability_status'] = $availabilityStatus;

            return $fields;
        }

        if (! $roleAbilityMap->allows($effectiveRoles, 'products.view')) {
            return $fields;
        }

        if ($roleAbilityMap->allows($effectiveRoles, 'products.view_sku')) {
            $fields['sku'] = $this->sku;
        }

        if ($roleAbilityMap->allows($effectiveRoles, 'products.view_selling_price')) {
            $canViewCost = $roleAbilityMap->allows($effectiveRoles, 'products.view_cost_price');
            $fields['selling_prices'] = $prices->map(function ($price) use ($canViewCost): array {
                $record = [
                    'currency_code' => $price->currency_code,
                    'selling_price' => $price->selling_price,
                    'price_version' => (int) $price->price_version,
                ];
                if ($canViewCost) {
                    $record['cost_price'] = $price->cost_price;
                }

                return $record;
            })->values()->all();
        }

        $fields['is_active'] = (bool) $this->is_active;

        return $fields;
    }
}
