<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CheckoutIdempotency extends Model
{
    public const OUTCOME_IN_PROGRESS = 'IN_PROGRESS';

    public const OUTCOME_SUCCEEDED = 'SUCCEEDED';

    public const OUTCOME_PRICE_CHANGED = 'PRICE_CHANGED';

    protected $table = 'checkout_idempotency';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'http_status' => 'integer',
            'response_payload' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
