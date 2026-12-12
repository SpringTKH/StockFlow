<?php

namespace App\Models;

use App\Support\RoleAbilityMap;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Product extends Model
{
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        if ($field !== null && $field !== $this->getRouteKeyName()) {
            return parent::resolveRouteBindingQuery($query, $value, $field);
        }

        return $query->whereStrictId((string) $value);
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeWhereStrictId(Builder $query, string $id): Builder
    {
        if (! preg_match('/\A[0-9]+\z/D', $id)) {
            return $query->whereRaw('1 = 0');
        }

        $id = ltrim($id, '0');
        $id = $id === '' ? '0' : $id;
        $maxId = '18446744073709551615';

        if (strlen($id) > strlen($maxId)
            || (strlen($id) === strlen($maxId) && strcmp($id, $maxId) > 0)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereRaw('products.id = CAST(? AS UNSIGNED)', [$id]);
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(ProductPrice::class);
    }

    public function inventory(): HasOne
    {
        return $this->hasOne(Inventory::class);
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeVisibleTo(
        Builder $query,
        User $user,
        RoleAbilityMap $roleAbilityMap,
    ): Builder {
        $roleNames = $user->roles()->pluck('role_name')->all();

        if (! $roleAbilityMap->allows($roleNames, 'products.view')) {
            return $query->whereRaw('1 = 0');
        }

        if (in_array('Customer', $roleNames, true)) {
            return $query->where('is_active', true)
                ->whereHas('category', fn (Builder $categoryQuery) => $categoryQuery->where('is_active', true));
        }

        return $query;
    }
}
