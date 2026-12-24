import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import { useAuth } from '../app/useAuth';
import { addressService } from '../services/api/addressService';
import type {
  SavedAddress,
  SavedAddressPayload,
} from '../services/api/addressTypes';
import { ApiError } from '../services/api/apiError';
import { authService } from '../services/api/authService';
import {
  SUPPORTED_COUNTRIES,
  type SupportedCountry,
} from '../services/api/authTypes';

const COUNTRY_LABELS: Record<SupportedCountry, string> = {
  MY: 'Malaysia (MY — MYR)',
  SG: 'Singapore (SG — SGD)',
  US: 'United States (US — USD)',
};

const EMPTY_FORM: SavedAddressPayload = {
  recipient_full_name: '',
  contact_phone_number: '',
  address_line_1: '',
  address_line_2: null,
  city_or_town: '',
  state_or_province: '',
  postal_code: '',
  country: 'MY',
};

function firstFieldErrors(error: unknown): Record<string, string> {
  if (!(error instanceof ApiError) || !error.details?.errors) {
    return {};
  }

  const out: Record<string, string> = {};
  for (const [field, messages] of Object.entries(error.details.errors)) {
    if (messages[0]) {
      out[field] = messages[0];
    }
  }
  return out;
}

function CustomerAccountPage() {
  const { user, refreshUser } = useAuth();
  const currentCountry = (
    user?.account_country &&
    SUPPORTED_COUNTRIES.includes(user.account_country as SupportedCountry)
      ? user.account_country
      : 'MY'
  ) as SupportedCountry;

  const [addresses, setAddresses] = useState<SavedAddress[]>([]);
  const [loadingAddresses, setLoadingAddresses] = useState(true);
  const [addressError, setAddressError] = useState<string | null>(null);
  const [addressFeedback, setAddressFeedback] = useState<string | null>(null);

  // Account Country state
  const [selectedTargetCountry, setSelectedTargetCountry] =
    useState<SupportedCountry | null>(null);
  const [selectedCountryAddressId, setSelectedCountryAddressId] = useState('');
  const [isUpdatingCountry, setIsUpdatingCountry] = useState(false);
  const [countryFeedback, setCountryFeedback] = useState<{
    type: 'success' | 'error';
    message: string;
  } | null>(null);

  const targetCountry = selectedTargetCountry ?? currentCountry;

  // Create / Edit Saved Address form state
  const [editingAddressId, setEditingAddressId] = useState<string | null>(null);
  const [showForm, setShowForm] = useState(false);
  const [formValues, setFormValues] = useState<SavedAddressPayload>({
    ...EMPTY_FORM,
    country: currentCountry,
  });
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [isSavingAddress, setIsSavingAddress] = useState(false);

  // Action states
  const [confirmDeleteId, setConfirmDeleteId] = useState<string | null>(null);
  const [busyAddressId, setBusyAddressId] = useState<string | null>(null);
  const actionLock = useRef(false);

  const loadAddresses = useCallback(async () => {
    setLoadingAddresses(true);
    setAddressError(null);
    try {
      const response = await addressService.listAddresses();
      setAddresses(response.data);
    } catch (error) {
      setAddressError(
        error instanceof ApiError
          ? error.message
          : 'Saved addresses could not be loaded.',
      );
    } finally {
      setLoadingAddresses(false);
    }
  }, []);

  useEffect(() => {
    let active = true;

    addressService
      .listAddresses()
      .then((response) => {
        if (active) {
          setAddresses(response.data);
          setAddressError(null);
        }
      })
      .catch((error) => {
        if (active) {
          setAddressError(
            error instanceof ApiError
              ? error.message
              : 'Saved addresses could not be loaded.',
          );
        }
      })
      .finally(() => {
        if (active) {
          setLoadingAddresses(false);
        }
      });

    return () => {
      active = false;
    };
  }, []);

  const matchingTargetAddresses = addresses.filter(
    (address) => address.country === targetCountry,
  );
  const effectiveCountryAddressId = matchingTargetAddresses.some(
    (address) => address.id === selectedCountryAddressId,
  )
    ? selectedCountryAddressId
    : matchingTargetAddresses[0]?.id ?? '';

  const handleCountrySubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (actionLock.current) {
      return;
    }

    if (targetCountry === currentCountry) {
      setCountryFeedback({
        type: 'error',
        message: 'Account country is already set to this country.',
      });
      return;
    }

    if (!effectiveCountryAddressId) {
      setCountryFeedback({
        type: 'error',
        message: `Add a saved shipping address for ${targetCountry} before switching your account country.`,
      });
      return;
    }

    actionLock.current = true;
    setIsUpdatingCountry(true);
    setCountryFeedback(null);

    try {
      const response = await authService.updateAccountCountry({
        account_country: targetCountry,
        default_address_id: effectiveCountryAddressId,
      });

      setSelectedTargetCountry(null);
      await refreshUser();
      await loadAddresses();

      const clearedNote = response.data.cart_cleared
        ? ' Your active cart items were cleared because your account currency changed.'
        : '';
      setCountryFeedback({
        type: 'success',
        message: `Account country updated to ${response.data.account_country} (${response.data.default_currency}).${clearedNote}`,
      });
    } catch (error) {
      const message =
        error instanceof ApiError
          ? Object.values(error.details?.errors ?? {}).flat()[0] ?? error.message
          : 'Account country could not be updated.';
      setCountryFeedback({ type: 'error', message });
    } finally {
      actionLock.current = false;
      setIsUpdatingCountry(false);
    }
  };

  const openCreateForm = () => {
    setEditingAddressId(null);
    setFormValues({ ...EMPTY_FORM, country: currentCountry });
    setFieldErrors({});
    setFormError(null);
    setShowForm(true);
  };

  const openEditForm = (address: SavedAddress) => {
    setEditingAddressId(address.id);
    setFormValues({
      recipient_full_name: address.recipient_full_name,
      contact_phone_number: address.contact_phone_number,
      address_line_1: address.address_line_1,
      address_line_2: address.address_line_2,
      city_or_town: address.city_or_town,
      state_or_province: address.state_or_province,
      postal_code: address.postal_code,
      country: address.country,
    });
    setFieldErrors({});
    setFormError(null);
    setShowForm(true);
  };

  const handleSaveAddress = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (actionLock.current) {
      return;
    }

    actionLock.current = true;
    setIsSavingAddress(true);
    setFieldErrors({});
    setFormError(null);
    setAddressFeedback(null);

    const payload: SavedAddressPayload = {
      ...formValues,
      recipient_full_name: formValues.recipient_full_name.trim(),
      contact_phone_number: formValues.contact_phone_number.trim(),
      address_line_1: formValues.address_line_1.trim(),
      address_line_2: formValues.address_line_2?.trim() || null,
      city_or_town: formValues.city_or_town.trim(),
      state_or_province: formValues.state_or_province.trim(),
      postal_code: formValues.postal_code.trim(),
    };

    try {
      if (editingAddressId) {
        await addressService.updateAddress(editingAddressId, payload);
        setAddressFeedback('Saved shipping address updated.');
      } else {
        await addressService.createAddress(payload);
        setAddressFeedback('Saved shipping address added.');
      }

      setShowForm(false);
      setEditingAddressId(null);
      await loadAddresses();
    } catch (error) {
      setFieldErrors(firstFieldErrors(error));
      setFormError(
        error instanceof ApiError
          ? error.message
          : 'Could not save the shipping address.',
      );
    } finally {
      actionLock.current = false;
      setIsSavingAddress(false);
    }
  };

  const handleSetDefault = async (addressId: string) => {
    if (actionLock.current) {
      return;
    }

    actionLock.current = true;
    setBusyAddressId(addressId);
    setAddressError(null);
    setAddressFeedback(null);

    try {
      await addressService.setDefaultAddress(addressId);
      setAddressFeedback('Default shipping address updated.');
      await loadAddresses();
    } catch (error) {
      setAddressError(
        error instanceof ApiError
          ? error.message
          : 'Could not set default shipping address.',
      );
    } finally {
      actionLock.current = false;
      setBusyAddressId(null);
    }
  };

  const handleDeleteAddress = async (addressId: string) => {
    if (actionLock.current) {
      return;
    }

    actionLock.current = true;
    setBusyAddressId(addressId);
    setAddressError(null);
    setAddressFeedback(null);

    try {
      await addressService.deleteAddress(addressId);
      setConfirmDeleteId(null);
      setAddressFeedback('Saved shipping address deleted.');
      await loadAddresses();
    } catch (error) {
      setAddressError(
        error instanceof ApiError
          ? error.message
          : 'Could not delete the saved shipping address.',
      );
    } finally {
      actionLock.current = false;
      setBusyAddressId(null);
    }
  };

  return (
    <section className="page" aria-labelledby="account-heading">
      <div className="page-heading">
        <p className="eyebrow">Customer Account</p>
        <h2 id="account-heading">Account Country &amp; Saved Addresses</h2>
        <p className="page-description">
          Manage your active account country ({user?.account_country ?? '—'} /{' '}
          {user?.default_currency ?? '—'}) and shipping addresses.
        </p>
      </div>

      <section className="panel-card" aria-labelledby="account-country-heading">
        <h3 id="account-country-heading">Account Country</h3>
        <p className="page-description">
          Changing your account country updates your currency, switches your
          designated default shipping address to an address in the target
          country, and clears active cart items if the currency changes.
        </p>

        {countryFeedback && (
          <p
            className={
              countryFeedback.type === 'error'
                ? 'form-message form-message--error'
                : 'category-feedback'
            }
            role={countryFeedback.type === 'error' ? 'alert' : 'status'}
          >
            {countryFeedback.message}
          </p>
        )}

        <form className="auth-form" onSubmit={handleCountrySubmit} noValidate>
          <div className="filter-grid">
            <div className="form-field">
              <label htmlFor="account-country-select">Target Account Country</label>
              <select
                id="account-country-select"
                value={targetCountry}
                onChange={(event) => {
                  setSelectedTargetCountry(event.target.value as SupportedCountry);
                  setCountryFeedback(null);
                }}
              >
                {SUPPORTED_COUNTRIES.map((code) => (
                  <option key={code} value={code}>
                    {COUNTRY_LABELS[code]}
                  </option>
                ))}
              </select>
            </div>

            {targetCountry !== currentCountry && (
              <div className="form-field">
                <label htmlFor="country-default-address-select">
                  New Default Address ({targetCountry})
                </label>
                {matchingTargetAddresses.length > 0 ? (
                  <select
                    id="country-default-address-select"
                    value={effectiveCountryAddressId}
                    onChange={(event) =>
                      setSelectedCountryAddressId(event.target.value)
                    }
                  >
                    {matchingTargetAddresses.map((address) => (
                      <option key={address.id} value={address.id}>
                        {address.recipient_full_name} — {address.address_line_1},{' '}
                        {address.city_or_town}
                      </option>
                    ))}
                  </select>
                ) : (
                  <p className="field-message">
                    No saved address exists for {targetCountry}. Create one below first.
                  </p>
                )}
              </div>
            )}
          </div>

          <div className="category-form__actions">
            <button
              className="button button--primary"
              type="submit"
              disabled={
                isUpdatingCountry ||
                targetCountry === currentCountry ||
                !effectiveCountryAddressId
              }
            >
              {isUpdatingCountry ? 'Updating...' : 'Update Account Country'}
            </button>
          </div>
        </form>
      </section>

      <section className="page" aria-labelledby="saved-addresses-heading">
        <div className="category-page__title">
          <h3 id="saved-addresses-heading">Saved Shipping Addresses</h3>
          <button
            className="button button--primary"
            type="button"
            onClick={openCreateForm}
          >
            Add Address
          </button>
        </div>

        {addressFeedback && (
          <p className="category-feedback" role="status">
            {addressFeedback}
          </p>
        )}

        {addressError && (
          <div className="category-state category-state--error" role="alert">
            <p>{addressError}</p>
          </div>
        )}

        {showForm && (
          <form
            className="category-form"
            onSubmit={handleSaveAddress}
            noValidate
          >
            <h3>
              {editingAddressId
                ? 'Edit Saved Address'
                : 'Add Saved Shipping Address'}
            </h3>
            {formError && (
              <p className="form-message form-message--error" role="alert">
                {formError}
              </p>
            )}
            <div className="filter-grid">
              <div className="form-field">
                <label htmlFor="addr-recipient">Recipient Full Name</label>
                <input
                  id="addr-recipient"
                  name="recipient_full_name"
                  required
                  value={formValues.recipient_full_name}
                  onChange={(event) =>
                    setFormValues((v) => ({
                      ...v,
                      recipient_full_name: event.target.value,
                    }))
                  }
                />
                {fieldErrors.recipient_full_name && (
                  <p className="field-message">{fieldErrors.recipient_full_name}</p>
                )}
              </div>

              <div className="form-field">
                <label htmlFor="addr-phone">Contact Phone Number</label>
                <input
                  id="addr-phone"
                  name="contact_phone_number"
                  required
                  value={formValues.contact_phone_number}
                  onChange={(event) =>
                    setFormValues((v) => ({
                      ...v,
                      contact_phone_number: event.target.value,
                    }))
                  }
                />
                {fieldErrors.contact_phone_number && (
                  <p className="field-message">
                    {fieldErrors.contact_phone_number}
                  </p>
                )}
              </div>

              <div className="form-field">
                <label htmlFor="addr-line1">Address Line 1</label>
                <input
                  id="addr-line1"
                  name="address_line_1"
                  required
                  value={formValues.address_line_1}
                  onChange={(event) =>
                    setFormValues((v) => ({
                      ...v,
                      address_line_1: event.target.value,
                    }))
                  }
                />
                {fieldErrors.address_line_1 && (
                  <p className="field-message">{fieldErrors.address_line_1}</p>
                )}
              </div>

              <div className="form-field">
                <label htmlFor="addr-line2">Address Line 2 (Optional)</label>
                <input
                  id="addr-line2"
                  name="address_line_2"
                  value={formValues.address_line_2 ?? ''}
                  onChange={(event) =>
                    setFormValues((v) => ({
                      ...v,
                      address_line_2: event.target.value || null,
                    }))
                  }
                />
              </div>

              <div className="form-field">
                <label htmlFor="addr-city">City or Town</label>
                <input
                  id="addr-city"
                  name="city_or_town"
                  required
                  value={formValues.city_or_town}
                  onChange={(event) =>
                    setFormValues((v) => ({
                      ...v,
                      city_or_town: event.target.value,
                    }))
                  }
                />
                {fieldErrors.city_or_town && (
                  <p className="field-message">{fieldErrors.city_or_town}</p>
                )}
              </div>

              <div className="form-field">
                <label htmlFor="addr-state">State or Province</label>
                <input
                  id="addr-state"
                  name="state_or_province"
                  required
                  value={formValues.state_or_province}
                  onChange={(event) =>
                    setFormValues((v) => ({
                      ...v,
                      state_or_province: event.target.value,
                    }))
                  }
                />
                {fieldErrors.state_or_province && (
                  <p className="field-message">{fieldErrors.state_or_province}</p>
                )}
              </div>

              <div className="form-field">
                <label htmlFor="addr-postal">Postal Code</label>
                <input
                  id="addr-postal"
                  name="postal_code"
                  required
                  value={formValues.postal_code}
                  onChange={(event) =>
                    setFormValues((v) => ({
                      ...v,
                      postal_code: event.target.value,
                    }))
                  }
                />
                {fieldErrors.postal_code && (
                  <p className="field-message">{fieldErrors.postal_code}</p>
                )}
              </div>

              <div className="form-field">
                <label htmlFor="addr-country">Country</label>
                <select
                  id="addr-country"
                  name="country"
                  value={formValues.country}
                  onChange={(event) =>
                    setFormValues((v) => ({
                      ...v,
                      country: event.target.value as SupportedCountry,
                    }))
                  }
                >
                  {SUPPORTED_COUNTRIES.map((code) => (
                    <option key={code} value={code}>
                      {COUNTRY_LABELS[code]}
                    </option>
                  ))}
                </select>
                {fieldErrors.country && (
                  <p className="field-message">{fieldErrors.country}</p>
                )}
              </div>
            </div>

            <div className="category-form__actions">
              <button
                className="button button--primary"
                type="submit"
                disabled={isSavingAddress}
              >
                {isSavingAddress
                  ? 'Saving...'
                  : editingAddressId
                    ? 'Save Changes'
                    : 'Create Address'}
              </button>
              <button
                className="button button--secondary"
                type="button"
                disabled={isSavingAddress}
                onClick={() => {
                  setShowForm(false);
                  setEditingAddressId(null);
                }}
              >
                Cancel
              </button>
            </div>
          </form>
        )}

        {loadingAddresses && (
          <p className="category-state" role="status">
            Loading saved addresses...
          </p>
        )}

        {!loadingAddresses && addresses.length === 0 && (
          <p className="category-state">
            No saved shipping addresses yet. Add one to enable checkout.
          </p>
        )}

        {!loadingAddresses && addresses.length > 0 && (
          <div className="address-grid">
            {addresses.map((address) => (
              <article className="panel-card" key={address.id}>
                <div className="category-page__title">
                  <strong>{address.recipient_full_name}</strong>
                  {address.is_default && (
                    <span className="status-badge status-badge--success">
                      Default
                    </span>
                  )}
                </div>
                <address className="address-block">
                  <span>{address.contact_phone_number}</span>
                  <span>{address.address_line_1}</span>
                  {address.address_line_2 && <span>{address.address_line_2}</span>}
                  <span>
                    {address.city_or_town}, {address.state_or_province}{' '}
                    {address.postal_code}
                  </span>
                  <span>{address.country}</span>
                </address>
                <div className="category-row-actions">
                  <button
                    className="button button--secondary"
                    type="button"
                    disabled={busyAddressId === address.id}
                    onClick={() => openEditForm(address)}
                  >
                    Edit
                  </button>
                  {!address.is_default && (
                    <button
                      className="button button--secondary"
                      type="button"
                      disabled={busyAddressId === address.id}
                      onClick={() => void handleSetDefault(address.id)}
                    >
                      Set Default
                    </button>
                  )}
                  <button
                    className="button button--secondary"
                    type="button"
                    disabled={busyAddressId === address.id}
                    onClick={() => setConfirmDeleteId(address.id)}
                  >
                    Delete
                  </button>
                </div>

                {confirmDeleteId === address.id && (
                  <div className="category-confirmation">
                    <p>Delete this saved address?</p>
                    <div className="category-row-actions">
                      <button
                        className="button button--primary"
                        type="button"
                        disabled={busyAddressId === address.id}
                        onClick={() => void handleDeleteAddress(address.id)}
                      >
                        Confirm Delete
                      </button>
                      <button
                        className="button button--secondary"
                        type="button"
                        onClick={() => setConfirmDeleteId(null)}
                      >
                        Cancel
                      </button>
                    </div>
                  </div>
                )}
              </article>
            ))}
          </div>
        )}
      </section>
    </section>
  );
}

export default CustomerAccountPage;
