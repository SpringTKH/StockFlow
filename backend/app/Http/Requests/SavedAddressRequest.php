<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use JsonException;
use stdClass;

class SavedAddressRequest extends FormRequest
{
    /**
     * @var list<string>
     */
    private const ALLOWED_FIELDS = [
        'recipient_full_name',
        'contact_phone_number',
        'address_line_1',
        'address_line_2',
        'city_or_town',
        'state_or_province',
        'postal_code',
        'country',
    ];

    /**
     * @var list<string>
     */
    private const TRIMMED_STRING_FIELDS = [
        'recipient_full_name',
        'contact_phone_number',
        'address_line_1',
        'address_line_2',
        'city_or_town',
        'state_or_province',
        'postal_code',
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
        $body = $this->jsonObjectBody();

        if ($body === null) {
            return [];
        }

        foreach (self::TRIMMED_STRING_FIELDS as $field) {
            if (array_key_exists($field, $body) && is_string($body[$field])) {
                $trimmed = Str::trim($body[$field]);
                $body[$field] = ($field === 'address_line_2' && $trimmed === '') ? null : $trimmed;
            }
        }

        return $body;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'recipient_full_name' => ['required', 'string', 'max:255'],
            'contact_phone_number' => ['required', 'string', 'max:32', 'regex:/\A[0-9+\-\s()]{6,32}\z/'],
            'address_line_1' => ['required', 'string', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'city_or_town' => ['required', 'string', 'max:150'],
            'state_or_province' => ['required', 'string', 'max:150'],
            'postal_code' => ['required', 'string', 'max:32', 'regex:/\A[\x20-\x7E]{1,32}\z/D'],
            'country' => ['required', 'string', Rule::in(array_keys(config('country_currency', [])))],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $body = $this->jsonObjectBody();
        $addressId = $this->route('addressId');

        $validator->after(function (Validator $validator) use ($body, $addressId): void {
            if ($body === null) {
                $validator->errors()->add('body', 'The request body must be a valid JSON object.');
            } else {
                foreach (array_keys($body) as $field) {
                    if (! is_string($field) || ! in_array($field, self::ALLOWED_FIELDS, true)) {
                        $validator->errors()->add((string) $field, 'Unknown request field.');
                    }
                }
            }

            if ($addressId !== null && ! StockAdjustmentRequest::isValidProductId($addressId)) {
                $validator->errors()->add('addressId', 'The addressId must be a valid positive unsigned BIGINT identifier.');
            }
        });
    }

    public function addressId(): string
    {
        return (string) $this->route('addressId');
    }

    /**
     * @return array{
     *     recipient_full_name: string,
     *     contact_phone_number: string,
     *     address_line_1: string,
     *     address_line_2: ?string,
     *     city_or_town: string,
     *     state_or_province: string,
     *     postal_code: string,
     *     country: string
     * }
     */
    public function normalizedPayload(): array
    {
        $validated = $this->validated();

        return [
            'recipient_full_name' => (string) $validated['recipient_full_name'],
            'contact_phone_number' => (string) $validated['contact_phone_number'],
            'address_line_1' => (string) $validated['address_line_1'],
            'address_line_2' => array_key_exists('address_line_2', $validated) && $validated['address_line_2'] !== null
                ? (string) $validated['address_line_2']
                : null,
            'city_or_town' => (string) $validated['city_or_town'],
            'state_or_province' => (string) $validated['state_or_province'],
            'postal_code' => (string) $validated['postal_code'],
            'country' => (string) $validated['country'],
        ];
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
