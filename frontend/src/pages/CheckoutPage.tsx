import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { useAuth } from '../app/useAuth';
import { addressService } from '../services/api/addressService';
import type { SavedAddress } from '../services/api/addressTypes';
import { ApiError } from '../services/api/apiError';
import { cartService } from '../services/api/cartService';
import type { CartView } from '../services/api/cartTypes';
import { createIdempotencyKey } from '../services/api/idempotency';
import { orderService } from '../services/api/orderService';
import type { ChangedPriceItem } from '../services/api/orderTypes';

function extractChangedItems(error: ApiError): ChangedPriceItem[] {
  const details = error.details?.details;
  if (!details || !Array.isArray(details.changed_items)) {
    return [];
  }

  return details.changed_items.filter(
    (entry): entry is ChangedPriceItem =>
      typeof entry === 'object' &&
      entry !== null &&
      typeof (entry as ChangedPriceItem).product_id === 'string' &&
      typeof (entry as ChangedPriceItem).current_selling_price === 'string',
  );
}

function getCheckoutErrorMessage(error: unknown): string {
  if (error instanceof ApiError) {
    if (error.code === 'INSUFFICIENT_STOCK') {
      return 'One or more items no longer have sufficient stock. Review your cart and adjust quantities.';
    }
    if (error.code === 'DEFAULT_ADDRESS_REQUIRED') {
      return 'You must designate a default saved shipping address matching your account country before checkout.';
    }
    if (error.code === 'ADDRESS_COUNTRY_MISMATCH') {
      return 'Your selected or default shipping address country does not match your account country.';
    }
    if (error.code === 'CART_ITEM_INELIGIBLE') {
      return 'One or more items in your cart are no longer eligible for checkout.';
    }
    if (error.code === 'EMPTY_CART') {
      return 'Your cart is empty.';
    }
    if (error.code === 'IDEMPOTENCY_CONFLICT') {
      return 'Checkout state changed since your previous attempt. Please review and try again.';
    }
    return error.message;
  }

  return 'Checkout could not be completed. Check your connection and try again.';
}

