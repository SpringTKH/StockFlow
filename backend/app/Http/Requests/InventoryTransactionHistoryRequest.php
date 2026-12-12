<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class InventoryTransactionHistoryRequest extends FormRequest
{
    /**
     * @var list<string>
     */
    public const TRANSACTION_TYPES = [
        'Stock In',
        'Stock Out',
        'Stock Adjustment',
        'Sales Deduction',
        'Cancellation Restoration',
    ];

    /**
     * @var list<string>
     */
    public const MOVEMENT_DIRECTIONS = [
        'IN',
        'OUT',
    ];

    /**
     * @var list<string>
     */
    private const ALLOWED_PARAMETERS = [
        'product_id',
        'transaction_type',
        'movement_direction',
        'reference_number',
        'date_from',
        'date_to',
        'page',
        'per_page',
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
        return $this->query->all();
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'product_id' => ['sometimes', 'required', self::productIdRule()],
            'transaction_type' => ['sometimes', 'required', self::transactionTypeRule()],
            'movement_direction' => ['sometimes', 'required', self::movementDirectionRule()],
            'reference_number' => ['sometimes', 'required', self::referenceNumberRule()],
            'date_from' => ['sometimes', 'required', self::utcDateRule()],
            'date_to' => ['sometimes', 'required', self::utcDateRule()],
            'page' => ['sometimes', 'required', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'required', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function productId(): ?string
    {
        $value = $this->validated('product_id');

        return is_string($value) ? $value : null;
    }

    public function transactionType(): ?string
    {
        $value = $this->validated('transaction_type');

        return is_string($value) ? $value : null;
    }

    public function movementDirection(): ?string
    {
        $value = $this->validated('movement_direction');

        return is_string($value) ? $value : null;
    }

    public function referenceNumber(): ?string
    {
        $value = $this->validated('reference_number');

        return is_string($value) ? $value : null;
    }

    public function dateFrom(): ?string
    {
        $value = $this->validated('date_from');

        return is_string($value) ? $value : null;
    }

    public function dateTo(): ?string
    {
        $value = $this->validated('date_to');

        return is_string($value) ? $value : null;
    }

    public function pageNumber(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? 20);
    }

    public function withValidator(Validator $validator): void
    {
        $query = $this->query->all();

        $validator->after(function (Validator $validator) use ($query): void {
            foreach (array_keys($query) as $parameter) {
                if (! is_string($parameter) || ! in_array($parameter, self::ALLOWED_PARAMETERS, true)) {
                    $validator->errors()->add((string) $parameter, 'Unknown request field.');
                }
            }

            if (array_key_exists('date_from', $query)
                && array_key_exists('date_to', $query)
                && ! $validator->errors()->has('date_from')
                && ! $validator->errors()->has('date_to')
                && is_string($query['date_from'])
                && is_string($query['date_to'])
                && strcmp($query['date_from'], $query['date_to']) > 0) {
                $validator->errors()->add('date_to', 'The date_to field must be a date after or equal to date_from.');
            }
        });
    }

    private static function productIdRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! StockAdjustmentRequest::isValidProductId($value)) {
                $fail('The '.$attribute.' must be a valid positive unsigned BIGINT identifier.');
            }
        };
    }

    private static function transactionTypeRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || ! in_array($value, self::TRANSACTION_TYPES, true)) {
                $fail('The selected '.$attribute.' is invalid.');
            }
        };
    }

    private static function movementDirectionRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || ! in_array($value, self::MOVEMENT_DIRECTIONS, true)) {
                $fail('The selected '.$attribute.' is invalid.');
            }
        };
    }

    private static function referenceNumberRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)
                || preg_match('/\AINV-(\d{4})(\d{2})(\d{2})-(\d{6})\z/D', $value, $matches) !== 1) {
                $fail('The '.$attribute.' must match the format INV-YYYYMMDD-NNNNNN.');

                return;
            }

            if (! checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
                $fail('The '.$attribute.' must contain a valid calendar date.');
            }
        };
    }

    private static function utcDateRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)
                || preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $value, $matches) !== 1) {
                $fail('The '.$attribute.' must be a valid UTC date in YYYY-MM-DD format.');

                return;
            }

            if (! checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
                $fail('The '.$attribute.' must be a valid calendar date.');
            }
        };
    }
}
