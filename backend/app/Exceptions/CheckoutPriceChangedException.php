<?php

namespace App\Exceptions;

use RuntimeException;

final class CheckoutPriceChangedException extends RuntimeException
{
    /**
     * @param  list<array{
     *     product_id: string,
     *     expected_price_version: int,
     *     current_price_version: int,
     *     current_selling_price: string,
     *     currency_code: string
     * }>  $changedItems
     * @param  array<string, mixed>|null  $storedResponsePayload
     */
    public function __construct(
        public readonly array $changedItems,
        public readonly ?array $storedResponsePayload = null,
        string $message = 'One or more product prices have changed. Please review the latest prices and confirm.',
    ) {
        parent::__construct($message);
    }

    /**
     * @return array<string, mixed>
     */
    public function toResponsePayload(): array
    {
        if ($this->storedResponsePayload !== null) {
            return $this->storedResponsePayload;
        }

        return [
            'error' => [
                'code' => 'PRICE_CHANGED',
                'details' => [
                    'changed_items' => $this->changedItems,
                ],
                'message' => $this->getMessage(),
            ],
        ];
    }
}
