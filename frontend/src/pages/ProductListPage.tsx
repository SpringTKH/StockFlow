import { useEffect, useRef, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import AppLayout from '../components/layouts/AppLayout';
import PublicLayout from '../components/layouts/PublicLayout';
import ProductImage from '../components/ProductImage';
import ProductPriceAvailability from '../components/ProductPriceAvailability';
import { getProductVisibility } from '../app/productVisibility';
import { useAuth } from '../app/useAuth';
import { ApiError } from '../services/api/apiError';
import {
  archiveProduct,
  getProducts,
  reactivateProduct,
} from '../services/api/productService';
import type {
  Product,
  ProductListResponse,
} from '../services/api/productTypes';

type ProductListState =
  | { status: 'loading' }
  | { status: 'error'; contextKey: string; message: string }
  | { status: 'success'; contextKey: string; response: ProductListResponse };

type ProductRequest = {
  key: string;
  promise: Promise<ProductListResponse>;
};

type LifecycleAction = 'archive' | 'reactivate';

type LifecycleOperation = {
  productId: string;
  action: LifecycleAction;
  phase: 'confirm' | 'pending';
  error?: string;
};

function getLifecycleErrorMessage(error: unknown, action: LifecycleAction): string {
  if (error instanceof ApiError) {
    if (error.status === 401) {
      return 'Your session may have expired. Please sign in again.';
    }
    if (error.status === 403) {
      return 'You do not have permission to manage Products.';
    }
    if (error.status === 404) {
      return 'This Product is no longer available. Refresh the list and try again.';
    }
    if (error.status === 409 && action === 'reactivate') {
      return 'This Product cannot be reactivated while its Category is archived. Edit the Product and reassign it to an Active Category first.';
    }
    if (error.status === 409) {
      return 'This Product could not be archived because of a conflict. Refresh the list and try again.';
    }
    if (error.status === 422) {
      return 'The Product lifecycle request was rejected. Refresh the list and try again.';
    }
  }

  const actionLabel = action === 'archive' ? 'archived' : 'reactivated';
  return `The Product could not be ${actionLabel}. Check your connection and try again.`;
}

function getListErrorMessage(error: unknown): string {
  if (error instanceof ApiError && error.status === 403) {
    return 'You do not have permission to view Products.';
  }

  if (error instanceof ApiError && error.status === 404) {
    return 'The Product list is not available.';
  }

  return 'Products could not be loaded. Check your connection and try again.';
}

function productFeedbackFromState(state: unknown): string | null {
  if (typeof state !== 'object' || state === null || !('productFeedback' in state)) {
    return null;
  }

  return typeof state.productFeedback === 'string'
    ? state.productFeedback
    : null;
}

function getSafeProductId(product: Product): string | null {
  const id: unknown = product.id;
  if (typeof id === 'string') {
    return id;
  }
  return typeof id === 'number' && Number.isSafeInteger(id) ? String(id) : null;
}

function ProductCard({
  product,
  canManageProducts,
  canViewProductPrices,
  customerCurrency,
  operation,
  onStartLifecycle,
  onConfirmLifecycle,
  onCancelLifecycle,
}: {
  product: Product;
  canManageProducts: boolean;
  canViewProductPrices: boolean;
  customerCurrency: string | null;
  operation: LifecycleOperation | null;
  onStartLifecycle: (productId: string, action: LifecycleAction) => void;
  onConfirmLifecycle: () => void;
  onCancelLifecycle: () => void;
}) {
  const productId = getSafeProductId(product);
  const productOperation = operation?.productId === productId ? operation : null;

  return (
    <article className="product-card">
      <ProductImage
        productId={productId}
        productName={product.name}
        imageReference={product.image_reference}
      />
      <div className="product-card__body">
        <div className="product-card__heading">
          <div>
            <h3>{product.name}</h3>
            <p className="product-card__category">{product.category.name}</p>
          </div>
          {canViewProductPrices && 'is_active' in product && (
            <span
              className={`product-status${product.is_active ? '' : ' product-status--archived'}`}
            >
              {product.is_active ? 'Active' : 'Archived'}
            </span>
          )}
        </div>

        {product.description !== null && (
          <p className="product-card__description">{product.description}</p>
        )}

        {canViewProductPrices && 'sku' in product && (
          <p className="product-card__detail">
            <span>SKU</span>
            <strong>{product.sku}</strong>
          </p>
        )}

        {productId !== null && (
          <div className="product-card__actions">
            <Link
              className="button button--secondary"
              to={`/products/${encodeURIComponent(productId)}`}
            >
              View Details
            </Link>
          </div>
        )}

        {canManageProducts && productId !== null && (
          <div className="product-card__actions">
            <Link
              className="button button--secondary"
              to={`/products/${encodeURIComponent(productId)}/edit`}
            >
              Edit
            </Link>
            {'is_active' in product && (
              <button
                className="button button--secondary"
                type="button"
                disabled={operation !== null}
                onClick={() =>
                  onStartLifecycle(productId, product.is_active ? 'archive' : 'reactivate')
                }
              >
                {productOperation?.phase === 'pending'
                  ? productOperation.action === 'archive'
                    ? 'Archiving...'
                    : 'Reactivating...'
                  : product.is_active
                    ? 'Archive'
                    : 'Reactivate'}
              </button>
            )}
          </div>
        )}
        {canViewProductPrices && productId !== null && (
          <div className="product-card__actions">
            <Link
              className="button button--secondary"
              to={`/products/${encodeURIComponent(productId)}/prices`}
            >
              View Prices
            </Link>
          </div>
        )}
        {canManageProducts && productId === null && (
          <p className="product-confirmation__error" role="alert">
            This Product ID cannot be represented safely. Product management actions are unavailable.
          </p>
        )}

        {productOperation?.phase === 'confirm' && (
          <div
            className="product-confirmation"
            role="group"
            aria-label={`Confirm ${productOperation.action} ${product.name}`}
          >
            <p>
              {productOperation.action === 'archive'
                ? `Archive ${product.name}? This will not permanently delete the Product.`
                : `Reactivate ${product.name}?`}
            </p>
            {productOperation.error && (
              <p className="product-confirmation__error" role="alert">
                {productOperation.error}
              </p>
            )}
            <div className="product-card__actions">
              <button
                className="button button--primary"
                type="button"
                onClick={onConfirmLifecycle}
              >
                {productOperation.action === 'archive'
                  ? 'Confirm Archive'
                  : 'Confirm Reactivation'}
              </button>
              <button
                className="button button--secondary"
                type="button"
                onClick={onCancelLifecycle}
              >
                Cancel
              </button>
            </div>
          </div>
        )}

        <ProductPriceAvailability
          product={product}
          customerCurrency={customerCurrency}
          canViewProductPrices={canViewProductPrices}
          canManageProducts={canManageProducts}
        />
      </div>
    </article>
  );
}

function ProductListContent({
  listState,
  canManageProducts,
  canViewProductPrices,
  customerCurrency,
  feedback,
  operation,
  onStartLifecycle,
  onConfirmLifecycle,
  onCancelLifecycle,
  onRetry,
  onPageChange,
}: {
  listState: ProductListState;
  canManageProducts: boolean;
  canViewProductPrices: boolean;
  customerCurrency: string | null;
  feedback: string | null;
  operation: LifecycleOperation | null;
  onStartLifecycle: (productId: string, action: LifecycleAction) => void;
  onConfirmLifecycle: () => void;
  onCancelLifecycle: () => void;
  onRetry: () => void;
  onPageChange: (page: number) => void;
}) {
  return (
    <section className="page product-page" aria-labelledby="products-heading">
      <div className="product-page__title">
        <div className="page-heading">
          <p className="eyebrow">Catalogue</p>
          <h2 id="products-heading">Products</h2>
          <p className="page-description">
            Browse Products available in StockFlow.
          </p>
        </div>
        {canManageProducts && (
          <Link className="button button--primary" to="/products/create">
            Create Product
          </Link>
        )}
      </div>

      {feedback && (
        <p className="product-feedback" role="status">
          {feedback}
        </p>
      )}

      {listState.status === 'loading' && (
        <p className="product-state" role="status">
          Loading Products...
        </p>
      )}

      {listState.status === 'error' && (
        <div className="product-state product-state--error" role="alert">
          <p>{listState.message}</p>
          <button className="button button--secondary" type="button" onClick={onRetry}>
            Retry
          </button>
        </div>
      )}

      {listState.status === 'success' && (
        <>
          <p className="product-list-summary" aria-live="polite">
            {listState.response.meta.total}{' '}
            {listState.response.meta.total === 1 ? 'Product' : 'Products'} total
          </p>

          {listState.response.data.length === 0 ? (
            <p className="product-state">No Products are available yet.</p>
          ) : (
            <div className="product-grid">
              {listState.response.data.map((product) => (
                <ProductCard
                  key={product.id}
                  product={product}
                  canManageProducts={canManageProducts}
                  canViewProductPrices={canViewProductPrices}
                  customerCurrency={customerCurrency}
                  operation={operation}
                  onStartLifecycle={onStartLifecycle}
                  onConfirmLifecycle={onConfirmLifecycle}
                  onCancelLifecycle={onCancelLifecycle}
                />
              ))}
            </div>
          )}

          <nav className="product-pagination" aria-label="Product pages">
            <button
              className="button button--secondary"
              type="button"
              disabled={operation !== null || listState.response.meta.current_page <= 1}
              onClick={() =>
                onPageChange(listState.response.meta.current_page - 1)
              }
            >
              Previous
            </button>
            <p aria-live="polite">
              Page {listState.response.meta.current_page} of{' '}
              {listState.response.meta.last_page}
            </p>
            <button
              className="button button--secondary"
              type="button"
              disabled={
                operation !== null || listState.response.meta.current_page >=
                listState.response.meta.last_page
              }
              onClick={() =>
                onPageChange(listState.response.meta.current_page + 1)
              }
            >
              Next
            </button>
          </nav>
        </>
      )}
    </section>
  );
}

function ProductListPage() {
  const { status, user } = useAuth();
  const location = useLocation();
  const [page, setPage] = useState(1);
  const [retryCount, setRetryCount] = useState(0);
  const [listState, setListState] = useState<ProductListState>({
    status: 'loading',
  });
  const [feedback, setFeedback] = useState(() =>
    productFeedbackFromState(location.state),
  );
  const [operation, setOperation] = useState<LifecycleOperation | null>(null);
  const requestRef = useRef<ProductRequest | null>(null);
  const lifecycleLock = useRef(false);
  const mounted = useRef(false);
  const {
    contextKey,
    useApplicationLayout,
    canManageProducts,
    canViewProductPrices,
    customerCurrency,
  } = getProductVisibility(status, user);

  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);

  useEffect(() => {
    let active = true;
    const requestKey = JSON.stringify([contextKey, page, retryCount]);

    let request = requestRef.current;
    if (!request || request.key !== requestKey) {
      request = { key: requestKey, promise: getProducts({ page }) };
      requestRef.current = request;
    }

    void request.promise.then(
      (response) => {
        if (requestRef.current === request) {
          requestRef.current = null;
        }
        if (active) {
          setListState({ status: 'success', contextKey, response });
        }
      },
      (error: unknown) => {
        if (requestRef.current === request) {
          requestRef.current = null;
        }
        if (active) {
          setListState({
            status: 'error',
            contextKey,
            message: getListErrorMessage(error),
          });
        }
      },
    );

    return () => {
      active = false;
    };
  }, [contextKey, page, retryCount]);

  const visibleListState: ProductListState =
    listState.status !== 'loading' && listState.contextKey !== contextKey
      ? { status: 'loading' }
      : listState;

  const handleLifecycleConfirmation = async () => {
    if (!canManageProducts || !operation || operation.phase !== 'confirm' || lifecycleLock.current) {
      return;
    }

    lifecycleLock.current = true;
    setOperation({ ...operation, phase: 'pending', error: undefined });
    try {
      const { data } = operation.action === 'archive'
        ? await archiveProduct(operation.productId)
        : await reactivateProduct(operation.productId);
      if (!mounted.current) {
        return;
      }

      setListState((current) =>
        current.status === 'success' && current.contextKey === contextKey
          ? {
            ...current,
            response: {
              ...current.response,
              data: current.response.data.map((product) =>
                getSafeProductId(product) === operation.productId ? data : product,
              ),
            },
          }
          : current,
      );
      setOperation(null);
      setFeedback(
        operation.action === 'archive'
          ? 'Product archived successfully.'
          : 'Product reactivated successfully.',
      );
    } catch (error) {
      if (mounted.current) {
        setOperation({
          ...operation,
          phase: 'confirm',
          error: getLifecycleErrorMessage(error, operation.action),
        });
      }
    } finally {
      lifecycleLock.current = false;
    }
  };

  const content = (
    <ProductListContent
      listState={visibleListState}
      canManageProducts={canManageProducts}
      canViewProductPrices={canViewProductPrices}
      customerCurrency={customerCurrency}
      feedback={feedback}
      operation={operation}
      onStartLifecycle={(productId, action) => {
        setFeedback(null);
        setOperation({ productId, action, phase: 'confirm' });
      }}
      onConfirmLifecycle={() => void handleLifecycleConfirmation()}
      onCancelLifecycle={() => setOperation(null)}
      onRetry={() => {
        setListState({ status: 'loading' });
        setRetryCount((count) => count + 1);
      }}
      onPageChange={(nextPage) => {
        setListState({ status: 'loading' });
        setPage(nextPage);
      }}
    />
  );

  if (useApplicationLayout) {
    return <AppLayout>{content}</AppLayout>;
  }

  return <PublicLayout>{content}</PublicLayout>;
}

export default ProductListPage;
