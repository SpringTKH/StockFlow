<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Support\RoleSetRules;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CategoryResource extends JsonResource
{
    /**
     * @return array<string, int|string|bool>
     */
    public function toArray(Request $request): array
    {
        $fields = [
            'id' => $this->getKey(),
            'name' => $this->name,
        ];
        $user = $request->user();

        if (! $user instanceof User) {
            return $fields;
        }

        $effectiveRoles = app(RoleSetRules::class)->effectiveRoleNames(
            $user->roles()->pluck('role_name')->all(),
        );

        if (in_array('Customer', $effectiveRoles, true)) {
            return $fields;
        }

        if (array_intersect($effectiveRoles, ['Admin', 'Manager', 'Staff', 'Viewer']) !== []) {
            $fields['is_active'] = (bool) $this->is_active;
        }

        return $fields;
    }
}
