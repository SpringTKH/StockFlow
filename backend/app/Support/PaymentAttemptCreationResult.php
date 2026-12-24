<?php

namespace App\Support;

use App\Models\PaymentAttempt;

final readonly class PaymentAttemptCreationResult
{
    public function __construct(
        public PaymentAttempt $attempt,
        public int $attemptNumber,
        public bool $replayed,
    ) {}
}
