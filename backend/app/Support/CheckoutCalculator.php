<?php

namespace App\Support;

use App\Exceptions\CartItemIneligibleException;
use App\Exceptions\CheckoutPriceChangedException;
use App\Exceptions\EmptyCartException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\MissingPriceVersionException;
use App\Services\CartService;
use InvalidArgumentException;

final class CheckoutCalculator
{
    private const MAX_DECIMAL_CENTS = 999999999999; // 9,999,999,999.99 (DECIMAL(12,2))

    /**
     * Pure authoritative checkout validation and calculation from locked database snapshots.
     *
     * @param  list<array{
     *     cart_item_id: string,
     *     product_id: string,
     *     quantity: int,
     *     product_name: string,
     *     product_sku: string,
     *     product_is_active: bool,
     *     category_is_active: bool,
     *     price_currency_code: ?string,
     *     selling_price: ?string,
     *     price_version: ?int,
     *     inventory_id: ?string,
     *     current_stock: int
     * }>  $items
     * @param  array<string, int>  $submittedPriceVersions
     */
    public function calculate(
        array $items,
        array $submittedPriceVersions,
        string $orderCurrency,
        string $shippingFee,
    ): CheckoutCalculation {
        if ($items === []) {
            throw new EmptyCartException('Your cart is empty.');
        }

        // Sort deterministically by unsigned BIGINT product_id ascending.
        usort(
            $items,
            static fn (array $a, array $b): int => strlen($a['product_id']) <=> strlen($b['product_id'])
                ?: strcmp($a['product_id'], $b['product_id']),
        );

        $ineligibleItems = [];
        foreach ($items as $item) {
            if ($item['quantity'] < 1 || $item['quantity'] > CartService::MAX_ITEM_QUANTITY) {
                throw new InvalidArgumentException('Cart item quantity is out of valid bounds.');
            }

            if (! $item['product_is_active']) {
                $ineligibleItems[] = [
                    'product_id' => $item['product_id'],
                    'reason' => 'PRODUCT_ARCHIVED',
                ];
            } elseif (! $item['category_is_active']) {
                $ineligibleItems[] = [
                    'product_id' => $item['product_id'],
                    'reason' => 'CATEGORY_ARCHIVED',
                ];
            } elseif ($item['selling_price'] === null
                || $item['price_version'] === null
                || $item['price_currency_code'] !== $orderCurrency) {
                $ineligibleItems[] = [
                    'product_id' => $item['product_id'],
                    'reason' => 'PRICE_UNAVAILABLE',
                ];
            }
        }

        if ($ineligibleItems !== []) {
            throw new CartItemIneligibleException(
                'One or more items in your cart are no longer eligible for checkout.',
                $ineligibleItems,
            );
        }

        $missingVersionProducts = [];
        foreach ($items as $item) {
            if (! array_key_exists($item['product_id'], $submittedPriceVersions)) {
                $missingVersionProducts[] = $item['product_id'];
            }
        }

        if ($missingVersionProducts !== []) {
            throw new MissingPriceVersionException(
                $missingVersionProducts,
                'Expected price version is required for every product in the cart (missing: '.implode(', ', $missingVersionProducts).').',
            );
        }

        $changedItems = [];
        foreach ($items as $item) {
            $expectedVersion = (int) $submittedPriceVersions[$item['product_id']];
            $currentVersion = (int) $item['price_version'];

            if ($expectedVersion !== $currentVersion) {
                $changedItems[] = [
                    'product_id' => $item['product_id'],
                    'currency_code' => $orderCurrency,
                    'current_price_version' => $currentVersion,
                    'current_selling_price' => (string) $item['selling_price'],
                    'expected_price_version' => $expectedVersion,
                ];
            }
        }

        if ($changedItems !== []) {
            throw new CheckoutPriceChangedException($changedItems);
        }

        $subtotalCents = 0;
        $lines = [];

        foreach ($items as $item) {
            if ($item['inventory_id'] === null || $item['current_stock'] < $item['quantity']) {
                throw new InsufficientStockException(
                    'Insufficient inventory stock to complete checkout.',
                );
            }

            $unitPriceStr = (string) $item['selling_price'];
            $unitCents = $this->decimalToCents($unitPriceStr);
            $lineCents = $unitCents * $item['quantity'];

            if ($lineCents > self::MAX_DECIMAL_CENTS - $subtotalCents) {
                throw new InvalidArgumentException('Order subtotal exceeds supported DECIMAL(12,2) precision.');
            }

            $subtotalCents += $lineCents;

            $lines[] = new CheckoutLineCalculation(
                cartItemId: $item['cart_item_id'],
                productId: $item['product_id'],
                inventoryId: $item['inventory_id'],
                productNameSnapshot: $item['product_name'],
                skuSnapshot: $item['product_sku'],
                quantity: $item['quantity'],
                unitPriceSnapshot: $this->centsToDecimal($unitCents),
                currencyCode: $orderCurrency,
                previousStock: $item['current_stock'],
                resultingStock: $item['current_stock'] - $item['quantity'],
            );
        }

        $shippingFeeCents = $this->decimalToCents($shippingFee);
        if ($shippingFeeCents > self::MAX_DECIMAL_CENTS - $subtotalCents) {
            throw new InvalidArgumentException('Order total exceeds supported DECIMAL(12,2) precision.');
        }

        $totalCents = $subtotalCents + $shippingFeeCents;

        return new CheckoutCalculation(
            lines: $lines,
            orderCurrency: $orderCurrency,
            subtotal: $this->centsToDecimal($subtotalCents),
            shippingFeeSnapshot: $this->centsToDecimal($shippingFeeCents),
            total: $this->centsToDecimal($totalCents),
        );
    }

    private function decimalToCents(string $value): int
    {
        if (preg_match('/\A(\d+)\.(\d{2})\z/', trim($value), $matches) !== 1) {
            throw new InvalidArgumentException("Invalid decimal monetary amount '{$value}'.");
        }

        $dollars = (int) $matches[1];
        $cents = (int) $matches[2];

        return ($dollars * 100) + $cents;
    }

    private function centsToDecimal(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
