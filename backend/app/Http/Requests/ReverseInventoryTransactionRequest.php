<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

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
        return $this->isJson() ? $this->json()->all() : [];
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

    protected function prepareForValidation(): void
    {
        if (! $this->isJson()) {
            return;
        }

        $json = $this->json();

        if ($json->has('reason') && is_string($json->get('reason'))) {
            $json->set('reason', Str::trim($json->get('reason')));
        }
    }

    public function withValidator(Validator $validator): void
    {
        $isJson = $this->isJson();
        $body = $isJson ? $this->json()->all() : [];
        $transactionId = $this->route('transactionId');

        $validator->after(function (Validator $validator) use ($isJson, $body, $transactionId): void {
            if (! $isJson) {
                $validator->errors()->add('body', 'The request body must be JSON.');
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
                    // Laravel skips non-implicit rules for NUL-only strings.
                    $validator->errors()->add('idempotency_key', 'The idempotency_key field must not be greater than 128 characters.');
                }
            }

            if (! self::isValidTransactionId($transactionId)) {
                $validator->errors()->add('transactionId', 'The transactionId must be a valid positive unsigned BIGINT identifier.');
            }
        });
    }
}
