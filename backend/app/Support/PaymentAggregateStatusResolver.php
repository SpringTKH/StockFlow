<?php

namespace App\Support;

use App\Models\Order;
use App\Models\PaymentAttempt;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class PaymentAggregateStatusResolver
{
    public const PAYMENT_WINDOW_HOURS = 24;

    public const ORDER_PAYMENT_UNPAID = 'Unpaid';

    public const ORDER_PAYMENT_PENDING = 'Pending';

    public const ORDER_PAYMENT_PAID = 'Paid';

    public const ORDER_PAYMENT_FAILED = 'Failed';

    /**
     * Derive aggregate Order Payment Status from Payment Attempt statuses.
     * Precedence: Paid > Pending > Failed > Unpaid.
     *
     * @param  iterable<int|string, PaymentAttempt|string>  $attemptsOrStatuses
     */
    public function resolveFromAttempts(iterable $attemptsOrStatuses): string
    {
        $hasPending = false;
        $hasAny = false;

        foreach ($attemptsOrStatuses as $entry) {
            $status = $entry instanceof PaymentAttempt
                ? (string) $entry->attempt_status
                : (string) $entry;

            $hasAny = true;

            if ($status === PaymentAttempt::STATUS_PAID) {
                return self::ORDER_PAYMENT_PAID;
            }

            if ($status === PaymentAttempt::STATUS_PENDING) {
                $hasPending = true;
            }
        }

        if ($hasPending) {
            return self::ORDER_PAYMENT_PENDING;
        }

        return $hasAny ? self::ORDER_PAYMENT_FAILED : self::ORDER_PAYMENT_UNPAID;
    }

    /**
     * Authoritative MySQL UTC clock (DATETIME(6) precision, BR-09).
     */
    public function mysqlUtcNow(): CarbonImmutable
    {
        $row = DB::selectOne("SELECT DATE_FORMAT(UTC_TIMESTAMP(6), '%Y-%m-%d %H:%i:%s.%f') AS now_utc");
        $raw = is_object($row) ? ($row->now_utc ?? null) : null;

        if (! is_string($raw) || $raw === '') {
            throw new RuntimeException('Unable to read authoritative UTC_TIMESTAMP(6) from MySQL.');
        }

        return $this->parseUtcMicrosecondTimestamp($raw);
    }

    public function paymentDeadlineForOrder(Order $order): CarbonImmutable
    {
        $rawCreatedAt = $order->getRawOriginal('created_at');
        if (is_string($rawCreatedAt) && $rawCreatedAt !== '') {
            return $this->parseUtcMicrosecondTimestamp($rawCreatedAt)->addHours(self::PAYMENT_WINDOW_HOURS);
        }

        if ($order->created_at !== null) {
            return CarbonImmutable::instance($order->created_at)->utc()->addHours(self::PAYMENT_WINDOW_HOURS);
        }

        throw new RuntimeException('Order is missing created_at timestamp for payment deadline calculation.');
    }

    public function isExpiredAt(Order $order, CarbonImmutable $nowUtc): bool
    {
        return $nowUtc->greaterThanOrEqualTo($this->paymentDeadlineForOrder($order));
    }

    /**
     * Strict BR-09 rule: only success_confirmed_at < payment_deadline qualifies.
     * Equality (=) or later (>) does NOT qualify.
     */
    public function hasQualifyingSuccessConfirmation(PaymentAttempt $attempt, Order $order): bool
    {
        $confirmedAt = $this->successConfirmedAtUtc($attempt);

        if ($confirmedAt === null) {
            return false;
        }

        return $confirmedAt->lessThan($this->paymentDeadlineForOrder($order));
    }

    public function successConfirmedAtUtc(PaymentAttempt $attempt): ?CarbonImmutable
    {
        $raw = $attempt->getRawOriginal('success_confirmed_at');
        if (is_string($raw) && $raw !== '') {
            return $this->parseUtcMicrosecondTimestamp($raw);
        }

        if ($attempt->success_confirmed_at !== null) {
            return CarbonImmutable::instance($attempt->success_confirmed_at)->utc();
        }

        return null;
    }

    public function parseUtcMicrosecondTimestamp(string $value): CarbonImmutable
    {
        $normalized = str_contains($value, '.') ? $value : $value.'.000000';
        $parsed = CarbonImmutable::createFromFormat('Y-m-d H:i:s.u', $normalized, 'UTC');

        if ($parsed === false) {
            return CarbonImmutable::parse($value, 'UTC');
        }

        return $parsed;
    }
}
