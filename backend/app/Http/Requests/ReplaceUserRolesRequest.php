<?php

namespace App\Http\Requests;

use App\Support\RoleSetRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ReplaceUserRolesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'roles' => ['present', 'array'],
            'roles.*' => ['string', 'distinct:strict', Rule::in(RoleSetRules::ROLE_ORDER)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return $this->getInputSource()->all();
    }

    public function withValidator(Validator $validator): void
    {
        $input = $this->validationData();
        $roleSetRules = app(RoleSetRules::class);

        $validator->after(function (Validator $validator) use ($input, $roleSetRules): void {
            foreach (array_keys($input) as $field) {
                if ($field !== 'roles') {
                    $validator->errors()->add((string) $field, 'Unknown request field.');
                }
            }

            if (! isset($input['roles']) || ! is_array($input['roles'])) {
                return;
            }

            foreach ($validator->errors()->keys() as $field) {
                if ($field === 'roles' || str_starts_with($field, 'roles.')) {
                    return;
                }
            }

            if (! array_is_list($input['roles'])) {
                $validator->errors()->add('roles', 'The roles must be a list.');

                return;
            }

            if (! $roleSetRules->isValidRoleSet($input['roles'])) {
                $validator->errors()->add('roles', 'The selected role combination is not allowed.');
            }
        });
    }
}
