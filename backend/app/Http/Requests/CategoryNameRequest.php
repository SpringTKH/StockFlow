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
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        $body = $this->isJson()
            ? $this->json()->all()
            : $this->request->all();

        if (array_key_exists('name', $body) && is_string($body['name'])) {
            $body['name'] = trim($body['name']);
        }

        return $body;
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
