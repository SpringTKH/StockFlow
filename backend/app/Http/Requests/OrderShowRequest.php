<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class OrderShowRequest extends FormRequest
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
        return $this->query->all();
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [];
    }

    public function orderId(): string
    {
        return (string) $this->route('orderId');
    }

    public static function isValidOrderId(mixed $value): bool
    {
        return StockAdjustmentRequest::isValidProductId($value);
    }

    public function withValidator(Validator $validator): void
    {
        $query = $this->query->all();
        $orderId = $this->route('orderId');

        $validator->after(function (Validator $validator) use ($query, $orderId): void {
            foreach (array_keys($query) as $parameter) {
                $validator->errors()->add((string) $parameter, 'Unknown request field.');
            }

            if (! self::isValidOrderId($orderId)) {
                $validator->errors()->add('orderId', 'The orderId must be a valid positive unsigned BIGINT identifier.');
            }
        });
    }
}
