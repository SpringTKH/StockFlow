<?php

namespace App\Services;

use App\Exceptions\ProductUnavailableException;
use App\Http\Requests\StockAdjustmentRequest;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class CartService
{
    public const MAX_ITEM_QUANTITY = 999;

    public const MAX_DISTINCT_ITEMS = 100;

    private const TRANSACTION_ATTEMPTS = 3;

    public function __construct(
        private readonly InventoryAvailabilityReader $availabilityReader,
    ) {}

    /**
     * Read-only view of the Customer's Active Cart. Never creates a database Cart row.
     *
     * @return array{
     *     id: ?string,
     *     currency_code: ?string,
     *     items: list<array<string, mixed>>
     * }
     */
    public function getActiveCartView(User $customer): array
    {
        $customerId = $this->requirePersistedUserId($customer);

        /** @var User $freshCustomer */
        $freshCustomer = User::query()->findOrFail($customerId);
        $currencyCode = is_string($freshCustomer->account_country)
            ? config("country_currency.{$freshCustomer->account_country}")
            : null;
        $currencyCode = is_string($currencyCode) ? $currencyCode : null;

        $cart = Cart::query()
            ->where('user_id', $customerId)
            ->where('is_active', true)
            ->first();

        if ($cart === null) {
            return [
                'id' => null,
                'currency_code' => $currencyCode,
                'items' => [],
            ];
        }

        $items = CartItem::query()
            ->with(['product.category', 'product.prices'])
            ->where('cart_id', $cart->getKey())
            ->orderBy('id')
            ->get();

        $productIds = $items
            ->map(static fn (CartItem $item): string => (string) ($item->getAttributes()['product_id'] ?? $item->product_id))
            ->values()
            ->all();

        $availabilityStatuses = $this->availabilityReader->availabilityStatusesFor($productIds);

        $serializedItems = [];
        foreach ($items as $item) {
            /** @var Product $product */
            $product = $item->product;
            /** @var Category $category */
            $category = $product->category;

            $rawItemId = $item->getAttributes()[$item->getKeyName()] ?? $item->getKey();
            $rawProductId = $item->getAttributes()['product_id'] ?? $item->product_id;
            $productIdStr = (string) $rawProductId;

            $matchingPrice = $currencyCode !== null
                ? $product->prices->first(
                    static fn (ProductPrice $price): bool => $price->currency_code === $currencyCode,
                )
                : null;

            $availability = $availabilityStatuses[$productIdStr] ?? 'OUT_OF_STOCK';

            $isProductActive = (bool) $product->is_active;
            $isCategoryActive = (bool) $category->is_active;

            $ineligibilityReason = null;
            if (! $isProductActive) {
                $ineligibilityReason = 'PRODUCT_ARCHIVED';
            } elseif (! $isCategoryActive) {
                $ineligibilityReason = 'CATEGORY_ARCHIVED';
            } elseif ($matchingPrice === null) {
                $ineligibilityReason = 'PRICE_UNAVAILABLE';
            } elseif ($availability !== 'IN_STOCK') {
                $ineligibilityReason = 'OUT_OF_STOCK';
            }

            $serializedItems[] = [
                'id' => (string) $rawItemId,
                'product_id' => $productIdStr,
                'quantity' => (int) $item->quantity,
                'product' => [
                    'id' => $productIdStr,
                    'name' => $product->name,
                    'image_reference' => $product->image_reference,
                    'is_active' => $isProductActive,
                    'category_is_active' => $isCategoryActive,
                ],
                'current_unit_price' => $matchingPrice !== null ? (string) $matchingPrice->selling_price : null,
                'currency_code' => $matchingPrice !== null ? (string) $matchingPrice->currency_code : null,
                'price_version' => $matchingPrice !== null ? (int) $matchingPrice->price_version : null,
                'availability_status' => $availability,
                'is_checkout_eligible' => $ineligibilityReason === null,
                'reason' => $ineligibilityReason,
            ];
        }

        $rawCartId = $cart->getAttributes()[$cart->getKeyName()] ?? $cart->getKey();

        return [
            'id' => (string) $rawCartId,
            'currency_code' => $currencyCode,
            'items' => $serializedItems,
        ];
    }

    /**
     * Add an eligible Product to the Customer's Active Cart (incrementing if already present).
     *
     * Lock ordering (aligned with W7D1 global hierarchy):
     * `T4 users[C] [S]` -> `T5 carts [X]` -> `T5 cart_items (ASC) [X]` ->
     * `T6 products [S]` -> `T7 categories [S]` -> `T8 product_prices [S]`.
     *
     * @return array{id: ?string, currency_code: ?string, items: list<array<string, mixed>>}
     */
    public function addItem(User $customer, string $productId, int $quantity): array
    {
        $customerId = $this->requirePersistedUserId($customer);
        $this->assertValidId($productId, 'product_id');
        $this->assertValidQuantity($quantity);

        for ($attempt = 1; $attempt <= self::TRANSACTION_ATTEMPTS; $attempt++) {
            try {
                DB::transaction(function () use ($customerId, $productId, $quantity): void {
                    /** @var User $lockedUser */
                    $lockedUser = User::query()
                        ->whereKey($customerId)
                        ->sharedLock()
                        ->firstOrFail();

                    $currencyCode = is_string($lockedUser->account_country)
                        ? config("country_currency.{$lockedUser->account_country}")
                        : null;

                    $cart = $this->findOrCreateLockedActiveCart($lockedUser);

                    $cartItems = CartItem::query()
                        ->where('cart_id', $cart->getKey())
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    $product = Product::query()
                        ->whereStrictId($productId)
                        ->sharedLock()
                        ->first();

                    if ($product === null) {
                        $exception = new ModelNotFoundException;
                        $exception->setModel(Product::class, [$productId]);

                        throw $exception;
                    }

                    $category = Category::query()
                        ->whereKey($product->category_id)
                        ->sharedLock()
                        ->first();

                    if (! $product->is_active || $category === null || ! $category->is_active) {
                        throw new ProductUnavailableException(
                            'This product is currently unavailable and cannot be added to the cart.',
                        );
                    }

                    $price = is_string($currencyCode)
                        ? ProductPrice::query()
                            ->where('product_id', $product->getKey())
                            ->where('currency_code', $currencyCode)
                            ->sharedLock()
                            ->first()
                        : null;

                    if ($price === null) {
                        throw new ProductUnavailableException(
                            'This product does not have an eligible price for your account currency.',
                        );
                    }

                    $existingItem = null;
                    foreach ($cartItems as $item) {
                        $rawPid = $item->getAttributes()['product_id'] ?? $item->product_id;
                        if ((string) $rawPid === $productId) {
                            $existingItem = $item;
                            break;
                        }
                    }

                    if ($existingItem !== null) {
                        $newQuantity = (int) $existingItem->quantity + $quantity;
                        if ($newQuantity > self::MAX_ITEM_QUANTITY) {
                            throw ValidationException::withMessages([
                                'quantity' => ['Cart item quantity cannot exceed '.self::MAX_ITEM_QUANTITY.'.'],
                            ]);
                        }

                        $existingItem->quantity = $newQuantity;
                        $existingItem->save();
                    } else {
                        if ($cartItems->count() >= self::MAX_DISTINCT_ITEMS) {
                            throw ValidationException::withMessages([
                                'product_id' => ['Cart cannot contain more than '.self::MAX_DISTINCT_ITEMS.' distinct items.'],
                            ]);
                        }

                        $item = new CartItem;
                        $item->cart_id = $cart->getKey();
                        $item->product_id = $product->getKey();
                        $item->quantity = $quantity;
                        $item->save();
                    }
                }, self::TRANSACTION_ATTEMPTS);

                break;
            } catch (QueryException $exception) {
                if ($this->isRecoverableCartUniqueConflict($exception) && $attempt < self::TRANSACTION_ATTEMPTS) {
                    continue;
                }

                throw $exception;
            }
        }

        return $this->getActiveCartView($customer);
    }

    /**
     * Update quantity of an owned Cart Item in the Customer's Active Cart.
     *
     * @return array{id: ?string, currency_code: ?string, items: list<array<string, mixed>>}
     */
    public function updateItem(User $customer, string $cartItemId, int $quantity): array
    {
        $customerId = $this->requirePersistedUserId($customer);
        $this->assertValidId($cartItemId, 'cartItemId');
        $this->assertValidQuantity($quantity);

        DB::transaction(function () use ($customerId, $cartItemId, $quantity): void {
            User::query()->whereKey($customerId)->sharedLock()->firstOrFail();

            $cart = Cart::query()
                ->where('user_id', $customerId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if ($cart === null) {
                throw $this->cartItemNotFound($cartItemId);
            }

            $items = CartItem::query()
                ->where('cart_id', $cart->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $target = $this->findOwnedCartItemOrFail($items, $cartItemId);
            $target->quantity = $quantity;
            $target->save();
        }, self::TRANSACTION_ATTEMPTS);

        return $this->getActiveCartView($customer);
    }

    /**
     * Remove a single owned Cart Item from the Customer's Active Cart.
     */
    public function removeItem(User $customer, string $cartItemId): void
    {
        $customerId = $this->requirePersistedUserId($customer);
        $this->assertValidId($cartItemId, 'cartItemId');

        DB::transaction(function () use ($customerId, $cartItemId): void {
            User::query()->whereKey($customerId)->sharedLock()->firstOrFail();

            $cart = Cart::query()
                ->where('user_id', $customerId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if ($cart === null) {
                throw $this->cartItemNotFound($cartItemId);
            }

            $items = CartItem::query()
                ->where('cart_id', $cart->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $target = $this->findOwnedCartItemOrFail($items, $cartItemId);
            $target->delete();
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Remove all items from the Customer's Active Cart without deleting the Cart row.
     */
    public function clearItems(User $customer): void
    {
        $customerId = $this->requirePersistedUserId($customer);

        DB::transaction(function () use ($customerId): void {
            User::query()->whereKey($customerId)->sharedLock()->firstOrFail();

            $cart = Cart::query()
                ->where('user_id', $customerId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if ($cart === null) {
                return;
            }

            CartItem::query()
                ->where('cart_id', $cart->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            CartItem::query()
                ->where('cart_id', $cart->getKey())
                ->delete();
        }, self::TRANSACTION_ATTEMPTS);
    }

    private function findOrCreateLockedActiveCart(User $lockedUser): Cart
    {
        $cart = Cart::query()
            ->where('user_id', $lockedUser->getKey())
            ->where('is_active', true)
            ->lockForUpdate()
            ->first();

        if ($cart !== null) {
            return $cart;
        }

        $cart = new Cart;
        $cart->user_id = $lockedUser->getKey();
        $cart->is_active = true;
        $cart->save();

        return $cart;
    }

    /**
     * @param  Collection<int, CartItem>  $items
     */
    private function findOwnedCartItemOrFail(Collection $items, string $cartItemId): CartItem
    {
        foreach ($items as $item) {
            $rawId = $item->getAttributes()[$item->getKeyName()] ?? $item->getKey();
            if ((string) $rawId === $cartItemId) {
                return $item;
            }
        }

        throw $this->cartItemNotFound($cartItemId);
    }

    private function isRecoverableCartUniqueConflict(QueryException $exception): bool
    {
        if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) {
            return false;
        }

        $message = (string) ($exception->errorInfo[2] ?? '');

        return str_contains($message, 'carts_active_user_id_unique')
            || str_contains($message, 'cart_items_cart_id_product_id_unique');
    }

    private function cartItemNotFound(string $cartItemId): ModelNotFoundException
    {
        $exception = new ModelNotFoundException;
        $exception->setModel(CartItem::class, [$cartItemId]);

        return $exception;
    }

    private function requirePersistedUserId(User $customer): int|string
    {
        $id = $customer->getAttributes()[$customer->getKeyName()] ?? $customer->getKey();
        if ($id === null || $id === '') {
            throw new InvalidArgumentException('Customer must be a persisted user.');
        }

        return $id;
    }

    private function assertValidId(string $id, string $field): void
    {
        if (! StockAdjustmentRequest::isValidProductId($id)) {
            throw new InvalidArgumentException("The {$field} must be a valid positive unsigned BIGINT identifier.");
        }
    }

    private function assertValidQuantity(int $quantity): void
    {
        if ($quantity < 1 || $quantity > self::MAX_ITEM_QUANTITY) {
            throw new InvalidArgumentException('Cart item quantity must be between 1 and '.self::MAX_ITEM_QUANTITY.'.');
        }
    }
}
