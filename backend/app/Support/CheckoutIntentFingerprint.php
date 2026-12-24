<?php

namespace App\Support;

final class CheckoutIntentFingerprint
{
    /**
     * Produce canonical JSON for a Checkout intent (BR-03), excluding `idempotency_key`.
     *
     * @param  list<array{product_id: string, quantity: int, expected_price_version: int}>  $items
     */
    public function canonicalJson(
        string $resolvedShippingAddressId,
        string $currencyCode,
        array $items,
    ): string {
        $normalizedItems = array_map(
            static fn (array $item): array => [
                'expected_price_version' => (int) $item['expected_price_version'],
                'product_id' => (string) $item['product_id'],
                'quantity' => (int) $item['quantity'],
            ],
            $items,
        );

        usort(
            $normalizedItems,
            static fn (array $a, array $b): int => strlen($a['product_id']) <=> strlen($b['product_id'])
                ?: strcmp($a['product_id'], $b['product_id']),
        );

        $canonicalPayload = [
            'currency_code' => $currencyCode,
            'items' => $normalizedItems,
            'shipping_address_id' => $resolvedShippingAddressId,
        ];

        return json_encode(
            $canonicalPayload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * Compute the 32-byte raw SHA-256 digest for `checkout_idempotency.intent_fingerprint` (`BINARY(32)`).
     *
     * @param  list<array{product_id: string, quantity: int, expected_price_version: int}>  $items
     */
    public function compute(
        string $resolvedShippingAddressId,
        string $currencyCode,
        array $items,
    ): string {
        return hash(
            'sha256',
            $this->canonicalJson($resolvedShippingAddressId, $currencyCode, $items),
            true,
        );
    }
}
