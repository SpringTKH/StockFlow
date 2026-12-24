<?php

namespace App\Services;

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientStockException;
use App\Http\Requests\StockAdjustmentRequest;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\User;
use App\Support\InventoryTransactionReferenceGenerator;
use App\Support\StockMovementCalculation;
use App\Support\StockMovementCalculator;
use App\Support\StockMovementResult;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class InventoryMovementService
{
    private const TRANSACTION_ATTEMPTS = 3;

    private const MAX_REFERENCE_ATTEMPTS = 10;

    public function __construct(
        private readonly StockMovementCalculator $calculator,
        private readonly InventoryTransactionReferenceGenerator $referenceGenerator,
    ) {}

    /**
     * Record a Stock In transaction and atomically increment Inventory stock.
     *
     * Lock ordering: `products [X]` -> `inventories [X]` (compatible with Week 5 hierarchy;
     * bounded deadlock retry up to {@see self::TRANSACTION_ATTEMPTS} attempts).
     * If the Product exists without an Inventory row, creates the missing row under the Product lock.
     */
    public function stockIn(
        User $actor,
        string $productId,
        int $quantity,
        string $reason,
        string $idempotencyKey,
    ): StockMovementResult {
        return $this->executeMovement(
            actor: $actor,
            productId: $productId,
            quantity: $quantity,
            reason: $reason,
            idempotencyKey: $idempotencyKey,
            transactionType: StockMovementCalculator::TRANSACTION_TYPE_STOCK_IN,
            movementDirection: StockMovementCalculator::DIRECTION_IN,
        );
    }

    /**
     * Record a Stock Out transaction and atomically decrement Inventory stock.
     *
     * Lock ordering: `products [X]` -> `inventories [X]` (compatible with Week 5 hierarchy;
     * bounded deadlock retry up to {@see self::TRANSACTION_ATTEMPTS} attempts).
     * If the Product exists without an Inventory row, throws {@see InsufficientStockException}.
     */
    public function stockOut(
        User $actor,
        string $productId,
        int $quantity,
        string $reason,
        string $idempotencyKey,
    ): StockMovementResult {
        return $this->executeMovement(
            actor: $actor,
            productId: $productId,
            quantity: $quantity,
            reason: $reason,
            idempotencyKey: $idempotencyKey,
            transactionType: StockMovementCalculator::TRANSACTION_TYPE_STOCK_OUT,
            movementDirection: StockMovementCalculator::DIRECTION_OUT,
        );
    }

    private function executeMovement(
        User $actor,
        string $productId,
        int $quantity,
        string $reason,
        string $idempotencyKey,
        string $transactionType,
        string $movementDirection,
    ): StockMovementResult {
        $this->assertValidInputs($actor, $productId, $quantity, $reason, $idempotencyKey);
        $normalizedReason = Str::trim($reason);

        try {
            return DB::transaction(function () use (
                $actor,
                $productId,
                $quantity,
                $normalizedReason,
                $idempotencyKey,
                $transactionType,
                $movementDirection,
            ): StockMovementResult {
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
                        $quantity,
                        $normalizedReason,
                        $transactionType,
                        $movementDirection,
                    );
                }

                $inventory = Inventory::query()
                    ->where('product_id', $product->getKey())
                    ->lockForUpdate()
                    ->first();

                if ($transactionType === StockMovementCalculator::TRANSACTION_TYPE_STOCK_IN) {
                    if ($inventory !== null) {
                        $calculation = $this->calculator->calculateStockIn(
                            $inventory->current_stock,
                            $quantity,
                            $normalizedReason,
                        );
                        $inventory->current_stock = $calculation->resultingStock;
                        $inventory->save();
                        $inventoryCreated = false;
                    } else {
                        [$inventory, $calculation, $inventoryCreated] = $this->createOrIncrementMissingInventory(
                            $product,
                            $quantity,
                            $normalizedReason,
                        );
                    }
                } else {
                    if ($inventory === null) {
                        throw new InsufficientStockException(
                            'Insufficient inventory stock to complete this operation.',
                        );
                    }

                    $calculation = $this->calculator->calculateStockOut(
                        $inventory->current_stock,
                        $quantity,
                        $normalizedReason,
                    );
                    $inventory->current_stock = $calculation->resultingStock;
                    $inventory->save();
                    $inventoryCreated = false;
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

                return new StockMovementResult(
                    inventory: $inventory,
                    product: $product,
                    transaction: $transaction,
                    calculation: $calculation,
                    inventoryCreated: $inventoryCreated,
                    replayed: false,
                );
            }, self::TRANSACTION_ATTEMPTS);
        } catch (QueryException $exception) {
            if (! $this->isDuplicateIdempotencyKeyViolation($exception)) {
                throw $exception;
            }

            return $this->resolveIdempotentRace(
                $actor,
                $productId,
                $quantity,
                $normalizedReason,
                $idempotencyKey,
                $transactionType,
                $movementDirection,
            );
        }
    }

    private function assertValidInputs(
        User $actor,
        string $productId,
        int $quantity,
        string $reason,
        string $idempotencyKey,
    ): void {
        if ($actor->getKey() === null) {
            throw new InvalidArgumentException('Actor must be a persisted user.');
        }

        if (! StockAdjustmentRequest::isValidProductId($productId)) {
            throw new InvalidArgumentException('The productId must be a valid positive unsigned BIGINT identifier.');
        }

        if ($quantity <= 0 || $quantity > StockMovementCalculator::MAX_UNSIGNED_INT) {
            throw new InvalidArgumentException('Stock movement quantity must be a positive unsigned integer.');
        }

        $trimmedReason = Str::trim($reason);
        if ($trimmedReason === '' || mb_strlen($trimmedReason, 'UTF-8') > StockMovementCalculator::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Stock movement reason is invalid.');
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
     * @return array{0: Inventory, 1: StockMovementCalculation, 2: bool}
     */
    private function createOrIncrementMissingInventory(
        Product $product,
        int $quantity,
        string $reason,
    ): array {
        $calculation = $this->calculator->calculateStockIn(0, $quantity, $reason);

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

            $recalculated = $this->calculator->calculateStockIn(
                $existingInventory->current_stock,
                $quantity,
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
        StockMovementCalculation $calculation,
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
                $transaction->order_id = null;
                $transaction->reference_number = $referenceNumber;
                $transaction->transaction_type = $calculation->transactionType;
                $transaction->movement_direction = $calculation->movementDirection;
                $transaction->quantity = $calculation->transactionQuantity;
                $transaction->reason = $calculation->reason;
                $transaction->idempotency_key = $idempotencyKey;
                $transaction->reversal_of_transaction_id = null;
                $transaction->restores_transaction_id = null;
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
        int $quantity,
        string $normalizedReason,
        string $idempotencyKey,
        string $transactionType,
        string $movementDirection,
    ): StockMovementResult {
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
            $quantity,
            $normalizedReason,
            $transactionType,
            $movementDirection,
        );
    }

    private function replayOrConflict(
        InventoryTransaction $existingTransaction,
        User $actor,
        string $productId,
        int $quantity,
        string $normalizedReason,
        string $transactionType,
        string $movementDirection,
    ): StockMovementResult {
        if (! $this->matchesLogicalRequest(
            $existingTransaction,
            $actor,
            $productId,
            $quantity,
            $normalizedReason,
            $transactionType,
            $movementDirection,
        )) {
            throw new IdempotencyConflictException(
                'This idempotency key has already been used for a different inventory operation.',
            );
        }

        /** @var Inventory $inventory */
        $inventory = $existingTransaction->inventory;
        /** @var Product $product */
        $product = $inventory->product;
        $existingTransaction->setRelation('user', $actor);

        return new StockMovementResult(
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
        int $quantity,
        string $normalizedReason,
        string $transactionType,
        string $movementDirection,
    ): bool {
        // D-1 guard: derived transactions (reversals or restorations) must never match an original Stock In/Out request.
        if ($existing->transaction_type !== $transactionType
            || $existing->reversal_of_transaction_id !== null
            || $existing->restores_transaction_id !== null) {
            return false;
        }

        if ($existing->movement_direction !== $movementDirection
            || (int) $existing->quantity !== $quantity) {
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
