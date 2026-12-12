<?php

namespace App\Services;

use App\Exceptions\IdempotencyConflictException;
use App\Http\Requests\StockAdjustmentRequest;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\User;
use App\Support\InventoryTransactionReferenceGenerator;
use App\Support\StockAdjustmentCalculation;
use App\Support\StockAdjustmentCalculator;
use App\Support\StockAdjustmentResult;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class StockAdjustmentService
{
    private const TRANSACTION_ATTEMPTS = 3;

    private const MAX_REFERENCE_ATTEMPTS = 10;

    public function __construct(
        private readonly StockAdjustmentCalculator $calculator,
        private readonly InventoryTransactionReferenceGenerator $referenceGenerator,
    ) {}

    /**
     * Adjust a Product's inventory balance and persist the corresponding immutable
     * InventoryTransaction inside a single database transaction (configured with up to
     * {@see self::TRANSACTION_ATTEMPTS} retry attempts).
     *
     * Callback contract for `$afterStockUpdated`:
     * - Executes inside the same database transaction as the Inventory and InventoryTransaction mutations, before commit.
     * - Does not execute when an already-committed request is replayed via `idempotency_key`.
     * - May execute more than once if Laravel retries the transaction after an eligible concurrency failure.
     * - Must perform only transaction-safe, rollback-capable database operations.
     * - Must not perform external API calls, email/notification delivery, or other non-transactional side effects.
     * - Must allow exceptions to propagate so the enclosing transaction rolls back completely.
     *
     * @param  (Closure(StockAdjustmentResult): void)|null  $afterStockUpdated
     */
    public function adjust(
        User $actor,
        string $productId,
        int $adjustmentQuantity,
        string $reason,
        string $idempotencyKey,
        ?Closure $afterStockUpdated = null,
    ): StockAdjustmentResult {
        $this->assertValidInputs($actor, $productId, $adjustmentQuantity, $reason, $idempotencyKey);
        $normalizedReason = Str::trim($reason);

        try {
            return DB::transaction(function () use (
                $actor,
                $productId,
                $adjustmentQuantity,
                $normalizedReason,
                $idempotencyKey,
                $afterStockUpdated,
            ): StockAdjustmentResult {
                $product = Product::query()
                    ->whereStrictId($productId)
                    ->lockForUpdate()
                    ->first();

                if ($product === null) {
                    throw $this->productNotFound($productId);
                }

                $existingTransaction = InventoryTransaction::query()
                    ->with('inventory.product')
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingTransaction !== null) {
                    return $this->replayOrConflict(
                        $existingTransaction,
                        $actor,
                        $productId,
                        $adjustmentQuantity,
                        $normalizedReason,
                    );
                }

                $inventory = Inventory::query()
                    ->where('product_id', $product->getKey())
                    ->lockForUpdate()
                    ->first();

                if ($inventory !== null) {
                    $calculation = $this->calculator->calculate(
                        $inventory->current_stock,
                        $adjustmentQuantity,
                        $normalizedReason,
                    );

                    $inventory->current_stock = $calculation->resultingStock;
                    $inventory->save();
                    $inventoryCreated = false;
                } else {
                    [$inventory, $calculation, $inventoryCreated] = $this->createOrAdjustMissingInventory(
                        $product,
                        $adjustmentQuantity,
                        $normalizedReason,
                    );
                }

                $inventory->setRelation('product', $product);

                $transaction = $this->persistTransaction(
                    $inventory,
                    $actor,
                    $calculation,
                    $idempotencyKey,
                );
                $transaction->setRelation('inventory', $inventory);
                $transaction->setRelation('user', $actor);

                $result = new StockAdjustmentResult(
                    inventory: $inventory,
                    product: $product,
                    transaction: $transaction,
                    calculation: $calculation,
                    inventoryCreated: $inventoryCreated,
                    replayed: false,
                );

                if ($afterStockUpdated !== null) {
                    $afterStockUpdated($result);
                }

                return $result;
            }, self::TRANSACTION_ATTEMPTS);
        } catch (QueryException $exception) {
            if (! $this->isDuplicateIdempotencyKeyViolation($exception)) {
                throw $exception;
            }

            return $this->resolveIdempotentRace(
                $actor,
                $productId,
                $adjustmentQuantity,
                $normalizedReason,
                $idempotencyKey,
            );
        }
    }

    private function assertValidInputs(
        User $actor,
        string $productId,
        int $adjustmentQuantity,
        string $reason,
        string $idempotencyKey,
    ): void {
        if ($actor->getKey() === null) {
            throw new InvalidArgumentException('Actor must be a persisted user.');
        }

        if (! StockAdjustmentRequest::isValidProductId($productId)) {
            throw new InvalidArgumentException('The productId must be a valid positive unsigned BIGINT identifier.');
        }

        if ($adjustmentQuantity === 0
            || $adjustmentQuantity > StockAdjustmentCalculator::MAX_UNSIGNED_INT
            || $adjustmentQuantity < -StockAdjustmentCalculator::MAX_UNSIGNED_INT) {
            throw new InvalidArgumentException('Stock adjustment quantity is out of the supported unsigned integer range.');
        }

        $trimmedReason = Str::trim($reason);
        if ($trimmedReason === '' || mb_strlen($trimmedReason, 'UTF-8') > StockAdjustmentCalculator::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Stock adjustment reason is invalid.');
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

    /**
     * @return array{0: Inventory, 1: StockAdjustmentCalculation, 2: bool}
     */
    private function createOrAdjustMissingInventory(
        Product $product,
        int $adjustmentQuantity,
        string $reason,
    ): array {
        $calculation = $this->calculator->calculate(0, $adjustmentQuantity, $reason);

        try {
            $inventory = new Inventory;
            $inventory->product_id = $product->getKey();
            $inventory->current_stock = $calculation->resultingStock;
            $inventory->save();

            return [$inventory, $calculation, true];
        } catch (QueryException $exception) {
            if (! $this->isDuplicateInventoryProductViolation($exception)) {
                throw $exception;
            }

            $existingInventory = Inventory::query()
                ->where('product_id', $product->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $recalculated = $this->calculator->calculate(
                $existingInventory->current_stock,
                $adjustmentQuantity,
                $reason,
            );

            $existingInventory->current_stock = $recalculated->resultingStock;
            $existingInventory->save();

            return [$existingInventory, $recalculated, false];
        }
    }

    private function persistTransaction(
        Inventory $inventory,
        User $actor,
        StockAdjustmentCalculation $calculation,
        string $idempotencyKey,
    ): InventoryTransaction {
        $createdAt = CarbonImmutable::now('UTC');

        for ($attempt = 1; $attempt <= self::MAX_REFERENCE_ATTEMPTS; $attempt++) {
            $referenceNumber = $this->referenceGenerator->generate($createdAt);

            if (preg_match('/\AINV-\d{8}-\d{6}\z/', $referenceNumber) !== 1) {
                throw new RuntimeException('Generated inventory transaction reference number does not match INV-YYYYMMDD-NNNNNN.');
            }

            try {
                $transaction = new InventoryTransaction;
                $transaction->inventory_id = $inventory->getKey();
                $transaction->user_id = $actor->getKey();
                $transaction->reference_number = $referenceNumber;
                $transaction->transaction_type = $calculation->transactionType;
                $transaction->movement_direction = $calculation->movementDirection;
                $transaction->quantity = $calculation->transactionQuantity;
                $transaction->reason = $calculation->reason;
                $transaction->idempotency_key = $idempotencyKey;
                $transaction->created_at = Carbon::instance($createdAt);
                $transaction->save();

                return $transaction;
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
        string $productId,
        int $adjustmentQuantity,
        string $normalizedReason,
        string $idempotencyKey,
    ): StockAdjustmentResult {
        $existingTransaction = InventoryTransaction::query()
            ->with('inventory.product')
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existingTransaction === null) {
            throw new IdempotencyConflictException('The idempotency key conflicted with a concurrent request.');
        }

        return $this->replayOrConflict(
            $existingTransaction,
            $actor,
            $productId,
            $adjustmentQuantity,
            $normalizedReason,
        );
    }

    private function replayOrConflict(
        InventoryTransaction $existingTransaction,
        User $actor,
        string $productId,
        int $adjustmentQuantity,
        string $normalizedReason,
    ): StockAdjustmentResult {
        if (! $this->matchesLogicalRequest(
            $existingTransaction,
            $actor,
            $productId,
            $adjustmentQuantity,
            $normalizedReason,
        )) {
            throw new IdempotencyConflictException(
                'This idempotency key has already been used for a different stock adjustment request.',
            );
        }

        /** @var Inventory $inventory */
        $inventory = $existingTransaction->inventory;
        /** @var Product $product */
        $product = $inventory->product;
        $existingTransaction->setRelation('user', $actor);

        return new StockAdjustmentResult(
            inventory: $inventory,
            product: $product,
            transaction: $existingTransaction,
            calculation: null,
            inventoryCreated: false,
            replayed: true,
        );
    }

    private function matchesLogicalRequest(
        InventoryTransaction $existing,
        User $actor,
        string $productId,
        int $adjustmentQuantity,
        string $normalizedReason,
    ): bool {
        if ($existing->transaction_type !== StockAdjustmentCalculator::TRANSACTION_TYPE
            || $existing->reversal_of_transaction_id !== null
            || $existing->restores_transaction_id !== null) {
            return false;
        }

        $expectedDirection = $adjustmentQuantity > 0
            ? StockAdjustmentCalculator::DIRECTION_IN
            : StockAdjustmentCalculator::DIRECTION_OUT;
        $expectedQuantity = $adjustmentQuantity > 0
            ? $adjustmentQuantity
            : -$adjustmentQuantity;

        if ($existing->movement_direction !== $expectedDirection
            || (int) $existing->quantity !== $expectedQuantity) {
            return false;
        }

        if ($existing->reason !== $normalizedReason) {
            return false;
        }

        if ($existing->user_id === null || (string) $existing->user_id !== (string) $actor->getKey()) {
            return false;
        }

        $inventory = $existing->inventory;
        if ($inventory === null || (string) $inventory->product_id !== $productId) {
            return false;
        }

        return true;
    }

    private function isDuplicateInventoryProductViolation(QueryException $exception): bool
    {
        return (int) ($exception->errorInfo[1] ?? 0) === 1062
            && str_contains((string) ($exception->errorInfo[2] ?? ''), 'inventories_product_id_unique');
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

    private function productNotFound(string $productId): ModelNotFoundException
    {
        $exception = new ModelNotFoundException;
        $exception->setModel(Product::class, [$productId]);

        return $exception;
    }
}
