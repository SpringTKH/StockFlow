import { useEffect, useRef, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { getProductVisibility } from '../app/productVisibility';
import { useAuth } from '../app/useAuth';
import ProductPriceAvailability from '../components/ProductPriceAvailability';
import AppLayout from '../components/layouts/AppLayout';
import PublicLayout from '../components/layouts/PublicLayout';
import { ApiError } from '../services/api/apiError';
import { getProduct } from '../services/api/productService';
import type { Product, ProductResponse } from '../services/api/productTypes';

type DetailState =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'success'; product: Product };

type ProductRequest = {
  key: string;
  promise: Promise<ProductResponse>;
};

function getDetailErrorMessage(error: unknown): string {
  if (error instanceof ApiError) {
    if (error.status === 401) {
      return 'Your session may have expired. Refresh the page and sign in again.';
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

function ProductDetailPage() {
  const { productId } = useParams<{ productId: string }>();
  const { status, user } = useAuth();
  const {
    contextKey,
    useApplicationLayout,
    canManageProducts,
    canViewProductPrices,
    customerCurrency,
  } = getProductVisibility(status, user);
  const [retryCount, setRetryCount] = useState(0);
  const [result, setResult] = useState<{ key: string; state: DetailState } | null>(null);
  const requestRef = useRef<ProductRequest | null>(null);
  const requestKey = JSON.stringify([contextKey, productId, retryCount]);

  useEffect(() => {
    if (!productId) {
      return;
    }

    let active = true;
    let request = requestRef.current;
    if (!request || request.key !== requestKey) {
      request = { key: requestKey, promise: getProduct(productId) };
      requestRef.current = request;
    }

    void request.promise.then(
      ({ data }) => {
        if (requestRef.current === request) {
          requestRef.current = null;
        }
        if (active) {
          setResult({ key: requestKey, state: { status: 'success', product: data } });
        }
      },
      (error: unknown) => {
        if (requestRef.current === request) {
          requestRef.current = null;
        }
        if (active) {
          setResult({
            key: requestKey,
            state: { status: 'error', message: getDetailErrorMessage(error) },
          });
        }
      },
    );

    return () => {
      active = false;
    };
  }, [productId, requestKey]);

  const detail: DetailState = !productId
    ? { status: 'error', message: 'Product not found.' }
    : result?.key === requestKey
      ? result.state
      : { status: 'loading' };

  const content = (
    <section className="page product-page product-detail-page" aria-labelledby="product-detail-heading">
      <div className="page-heading">
        <p className="eyebrow">Catalogue</p>
        <h2 id="product-detail-heading">Product Details</h2>
      </div>
      <Link className="button button--secondary" to="/products">
        Back to Products
      </Link>

      {detail.status === 'loading' && (
        <p className="product-state" role="status">Loading Product...</p>
      )}
      {detail.status === 'error' && (
        <div className="product-state product-state--error" role="alert">
          <p>{detail.message}</p>
          {productId && (
            <button
              className="button button--secondary"
              type="button"
              onClick={() => setRetryCount((count) => count + 1)}
            >
              Retry
            </button>
          )}
        </div>
      )}
      {detail.status === 'success' && (
        <article className="product-card">
          <div className="product-card__image" aria-hidden="true">
            Image preview unavailable
          </div>
          <div className="product-card__body">
            <div className="product-card__heading">
              <div>
                <h3>{detail.product.name}</h3>
                <p className="product-card__category">{detail.product.category.name}</p>
              </div>
              {canViewProductPrices && 'is_active' in detail.product && (
                <span className={`product-status${detail.product.is_active ? '' : ' product-status--archived'}`}>
                  {detail.product.is_active ? 'Active' : 'Archived'}
                </span>
              )}
            </div>
            {detail.product.description !== null && (
              <p className="product-card__description">{detail.product.description}</p>
            )}
            {canViewProductPrices && 'sku' in detail.product && (
              <p className="product-card__detail">
                <span>SKU</span>
                <strong>{detail.product.sku}</strong>
              </p>
            )}
            <ProductPriceAvailability
              product={detail.product}
              customerCurrency={customerCurrency}
              canViewProductPrices={canViewProductPrices}
              canManageProducts={canManageProducts}
            />
          </div>
        </article>
      )}
    </section>
  );

  return useApplicationLayout
    ? <AppLayout>{content}</AppLayout>
    : <PublicLayout>{content}</PublicLayout>;
}

export default ProductDetailPage;
