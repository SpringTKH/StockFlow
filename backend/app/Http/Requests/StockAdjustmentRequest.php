<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;
use JsonException;
use stdClass;

class StockAdjustmentRequest extends FormRequest
{
    private const MAX_UNSIGNED_INT_QUANTITY = 4294967295;

    private const MAX_UNSIGNED_BIGINT_ID = '18446744073709551615';

    /**
     * @var list<string>
     */
    private const ALLOWED_FIELDS = [
        'quantity',
        'reason',
        'idempotency_key',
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

        if (array_key_exists('reason', $body) && is_string($body['reason'])) {
            $body['reason'] = Str::trim($body['reason']);
        }

        return $body;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'quantity' => ['required', self::quantityRule()],
            'reason' => ['required', 'string', 'max:500'],
            'idempotency_key' => ['required', 'string', self::idempotencyKeyRule()],
        ];
    }

    public function productId(): string
    {
        return (string) $this->route('productId');
    }

    public static function isValidProductId(mixed $value): bool
    {
        if (! is_string($value) || ! preg_match('/\A[1-9][0-9]*\z/D', $value)) {
            return false;
        }

        if (strlen($value) > strlen(self::MAX_UNSIGNED_BIGINT_ID)) {
            return false;
        }

        if (strlen($value) === strlen(self::MAX_UNSIGNED_BIGINT_ID)
            && strcmp($value, self::MAX_UNSIGNED_BIGINT_ID) > 0) {
            return false;
        }

        return true;
    }

    public static function quantityRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_int($value)) {
                $fail('The '.$attribute.' field must be an integer.');

                return;
            }

            if ($value === 0) {
                $fail('The '.$attribute.' field must not be zero.');

                return;
            }

            if ($value > self::MAX_UNSIGNED_INT_QUANTITY || $value < -self::MAX_UNSIGNED_INT_QUANTITY) {
                $fail('The '.$attribute.' field is out of range.');
            }
        };
    }

    public static function idempotencyKeyRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }

            if ($value === '' || trim($value) === '' || Str::trim($value) === '') {
                $fail('The '.$attribute.' field is required.');

                return;
            }

            if (preg_match('/\A[\x00-\x7F]+\z/D', $value) !== 1) {
                $fail('The '.$attribute.' field must contain ASCII characters only.');

                return;
            }

            if (preg_match('/\A[ \t\n\r\f\v]|[ \t\n\r\f\v]\z/', $value) === 1) {
                $fail('The '.$attribute.' field must not have leading or trailing whitespace.');

                return;
            }

            if (strlen($value) > 128) {
                $fail('The '.$attribute.' field must not be greater than 128 characters.');
            }
        };
    }

    public function withValidator(Validator $validator): void
    {
        $body = $this->jsonObjectBody();
        $productId = $this->route('productId');

        $validator->after(function (Validator $validator) use ($body, $productId): void {
            if ($body === null) {
                $validator->errors()->add('body', 'The request body must be a valid JSON object.');
            } else {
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
                        // Laravel skips non-implicit rules for NUL-only strings.
                        $validator->errors()->add('idempotency_key', 'The idempotency_key field must not be greater than 128 characters.');
                    }
                }
            }

            if (! self::isValidProductId($productId)) {
                $validator->errors()->add('productId', 'The productId must be a valid positive unsigned BIGINT identifier.');
            }
        });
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
