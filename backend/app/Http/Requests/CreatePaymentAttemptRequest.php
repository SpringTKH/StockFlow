<?php

namespace App\Http\Requests;

use App\Models\PaymentAttempt;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use JsonException;
use stdClass;

class CreatePaymentAttemptRequest extends FormRequest
{
    /**
     * @var list<string>
     */
    private const ALLOWED_FIELDS = [
        'method',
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
        $body = $this->jsonObjectBody() ?? [];
        $body['orderId'] = (string) $this->route('orderId', '');

        return $body;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'orderId' => ['required', 'string'],
            'method' => ['required', 'string'],
            'idempotency_key' => ['required', 'string', StockAdjustmentRequest::idempotencyKeyRule()],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $body = $this->jsonObjectBody();
        $orderId = (string) $this->route('orderId', '');

        $validator->after(function (Validator $validator) use ($body, $orderId): void {
            if (! OrderShowRequest::isValidOrderId($orderId)) {
                $validator->errors()->add('orderId', 'The orderId must be a valid positive unsigned BIGINT identifier.');
            }

            if ($body === null) {
                $validator->errors()->add('body', 'The request body must be a valid JSON object.');

                return;
            }

            foreach (array_keys($body) as $field) {
                if (! is_string($field) || ! in_array($field, self::ALLOWED_FIELDS, true)) {
                    $validator->errors()->add((string) $field, 'Unknown request field.');
                }
            }

            $method = $body['method'] ?? null;
            if (is_string($method) && ! in_array($method, PaymentAttempt::ALLOWED_METHODS, true)) {
                $validator->errors()->add(
                    'method',
                    'The method must be one of: '.implode(', ', PaymentAttempt::ALLOWED_METHODS).'.',
                );
            }

            $idempotencyKey = $body['idempotency_key'] ?? null;
            if (is_string($idempotencyKey) && ! $validator->errors()->has('idempotency_key')) {
                if (trim($idempotencyKey) === '') {
                    $validator->errors()->add('idempotency_key', 'The idempotency_key field is required.');
                } elseif (strlen($idempotencyKey) > 128) {
                    $validator->errors()->add('idempotency_key', 'The idempotency_key field must not be greater than 128 characters.');
                }
            }
        });
    }

    public function orderId(): string
    {
        return (string) $this->route('orderId', '');
    }

    public function paymentMethod(): string
    {
        return (string) $this->validated('method');
    }

    public function idempotencyKey(): string
    {
        return (string) $this->validated('idempotency_key');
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
