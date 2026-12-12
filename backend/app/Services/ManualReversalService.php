<?php

namespace App\Services;

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\TransactionAlreadyReversedException;
use App\Http\Requests\ReverseInventoryTransactionRequest;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\User;
use App\Support\InventoryTransactionReferenceGenerator;
use App\Support\ManualReversalCalculation;
use App\Support\ManualReversalCalculator;
use App\Support\ManualReversalResult;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class ManualReversalService
{
    private const TRANSACTION_ATTEMPTS = 3;

    private const MAX_REFERENCE_ATTEMPTS = 10;

    public function __construct(
        private readonly ManualReversalCalculator $calculator,
        private readonly InventoryTransactionReferenceGenerator $referenceGenerator,
    ) {}

    /**
     * Reverse an eligible manual InventoryTransaction and update Inventory stock
     * atomically inside a single database transaction (configured with up to
     * {@see self::TRANSACTION_ATTEMPTS} retry attempts).
     *
     * Lock ordering:
     * 1. Original `inventory_transactions` row (`FOR UPDATE`) — serializes concurrent
     *    reversals targeting the same original transaction before eligibility checks.
     * 2. Associated `products` row (`FOR UPDATE`).
     * 3. Associated `inventories` row (`FOR UPDATE`) — preserves `Product -> Inventory`
     *    ordering consistent with {@see StockAdjustmentService}.
     *
     * Callback contract for `$afterReversed`:
     * - Executes inside the same database transaction as the Inventory and Reversal Transaction mutations, before commit.
     * - Does not execute when an already-committed reversal is replayed via `idempotency_key`.
     * - May execute more than once if Laravel retries the transaction after an eligible concurrency failure.
     * - Must perform only transaction-safe, rollback-capable database operations.
     * - Must not perform external API calls, email/notification delivery, or other non-transactional side effects.
     * - Must allow exceptions to propagate so the enclosing transaction rolls back completely.
     *
     * @param  (Closure(ManualReversalResult): void)|null  $afterReversed
     */
    public function reverse(
        User $actor,
        string $transactionId,
        string $reason,
        string $idempotencyKey,
        ?Closure $afterReversed = null,
    ): ManualReversalResult {
        $this->assertValidInputs($actor, $transactionId, $reason, $idempotencyKey);
        $normalizedReason = Str::trim($reason);

        try {
            return DB::transaction(function () use (
                $actor,
                $transactionId,
                $normalizedReason,
                $idempotencyKey,
                $afterReversed,
            ): ManualReversalResult {
                $originalTransaction = InventoryTransaction::query()
                    ->whereRaw('inventory_transactions.id = CAST(? AS UNSIGNED)', [$transactionId])
                    ->lockForUpdate()
                    ->first();

                if ($originalTransaction === null) {
                    throw $this->transactionNotFound($transactionId);
                }

                $productId = Inventory::query()
                    ->whereKey($originalTransaction->inventory_id)
                    ->value('product_id');

                if ($productId === null) {
                    throw new RuntimeException('The inventory record referenced by the original transaction was not found.');
                }

                /** @var Product $product */
                $product = Product::query()
                    ->whereKey($productId)
                    ->lockForUpdate()
                    ->firstOrFail();

                /** @var Inventory $inventory */
                $inventory = Inventory::query()
                    ->whereKey($originalTransaction->inventory_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $existingByKey = InventoryTransaction::query()
                    ->with('inventory.product')
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingByKey !== null) {
                    return $this->replayOrConflict(
                        $existingByKey,
                        $originalTransaction,
                        $actor,
                        $transactionId,
                        $normalizedReason,
                    );
                }

                $alreadyReversed = InventoryTransaction::query()
                    ->where('reversal_of_transaction_id', $originalTransaction->getKey())
                    ->exists();

                $calculation = $this->calculator->calculate(
                    originalTransactionType: $originalTransaction->transaction_type,
                    originalMovementDirection: $originalTransaction->movement_direction,
                    originalQuantity: (int) $originalTransaction->quantity,
                    reversalOfTransactionId: $originalTransaction->reversal_of_transaction_id,
                    alreadyReversed: $alreadyReversed,
                    currentStock: $inventory->current_stock,
                    reason: $normalizedReason,
                );

                $inventory->current_stock = $calculation->resultingStock;
                $inventory->save();
                $inventory->setRelation('product', $product);

                $reversalTransaction = $this->persistReversalTransaction(
                    $inventory,
                    $originalTransaction,
                    $actor,
                    $calculation,
                    $idempotencyKey,
                );
                $reversalTransaction->setRelation('inventory', $inventory);
                $reversalTransaction->setRelation('user', $actor);

                $result = new ManualReversalResult(
                    inventory: $inventory,
                    product: $product,
                    originalTransaction: $originalTransaction,
                    reversalTransaction: $reversalTransaction,
                    calculation: $calculation,
                    replayed: false,
                );

                if ($afterReversed !== null) {
                    $afterReversed($result);
                }

                return $result;
            }, self::TRANSACTION_ATTEMPTS);
        } catch (QueryException $exception) {
            if ($this->isDuplicateIdempotencyKeyViolation($exception)) {
                return $this->resolveIdempotentRace(
                    $actor,
                    $transactionId,
                    $normalizedReason,
                    $idempotencyKey,
                );
            }

            if ($this->isDuplicateReversalViolation($exception)) {
                throw new TransactionAlreadyReversedException(
                    'This inventory transaction has already been reversed.',
                    previous: $exception,
                );
            }

            throw $exception;
        }
    }

    private function assertValidInputs(
        User $actor,
        string $transactionId,
        string $reason,
        string $idempotencyKey,
    ): void {
        if ($actor->getKey() === null) {
            throw new InvalidArgumentException('Actor must be a persisted user.');
        }

        if (! ReverseInventoryTransactionRequest::isValidTransactionId($transactionId)) {
            throw new InvalidArgumentException('The transactionId must be a valid positive unsigned BIGINT identifier.');
        }

        $trimmedReason = Str::trim($reason);
        if ($trimmedReason === '' || mb_strlen($trimmedReason, 'UTF-8') > ManualReversalCalculator::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Reversal correction reason is invalid.');
        }

        if ($idempotencyKey === ''
            || trim($idempotencyKey) === ''
            || Str::trim($idempotencyKey) === ''
            || strlen($idempotencyKey) > 128
            || preg_match('/\A[\x00-\x7F]+\z/D', $idempotencyKey) !== 1
            || preg_match('/\A[ \t\n\r\f\v]|[ \t\n\r\f\v]\z/', $idempotencyKey) === 1) {
            throw new InvalidArgumentException('The idempotency_key is invalid.');
        }
    }

    private function persistReversalTransaction(
        Inventory $inventory,
        InventoryTransaction $originalTransaction,
        User $actor,
        ManualReversalCalculation $calculation,
        string $idempotencyKey,
    ): InventoryTransaction {
        $createdAt = CarbonImmutable::now('UTC');

        for ($attempt = 1; $attempt <= self::MAX_REFERENCE_ATTEMPTS; $attempt++) {
            $referenceNumber = $this->referenceGenerator->generate($createdAt);

            if (preg_match('/\AINV-\d{8}-\d{6}\z/', $referenceNumber) !== 1) {
                throw new RuntimeException('Generated inventory transaction reference number does not match INV-YYYYMMDD-NNNNNN.');
            }

            try {
                $reversal = new InventoryTransaction;
                $reversal->inventory_id = $inventory->getKey();
                $reversal->user_id = $actor->getKey();
                $reversal->reference_number = $referenceNumber;
                $reversal->transaction_type = $calculation->transactionType;
                $reversal->movement_direction = $calculation->movementDirection;
                $reversal->quantity = $calculation->quantity;
                $reversal->reason = $calculation->reason;
                $reversal->idempotency_key = $idempotencyKey;
                $reversal->reversal_of_transaction_id = $originalTransaction->getKey();
                $reversal->created_at = Carbon::instance($createdAt);
                $reversal->save();

                return $reversal;
            } catch (QueryException $exception) {
                if (! $this->isDuplicateReferenceNumberViolation($exception)) {
                    throw $exception;
                }
            }
        }

        throw new RuntimeException('Unable to generate a unique inventory transaction reference number.');
    }

    private function resolveIdempotentRace(
        User $actor,
        string $transactionId,
        string $normalizedReason,
        string $idempotencyKey,
    ): ManualReversalResult {
        $existingByKey = InventoryTransaction::query()
            ->with('inventory.product')
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existingByKey === null) {
            throw new IdempotencyConflictException('The idempotency key conflicted with a concurrent request.');
        }

        $originalTransaction = InventoryTransaction::query()
            ->whereRaw('inventory_transactions.id = CAST(? AS UNSIGNED)', [$transactionId])
            ->first();

        if ($originalTransaction === null) {
            throw new IdempotencyConflictException(
                'This idempotency key has already been used for a different inventory operation.',
            );
        }

        return $this->replayOrConflict(
            $existingByKey,
            $originalTransaction,
            $actor,
            $transactionId,
            $normalizedReason,
        );
    }

    private function replayOrConflict(
        InventoryTransaction $existingByKey,
        InventoryTransaction $originalTransaction,
        User $actor,
        string $transactionId,
        string $normalizedReason,
    ): ManualReversalResult {
        if (! $this->matchesLogicalRequest($existingByKey, $actor, $transactionId, $normalizedReason)) {
            throw new IdempotencyConflictException(
                'This idempotency key has already been used for a different inventory operation.',
            );
        }

        /** @var Inventory $inventory */
        $inventory = $existingByKey->inventory;
        /** @var Product $product */
        $product = $inventory->product;
        $existingByKey->setRelation('user', $actor);

        return new ManualReversalResult(
            inventory: $inventory,
            product: $product,
            originalTransaction: $originalTransaction,
            reversalTransaction: $existingByKey,
            calculation: null,
            replayed: true,
        );
    }

    private function matchesLogicalRequest(
        InventoryTransaction $existing,
        User $actor,
        string $originalTransactionId,
        string $normalizedReason,
    ): bool {
        if ($existing->reversal_of_transaction_id === null
            || (string) $existing->reversal_of_transaction_id !== $originalTransactionId) {
            return false;
        }

        if ($existing->user_id === null || (string) $existing->user_id !== (string) $actor->getKey()) {
            return false;
        }

        if ($existing->reason !== $normalizedReason) {
            return false;
        }

        return true;
    }

    private function isDuplicateReferenceNumberViolation(QueryException $exception): bool
    {
        return (int) ($exception->errorInfo[1] ?? 0) === 1062
            && str_contains((string) ($exception->errorInfo[2] ?? ''), 'inventory_transactions_reference_number_unique');
    }

    private function isDuplicateIdempotencyKeyViolation(QueryException $exception): bool
    {
        return (int) ($exception->errorInfo[1] ?? 0) === 1062
            && str_contains((string) ($exception->errorInfo[2] ?? ''), 'inventory_transactions_idempotency_key_unique');
    }

    private function isDuplicateReversalViolation(QueryException $exception): bool
    {
        return (int) ($exception->errorInfo[1] ?? 0) === 1062
            && str_contains((string) ($exception->errorInfo[2] ?? ''), 'inventory_transactions_reversal_of_transaction_id_unique');
    }

    private function transactionNotFound(string $transactionId): ModelNotFoundException
    {
        $exception = new ModelNotFoundException;
        $exception->setModel(InventoryTransaction::class, [$transactionId]);

        return $exception;
    }
}
