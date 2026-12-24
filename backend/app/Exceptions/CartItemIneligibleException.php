<?php

namespace App\Exceptions;

use RuntimeException;

final class CartItemIneligibleException extends RuntimeException
{
    /**
     * @param  list<array{product_id: string, reason: string}>  $ineligibleItems
     */
    public function __construct(
        string $message = 'One or more items in your cart are no longer eligible for checkout.',
        public readonly array $ineligibleItems = [],
    ) {
        parent::__construct($message);
    }
}
