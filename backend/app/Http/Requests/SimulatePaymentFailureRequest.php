<?php

namespace App\Http\Requests;

use App\Models\PaymentAttempt;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use JsonException;
use stdClass;

class SimulatePaymentFailureRequest extends FormRequest
{
    /**
     * @var list<string>
     */
    private const ALLOWED_FIELDS = [
        'failure_reason',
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
        $parsed = $this->parseOptionalJsonBody();
        $data = is_array($parsed['body']) ? $parsed['body'] : [];
        $data['orderId'] = (string) $this->route('orderId', '');
        $data['attemptId'] = (string) $this->route('attemptId', '');

        return $data;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'orderId' => ['required', 'string'],
            'attemptId' => ['required', 'string'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $orderId = (string) $this->route('orderId', '');
        $attemptId = (string) $this->route('attemptId', '');
        $parsed = $this->parseOptionalJsonBody();

        $validator->after(function (Validator $validator) use ($orderId, $attemptId, $parsed): void {
            if (! OrderShowRequest::isValidOrderId($orderId)) {
                $validator->errors()->add('orderId', 'The orderId must be a valid positive unsigned BIGINT identifier.');
            }

            if (! OrderShowRequest::isValidOrderId($attemptId)) {
                $validator->errors()->add('attemptId', 'The attemptId must be a valid positive unsigned BIGINT identifier.');
            }

            if ($parsed['invalid']) {
                $validator->errors()->add('body', 'The request body must be empty or a valid JSON object.');

                return;
            }

            $body = $parsed['body'];
            if (! is_array($body)) {
                return;
            }

            foreach (array_keys($body) as $field) {
                if (! is_string($field) || ! in_array($field, self::ALLOWED_FIELDS, true)) {
                    $validator->errors()->add((string) $field, 'Unknown request field.');
                }
            }

            if (array_key_exists('failure_reason', $body)) {
                $reason = $body['failure_reason'];
                if (! is_string($reason) || ! in_array($reason, PaymentAttempt::EXTERNAL_FAILURE_REASONS, true)) {
                    $validator->errors()->add(
                        'failure_reason',
                        'The failure_reason must be one of: '.implode(', ', PaymentAttempt::EXTERNAL_FAILURE_REASONS).'.',
                    );
                }
            }
        });
    }

    public function orderId(): string
    {
        return (string) $this->route('orderId', '');
    }

    public function attemptId(): string
    {
        return (string) $this->route('attemptId', '');
    }

    public function failureReason(): string
    {
        $parsed = $this->parseOptionalJsonBody();
        if (is_array($parsed['body']) && isset($parsed['body']['failure_reason']) && is_string($parsed['body']['failure_reason'])) {
            return $parsed['body']['failure_reason'];
        }

        return PaymentAttempt::FAILURE_SIMULATED_FAILURE;
    }

    /**
     * @return array{invalid: bool, body: array<string, mixed>|null}
     */
    private function parseOptionalJsonBody(): array
    {
        $rawContent = $this->getContent();
        if (! is_string($rawContent) || trim($rawContent) === '' || trim($rawContent) === '[]') {
            return ['invalid' => false, 'body' => null];
        }

        if (! $this->isJson()) {
            return ['invalid' => true, 'body' => null];
        }

        try {
            $decodedObject = json_decode($rawContent, false, 512, JSON_THROW_ON_ERROR);
            if (! $decodedObject instanceof stdClass) {
                return ['invalid' => true, 'body' => null];
            }

            $decodedArray = json_decode($rawContent, true, 512, JSON_THROW_ON_ERROR);

            return [
                'invalid' => ! is_array($decodedArray),
                'body' => is_array($decodedArray) ? $decodedArray : null,
            ];
        } catch (JsonException) {
            return ['invalid' => true, 'body' => null];
        }
    }
}
