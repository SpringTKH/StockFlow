import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Link, useParams } from 'react-router-dom';
import { hasAnyEffectiveRole, PRODUCT_ROUTE_ROLES } from '../app/authorization';
import { useAuth } from '../app/useAuth';
import { ApiError } from '../services/api/apiError';
import {
  getProduct,
  getProductPrices,
  updateProductPrice,
} from '../services/api/productService';
import type {
  Product,
  ProductPrice,
  ProductPriceCurrency,
  ProductPriceUpdatePayload,
  ProductResponse,
} from '../services/api/productTypes';

const supportedCurrencies: readonly ProductPriceCurrency[] = [
  'MYR',
  'SGD',
  'USD',
];

type PriceField = keyof ProductPriceUpdatePayload;

type PriceFieldErrors = Partial<Record<PriceField, string>>;

type PriceFormValues = ProductPriceUpdatePayload;

type PriceMutationStates = Partial<
  Record<ProductPriceCurrency, PriceMutationState>
>;

type PriceMutationState = {
  pending: boolean;
  message?: string;
  messageType?: 'error' | 'success';
  fieldErrors?: PriceFieldErrors;
  conflict?: boolean;
  refreshPending?: boolean;
  refreshError?: string;
};

type LoadState<T> =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'success'; data: T };

type KeyedLoadState<T> = {
  key: string;
  state: LoadState<T>;
} | null;

type ProductRequest = {
  key: string;
  promise: Promise<ProductResponse>;
};

type PriceRequest = {
  key: string;
  promise: ReturnType<typeof getProductPrices>;
};

function getProductErrorMessage(error: unknown): string {
  if (error instanceof ApiError) {
    if (error.status === 401) {
      return 'Your session may have expired. Please sign in again.';
    }
    if (error.status === 403) {
      return 'You do not have permission to view this Product.';
    }
    if (error.status === 404) {
      return 'Product not found.';
    }
  }

  return 'Product details could not be loaded. Check your connection and try again.';
}

function getPricesErrorMessage(error: unknown): string {
  if (error instanceof ApiError) {
    if (error.status === 401) {
      return 'Your session may have expired. Please sign in again.';
    }
    if (error.status === 403) {
      return 'You do not have permission to view Product Prices.';
    }
    if (error.status === 404) {
      return 'Product Prices could not be found.';
    }
  }

  return 'Product Prices could not be loaded. Check your connection and try again.';
}

function validatePriceValues(values: PriceFormValues): PriceFieldErrors {
  const errors: PriceFieldErrors = {};
  const fields: PriceField[] = ['selling_price', 'cost_price'];

  for (const field of fields) {
    const value = values[field];
    if (!value) {
      errors[field] = 'This field is required.';
      continue;
    }

    if (!/^[0-9]+(?:\.[0-9]{1,2})?$/.test(value)) {
      errors[field] = 'Enter a non-negative decimal with at most two decimal places.';
      continue;
    }

    const whole = value.split('.')[0];
    const significantWhole = whole.replace(/^0+/, '') || '0';
    if (significantWhole.length > 10) {
      errors[field] = 'The value must not exceed 9999999999.99.';
    }
  }

  return errors;
}

function priceFormValues(
  price: ProductPrice | undefined,
  draft: PriceFormValues | undefined,
): PriceFormValues {
  return draft ?? {
    selling_price: price?.selling_price ?? '',
    cost_price: price?.cost_price ?? '',
  };
}

function getPriceMutationError(error: unknown): {
  message: string;
  fieldErrors: PriceFieldErrors;
  conflict: boolean;
} {
  if (!(error instanceof ApiError)) {
    return {
      message: 'The Price could not be saved. Check your connection and try again.',
      fieldErrors: {},
      conflict: false,
    };
  }

  if (error.status === 401) {
    return {
      message: 'Your session may have expired. Please sign in again.',
      fieldErrors: {},
      conflict: false,
    };
  }
  if (error.status === 403) {
    return {
      message: 'You do not have permission to manage Product Prices.',
      fieldErrors: {},
      conflict: false,
    };
  }
  if (error.status === 404) {
    return {
      message: 'The Product or Price is no longer available. Refresh the page and try again.',
      fieldErrors: {},
      conflict: false,
    };
  }
  if (error.status === 409) {
    return {
      message: 'This Price may have been changed or created by another request. Refresh Price data before continuing. Your entered values have been kept.',
      fieldErrors: {},
      conflict: true,
    };
  }
  if (error.status === 422) {
    const errors = error.details?.errors ?? {};
    const fieldErrors: PriceFieldErrors = {};
    for (const field of ['selling_price', 'cost_price'] as const) {
      const message = errors[field]?.[0];
      if (message) {
        fieldErrors[field] = message;
      }
    }

    return {
      message: Object.keys(fieldErrors).length > 0
        ? ''
        : 'Please review the Selling Price and Cost Price values.',
      fieldErrors,
      conflict: false,
    };
  }

  return {
    message: 'The Price could not be saved. Check your connection and try again.',
    fieldErrors: {},
    conflict: false,
  };
}

