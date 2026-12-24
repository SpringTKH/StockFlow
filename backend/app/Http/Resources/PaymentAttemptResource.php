<?php

namespace App\Http\Resources;

use App\Models\PaymentAttempt;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PaymentAttemptResource extends JsonResource
{
    public function __construct(
        PaymentAttempt $resource,
        private readonly int $attemptNumber,
    ) {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var PaymentAttempt $attempt */
        $attempt = $this->resource;

        $rawId = $attempt->getAttributes()[$attempt->getKeyName()] ?? $attempt->getKey();
        $rawOrderId = $attempt->getAttributes()['order_id'] ?? $attempt->order_id;

        return [
            'id' => (string) $rawId,
            'order_id' => (string) $rawOrderId,
            'attempt_number' => $this->attemptNumber,
            'method' => (string) $attempt->method,
            'attempt_status' => (string) $attempt->attempt_status,
            'attempted_at' => $this->formatUtcMicros($attempt->getRawOriginal('attempted_at'), $attempt->attempted_at),
            'success_confirmed_at' => $this->formatUtcMicros(
                $attempt->getRawOriginal('success_confirmed_at'),
                $attempt->success_confirmed_at,
            ),
            'failure_reason' => $attempt->failure_reason !== null ? (string) $attempt->failure_reason : null,
        ];
    }

    private function formatUtcMicros(mixed $rawValue, mixed $castValue): ?string
    {
        if (is_string($rawValue) && $rawValue !== '') {
            $normalized = str_contains($rawValue, '.') ? $rawValue : $rawValue.'.000000';
            $parsed = CarbonImmutable::createFromFormat('Y-m-d H:i:s.u', $normalized, 'UTC');
            if ($parsed !== false) {
                return $parsed->format('Y-m-d\TH:i:s.u\Z');
            }
        }

        if ($castValue !== null) {
            return CarbonImmutable::instance($castValue)->utc()->format('Y-m-d\TH:i:s.u\Z');
        }

        return null;
    }
}
