<?php

namespace App\Models;

use App\Support\RoleAbilityMap;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /**
     * @param  Builder<Category>  $query
     * @return Builder<Category>
     */
    public function scopeVisibleTo(
        Builder $query,
        User $user,
        RoleAbilityMap $roleAbilityMap,
    ): Builder {
        $roleNames = $user->roles()->pluck('role_name')->all();

        if (! $roleAbilityMap->allows($roleNames, 'categories.view')) {
            return $query->whereRaw('1 = 0');
        }

        if (in_array('Customer', $roleNames, true)) {
            return $query->where('is_active', true);
        }

        return $query;
    }
}
