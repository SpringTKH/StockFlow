<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use JsonException;
use stdClass;

class SimulatePaymentSuccessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return [
            'orderId' => (string) $this->route('orderId', ''),
            'attemptId' => (string) $this->route('attemptId', ''),
        ];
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
        $rawContent = $this->getContent();

        $validator->after(function (Validator $validator) use ($orderId, $attemptId, $rawContent): void {
            if (! OrderShowRequest::isValidOrderId($orderId)) {
                $validator->errors()->add('orderId', 'The orderId must be a valid positive unsigned BIGINT identifier.');
            }

            if (! OrderShowRequest::isValidOrderId($attemptId)) {
                $validator->errors()->add('attemptId', 'The attemptId must be a valid positive unsigned BIGINT identifier.');
            }

            if (! is_string($rawContent) || trim($rawContent) === '' || trim($rawContent) === '[]') {
                return;
            }

            if (! $this->isJson()) {
                $validator->errors()->add('body', 'The simulate-success endpoint does not accept a non-JSON request body.');

                return;
            }

            try {
                $decodedObject = json_decode($rawContent, false, 512, JSON_THROW_ON_ERROR);
                if (! $decodedObject instanceof stdClass) {
                    $validator->errors()->add('body', 'The request body must be empty or an empty JSON object.');

                    return;
                }

                foreach (array_keys(get_object_vars($decodedObject)) as $field) {
                    $validator->errors()->add((string) $field, 'Unknown request field.');
                }
            } catch (JsonException) {
                $validator->errors()->add('body', 'The request body must be valid JSON.');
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
}
