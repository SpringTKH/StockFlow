<?php

namespace App\Support;

final readonly class CheckoutCalculation
{
    /**
     * @param  list<CheckoutLineCalculation>  $lines
     */
    public function __construct(
        public array $lines,
        public string $orderCurrency,
        public string $subtotal,
        public string $shippingFeeSnapshot,
        public string $total,
    ) {}
}
