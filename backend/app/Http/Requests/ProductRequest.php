<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

class ProductRequest extends FormRequest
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
            'description' => ['nullable', 'string', 'max:65535'],
            'sku' => ['present', 'string', 'min:1', 'max:64', 'regex:/\A[\x00-\x7F]*\z/D'],
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'image_reference' => self::imageReferenceRules(),
        ];
    }

    /**
     * @return array<int, string|Closure>
     */
    public static function imageReferenceRules(): array
    {
        return [
            'nullable',
            'string',
            'max:512',
            static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value)) {
                    return;
                }

                do {
                    if (preg_match('~\A(?:[\\\\/]|[A-Za-z]:|[A-Za-z][A-Za-z0-9+.-]*://)~', $value)
                        || preg_match('~(?:\A|[\\\\/])\.\.(?:[\\\\/]|\z)~', $value)) {
                        $fail('The image reference must be a relative storage key.');

                        return;
                    }

                    $decoded = rawurldecode($value);
                    if ($decoded === $value) {
                        break;
                    }
                    $value = $decoded;
                } while (true);
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['name', 'sku', 'description', 'category_id', 'image_reference'] as $field) {
            if (is_string($this->input($field))) {
                $value = $this->input($field);
                $value = $field === 'sku'
                    ? (preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $value) ?? trim($value, " \t\n\r\v\x0C"))
                    : Str::trim($value);
                $this->merge([$field => $value === '' && $field !== 'sku' ? null : $value]);
            }
        }
    }

    public function withValidator(Validator $validator): void
    {
        $body = $this->isJson() ? $this->json()->all() : $this->request->all();
        $validator->after(function (Validator $validator) use ($body): void {
            foreach (array_keys($body) as $field) {
                if (! is_string($field) || ! in_array($field, ['name', 'description', 'sku', 'category_id', 'image_reference'], true)) {
                    $validator->errors()->add((string) $field, 'Unknown request field.');
                }
            }

            $sku = $this->input('sku');
            if ($sku === '') {
                $validator->errors()->add('sku', 'The sku field is required.');
            } elseif (is_string($sku) && mb_strlen($sku) > 64 && ! $validator->errors()->has('sku')) {
                // Laravel skips non-implicit rules for NUL-only strings.
                $validator->errors()->add('sku', 'The sku field must not be greater than 64 characters.');
            }
        });
    }
}
