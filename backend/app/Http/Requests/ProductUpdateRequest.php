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

    /**
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        $body = $this->isJson() ? $this->json()->all() : $this->request->all();

        if (array_key_exists('name', $body) && is_string($body['name'])) {
            $body['name'] = trim($body['name']);
        }
        if (array_key_exists('image_reference', $body) && is_string($body['image_reference'])) {
            $body['image_reference'] = trim($body['image_reference']);
        }

        return $body;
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
