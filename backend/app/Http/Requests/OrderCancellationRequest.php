<?php

namespace App\Http\Requests;

use App\Support\CancellationRestorationCalculator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;
use JsonException;
use stdClass;

class OrderCancellationRequest extends FormRequest
{
    /**
     * @var list<string>
     */
    private const ALLOWED_FIELDS = [
        'cancellation_reason',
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

        if (array_key_exists('cancellation_reason', $body) && is_string($body['cancellation_reason'])) {
            $body['cancellation_reason'] = Str::trim($body['cancellation_reason']);
        }

        return $body;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'cancellation_reason' => ['required', 'string', 'max:'.CancellationRestorationCalculator::MAX_REASON_LENGTH],
        ];
    }

    public function orderId(): string
    {
        return (string) $this->route('orderId');
    }

    public function cancellationReason(): string
    {
        return (string) $this->validated('cancellation_reason');
    }

    public function withValidator(Validator $validator): void
    {
        $body = $this->jsonObjectBody();
        $orderId = $this->route('orderId');

        $validator->after(function (Validator $validator) use ($body, $orderId): void {
            if ($body === null) {
                $validator->errors()->add('body', 'The request body must be a valid JSON object.');
            } else {
                foreach (array_keys($body) as $field) {
                    if (! is_string($field) || ! in_array($field, self::ALLOWED_FIELDS, true)) {
                        $validator->errors()->add((string) $field, 'Unknown request field.');
                    }
                }
            }

            if (! OrderShowRequest::isValidOrderId($orderId)) {
                $validator->errors()->add('orderId', 'The orderId must be a valid positive unsigned BIGINT identifier.');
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