function PriceRecord({
  price,
  canViewCostPrice,
}: {
  price: ProductPrice;
  canViewCostPrice: boolean;
}) {
  return (
    <li className="product-pricing__item">
      <h4>{price.currency_code}</h4>
      <dl className="product-pricing__values">
        <div>
          <dt>Selling Price</dt>
          <dd>{price.selling_price}</dd>
        </div>
        {canViewCostPrice && typeof price.cost_price === 'string' && (
          <div>
            <dt>Cost Price</dt>
            <dd>{price.cost_price}</dd>
          </div>
        )}
      </dl>
      <p className="product-pricing__version">
        Price version {price.price_version}
      </p>
    </li>
  );
}

function PriceManagementForm({
  currency,
  price,
  values,
  mutation,
  onChange,
  onSubmit,
  onRefresh,
}: {
  currency: ProductPriceCurrency;
  price?: ProductPrice;
  values: PriceFormValues;
  mutation: PriceMutationState;
  onChange: (field: PriceField, value: string) => void;
  onSubmit: (event: FormEvent<HTMLFormElement>) => void;
  onRefresh: () => void;
}) {
  const fieldId = (field: PriceField) =>
    `product-price-${currency}-${field}`;

  return (
    <article className="product-pricing__item">
      <div className="product-pricing__heading">
        <h4>{currency}</h4>
        <span className={price ? 'product-price-status' : 'product-price-status product-price-status--unconfigured'}>
          {price ? 'Configured' : 'Not configured'}
        </span>
      </div>
      {price && (
        <p className="product-pricing__version">
          Price version {price.price_version}
        </p>
      )}
      <form
        className="product-price-form"
        aria-label={`${currency} Price`}
        noValidate
        onSubmit={onSubmit}
      >
        <fieldset disabled={mutation.pending}>
          <div className="form-field">
            <label htmlFor={fieldId('selling_price')}>
              {currency} Selling Price
            </label>
            <input
              id={fieldId('selling_price')}
              name="selling_price"
              type="text"
              inputMode="decimal"
              autoComplete="off"
              value={values.selling_price}
              aria-invalid={Boolean(mutation.fieldErrors?.selling_price)}
              aria-describedby={
                mutation.fieldErrors?.selling_price
                  ? `${fieldId('selling_price')}-error`
                  : undefined
              }
              onChange={(event) => onChange('selling_price', event.target.value)}
            />
            {mutation.fieldErrors?.selling_price && (
              <p
                className="field-message"
                id={`${fieldId('selling_price')}-error`}
                role="alert"
              >
                {mutation.fieldErrors.selling_price}
              </p>
            )}
          </div>
          <div className="form-field">
            <label htmlFor={fieldId('cost_price')}>
              {currency} Cost Price
            </label>
            <input
              id={fieldId('cost_price')}
              name="cost_price"
              type="text"
              inputMode="decimal"
              autoComplete="off"
              value={values.cost_price}
              aria-invalid={Boolean(mutation.fieldErrors?.cost_price)}
              aria-describedby={
                mutation.fieldErrors?.cost_price
                  ? `${fieldId('cost_price')}-error`
                  : undefined
              }
              onChange={(event) => onChange('cost_price', event.target.value)}
            />
            {mutation.fieldErrors?.cost_price && (
              <p
                className="field-message"
                id={`${fieldId('cost_price')}-error`}
                role="alert"
              >
                {mutation.fieldErrors.cost_price}
              </p>
            )}
          </div>
        </fieldset>
        {mutation.message && (
          <p
            className={
              mutation.messageType === 'success'
                ? 'form-message product-price-message--success'
                : 'form-message form-message--error'
            }
            role={mutation.messageType === 'success' ? 'status' : 'alert'}
          >
            {mutation.message}
          </p>
        )}
        {mutation.conflict && (
          <div className="product-price-refresh">
            {mutation.refreshError && (
              <p className="field-message form-message--error" role="alert">
                {mutation.refreshError}
              </p>
            )}
            <button
              className="button button--secondary"
              type="button"
              disabled={mutation.refreshPending}
              onClick={onRefresh}
            >
              {mutation.refreshPending
                ? 'Refreshing...'
                : `Refresh ${currency} Price data`}
            </button>
          </div>
        )}
        <button
          className="button button--primary"
          type="submit"
          disabled={mutation.pending || mutation.conflict === true}
        >
          {mutation.pending
            ? 'Saving...'
            : price
              ? `Save ${currency} Price`
              : `Create ${currency} Price`}
        </button>
      </form>
    </article>
  );
}

