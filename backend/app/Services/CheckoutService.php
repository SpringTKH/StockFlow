<?php

namespace App\Services;

use App\Exceptions\AddressCountryMismatchException;
use App\Exceptions\CheckoutPriceChangedException;
use App\Exceptions\DefaultAddressRequiredException;
use App\Exceptions\EmptyCartException;
use App\Exceptions\IdempotencyConflictException;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\CheckoutIdempotency;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\OrderAddressSnapshot;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\SavedAddress;
use App\Models\User;
use App\Support\CheckoutCalculation;
use App\Support\CheckoutCalculator;
use App\Support\CheckoutIntentFingerprint;
use App\Support\CheckoutResult;
use App\Support\InventoryTransactionReferenceGenerator;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

final class CheckoutService
{
    private const TRANSACTION_ATTEMPTS = 3;

    private const MAX_PREFLIGHT_RETRIES = 3;

    private const MAX_REFERENCE_ATTEMPTS = 10;

    private const STALE_PREFLIGHT_TOKEN = '__STOCKFLOW_STALE_PREFLIGHT__';

    public function __construct(
        private readonly CheckoutCalculator $calculator,
        private readonly CheckoutIntentFingerprint $fingerprint,
        private readonly InventoryTransactionReferenceGenerator $referenceGenerator,
    ) {}

