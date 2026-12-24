<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use JsonException;
use stdClass;

class CheckoutRequest extends FormRequest
{
    private const MAX_PRICE_VERSION = 4294967295;

    /**
     * @var list<string>
     */
    private const ALLOWED_FIELDS = [
        'idempotency_key',
        'shipping_address_id',
        'price_versions',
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
            'idempotency_key' => ['required', 'string', StockAdjustmentRequest::idempotencyKeyRule()],
            'shipping_address_id' => ['sometimes', 'nullable', UpdateAccountCountryRequest::defaultAddressIdRule()],
            'price_versions' => ['required'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $decodedObject = $this->rawJsonObject();
        $body = $this->jsonObjectBody();

        $validator->after(function (Validator $validator) use ($decodedObject, $body): void {
            if ($decodedObject === null || $body === null) {
                $validator->errors()->add('body', 'The request body must be a valid JSON object.');

                return;
            }

            foreach (array_keys($body) as $field) {
                if (! is_string($field) || ! in_array($field, self::ALLOWED_FIELDS, true)) {
                    $validator->errors()->add((string) $field, 'Unknown request field.');
                }
            }

            $idempotencyKey = $body['idempotency_key'] ?? null;
            if (is_string($idempotencyKey) && ! $validator->errors()->has('idempotency_key')) {
                if (trim($idempotencyKey) === '') {
                    $validator->errors()->add('idempotency_key', 'The idempotency_key field is required.');
                } elseif (strlen($idempotencyKey) > 128) {
                    $validator->errors()->add('idempotency_key', 'The idempotency_key field must not be greater than 128 characters.');
                }
            }

            if (! property_exists($decodedObject, 'price_versions')) {
                return;
            }

            $rawPriceVersions = $decodedObject->price_versions;
            if (! $rawPriceVersions instanceof stdClass) {
                $validator->errors()->add('price_versions', 'The price_versions field must be a JSON object mapping product IDs to positive integer versions.');

                return;
            }

            $entries = get_object_vars($rawPriceVersions);
            if ($entries === []) {
                $validator->errors()->add('price_versions', 'The price_versions object must not be empty.');

                return;
            }

            foreach ($entries as $productId => $version) {
                $productIdStr = (string) $productId;
                if (! StockAdjustmentRequest::isValidProductId($productIdStr)) {
                    $validator->errors()->add(
                        "price_versions.{$productIdStr}",
                        'Every price_versions key must be a valid positive unsigned BIGINT product identifier.',
                    );

                    continue;
                }

                if (! is_int($version) || $version < 1 || $version > self::MAX_PRICE_VERSION) {
                    $validator->errors()->add(
                        "price_versions.{$productIdStr}",
                        'Every expected price version must be a positive integer.',
                    );
                }
            }
        });
    }

    public function idempotencyKey(): string
    {
        return (string) $this->validated('idempotency_key');
    }

    public function shippingAddressId(): ?string
    {
        $validated = $this->validated();

        if (! array_key_exists('shipping_address_id', $validated) || $validated['shipping_address_id'] === null) {
            return null;
        }

        return (string) $validated['shipping_address_id'];
    }

    /**
     * @return array<string, int>
     */
    public function priceVersions(): array
    {
        $decodedObject = $this->rawJsonObject();
        if ($decodedObject === null || ! property_exists($decodedObject, 'price_versions') || ! $decodedObject->price_versions instanceof stdClass) {
            return [];
        }

        $result = [];
        foreach (get_object_vars($decodedObject->price_versions) as $productId => $version) {
            $result[(string) $productId] = (int) $version;
        }

        return $result;
    }

    private function rawJsonObject(): ?stdClass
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

            return $decodedObject instanceof stdClass ? $decodedObject : null;
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function jsonObjectBody(): ?array
    {
        if ($this->rawJsonObject() === null) {
            return null;
        }

        try {
            $decodedArray = json_decode((string) $this->getContent(), true, 512, JSON_THROW_ON_ERROR);

            return is_array($decodedArray) ? $decodedArray : null;
        } catch (JsonException) {
            return null;
        }
    }
}
