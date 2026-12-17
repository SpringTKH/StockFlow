<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Support\RoleSetRules;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CategoryResource extends JsonResource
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

        $effectiveRoles = $this->effectiveRoles ?? app(RoleSetRules::class)->effectiveRoleNames(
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
