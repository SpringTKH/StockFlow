<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentAttempt extends Model
{
    public const STATUS_PENDING = 'Pending';

    public const STATUS_PAID = 'Paid';

    public const STATUS_FAILED = 'Failed';

    public const METHOD_CARD = 'card';

    public const METHOD_BANK_TRANSFER = 'bank_transfer';

    public const METHOD_E_WALLET = 'e_wallet';

    /**
     * @var list<string>
     */
    public const ALLOWED_METHODS = [
        self::METHOD_CARD,
        self::METHOD_BANK_TRANSFER,
        self::METHOD_E_WALLET,
    ];

    public const FAILURE_INSUFFICIENT_FUNDS = 'insufficient_funds';

    public const FAILURE_CARD_DECLINED = 'card_declined';

    public const FAILURE_PAYMENT_GATEWAY_TIMEOUT = 'payment_gateway_timeout';

    public const FAILURE_SIMULATED_FAILURE = 'simulated_failure';

    public const FAILURE_ORDER_EXPIRED = 'order_expired';

    public const FAILURE_ORDER_CANCELLED = 'order_cancelled';

    /**
     * Externally selectable simulated failure reasons (BR-08).
     *
     * @var list<string>
     */
    public const EXTERNAL_FAILURE_REASONS = [
        self::FAILURE_INSUFFICIENT_FUNDS,
        self::FAILURE_CARD_DECLINED,
        self::FAILURE_PAYMENT_GATEWAY_TIMEOUT,
        self::FAILURE_SIMULATED_FAILURE,
    ];

    /**
     * Internal-only system failure reasons (never accepted from Customer API input).
     *
     * @var list<string>
     */
    public const INTERNAL_FAILURE_REASONS = [
        self::FAILURE_ORDER_EXPIRED,
        self::FAILURE_ORDER_CANCELLED,
    ];

    protected $table = 'payment_attempts';

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /**
     * @var list<string>
     */
    protected $hidden = [
        'pending_order_id',
        'idempotency_key',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempted_at' => 'datetime',
            'success_confirmed_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
