<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use JsonException;
use stdClass;

class UpdateCartItemRequest extends FormRequest
{
    /**
     * @var list<string>
     */
    private const ALLOWED_FIELDS = [
        'quantity',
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
            'quantity' => ['required', AddCartItemRequest::quantityRule()],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $body = $this->jsonObjectBody();
        $cartItemId = $this->route('cartItemId');

        $validator->after(function (Validator $validator) use ($body, $cartItemId): void {
            if ($body === null) {
                $validator->errors()->add('body', 'The request body must be a valid JSON object.');
            } else {
                foreach (array_keys($body) as $field) {
                    if (! is_string($field) || ! in_array($field, self::ALLOWED_FIELDS, true)) {
                        $validator->errors()->add((string) $field, 'Unknown request field.');
                    }
                }
            }

            if (! StockAdjustmentRequest::isValidProductId($cartItemId)) {
                $validator->errors()->add('cartItemId', 'The cartItemId must be a valid positive unsigned BIGINT identifier.');
            }
        });
    }

    public function cartItemId(): string
    {
        return (string) $this->route('cartItemId');
    }

    public function quantity(): int
    {
        return (int) $this->validated('quantity');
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