    /**
     * Atomically validate the Customer's Active Cart, create an Order with Order Items
     * and immutable Order Address Snapshot, deduct Inventory via Sales Deduction transactions,
     * consume checked-out Cart Items, and commit Checkout Idempotency (`SUCCEEDED` or `PRICE_CHANGED`).
     *
     * Approved Global Lock Order (BR-04):
     * - T0: `checkout_idempotency` (exclusive claim / unique-key serialization)
     * - T4: `users` (Customer — `FOR SHARE`)
     * - T5: `carts` (`FOR UPDATE`) -> `cart_items` (`ORDER BY id ASC FOR UPDATE`)
     *       -> `saved_addresses` (`ORDER BY id ASC FOR UPDATE`)
     * - T6: `products` (`ORDER BY id ASC FOR UPDATE`)
     * - T7: `categories` (`ORDER BY id ASC FOR SHARE`)
     * - T8: `product_prices` (`ORDER BY id ASC FOR SHARE`)
     * - T9: `inventories` (`ORDER BY id ASC FOR UPDATE`)
     *
     * @param  array<string, int>  $priceVersions
     * @param  (Closure(string): void)|null  $failureHook  Optional stage hook for atomic rollback testing.
     */
    public function checkout(
        User $customer,
        string $idempotencyKey,
        ?string $shippingAddressId,
        array $priceVersions,
        ?Closure $failureHook = null,
    ): CheckoutResult {
        $customerId = $this->requirePersistedUserId($customer);

        for ($preflightAttempt = 1; $preflightAttempt <= self::MAX_PREFLIGHT_RETRIES; $preflightAttempt++) {
            // 1. Check for an already-committed idempotency record first so retries after
            //    cart consumption (SUCCEEDED) or PRICE_CHANGED replay cleanly.
            $existingCommitted = CheckoutIdempotency::query()
                ->where('customer_id', $customerId)
                ->where('idempotency_key', $idempotencyKey)
                ->whereIn('outcome_status', [
                    CheckoutIdempotency::OUTCOME_SUCCEEDED,
                    CheckoutIdempotency::OUTCOME_PRICE_CHANGED,
                ])
                ->first();

            if ($existingCommitted !== null) {
                return $this->replayOrConflictCommitted(
                    $customerId,
                    $existingCommitted,
                    $shippingAddressId,
                    $priceVersions,
                );
            }

            // 2. Read-only preflight to derive candidate canonical fingerprint before T0 claim.
            $candidateFingerprint = $this->computePreflightCandidateFingerprint(
                $customerId,
                $shippingAddressId,
                $priceVersions,
            );

            // If preflight could not build a candidate (e.g., empty cart, missing default,
            // foreign address, country mismatch, missing price_version), authoritatively verify
            // under T4(S)->T5 locks WITHOUT inserting a T0 claim so zero IN_PROGRESS rows are written.
            if ($candidateFingerprint === null) {
                $becameValidUnderLock = $this->verifyPreflightFailureUnderLocks(
                    $customerId,
                    $shippingAddressId,
                    $priceVersions,
                );

                if ($becameValidUnderLock) {
                    continue;
                }
            }

            try {
                $txOutcome = DB::transaction(function () use (
                    $customerId,
                    $idempotencyKey,
                    $shippingAddressId,
                    $priceVersions,
                    $candidateFingerprint,
                    $failureHook,
                ): array {
                    $now = Carbon::instance(CarbonImmutable::now('UTC'));

                    // T0: Exclusive claim / unique-key serialization on checkout_idempotency.
                    $claim = new CheckoutIdempotency;
                    $claim->customer_id = $customerId;
                    $claim->idempotency_key = $idempotencyKey;
                    $claim->intent_fingerprint = $candidateFingerprint;
                    $claim->order_id = null;
                    $claim->outcome_status = CheckoutIdempotency::OUTCOME_IN_PROGRESS;
                    $claim->http_status = null;
                    $claim->response_payload = null;
                    $claim->created_at = $now;
                    $claim->updated_at = $now;
                    $claim->save();

                    // T4: Customer row locked FOR SHARE (never FOR UPDATE per BR-04).
                    /** @var User $lockedCustomer */
                    $lockedCustomer = User::query()
                        ->whereKey($customerId)
                        ->sharedLock()
                        ->firstOrFail();

                    // T5: Active Cart -> Cart Items (ASC) -> Saved Addresses (ASC) locked FOR UPDATE.
                    $lockedCart = Cart::query()
                        ->where('user_id', $lockedCustomer->getKey())
                        ->where('is_active', true)
                        ->lockForUpdate()
                        ->first();

                    /** @var Collection<int, CartItem> $lockedCartItems */
                    $lockedCartItems = $lockedCart !== null
                        ? CartItem::query()
                            ->where('cart_id', $lockedCart->getKey())
                            ->orderBy('id')
                            ->lockForUpdate()
                            ->get()
                        : new Collection;

                    /** @var Collection<int, SavedAddress> $lockedAddresses */
                    $lockedAddresses = SavedAddress::query()
                        ->where('user_id', $lockedCustomer->getKey())
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    if ($lockedCart === null || $lockedCartItems->isEmpty()) {
                        throw new EmptyCartException('Your cart is empty.');
                    }

                    $accountCountry = (string) $lockedCustomer->account_country;
                    $currencyCode = $this->resolveCurrencyForCountry($accountCountry);
                    $shippingFee = $this->resolveShippingFeeForCountry($accountCountry);

                    $resolvedAddress = $this->resolveEligibleShippingAddress(
                        $lockedAddresses,
                        $accountCountry,
                        $shippingAddressId,
                    );

                    // Ensure every locked Cart product has a submitted expected price version before
                    // recomputing the authoritative fingerprint.
                    $fingerprintItems = [];
                    $missingVersions = [];
                    foreach ($lockedCartItems as $cartItem) {
                        $pid = (string) ($cartItem->getAttributes()['product_id'] ?? $cartItem->product_id);
                        if (! array_key_exists($pid, $priceVersions)) {
                            $missingVersions[] = $pid;

                            continue;
                        }

                        $fingerprintItems[] = [
                            'product_id' => $pid,
                            'quantity' => (int) $cartItem->quantity,
                            'expected_price_version' => (int) $priceVersions[$pid],
                        ];
                    }

                    if ($missingVersions !== []) {
                        throw ValidationException::withMessages([
                            'price_versions' => [
                                'Expected price version is required for every product in the cart (missing: '.implode(', ', $missingVersions).').',
                            ],
                        ]);
                    }

                    $resolvedAddressIdStr = (string) ($resolvedAddress->getAttributes()[$resolvedAddress->getKeyName()] ?? $resolvedAddress->getKey());
                    $authoritativeFingerprint = $this->fingerprint->compute(
                        $resolvedAddressIdStr,
                        $currencyCode,
                        $fingerprintItems,
                    );

                    // Revalidation guard: never commit a stale fingerprint.
                    if (! hash_equals($candidateFingerprint, $authoritativeFingerprint)) {
                        throw new RuntimeException(self::STALE_PREFLIGHT_TOKEN);
                    }

                    // T6: Products (ASC) locked FOR UPDATE.
                    $productIds = $this->sortUnsignedDecimalIds(
                        $lockedCartItems
                            ->map(static fn (CartItem $item): string => (string) ($item->getAttributes()['product_id'] ?? $item->product_id))
                            ->all(),
                    );

                    $lockedProducts = Product::query()
                        ->whereIn('id', $productIds)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy(static fn (Product $p): string => (string) ($p->getAttributes()[$p->getKeyName()] ?? $p->getKey()));

                    // T7: Categories (ASC) locked FOR SHARE.
                    $categoryIds = $this->sortUnsignedDecimalIds(
                        $lockedProducts
                            ->map(static fn (Product $p): string => (string) ($p->getAttributes()['category_id'] ?? $p->category_id))
                            ->all(),
                    );

                    $lockedCategories = Category::query()
                        ->whereIn('id', $categoryIds)
                        ->orderBy('id')
                        ->sharedLock()
                        ->get()
                        ->keyBy(static fn (Category $c): string => (string) ($c->getAttributes()[$c->getKeyName()] ?? $c->getKey()));

                    // T8: Product Prices (ASC) locked FOR SHARE.
                    $lockedPrices = ProductPrice::query()
                        ->whereIn('product_id', $productIds)
                        ->where('currency_code', $currencyCode)
                        ->orderBy('id')
                        ->sharedLock()
                        ->get()
                        ->keyBy(static fn (ProductPrice $pp): string => (string) ($pp->getAttributes()['product_id'] ?? $pp->product_id));

                    // T9: Inventories (ASC) locked FOR UPDATE.
                    $lockedInventories = Inventory::query()
                        ->whereIn('product_id', $productIds)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy(static fn (Inventory $inv): string => (string) ($inv->getAttributes()['product_id'] ?? $inv->product_id));

                    $calcInputs = [];
                    foreach ($lockedCartItems as $cartItem) {
                        $cartItemId = (string) ($cartItem->getAttributes()[$cartItem->getKeyName()] ?? $cartItem->getKey());
                        $pid = (string) ($cartItem->getAttributes()['product_id'] ?? $cartItem->product_id);
                        /** @var Product $product */
                        $product = $lockedProducts->get($pid);
                        $cid = (string) ($product->getAttributes()['category_id'] ?? $product->category_id);
                        /** @var Category $category */
                        $category = $lockedCategories->get($cid);
                        /** @var ?ProductPrice $price */
                        $price = $lockedPrices->get($pid);
                        /** @var ?Inventory $inventory */
                        $inventory = $lockedInventories->get($pid);

                        $calcInputs[] = [
                            'cart_item_id' => $cartItemId,
                            'product_id' => $pid,
                            'quantity' => (int) $cartItem->quantity,
                            'product_name' => (string) $product->name,
                            'product_sku' => (string) $product->sku,
                            'product_is_active' => (bool) $product->is_active,
                            'category_is_active' => (bool) $category->is_active,
                            'price_currency_code' => $price !== null ? (string) $price->currency_code : null,
                            'selling_price' => $price !== null ? (string) $price->selling_price : null,
                            'price_version' => $price !== null ? (int) $price->price_version : null,
                            'inventory_id' => $inventory !== null
                                ? (string) ($inventory->getAttributes()[$inventory->getKeyName()] ?? $inventory->getKey())
                                : null,
                            'current_stock' => $inventory !== null ? (int) $inventory->current_stock : 0,
                        ];
                    }

                    try {
                        $calculation = $this->calculator->calculate(
                            items: $calcInputs,
                            submittedPriceVersions: $priceVersions,
                            orderCurrency: $currencyCode,
                            shippingFee: $shippingFee,
                        );
                    } catch (CheckoutPriceChangedException $priceChanged) {
                        // BR-02: Commit ONLY the completed PRICE_CHANGED outcome; zero Order/Inventory/Cart effects.
                        $payload = $priceChanged->toResponsePayload();
                        $claim->outcome_status = CheckoutIdempotency::OUTCOME_PRICE_CHANGED;
                        $claim->http_status = 409;
                        $claim->order_id = null;
                        $claim->response_payload = $payload;
                        $claim->updated_at = Carbon::instance(CarbonImmutable::now('UTC'));
                        $claim->save();

                        return [
                            'type' => 'price_changed',
                            'exception' => new CheckoutPriceChangedException(
                                $priceChanged->changedItems,
                                $payload,
                                $priceChanged->getMessage(),
                            ),
                        ];
                    }

                    $order = $this->persistSuccessfulCheckout(
                        $lockedCustomer,
                        $resolvedAddress,
                        $calculation,
                        $lockedInventories,
                        $claim,
                        $failureHook,
                    );

                    return [
                        'type' => 'succeeded',
                        'order' => $order,
                    ];
                }, self::TRANSACTION_ATTEMPTS);

                if ($txOutcome['type'] === 'price_changed') {
                    throw $txOutcome['exception'];
                }

                /** @var Order $order */
                $order = $txOutcome['order'];
                $order->load([
                    'items' => static function ($query): void {
                        $query->orderBy('id');
                    },
                    'addressSnapshot',
                ]);

                return new CheckoutResult(order: $order, replayed: false);
            } catch (QueryException $exception) {
                if (! $this->isDuplicateCheckoutIdempotencyViolation($exception)) {
                    throw $exception;
                }

                $committed = CheckoutIdempotency::query()
                    ->where('customer_id', $customerId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->whereIn('outcome_status', [
                        CheckoutIdempotency::OUTCOME_SUCCEEDED,
                        CheckoutIdempotency::OUTCOME_PRICE_CHANGED,
                    ])
                    ->first();

                if ($committed !== null) {
                    return $this->replayOrConflictCommitted(
                        $customerId,
                        $committed,
                        $shippingAddressId,
                        $priceVersions,
                    );
                }

                // Winner rolled back (no committed record); retry cleanly if attempts remain.
                if ($preflightAttempt < self::MAX_PREFLIGHT_RETRIES) {
                    continue;
                }

                throw new IdempotencyConflictException(
                    'This idempotency key conflicted with a concurrent checkout request.',
                    previous: $exception,
                );
            } catch (RuntimeException $exception) {
                if ($exception->getMessage() === self::STALE_PREFLIGHT_TOKEN) {
                    if ($preflightAttempt < self::MAX_PREFLIGHT_RETRIES) {
                        continue;
                    }

                    throw new IdempotencyConflictException(
                        'Cart or address state changed concurrently during checkout. Please retry.',
                        previous: $exception,
                    );
                }

                throw $exception;
            }
        }

        throw new IdempotencyConflictException('Checkout could not be completed due to concurrent updates.');
    }

    /**
     * @param  Collection<string, Inventory>  $lockedInventories
     * @param  (Closure(string): void)|null  $failureHook
     */
    private function persistSuccessfulCheckout(
        User $lockedCustomer,
        SavedAddress $resolvedAddress,
        CheckoutCalculation $calculation,
        Collection $lockedInventories,
        CheckoutIdempotency $claim,
        ?Closure $failureHook,
    ): Order {
        $nowUtc = CarbonImmutable::now('UTC');
        $nowCarbon = Carbon::instance($nowUtc);

        $order = new Order;
        $order->customer_id = $lockedCustomer->getKey();
        $order->cancelled_by = null;
        $order->order_status = 'Pending';
        $order->payment_status = 'Unpaid';
        $order->order_currency = $calculation->orderCurrency;
        $order->subtotal = $calculation->subtotal;
        $order->shipping_fee_snapshot = $calculation->shippingFeeSnapshot;
        $order->total = $calculation->total;
        $order->cancellation_reason = null;
        $order->created_at = $nowCarbon;
        $order->updated_at = $nowCarbon;
        $order->save();

        if ($failureHook !== null) {
            $failureHook('after_order');
        }

        $consumedCartItemIds = [];
        foreach ($calculation->lines as $line) {
            $orderItem = new OrderItem;
            $orderItem->order_id = $order->getKey();
            $orderItem->product_id = $line->productId;
            $orderItem->quantity = $line->quantity;
            $orderItem->product_name_snapshot = $line->productNameSnapshot;
            $orderItem->sku_snapshot = $line->skuSnapshot;
            $orderItem->unit_price_snapshot = $line->unitPriceSnapshot;
            $orderItem->currency_code = $line->currencyCode;
            $orderItem->save();

            $consumedCartItemIds[] = $line->cartItemId;
        }

        if ($failureHook !== null) {
            $failureHook('after_order_items');
        }

        $snapshot = new OrderAddressSnapshot;
        $snapshot->order_id = $order->getKey();
        $snapshot->recipient_full_name = $resolvedAddress->recipient_full_name;
        $snapshot->contact_phone_number = $resolvedAddress->contact_phone_number;
        $snapshot->address_line_1 = $resolvedAddress->address_line_1;
        $snapshot->address_line_2 = $resolvedAddress->address_line_2;
        $snapshot->city_or_town = $resolvedAddress->city_or_town;
        $snapshot->state_or_province = $resolvedAddress->state_or_province;
        $snapshot->postal_code = $resolvedAddress->postal_code;
        $snapshot->country = $resolvedAddress->country;
        $snapshot->save();

        if ($failureHook !== null) {
            $failureHook('after_address_snapshot');
        }

        $firstDeductionFired = false;
        $firstSalesTxFired = false;

        foreach ($calculation->lines as $line) {
            /** @var Inventory $inventory */
            $inventory = $lockedInventories->get($line->productId);
            $inventory->current_stock = $line->resultingStock;
            $inventory->save();

            if (! $firstDeductionFired) {
                $firstDeductionFired = true;
                if ($failureHook !== null) {
                    $failureHook('after_first_inventory_deduction');
                }
            }

            $this->persistSalesDeductionTransaction($inventory, $order, $line->quantity, $nowUtc);

            if (! $firstSalesTxFired) {
                $firstSalesTxFired = true;
                if ($failureHook !== null) {
                    $failureHook('after_first_sales_deduction');
                }
            }
        }

        // Consume ONLY the checked-out Cart Items; keep the Cart Active.
        CartItem::query()
            ->whereIn('id', $consumedCartItemIds)
            ->delete();

        if ($failureHook !== null) {
            $failureHook('before_idempotency_completion');
        }

        $claim->order_id = $order->getKey();
        $claim->outcome_status = CheckoutIdempotency::OUTCOME_SUCCEEDED;
        $claim->http_status = 201;
        $claim->response_payload = null;
        $claim->updated_at = Carbon::instance(CarbonImmutable::now('UTC'));
        $claim->save();

        return $order;
    }

    private function persistSalesDeductionTransaction(
        Inventory $inventory,
        Order $order,
        int $quantity,
        CarbonImmutable $createdAt,
    ): InventoryTransaction {
        for ($attempt = 1; $attempt <= self::MAX_REFERENCE_ATTEMPTS; $attempt++) {
            $referenceNumber = $this->referenceGenerator->generate($createdAt);

            if (preg_match('/\AINV-\d{8}-\d{6}\z/', $referenceNumber) !== 1) {
                throw new RuntimeException('Generated inventory transaction reference number does not match INV-YYYYMMDD-NNNNNN.');
            }

            try {
                $transaction = new InventoryTransaction;
                $transaction->inventory_id = $inventory->getKey();
                $transaction->user_id = null;
                $transaction->order_id = $order->getKey();
                $transaction->reference_number = $referenceNumber;
                $transaction->transaction_type = 'Sales Deduction';
                $transaction->movement_direction = 'OUT';
                $transaction->quantity = $quantity;
                $transaction->reason = null;
                $transaction->idempotency_key = null;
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

    /**
     * @param  array<string, int>  $priceVersions
     */
    private function computePreflightCandidateFingerprint(
        int|string $customerId,
        ?string $shippingAddressId,
        array $priceVersions,
    ): ?string {
        $user = User::query()->find($customerId);
        if ($user === null || ! is_string($user->account_country)) {
            return null;
        }

        $currencyCode = config("country_currency.{$user->account_country}");
        if (! is_string($currencyCode)) {
            return null;
        }

        $cart = Cart::query()
            ->where('user_id', $customerId)
            ->where('is_active', true)
            ->first();

        if ($cart === null) {
            return null;
        }

        $cartItems = CartItem::query()
            ->where('cart_id', $cart->getKey())
            ->orderBy('id')
            ->get();

        if ($cartItems->isEmpty()) {
            return null;
        }

        $addresses = SavedAddress::query()
            ->where('user_id', $customerId)
            ->orderBy('id')
            ->get();

        try {
            $resolvedAddress = $this->resolveEligibleShippingAddress(
                $addresses,
                $user->account_country,
                $shippingAddressId,
            );
        } catch (ModelNotFoundException|DefaultAddressRequiredException|AddressCountryMismatchException) {
            return null;
        }

        $fingerprintItems = [];
        foreach ($cartItems as $item) {
            $pid = (string) ($item->getAttributes()['product_id'] ?? $item->product_id);
            if (! array_key_exists($pid, $priceVersions)) {
                return null;
            }

            $fingerprintItems[] = [
                'product_id' => $pid,
                'quantity' => (int) $item->quantity,
                'expected_price_version' => (int) $priceVersions[$pid],
            ];
        }

        $resolvedAddressIdStr = (string) ($resolvedAddress->getAttributes()[$resolvedAddress->getKeyName()] ?? $resolvedAddress->getKey());

        return $this->fingerprint->compute($resolvedAddressIdStr, $currencyCode, $fingerprintItems);
    }

    /**
     * Authoritatively verify a preflight failure under T4(S)->T5 locks without inserting a T0 claim.
     * Returns true ONLY if state concurrently became valid so the caller should retry preflight.
     *
     * @param  array<string, int>  $priceVersions
     */
    private function verifyPreflightFailureUnderLocks(
        int|string $customerId,
        ?string $shippingAddressId,
        array $priceVersions,
    ): bool {
        return DB::transaction(function () use ($customerId, $shippingAddressId, $priceVersions): bool {
            /** @var User $lockedCustomer */
            $lockedCustomer = User::query()
                ->whereKey($customerId)
                ->sharedLock()
                ->firstOrFail();

            $lockedCart = Cart::query()
                ->where('user_id', $lockedCustomer->getKey())
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            $lockedCartItems = $lockedCart !== null
                ? CartItem::query()
                    ->where('cart_id', $lockedCart->getKey())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                : new Collection;

            $lockedAddresses = SavedAddress::query()
                ->where('user_id', $lockedCustomer->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($lockedCart === null || $lockedCartItems->isEmpty()) {
                throw new EmptyCartException('Your cart is empty.');
            }

            $accountCountry = (string) $lockedCustomer->account_country;
            $this->resolveCurrencyForCountry($accountCountry);
            $this->resolveEligibleShippingAddress($lockedAddresses, $accountCountry, $shippingAddressId);

            $missingVersions = [];
            foreach ($lockedCartItems as $item) {
                $pid = (string) ($item->getAttributes()['product_id'] ?? $item->product_id);
                if (! array_key_exists($pid, $priceVersions)) {
                    $missingVersions[] = $pid;
                }
            }

            if ($missingVersions !== []) {
                throw ValidationException::withMessages([
                    'price_versions' => [
                        'Expected price version is required for every product in the cart (missing: '.implode(', ', $missingVersions).').',
                    ],
                ]);
            }

            return true;
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Replay a committed SUCCEEDED or PRICE_CHANGED checkout idempotency record,
     * or throw 409 IDEMPOTENCY_CONFLICT if the submitted intent does not match the stored fingerprint.
     *
     * @param  array<string, int>  $priceVersions
     */
    private function replayOrConflictCommitted(
        int|string $customerId,
        CheckoutIdempotency $record,
        ?string $shippingAddressId,
        array $priceVersions,
    ): CheckoutResult {
        $storedFingerprint = (string) $record->intent_fingerprint;

        if ($record->outcome_status === CheckoutIdempotency::OUTCOME_PRICE_CHANGED) {
            $liveFingerprint = $this->computePreflightCandidateFingerprint(
                $customerId,
                $shippingAddressId,
                $priceVersions,
            );

            if ($liveFingerprint === null || ! hash_equals($storedFingerprint, $liveFingerprint)) {
                throw new IdempotencyConflictException(
                    'This idempotency key has already been used for a different checkout request.',
                );
            }

            $payload = is_array($record->response_payload) ? $record->response_payload : null;
            $changedItems = is_array($payload['error']['details']['changed_items'] ?? null)
                ? $payload['error']['details']['changed_items']
                : [];

            throw new CheckoutPriceChangedException($changedItems, $payload);
        }

        if ($record->outcome_status === CheckoutIdempotency::OUTCOME_SUCCEEDED && $record->order_id !== null) {
            /** @var Order|null $order */
            $order = Order::query()
                ->with([
                    'items' => static function ($query): void {
                        $query->orderBy('id');
                    },
                    'addressSnapshot',
                ])
                ->find($record->order_id);

            if ($order === null) {
                throw new IdempotencyConflictException(
                    'The order referenced by this idempotency key could not be found.',
                );
            }

            // Reconstruct the expected canonical fingerprint against the committed Order's items
            // (since successful checkout consumed the original Cart items) AND ensure an active
            // non-empty cart with conflicting quantities for the same products does not replay falsely.
            $user = User::query()->find($customerId);
            $addresses = SavedAddress::query()
                ->where('user_id', $customerId)
                ->orderBy('id')
                ->get();

            $resolvedAddressIdStr = null;
            if ($shippingAddressId !== null) {
                foreach ($addresses as $address) {
                    $rawId = (string) ($address->getAttributes()[$address->getKeyName()] ?? $address->getKey());
                    if ($rawId === $shippingAddressId) {
                        $resolvedAddressIdStr = $rawId;
                        break;
                    }
                }
            } else {
                foreach ($addresses as $address) {
                    if ($address->is_default) {
                        $resolvedAddressIdStr = (string) ($address->getAttributes()[$address->getKeyName()] ?? $address->getKey());
                        break;
                    }
                }
            }

            if ($resolvedAddressIdStr === null || $user === null) {
                throw new IdempotencyConflictException(
                    'This idempotency key has already been used for a different checkout request.',
                );
            }

            // If live cart currently has items matching the exact requested price_versions keys
            // with different quantities, treat it as a different checkout intent.
            $liveCart = Cart::query()
                ->where('user_id', $customerId)
                ->where('is_active', true)
                ->first();
            $liveCartItems = $liveCart !== null
                ? CartItem::query()->where('cart_id', $liveCart->getKey())->orderBy('id')->get()
                : new Collection;

            if ($liveCartItems->isNotEmpty()) {
                $liveFingerprint = $this->computePreflightCandidateFingerprint(
                    $customerId,
                    $shippingAddressId,
                    $priceVersions,
                );
                if ($liveFingerprint !== null && ! hash_equals($storedFingerprint, $liveFingerprint)) {
                    throw new IdempotencyConflictException(
                        'This idempotency key has already been used for a different checkout request.',
                    );
                }
            }

            // Verify every Order item has a matching submitted price_version and no extra unexpected product keys.
            $orderItemsForFingerprint = [];
            foreach ($order->items as $orderItem) {
                $pid = (string) ($orderItem->getAttributes()['product_id'] ?? $orderItem->product_id);
                if (! array_key_exists($pid, $priceVersions)) {
                    throw new IdempotencyConflictException(
                        'This idempotency key has already been used for a different checkout request.',
                    );
                }

                $orderItemsForFingerprint[] = [
                    'product_id' => $pid,
                    'quantity' => (int) $orderItem->quantity,
                    'expected_price_version' => (int) $priceVersions[$pid],
                ];
            }

            if (count($orderItemsForFingerprint) !== count($priceVersions)) {
                throw new IdempotencyConflictException(
                    'This idempotency key has already been used for a different checkout request.',
                );
            }

            $reconstructedFingerprint = $this->fingerprint->compute(
                $resolvedAddressIdStr,
                (string) $order->order_currency,
                $orderItemsForFingerprint,
            );

            if (! hash_equals($storedFingerprint, $reconstructedFingerprint)) {
                throw new IdempotencyConflictException(
                    'This idempotency key has already been used for a different checkout request.',
                );
            }

            return new CheckoutResult(order: $order, replayed: true);
        }

        throw new IdempotencyConflictException(
            'This idempotency key cannot be replayed.',
        );
    }

    /**
     * Enforce REQUIREMENTS.md §4 Q65 & Q68:
     * - Checkout ALWAYS requires a valid designated Default Saved Address matching account_country.
     * - If shipping_address_id is omitted/null, use the Default.
     * - If shipping_address_id is provided, it must belong to the Customer (404 otherwise)
     *   and match account_country (409 ADDRESS_COUNTRY_MISMATCH otherwise).
     *
     * @param  Collection<int, SavedAddress>  $ownedAddresses
     */
    private function resolveEligibleShippingAddress(
        Collection $ownedAddresses,
        string $accountCountry,
        ?string $requestedAddressId,
    ): SavedAddress {
        $defaultAddress = null;
        $requestedAddress = null;

        foreach ($ownedAddresses as $address) {
            if ($address->is_default) {
                $defaultAddress = $address;
            }

            if ($requestedAddressId !== null) {
                $rawId = (string) ($address->getAttributes()[$address->getKeyName()] ?? $address->getKey());
                if ($rawId === $requestedAddressId) {
                    $requestedAddress = $address;
                }
            }
        }

        if ($requestedAddressId !== null && $requestedAddress === null) {
            $exception = new ModelNotFoundException;
            $exception->setModel(SavedAddress::class, [$requestedAddressId]);

            throw $exception;
        }

        if ($defaultAddress === null) {
            throw new DefaultAddressRequiredException(
                'A designated default saved address is required before checkout.',
            );
        }

        if ($defaultAddress->country !== $accountCountry) {
            throw new AddressCountryMismatchException(
                'Your default saved address country must match your account country before checkout.',
            );
        }

        $selected = $requestedAddress ?? $defaultAddress;

        if ($selected->country !== $accountCountry) {
            throw new AddressCountryMismatchException(
                'The selected shipping address country must match your account country.',
            );
        }

        return $selected;
    }

    private function resolveCurrencyForCountry(string $country): string
    {
        $currency = config("country_currency.{$country}");
        if (! is_string($currency) || $currency === '') {
            throw new InvalidArgumentException("Unsupported account country '{$country}'.");
        }

        return $currency;
    }

    private function resolveShippingFeeForCountry(string $country): string
    {
        $fee = config("shipping_fees.{$country}");
        if (! is_string($fee) || $fee === '') {
            throw new InvalidArgumentException("Unsupported shipping fee configuration for country '{$country}'.");
        }

        return $fee;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function sortUnsignedDecimalIds(array $ids): array
    {
        $unique = array_values(array_unique($ids));
        usort(
            $unique,
            static fn (string $a, string $b): int => strlen($a) <=> strlen($b) ?: strcmp($a, $b),
        );

        return $unique;
    }

    private function isDuplicateCheckoutIdempotencyViolation(QueryException $exception): bool
    {
        return (int) ($exception->errorInfo[1] ?? 0) === 1062
            && str_contains((string) ($exception->errorInfo[2] ?? ''), 'checkout_idempotency_customer_id_key_unique');
    }

    private function isDuplicateReferenceNumberViolation(QueryException $exception): bool
    {
        return (int) ($exception->errorInfo[1] ?? 0) === 1062
            && str_contains((string) ($exception->errorInfo[2] ?? ''), 'inventory_transactions_reference_number_unique');
    }

    private function requirePersistedUserId(User $customer): int|string
    {
        $id = $customer->getAttributes()[$customer->getKeyName()] ?? $customer->getKey();
        if ($id === null || $id === '') {
            throw new InvalidArgumentException('Customer must be a persisted user.');
        }

        return $id;
    }
}
