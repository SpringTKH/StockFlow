import { useEffect, useRef, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { getEffectiveRoles } from '../app/authorization';
import { getProductVisibility } from '../app/productVisibility';
import { useAuth } from '../app/useAuth';
import ProductImage from '../components/ProductImage';
import ProductPriceAvailability from '../components/ProductPriceAvailability';
import AppLayout from '../components/layouts/AppLayout';
import PublicLayout from '../components/layouts/PublicLayout';
import { ApiError } from '../services/api/apiError';
import { cartService } from '../services/api/cartService';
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
  const effectiveRoles = getEffectiveRoles(user?.roles);
  const isCustomer =
    status === 'authenticated' &&
    effectiveRoles.length === 1 &&
    effectiveRoles[0] === 'Customer';
  const [retryCount, setRetryCount] = useState(0);
  const [result, setResult] = useState<{ key: string; state: DetailState } | null>(null);
  const [cartQty, setCartQty] = useState('1');
  const [isAddingToCart, setIsAddingToCart] = useState(false);
  const [cartFeedback, setCartFeedback] = useState<{
    type: 'success' | 'error';
    message: string;
  } | null>(null);
  const addLock = useRef(false);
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
          <ProductImage
            productId={String(detail.product.id)}
            productName={detail.product.name}
            imageReference={detail.product.image_reference}
          />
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
            {isCustomer && (
              <div className="product-cart-bar">
                <div className="payment-controls">
                  <div className="form-field">
                    <label htmlFor="product-cart-qty">Quantity</label>
                    <input
                      id="product-cart-qty"
                      type="number"
                      min={1}
                      max={999}
                      step={1}
                      value={cartQty}
                      onChange={(event) => {
                        setCartQty(event.target.value);
                        setCartFeedback(null);
                      }}
                    />
                  </div>
                  <button
                    className="button button--primary"
                    type="button"
                    disabled={isAddingToCart}
                    onClick={() => {
                      if (addLock.current) {
                        return;
                      }
                      const parsed = Number(cartQty.trim());
                      if (!Number.isInteger(parsed) || parsed < 1 || parsed > 999) {
                        setCartFeedback({
                          type: 'error',
                          message: 'Enter a whole quantity between 1 and 999.',
                        });
                        return;
                      }
                      addLock.current = true;
                      setIsAddingToCart(true);
                      setCartFeedback(null);
                      void cartService
                        .addItem(String(detail.product.id), parsed)
                        .then(
                          () => {
                            setCartFeedback({
                              type: 'success',
                              message: 'Added to your cart.',
                            });
                          },
                          (error: unknown) => {
                            setCartFeedback({
                              type: 'error',
                              message:
                                error instanceof ApiError
                                  ? error.message
                                  : 'Could not add this product to your cart.',
                            });
                          },
                        )
                        .finally(() => {
                          addLock.current = false;
                          setIsAddingToCart(false);
                        });
                    }}
                  >
                    {isAddingToCart ? 'Adding...' : 'Add to Cart'}
                  </button>
                  <Link className="button button--secondary" to="/cart">
                    View Cart
                  </Link>
                </div>
                {cartFeedback && (
                  <p
                    className={
                      cartFeedback.type === 'error'
                        ? 'form-message form-message--error'
                        : 'category-feedback'
                    }
                    role={cartFeedback.type === 'error' ? 'alert' : 'status'}
                  >
                    {cartFeedback.message}
                  </p>
                )}
              </div>
            )}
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
