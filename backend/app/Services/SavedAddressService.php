<?php

namespace App\Services;

use App\Exceptions\AddressCountryMismatchException;
use App\Exceptions\DefaultAddressRequiredException;
use App\Http\Requests\StockAdjustmentRequest;
use App\Models\SavedAddress;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class SavedAddressService
{
    private const TRANSACTION_ATTEMPTS = 3;

    /**
     * @return Collection<int, SavedAddress>
     */
    public function listForCustomer(User $customer): Collection
    {
        $customerId = $this->requirePersistedUserId($customer);

        return SavedAddress::query()
            ->where('user_id', $customerId)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array{
     *     recipient_full_name: string,
     *     contact_phone_number: string,
     *     address_line_1: string,
     *     address_line_2: ?string,
     *     city_or_town: string,
     *     state_or_province: string,
     *     postal_code: string,
     *     country: string
     * }  $payload
     */
    public function create(User $customer, array $payload): SavedAddress
    {
        $customerId = $this->requirePersistedUserId($customer);

        $address = new SavedAddress;
        $address->user_id = $customerId;
        $address->recipient_full_name = $payload['recipient_full_name'];
        $address->contact_phone_number = $payload['contact_phone_number'];
        $address->address_line_1 = $payload['address_line_1'];
        $address->address_line_2 = $payload['address_line_2'];
        $address->city_or_town = $payload['city_or_town'];
        $address->state_or_province = $payload['state_or_province'];
        $address->postal_code = $payload['postal_code'];
        $address->country = $payload['country'];
        $address->is_default = false;
        $address->save();

        return $address;
    }

    /**
     * Update an owned Saved Address while preserving BR-16 (a Default address cannot be
     * changed to a country that does not match the customer's account_country).
     *
     * Lock ordering: `users [X]` -> `saved_addresses (ASC) [X]`.
     *
     * @param  array{
     *     recipient_full_name: string,
     *     contact_phone_number: string,
     *     address_line_1: string,
     *     address_line_2: ?string,
     *     city_or_town: string,
     *     state_or_province: string,
     *     postal_code: string,
     *     country: string
     * }  $payload
     */
    public function update(User $customer, string $addressId, array $payload): SavedAddress
    {
        $customerId = $this->requirePersistedUserId($customer);
        $this->assertValidAddressId($addressId);

        return DB::transaction(function () use ($customerId, $addressId, $payload): SavedAddress {
            [$lockedUser, $addresses] = $this->lockUserAndAddresses($customerId);
            $target = $this->findOwnedAddressOrFail($addresses, $addressId);

            if ($target->is_default && $payload['country'] !== $lockedUser->account_country) {
                throw new AddressCountryMismatchException(
                    'The default saved address country must match your account country.',
                );
            }

            $target->recipient_full_name = $payload['recipient_full_name'];
            $target->contact_phone_number = $payload['contact_phone_number'];
            $target->address_line_1 = $payload['address_line_1'];
            $target->address_line_2 = $payload['address_line_2'];
            $target->city_or_town = $payload['city_or_town'];
            $target->state_or_province = $payload['state_or_province'];
            $target->postal_code = $payload['postal_code'];
            $target->country = $payload['country'];
            $target->save();

            return $target;
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Designate an owned Saved Address as the Customer's sole Default address.
     *
     * Lock ordering: `users [X]` -> `saved_addresses (ASC) [X]`.
     * Enforces BR-16 country match (`409 ADDRESS_COUNTRY_MISMATCH`).
     */
    public function setDefault(User $customer, string $addressId): SavedAddress
    {
        $customerId = $this->requirePersistedUserId($customer);
        $this->assertValidAddressId($addressId);

        return DB::transaction(function () use ($customerId, $addressId): SavedAddress {
            [$lockedUser, $addresses] = $this->lockUserAndAddresses($customerId);
            $target = $this->findOwnedAddressOrFail($addresses, $addressId);

            if ($target->country !== $lockedUser->account_country) {
                throw new AddressCountryMismatchException(
                    'The default saved address country must match your account country.',
                );
            }

            if ($target->is_default) {
                return $target;
            }

            // Unset existing default first to satisfy UNIQUE(default_user_id).
            foreach ($addresses as $address) {
                if ($address->is_default) {
                    $address->is_default = false;
                    $address->save();
                }
            }

            $target->is_default = true;
            $target->save();

            return $target;
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Delete an owned non-Default Saved Address.
     *
     * Lock ordering: `users [X]` -> `saved_addresses (ASC) [X]`.
     * Rejects deleting the current Default address (`409 DEFAULT_ADDRESS_REQUIRED`).
     */
    public function delete(User $customer, string $addressId): void
    {
        $customerId = $this->requirePersistedUserId($customer);
        $this->assertValidAddressId($addressId);

        DB::transaction(function () use ($customerId, $addressId): void {
            [, $addresses] = $this->lockUserAndAddresses($customerId);
            $target = $this->findOwnedAddressOrFail($addresses, $addressId);

            if ($target->is_default) {
                throw new DefaultAddressRequiredException(
                    'Cannot delete the default saved address. Designate another default address first.',
                );
            }

            $target->delete();
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * @return array{0: User, 1: Collection<int, SavedAddress>}
     */
    private function lockUserAndAddresses(int|string $customerId): array
    {
        /** @var User $lockedUser */
        $lockedUser = User::query()
            ->whereKey($customerId)
            ->lockForUpdate()
            ->firstOrFail();

        $addresses = SavedAddress::query()
            ->where('user_id', $lockedUser->getKey())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        return [$lockedUser, $addresses];
    }

    /**
     * @param  Collection<int, SavedAddress>  $addresses
     */
    private function findOwnedAddressOrFail(Collection $addresses, string $addressId): SavedAddress
    {
        foreach ($addresses as $address) {
            $rawId = $address->getAttributes()[$address->getKeyName()] ?? $address->getKey();
            if ((string) $rawId === $addressId) {
                return $address;
            }
        }

        $exception = new ModelNotFoundException;
        $exception->setModel(SavedAddress::class, [$addressId]);

        throw $exception;
    }

    private function requirePersistedUserId(User $customer): int|string
    {
        $id = $customer->getAttributes()[$customer->getKeyName()] ?? $customer->getKey();
        if ($id === null || $id === '') {
            throw new InvalidArgumentException('Customer must be a persisted user.');
        }

        return $id;
    }

    private function assertValidAddressId(string $addressId): void
    {
        if (! StockAdjustmentRequest::isValidProductId($addressId)) {
            throw new InvalidArgumentException('The addressId must be a valid positive unsigned BIGINT identifier.');
        }
    }
}
