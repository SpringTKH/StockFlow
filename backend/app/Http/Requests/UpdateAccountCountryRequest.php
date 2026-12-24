<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use JsonException;
use stdClass;

class UpdateAccountCountryRequest extends FormRequest
{
    /**
     * @var list<string>
     */
    private const ALLOWED_FIELDS = [
        'account_country',
        'default_address_id',
    ];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return $this->jsonObjectBody() ?? [];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'account_country' => [
                'required',
                'string',
                Rule::in(array_keys(config('country_currency', []))),
            ],
            'default_address_id' => [
                'sometimes',
                'nullable',
                self::defaultAddressIdRule(),
            ],
        ];
    }

    public static function defaultAddressIdRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null) {
                return;
            }

            if (is_int($value)) {
                if ($value <= 0) {
                    $fail('The '.$attribute.' must be a valid positive unsigned BIGINT identifier.');
                }

                return;
            }

            if (is_string($value) && StockAdjustmentRequest::isValidProductId($value)) {
                return;
            }

            $fail('The '.$attribute.' must be a valid positive unsigned BIGINT identifier.');
        };
    }

    public function withValidator(Validator $validator): void
    {
        $body = $this->jsonObjectBody();

        $validator->after(function (Validator $validator) use ($body): void {
            if ($body === null) {
                $validator->errors()->add('body', 'The request body must be a valid JSON object.');

                return;
            }

            foreach (array_keys($body) as $field) {
                if (! is_string($field) || ! in_array($field, self::ALLOWED_FIELDS, true)) {
                    $validator->errors()->add((string) $field, 'Unknown request field.');
                }
            }
        });
    }

    public function accountCountry(): string
    {
        return (string) $this->validated('account_country');
    }

    public function defaultAddressId(): ?string
    {
        $validated = $this->validated();

        if (! array_key_exists('default_address_id', $validated) || $validated['default_address_id'] === null) {
            return null;
        }

        return (string) $validated['default_address_id'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function jsonObjectBody(): ?array
    {
        if (! $this->isJson()) {
            return null;
        }

        $rawContent = $this->getContent();
        if (! is_string($rawContent) || trim($rawContent) === '') {
            return null;
        }

        try {
            $decodedObject = json_decode($rawContent, false, 512, JSON_THROW_ON_ERROR);
            if (! $decodedObject instanceof stdClass) {
                return null;
            }

            $decodedArray = json_decode($rawContent, true, 512, JSON_THROW_ON_ERROR);

            return is_array($decodedArray) ? $decodedArray : null;
        } catch (JsonException) {
            return null;
        }
    }
}
