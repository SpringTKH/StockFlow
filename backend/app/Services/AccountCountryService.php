<?php

namespace App\Services;

use App\Exceptions\AddressCountryMismatchException;
use App\Http\Requests\StockAdjustmentRequest;
use App\Models\SavedAddress;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class AccountCountryService
{
    private const TRANSACTION_ATTEMPTS = 3;

    /**
     * Atomically update a Customer's account_country and (for country transitions, or when
     * optionally supplied on a same-country update) replace their Default Saved Address.
     *
     * Lock ordering (following the reviewed W7D1 global lock hierarchy):
     * 1. `users` (`FOR UPDATE`) — serializes all country/address/cart mutations for the Customer.
     * 2. `carts` (Active Cart, `FOR UPDATE`) -> `cart_items` (`ORDER BY id ASC FOR UPDATE`).
     * 3. `saved_addresses` (`WHERE user_id = ? ORDER BY id ASC FOR UPDATE`).
     *
     * Invariants enforced atomically:
     * - Country transitions (`newCountry !== current account_country`) require `default_address_id`.
     * - Target address must exist, belong to the authenticated Customer (`404` otherwise), and
     *   have `country === newCountry` (`409 ADDRESS_COUNTRY_MISMATCH` otherwise).
     * - Previous Default address is unset before setting the target Default to satisfy
     *   `UNIQUE(default_user_id)`; no Saved Address `country` or unrelated data is ever mutated.
     * - Same-country updates do not require `default_address_id` unless needed to replace a
     *   mismatched Default; if supplied, the target address is validated and designated Default.
     * - Active Cart items are cleared if and only if the derived default currency changes (Q62).
     *
     * Callback contract for `$afterUpdated`:
     * - Executes inside the same database transaction before commit; intended for rollback testing.
     * - Must perform only transaction-safe operations and allow exceptions to propagate.
     *
     * @param  (Closure(User, ?SavedAddress, bool): void)|null  $afterUpdated
     * @return array{user: User, default_address: ?SavedAddress, cart_cleared: bool}
     */
    public function update(
        User $actor,
        string $newCountry,
        ?string $defaultAddressId = null,
        ?Closure $afterUpdated = null,
    ): array {
        $actorId = $actor->getAttributes()[$actor->getKeyName()] ?? $actor->getKey();
        if ($actorId === null || $actorId === '') {
            throw new InvalidArgumentException('Actor must be a persisted user.');
        }

        $supportedMap = config('country_currency', []);
        if (! array_key_exists($newCountry, $supportedMap)) {
            throw new InvalidArgumentException('The selected account country is not supported.');
        }

        if ($defaultAddressId !== null && ! StockAdjustmentRequest::isValidProductId($defaultAddressId)) {
            throw new InvalidArgumentException('The default_address_id must be a valid positive unsigned BIGINT identifier.');
        }

        return DB::transaction(function () use (
            $actorId,
            $newCountry,
            $defaultAddressId,
            $supportedMap,
            $afterUpdated,
        ): array {
            /** @var User $lockedUser */
            $lockedUser = User::query()
                ->whereKey($actorId)
                ->lockForUpdate()
                ->firstOrFail();

            $activeCartId = DB::table('carts')
                ->where('user_id', $lockedUser->getKey())
                ->where('is_active', true)
                ->lockForUpdate()
                ->value('id');

            $activeCartItemIds = [];
            if ($activeCartId !== null) {
                $activeCartItemIds = DB::table('cart_items')
                    ->where('cart_id', $activeCartId)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('id')
                    ->all();
            }

            $savedAddresses = SavedAddress::query()
                ->where('user_id', $lockedUser->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $oldCountry = $lockedUser->account_country;
            $isCountryTransition = $oldCountry !== $newCountry;

            if ($isCountryTransition && $defaultAddressId === null) {
                throw ValidationException::withMessages([
                    'default_address_id' => ['The default_address_id field is required when changing account_country.'],
                ]);
            }

            $resultingDefault = null;

            if ($defaultAddressId !== null) {
                $target = null;
                foreach ($savedAddresses as $address) {
                    $rawId = $address->getAttributes()[$address->getKeyName()] ?? $address->getKey();
                    if ((string) $rawId === $defaultAddressId) {
                        $target = $address;
                        break;
                    }
                }

                if ($target === null) {
                    $exception = new ModelNotFoundException;
                    $exception->setModel(SavedAddress::class, [$defaultAddressId]);

                    throw $exception;
                }

                if ($target->country !== $newCountry) {
                    throw new AddressCountryMismatchException(
                        'The selected default saved address country must match the requested account country.',
                    );
                }

                if (! $target->is_default) {
                    // Unset existing default first to satisfy UNIQUE(default_user_id).
                    foreach ($savedAddresses as $address) {
                        if ($address->is_default) {
                            $address->is_default = false;
                            $address->save();
                        }
                    }

                    $target->is_default = true;
                    $target->save();
                }

                $resultingDefault = $target;
            } else {
                // Same-country update with no default_address_id: preserve existing Default
                // while still defending the BR-16 invariant.
                foreach ($savedAddresses as $address) {
                    if ($address->is_default) {
                        if ($address->country !== $newCountry) {
                            throw new AddressCountryMismatchException(
                                'Cannot keep a default saved address belonging to a different country.',
                            );
                        }
                        $resultingDefault = $address;
                        break;
                    }
                }
            }

            $oldCurrency = is_string($oldCountry) ? ($supportedMap[$oldCountry] ?? null) : null;
            $newCurrency = $supportedMap[$newCountry];

            if ($isCountryTransition) {
                $lockedUser->account_country = $newCountry;
                $lockedUser->save();
            }

            $cartCleared = false;
            if ($oldCurrency !== $newCurrency && $activeCartId !== null && $activeCartItemIds !== []) {
                DB::table('cart_items')
                    ->where('cart_id', $activeCartId)
                    ->delete();
                $cartCleared = true;
            }

            if ($afterUpdated !== null) {
                $afterUpdated($lockedUser, $resultingDefault, $cartCleared);
            }

            $lockedUser->load('roles');

            return [
                'user' => $lockedUser,
                'default_address' => $resultingDefault,
                'cart_cleared' => $cartCleared,
            ];
        }, self::TRANSACTION_ATTEMPTS);
    }
}
