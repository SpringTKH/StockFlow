<?php

namespace App\Exceptions;

use RuntimeException;

final class MissingPriceVersionException extends RuntimeException
{
    /**
     * @param  list<string>  $missingProductIds
     */
    public function __construct(
        public readonly array $missingProductIds,
        string $message = 'Expected price version is required for every product in the cart.',
    ) {
        parent::__construct($message);
    }
}
