<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ProductPriceRequest extends FormRequest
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
        return $this->isJson() ? $this->json()->all() : $this->request->all();
    }

    public function rules(): array
    {
        return [
            'selling_price' => ['required', 'string', self::decimalRule()],
            'cost_price' => ['required', 'string', self::decimalRule()],
        ];
    }

    public static function decimalRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (self::normalizeDecimal($value) === null) {
                $fail('The '.$attribute.' must be a valid decimal string.');
            }
        };
    }

    public static function normalizeDecimal(mixed $value): ?string
    {
        if (! is_string($value)
            || ! preg_match('/\A([0-9]+)(?:\.([0-9]{1,2}))?\z/D', $value, $matches)) {
            return null;
        }

        $whole = ltrim($matches[1], '0');
        $whole = $whole === '' ? '0' : $whole;

        if (strlen($whole) > 10) {
            return null;
        }

        $fraction = str_pad($matches[2] ?? '', 2, '0');

        return $whole.'.'.$fraction;
    }

    public function withValidator(Validator $validator): void
    {
        $body = $this->isJson() ? $this->json()->all() : $this->request->all();
        $allowed = ['selling_price', 'cost_price'];

        $validator->after(function (Validator $validator) use ($body, $allowed): void {
            foreach (array_keys($body) as $field) {
                if (! is_string($field) || ! in_array($field, $allowed, true)) {
                    $validator->errors()->add((string) $field, 'Unknown request field.');
                }
            }
        });
    }
}
