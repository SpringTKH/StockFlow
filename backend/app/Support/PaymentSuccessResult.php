<?php

namespace App\Support;

use App\Models\PaymentAttempt;

final readonly class PaymentSuccessResult
{
    public function __construct(
        public PaymentAttempt $attempt,
        public int $attemptNumber,
        public bool $finalized,
    ) {}
}
