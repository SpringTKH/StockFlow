<?php

namespace App\Http\Requests;

use App\Services\CartService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use JsonException;
use stdClass;

class AddCartItemRequest extends FormRequest
{
    /**
     * @var list<string>
     */
    private const ALLOWED_FIELDS = [
        'product_id',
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
            'product_id' => ['required', self::productIdRule()],
            'quantity' => ['required', self::quantityRule()],
        ];
    }

    public static function productIdRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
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

    public static function quantityRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_int($value)) {
                $fail('The '.$attribute.' field must be an integer.');

                return;
            }

            if ($value < 1 || $value > CartService::MAX_ITEM_QUANTITY) {
                $fail('The '.$attribute.' field must be between 1 and '.CartService::MAX_ITEM_QUANTITY.'.');
            }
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

    public function productId(): string
    {
        return (string) $this->validated('product_id');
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
