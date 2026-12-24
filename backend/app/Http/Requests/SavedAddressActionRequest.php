<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use JsonException;
use stdClass;

class SavedAddressActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [];
    }

    public function withValidator(Validator $validator): void
    {
        $addressId = $this->route('addressId');

        $validator->after(function (Validator $validator) use ($addressId): void {
            if (! StockAdjustmentRequest::isValidProductId($addressId)) {
                $validator->errors()->add('addressId', 'The addressId must be a valid positive unsigned BIGINT identifier.');
            }

            foreach (array_keys($this->query->all()) as $queryParam) {
                $validator->errors()->add((string) $queryParam, 'Unknown query parameter.');
            }

            $rawContent = $this->getContent();
            if (is_string($rawContent) && trim($rawContent) !== '') {
                if (! $this->isJson()) {
                    $validator->errors()->add('body', 'The request body must be empty or an empty JSON object.');

                    return;
                }

                try {
                    $decodedObject = json_decode($rawContent, false, 512, JSON_THROW_ON_ERROR);
                    if ($decodedObject === []) {
                        return;
                    }

                    if (! $decodedObject instanceof stdClass) {
                        $validator->errors()->add('body', 'The request body must be empty or an empty JSON object.');

                        return;
                    }

                    $decodedArray = json_decode($rawContent, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($decodedArray)) {
                        foreach (array_keys($decodedArray) as $field) {
                            $validator->errors()->add((string) $field, 'Unknown request field.');
                        }
                    }
                } catch (JsonException) {
                    $validator->errors()->add('body', 'The request body must be a valid JSON object.');
                }
            }
        });
    }

    public function addressId(): string
    {
        return (string) $this->route('addressId');
    }
}
