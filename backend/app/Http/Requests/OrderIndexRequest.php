<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class OrderIndexRequest extends FormRequest
{
    /**
     * @var list<string>
     */
    private const ALLOWED_PARAMETERS = [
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
            'page' => ['sometimes', 'required', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'required', 'integer', 'min:1', 'max:100'],
        ];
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
        });
    }
}
