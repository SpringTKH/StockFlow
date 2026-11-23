<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ProductUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['present', 'nullable', 'string', 'max:65535'],
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'image_reference' => ['present', ...ProductRequest::imageReferenceRules()],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
        if (is_string($this->input('image_reference'))) {
            $this->merge(['image_reference' => trim($this->input('image_reference'))]);
        }
    }

    public function withValidator(Validator $validator): void
    {
        $body = $this->isJson() ? $this->json()->all() : $this->request->all();
        $allowed = ['name', 'description', 'category_id', 'image_reference'];
        $validator->after(function (Validator $validator) use ($body, $allowed): void {
            foreach (array_keys($body) as $field) {
                if (! is_string($field) || ! in_array($field, $allowed, true)) {
                    $validator->errors()->add((string) $field, 'Unknown request field.');
                }
            }

        });
    }
}