function ProductPricingPage() {
  const { productId } = useParams<{ productId: string }>();
  const { user } = useAuth();
  const [productRetry, setProductRetry] = useState(0);
  const [pricesRetry, setPricesRetry] = useState(0);
  const [productLoad, setProductLoad] = useState<KeyedLoadState<Product>>(null);
  const [pricesLoad, setPricesLoad] = useState<KeyedLoadState<ProductPrice[]>>(null);
  const [priceDrafts, setPriceDrafts] = useState<
    Partial<Record<ProductPriceCurrency, PriceFormValues>>
  >({});
  const [priceMutations, setPriceMutations] = useState<PriceMutationStates>({});
  const productRequestRef = useRef<ProductRequest | null>(null);
  const pricesRequestRef = useRef<PriceRequest | null>(null);
  const submissionLocks = useRef(new Set<string>());
  const refreshLocks = useRef(new Set<string>());
  const mounted = useRef(false);
  const currentProductId = useRef(productId);
  currentProductId.current = productId;

  const productRequestKey = `${productId}:${productRetry}`;
  const pricesRequestKey = `${productId}:${pricesRetry}`;

  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);

  useEffect(() => {
    setPriceDrafts({});
    setPriceMutations({});
  }, [productId]);

  useEffect(() => {
    if (!productId) {
      return;
    }

    let active = true;
    let request = productRequestRef.current;
    if (!request || request.key !== productRequestKey) {
      request = { key: productRequestKey, promise: getProduct(productId) };
      productRequestRef.current = request;
    }

    void request.promise.then(
      (response) => {
        if (productRequestRef.current === request) {
          productRequestRef.current = null;
        }
        if (active) {
          setProductLoad({
            key: productRequestKey,
            state: { status: 'success', data: response.data },
          });
        }
      },
      (error: unknown) => {
        if (productRequestRef.current === request) {
          productRequestRef.current = null;
        }
        if (active) {
          setProductLoad({
            key: productRequestKey,
            state: { status: 'error', message: getProductErrorMessage(error) },
          });
        }
      },
    );

    return () => {
      active = false;
    };
  }, [productId, productRequestKey]);

  useEffect(() => {
    if (!productId) {
      return;
    }

    let active = true;
    let request = pricesRequestRef.current;
    if (!request || request.key !== pricesRequestKey) {
      request = { key: pricesRequestKey, promise: getProductPrices(productId) };
      pricesRequestRef.current = request;
    }

    void request.promise.then(
      (response) => {
        if (pricesRequestRef.current === request) {
          pricesRequestRef.current = null;
        }
        if (active) {
          setPricesLoad({
            key: pricesRequestKey,
            state: { status: 'success', data: response.data },
          });
        }
      },
      (error: unknown) => {
        if (pricesRequestRef.current === request) {
          pricesRequestRef.current = null;
        }
        if (active) {
          setPricesLoad({
            key: pricesRequestKey,
            state: { status: 'error', message: getPricesErrorMessage(error) },
          });
        }
      },
    );

    return () => {
      active = false;
    };
  }, [productId, pricesRequestKey]);

  const currentProductLoad =
    productLoad?.key === productRequestKey
      ? productLoad.state
      : { status: 'loading' as const };
  const currentPricesLoad =
    pricesLoad?.key === pricesRequestKey
      ? pricesLoad.state
      : { status: 'loading' as const };
  const canManagePrices = hasAnyEffectiveRole(
    user?.roles,
    PRODUCT_ROUTE_ROLES.manage,
  );
  const canViewCostPrice = canManagePrices;
  const loadedPrices =
    currentPricesLoad.status === 'success' ? currentPricesLoad.data : [];
  const pricesByCurrency = new Map(
    loadedPrices.map((price) => [price.currency_code, price]),
  );

  const isCurrentPage = () =>
    mounted.current && currentProductId.current === productId;

  const updateMutation = (
    currency: ProductPriceCurrency,
    state: PriceMutationState,
  ) => {
    setPriceMutations((current) => ({ ...current, [currency]: state }));
  };

  const handlePriceChange = (
    currency: ProductPriceCurrency,
    field: PriceField,
    value: string,
  ) => {
    const values = priceFormValues(
      pricesByCurrency.get(currency),
      priceDrafts[currency],
    );
    setPriceDrafts((current) => ({
      ...current,
      [currency]: { ...values, [field]: value },
    }));
    setPriceMutations((current) => {
      const mutation = current[currency];
      if (!mutation?.fieldErrors?.[field]) {
        return current;
      }

      const fieldErrors = { ...mutation.fieldErrors };
      delete fieldErrors[field];
      return {
        ...current,
        [currency]: { ...mutation, fieldErrors },
      };
    });
  };

  const handlePriceSubmit = async (
    currency: ProductPriceCurrency,
    event: FormEvent<HTMLFormElement>,
  ) => {
    event.preventDefault();
    const lockKey = `${productId}:${currency}`;
    if (
      !canManagePrices ||
      !productId ||
      submissionLocks.current.has(lockKey)
    ) {
      return;
    }

    const values = priceFormValues(
      pricesByCurrency.get(currency),
      priceDrafts[currency],
    );
    const fieldErrors = validatePriceValues(values);
    if (Object.keys(fieldErrors).length > 0) {
      updateMutation(currency, {
        pending: false,
        fieldErrors,
      });
      return;
    }

    const payload: ProductPriceUpdatePayload = {
      selling_price: values.selling_price,
      cost_price: values.cost_price,
    };
    submissionLocks.current.add(lockKey);
    updateMutation(currency, {
      pending: true,
      fieldErrors: {},
    });

    try {
      const response = await updateProductPrice(productId, currency, payload);
      if (!isCurrentPage()) {
        return;
      }

      const updatedPrice = response.data;
      setPricesLoad((current) => {
        if (
          current?.key !== pricesRequestKey ||
          current.state.status !== 'success'
        ) {
          return current;
        }

        const nextPrices = [
          ...current.state.data.filter((price) => price.currency_code !== currency),
          updatedPrice,
        ].sort(
          (left, right) =>
            supportedCurrencies.indexOf(left.currency_code) -
            supportedCurrencies.indexOf(right.currency_code),
        );
        return {
          ...current,
          state: { status: 'success', data: nextPrices },
        };
      });
      setPriceDrafts((current) => ({
        ...current,
        [currency]: {
          selling_price: updatedPrice.selling_price,
          cost_price: updatedPrice.cost_price,
        },
      }));
      updateMutation(currency, {
        pending: false,
        fieldErrors: {},
        message: `${currency} Price saved successfully.`,
        messageType: 'success',
      });
    } catch (error) {
      if (isCurrentPage()) {
        const result = getPriceMutationError(error);
        updateMutation(currency, {
          pending: false,
          fieldErrors: result.fieldErrors,
          message: result.message,
          messageType: 'error',
          conflict: result.conflict,
        });
      }
    } finally {
      submissionLocks.current.delete(lockKey);
      if (isCurrentPage()) {
        setPriceMutations((current) => {
          const mutation = current[currency];
          return mutation?.pending
            ? { ...current, [currency]: { ...mutation, pending: false } }
            : current;
        });
      }
    }
  };

  const handleRefreshCurrency = async (currency: ProductPriceCurrency) => {
    const lockKey = `${productId}:${currency}`;
    if (!productId || refreshLocks.current.has(lockKey)) {
      return;
    }

    refreshLocks.current.add(lockKey);
    setPriceMutations((current) => ({
      ...current,
      [currency]: {
        ...current[currency],
        pending: false,
        refreshPending: true,
        refreshError: undefined,
      },
    }));

    try {
      const response = await getProductPrices(productId);
      if (!isCurrentPage()) {
        return;
      }
      setPricesLoad({
        key: pricesRequestKey,
        state: { status: 'success', data: response.data },
      });
      setPriceDrafts((current) => {
        const next = { ...current };
        delete next[currency];
        return next;
      });
      updateMutation(currency, {
        pending: false,
        message: `${currency} Price data refreshed. Review the current values before saving.`,
        messageType: 'success',
      });
    } catch (error) {
      if (isCurrentPage()) {
        setPriceMutations((current) => ({
          ...current,
          [currency]: {
            ...current[currency],
            refreshPending: false,
            refreshError: getPricesErrorMessage(error),
          },
        }));
      }
    } finally {
      refreshLocks.current.delete(lockKey);
      if (isCurrentPage()) {
        setPriceMutations((current) => {
          const mutation = current[currency];
          return mutation?.refreshPending
            ? {
                ...current,
                [currency]: { ...mutation, refreshPending: false },
              }
            : current;
        });
      }
    }
  };

  return (
    <section
      className="page product-pricing-page"
      aria-label="Product Pricing"
    >
      <div className="product-page__title">
        <div className="page-heading">
          <p className="eyebrow">Product management</p>
          <p className="page-description">
            {canManagePrices
              ? 'View and manage the current prices configured for this Product.'
              : 'View the current prices configured for this Product.'}
          </p>
        </div>
        <Link className="button button--secondary" to="/products">
          Back to Products
        </Link>
      </div>

      <section
        className="product-pricing__identity"
        aria-label="Product information"
      >
        {currentProductLoad.status === 'loading' && (
          <p className="product-state" role="status">
            Loading Product...
          </p>
        )}
        {currentProductLoad.status === 'error' && (
          <div className="product-state product-state--error" role="alert">
            <p>{currentProductLoad.message}</p>
            <button
              className="button button--secondary"
              type="button"
              onClick={() => {
                setProductLoad({
                  key: productRequestKey,
                  state: { status: 'loading' },
                });
                setProductRetry((attempt) => attempt + 1);
              }}
            >
              Retry Product
            </button>
          </div>
        )}
        {currentProductLoad.status === 'success' && (
          <div className="page-heading">
            <h2>{currentProductLoad.data.name}</h2>
            <p className="page-description">
              Category: {currentProductLoad.data.category.name}
            </p>
          </div>
        )}
      </section>

      <section aria-labelledby="product-prices-heading">
        <div className="page-heading">
          <h2 id="product-prices-heading">Prices</h2>
        </div>

        {currentPricesLoad.status === 'loading' && (
          <p className="product-state" role="status">
            Loading Product Prices...
          </p>
        )}
        {currentPricesLoad.status === 'error' && (
          <div className="product-state product-state--error" role="alert">
            <p>{currentPricesLoad.message}</p>
            <button
              className="button button--secondary"
              type="button"
              onClick={() => {
                setPricesLoad({
                  key: pricesRequestKey,
                  state: { status: 'loading' },
                });
                setPricesRetry((attempt) => attempt + 1);
              }}
            >
              Retry Prices
            </button>
          </div>
        )}
        {currentPricesLoad.status === 'success' &&
          (canManagePrices ? (
            <>
              {loadedPrices.length === 0 && (
                <p className="product-state">
                  No prices are configured for this Product.
                </p>
              )}
              <div className="product-pricing__management-list">
                {supportedCurrencies.map((currency) => {
                  const price = pricesByCurrency.get(currency);
                  const mutation = priceMutations[currency] ?? { pending: false };
                  return (
                    <PriceManagementForm
                      key={currency}
                      currency={currency}
                      price={price}
                      values={priceFormValues(price, priceDrafts[currency])}
                      mutation={mutation}
                      onChange={(field, value) =>
                        handlePriceChange(currency, field, value)
                      }
                      onSubmit={(event) =>
                        void handlePriceSubmit(currency, event)
                      }
                      onRefresh={() => void handleRefreshCurrency(currency)}
                    />
                  );
                })}
              </div>
            </>
          ) : currentPricesLoad.data.length === 0 ? (
            <p className="product-state">
              No prices are configured for this Product.
            </p>
          ) : (
            <ul className="product-pricing__list">
              {currentPricesLoad.data.map((price) => (
                <PriceRecord
                  key={price.currency_code}
                  price={price}
                  canViewCostPrice={canViewCostPrice}
                />
              ))}
            </ul>
          ))}
      </section>
    </section>
  );
}

export default ProductPricingPage;
