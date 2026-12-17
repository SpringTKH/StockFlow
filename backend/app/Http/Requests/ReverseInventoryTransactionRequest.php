<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;
use JsonException;
use stdClass;

class ReverseInventoryTransactionRequest extends FormRequest
{
    /**
     * @var list<string>
     */
    private const ALLOWED_FIELDS = [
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
            'reason' => ['required', 'string', 'max:500'],
            'idempotency_key' => ['required', 'string', StockAdjustmentRequest::idempotencyKeyRule()],
        ];
    }

    public function transactionId(): string
    {
        return (string) $this->route('transactionId');
    }

    public static function isValidTransactionId(mixed $value): bool
    {
        return StockAdjustmentRequest::isValidProductId($value);
    }

    public function withValidator(Validator $validator): void
    {
        $body = $this->jsonObjectBody();
        $transactionId = $this->route('transactionId');

        $validator->after(function (Validator $validator) use ($body, $transactionId): void {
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

            if (! self::isValidTransactionId($transactionId)) {
                $validator->errors()->add('transactionId', 'The transactionId must be a valid positive unsigned BIGINT identifier.');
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
        if (trim($rawContent) === '') {
            return null;
        }

        try {
            $decoded = json_decode($rawContent, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! $decoded instanceof stdClass) {
            return null;
        }

        return get_object_vars($decoded);
    }
}