function CheckoutPage() {
  const { user } = useAuth();
  const navigate = useNavigate();

  const [cart, setCart] = useState<CartView | null>(null);
  const [addresses, setAddresses] = useState<SavedAddress[]>([]);
  const [selectedAddressId, setSelectedAddressId] = useState<string>('');
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [checkoutError, setCheckoutError] = useState<string | null>(null);
  const [changedPrices, setChangedPrices] = useState<ChangedPriceItem[]>([]);

  const submitLock = useRef(false);
  const idempotencyKeyRef = useRef<string>(createIdempotencyKey('chk'));

  const loadCheckoutData = useCallback(async (rotateKey: boolean) => {
    setLoading(true);
    setLoadError(null);
    if (rotateKey) {
      idempotencyKeyRef.current = createIdempotencyKey('chk');
    }

    try {
      const [cartResp, addrResp] = await Promise.all([
        cartService.getCart(),
        addressService.listAddresses(),
      ]);
      setCart(cartResp.data);
      setAddresses(addrResp.data);

      const eligibleAddresses = addrResp.data.filter(
        (address) => address.country === user?.account_country,
      );
      const defaultEligible = eligibleAddresses.find((addr) => addr.is_default);
      setSelectedAddressId((prev) =>
        prev && eligibleAddresses.some((addr) => addr.id === prev)
          ? prev
          : defaultEligible?.id ?? '',
      );
    } catch (error) {
      setLoadError(
        error instanceof ApiError
          ? error.message
          : 'Checkout information could not be loaded.',
      );
    } finally {
      setLoading(false);
    }
  }, [user?.account_country]);

  useEffect(() => {
    let active = true;

    Promise.all([cartService.getCart(), addressService.listAddresses()])
      .then(([cartResp, addrResp]) => {
        if (!active) {
          return;
        }
        setCart(cartResp.data);
        setAddresses(addrResp.data);

        const eligible = addrResp.data.filter(
          (address) => address.country === user?.account_country,
        );
        const defaultEligible = eligible.find((addr) => addr.is_default);
        setSelectedAddressId((prev) =>
          prev && eligible.some((addr) => addr.id === prev)
            ? prev
            : defaultEligible?.id ?? '',
        );
        setLoadError(null);
      })
      .catch((error) => {
        if (!active) {
          return;
        }
        setLoadError(
          error instanceof ApiError
            ? error.message
            : 'Checkout information could not be loaded.',
        );
      })
      .finally(() => {
        if (active) {
          setLoading(false);
        }
      });

    return () => {
      active = false;
    };
  }, [user?.account_country]);

  const eligibleAddresses = addresses.filter(
    (address) => address.country === user?.account_country,
  );
  const hasOtherCountryAddresses = addresses.some(
    (address) => address.country !== user?.account_country,
  );
  const defaultEligibleAddress =
    eligibleAddresses.find((address) => address.is_default) ?? null;
  const selectedEligibleAddress =
    eligibleAddresses.find((address) => address.id === selectedAddressId) ?? null;
  const resolvedAddress = selectedEligibleAddress ?? defaultEligibleAddress;
  const hasIneligibleItems =
    cart?.items.some((item) => !item.is_checkout_eligible) ?? false;

  const canSubmit =
    !loading &&
    cart !== null &&
    cart.items.length > 0 &&
    !hasIneligibleItems &&
    resolvedAddress !== null &&
    changedPrices.length === 0;

  const handlePlaceOrder = async () => {
    if (!cart || !canSubmit || !resolvedAddress || submitLock.current) {
      return;
    }

    const priceVersions: Record<string, number> = {};
    for (const item of cart.items) {
      if (item.price_version === null) {
        setCheckoutError('One or more items are missing price version information.');
        return;
      }
      priceVersions[item.product_id] = item.price_version;
    }

    submitLock.current = true;
    setIsSubmitting(true);
    setCheckoutError(null);

    try {
      const response = await orderService.checkout({
        idempotency_key: idempotencyKeyRef.current,
        shipping_address_id: resolvedAddress.id,
        price_versions: priceVersions,
      });

      navigate(`/orders/${encodeURIComponent(response.data.id)}`, {
        replace: true,
      });
    } catch (error) {
      if (error instanceof ApiError && error.status === 409 && error.code === 'PRICE_CHANGED') {
        const items = extractChangedItems(error);
        setChangedPrices(items);
        setCheckoutError(
          'Product prices changed while you were reviewing your cart. Refresh to confirm the updated prices before placing your order.',
        );
      } else {
        if (error instanceof ApiError && error.code === 'IDEMPOTENCY_CONFLICT') {
          idempotencyKeyRef.current = createIdempotencyKey('chk');
        }
        setCheckoutError(getCheckoutErrorMessage(error));
      }
    } finally {
      submitLock.current = false;
      setIsSubmitting(false);
    }
  };

  const handleConfirmUpdatedPrices = async () => {
    setChangedPrices([]);
    setCheckoutError(null);
    await loadCheckoutData(true);
  };

  return (
    <section className="page" aria-labelledby="checkout-heading">
      <div className="category-page__title">
        <div className="page-heading">
          <p className="eyebrow">Checkout</p>
          <h2 id="checkout-heading">Review &amp; Place Order</h2>
          <p className="page-description">
            Confirm your shipping address and current item prices. Stock is
            deducted immediately upon order creation.
          </p>
        </div>
        <Link className="button button--secondary" to="/cart">
          Back to Cart
        </Link>
      </div>

      {loading && (
        <p className="category-state" role="status">
          Loading checkout details...
        </p>
      )}

      {loadError && (
        <div className="category-state category-state--error" role="alert">
          <p>{loadError}</p>
          <button
            className="button button--secondary"
            type="button"
            onClick={() => void loadCheckoutData(false)}
          >
            Retry
          </button>
        </div>
      )}

      {!loading && !loadError && cart && cart.items.length === 0 && (
        <div className="panel-card">
          <p className="page-description">Your cart is empty.</p>
          <Link className="button button--primary" to="/products">
            Browse Products
          </Link>
        </div>
      )}

      {!loading && !loadError && cart && cart.items.length > 0 && (
        <>
          {checkoutError && (
            <p className="form-message form-message--error" role="alert">
              {checkoutError}
            </p>
          )}

          {changedPrices.length > 0 && (
            <section className="panel-card" aria-labelledby="price-changed-heading">
              <h3 id="price-changed-heading">Updated Prices Require Confirmation</h3>
              <div className="category-table-wrap">
                <table className="category-table">
                  <thead>
                    <tr>
                      <th scope="col">Product ID</th>
                      <th scope="col">Previous Version</th>
                      <th scope="col">Current Version</th>
                      <th scope="col">Updated Price</th>
                    </tr>
                  </thead>
                  <tbody>
                    {changedPrices.map((changed) => (
                      <tr key={changed.product_id}>
                        <th scope="row">#{changed.product_id}</th>
                        <td>v{changed.expected_price_version}</td>
                        <td>v{changed.current_price_version}</td>
                        <td>
                          <strong>
                            {changed.currency_code} {changed.current_selling_price}
                          </strong>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <div className="category-form__actions">
                <button
                  className="button button--primary"
                  type="button"
                  onClick={() => void handleConfirmUpdatedPrices()}
                >
                  Refresh &amp; Accept Updated Prices
                </button>
                <Link className="button button--secondary" to="/cart">
                  Return to Cart
                </Link>
              </div>
            </section>
          )}

          <section className="panel-card" aria-labelledby="checkout-address-heading">
            <h3 id="checkout-address-heading">
              Shipping Address ({user?.account_country ?? '—'})
            </h3>
            {eligibleAddresses.length === 0 ? (
              <div className="category-confirmation">
                <p>
                  No saved shipping address matches your account country (
                  {user?.account_country ?? '—'}).
                  {hasOtherCountryAddresses
                    ? ' Saved addresses in other countries cannot be used for checkout.'
                    : ''}{' '}
                  Add a shipping address for {user?.account_country ?? '—'} before
                  placing an order.
                </p>
                <Link className="button button--primary" to="/account">
                  Manage Saved Addresses
                </Link>
              </div>
            ) : (
              <>
                {resolvedAddress === null && (
                  <p className="field-message" role="status">
                    Select a saved shipping address for{' '}
                    {user?.account_country ?? '—'} to continue with checkout.
                  </p>
                )}
                <div className="address-radio-list">
                  {eligibleAddresses.map((address) => (
                    <label className="address-radio-card" key={address.id}>
                      <input
                        type="radio"
                        name="shipping_address_id"
                        value={address.id}
                        checked={resolvedAddress?.id === address.id}
                        onChange={() => {
                          setSelectedAddressId(address.id);
                          idempotencyKeyRef.current = createIdempotencyKey('chk');
                          setCheckoutError(null);
                        }}
                      />
                      <span className="address-block">
                        <strong>
                          {address.recipient_full_name}{' '}
                          {address.is_default ? '(Default)' : ''}
                        </strong>
                        <span>{address.contact_phone_number}</span>
                        <span>
                          {address.address_line_1}
                          {address.address_line_2 ? `, ${address.address_line_2}` : ''}
                        </span>
                        <span>
                          {address.city_or_town}, {address.state_or_province}{' '}
                          {address.postal_code}, {address.country}
                        </span>
                      </span>
                    </label>
                  ))}
                </div>
              </>
            )}
          </section>

          <section className="page" aria-labelledby="checkout-items-heading">
            <h3 id="checkout-items-heading">Order Items</h3>
            <div className="category-table-wrap">
              <table className="category-table">
                <thead>
                  <tr>
                    <th scope="col">Product</th>
                    <th scope="col">Quantity</th>
                    <th scope="col">Unit Price</th>
                    <th scope="col">Price Version</th>
                  </tr>
                </thead>
                <tbody>
                  {cart.items.map((item) => (
                    <tr key={item.id}>
                      <th scope="row">{item.product.name}</th>
                      <td>{item.quantity}</td>
                      <td>
                        {item.current_unit_price !== null && item.currency_code
                          ? `${item.currency_code} ${item.current_unit_price}`
                          : 'Unavailable'}
                      </td>
                      <td>
                        {item.price_version !== null
                          ? `v${item.price_version}`
                          : '—'}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </section>

          <div className="status-card">
            <div>
              <p className="status-label">Confirm Order</p>
              <p className="page-description">
                Final shipping fee and total are computed authoritatively by the
                backend upon submission.
              </p>
            </div>
            <button
              className="button button--primary"
              type="button"
              disabled={!canSubmit || isSubmitting}
              onClick={() => void handlePlaceOrder()}
            >
              {isSubmitting ? 'Placing Order...' : 'Place Order'}
            </button>
          </div>
        </>
      )}
    </section>
  );
}

export default CheckoutPage;
