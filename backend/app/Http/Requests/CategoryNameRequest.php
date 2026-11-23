<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CategoryNameRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');

        if (is_string($name)) {
            $this->merge(['name' => trim($name)]);
        }
    }

    public function withValidator(Validator $validator): void
    {
        $body = $this->isJson()
            ? $this->json()->all()
            : $this->request->all();

        $validator->after(function (Validator $validator) use ($body): void {
            foreach (array_keys($body) as $field) {
                if ($field !== 'name') {
                    $validator->errors()->add((string) $field, 'Unknown request field.');
                }
            }
        });
    }
}
