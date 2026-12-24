import { useCallback, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { ApiError } from '../services/api/apiError';
import { cartService } from '../services/api/cartService';
import type {
  CartIneligibilityReason,
  CartItemView,
  CartView,
} from '../services/api/cartTypes';

const REASON_LABELS: Record<CartIneligibilityReason, string> = {
  PRODUCT_ARCHIVED: 'Product is archived and cannot be checked out.',
  CATEGORY_ARCHIVED: 'Product category is archived and cannot be checked out.',
  PRICE_UNAVAILABLE: 'No active price is available in your account currency.',
  OUT_OF_STOCK: 'Currently out of stock.',
};

type CartState =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'success'; cart: CartView };

function CartPage() {
  const [state, setState] = useState<CartState>({ status: 'loading' });
  const [busyItemId, setBusyItemId] = useState<string | null>(null);
  const [isClearing, setIsClearing] = useState(false);
  const [confirmClear, setConfirmClear] = useState(false);
  const [feedback, setFeedback] = useState<{
    type: 'success' | 'error';
    message: string;
  } | null>(null);
  const actionLock = useRef(false);

  const loadCart = useCallback(async () => {
    setState({ status: 'loading' });
    try {
      const response = await cartService.getCart();
      setState({ status: 'success', cart: response.data });
    } catch (error) {
      setState({
        status: 'error',
        message:
          error instanceof ApiError
            ? error.message
            : 'Cart could not be loaded.',
      });
    }
  }, []);

  useEffect(() => {
    let active = true;

    cartService
      .getCart()
      .then((response) => {
        if (active) {
          setState({ status: 'success', cart: response.data });
        }
      })
      .catch((error) => {
        if (active) {
          setState({
            status: 'error',
            message:
              error instanceof ApiError
                ? error.message
                : 'Cart could not be loaded.',
          });
        }
      });

    return () => {
      active = false;
    };
  }, []);

  const handleUpdateQuantity = async (item: CartItemView, nextQuantity: number) => {
    if (actionLock.current || nextQuantity < 1 || nextQuantity > 999) {
      return;
    }

    actionLock.current = true;
    setBusyItemId(item.id);
    setFeedback(null);

    try {
      const response = await cartService.updateItem(item.id, nextQuantity);
      setState({ status: 'success', cart: response.data });
    } catch (error) {
      const message =
        error instanceof ApiError
          ? Object.values(error.details?.errors ?? {}).flat()[0] ?? error.message
          : 'Could not update quantity.';
      setFeedback({ type: 'error', message });
    } finally {
      actionLock.current = false;
      setBusyItemId(null);
    }
  };

  const handleRemoveItem = async (itemId: string) => {
    if (actionLock.current) {
      return;
    }

    actionLock.current = true;
    setBusyItemId(itemId);
    setFeedback(null);

    try {
      await cartService.removeItem(itemId);
      setFeedback({ type: 'success', message: 'Item removed from cart.' });
      await loadCart();
    } catch (error) {
      setFeedback({
        type: 'error',
        message:
          error instanceof ApiError ? error.message : 'Could not remove item.',
      });
    } finally {
      actionLock.current = false;
      setBusyItemId(null);
    }
  };

  const handleClearCart = async () => {
    if (actionLock.current) {
      return;
    }

    actionLock.current = true;
    setIsClearing(true);
    setFeedback(null);

    try {
      await cartService.clearCart();
      setConfirmClear(false);
      setFeedback({ type: 'success', message: 'Cart cleared.' });
      await loadCart();
    } catch (error) {
      setFeedback({
        type: 'error',
        message:
          error instanceof ApiError ? error.message : 'Could not clear cart.',
      });
    } finally {
      actionLock.current = false;
      setIsClearing(false);
    }
  };

  const cart = state.status === 'success' ? state.cart : null;
  const ineligibleItems =
    cart?.items.filter((item) => !item.is_checkout_eligible) ?? [];
  const canProceedToCheckout =
    cart !== null && cart.items.length > 0 && ineligibleItems.length === 0;

  return (
    <section className="page" aria-labelledby="cart-heading">
      <div className="category-page__title">
        <div className="page-heading">
          <p className="eyebrow">Shopping Cart</p>
          <h2 id="cart-heading">Your Cart</h2>
          <p className="page-description">
            Review items, quantities, live pricing, and checkout eligibility.
          </p>
        </div>
        <div className="category-row-actions">
          <Link className="button button--secondary" to="/products">
            Continue Shopping
          </Link>
          {cart && cart.items.length > 0 && (
            <button
              className="button button--secondary"
              type="button"
              disabled={isClearing}
              onClick={() => setConfirmClear(true)}
            >
              Clear Cart
            </button>
          )}
        </div>
      </div>

      {confirmClear && (
        <div className="category-confirmation">
          <p>Remove all items from your active cart?</p>
          <div className="category-row-actions">
            <button
              className="button button--primary"
              type="button"
              disabled={isClearing}
              onClick={() => void handleClearCart()}
            >
              {isClearing ? 'Clearing...' : 'Confirm Clear Cart'}
            </button>
            <button
              className="button button--secondary"
              type="button"
              disabled={isClearing}
              onClick={() => setConfirmClear(false)}
            >
              Cancel
            </button>
          </div>
        </div>
      )}

      {feedback && (
        <p
          className={
            feedback.type === 'error'
              ? 'form-message form-message--error'
              : 'category-feedback'
          }
          role={feedback.type === 'error' ? 'alert' : 'status'}
        >
          {feedback.message}
        </p>
      )}

      {state.status === 'loading' && (
        <p className="category-state" role="status">
          Loading cart...
        </p>
      )}

      {state.status === 'error' && (
        <div className="category-state category-state--error" role="alert">
          <p>{state.message}</p>
          <button
            className="button button--secondary"
            type="button"
            onClick={() => void loadCart()}
          >
            Retry
          </button>
        </div>
      )}

      {cart && cart.items.length === 0 && (
        <div className="panel-card">
          <p className="page-description">Your shopping cart is currently empty.</p>
          <div className="category-form__actions">
            <Link className="button button--primary" to="/products">
              Browse Products
            </Link>
          </div>
        </div>
      )}

      {cart && cart.items.length > 0 && (
        <>
          {ineligibleItems.length > 0 && (
            <p className="form-message form-message--error" role="alert">
              Remove or resolve ineligible items before proceeding to checkout.
            </p>
          )}

          <div className="category-table-wrap">
            <table className="category-table">
              <thead>
                <tr>
                  <th scope="col">Product</th>
                  <th scope="col">Unit Price</th>
                  <th scope="col">Availability</th>
                  <th scope="col">Quantity</th>
                  <th scope="col">Eligibility</th>
                  <th scope="col">Actions</th>
                </tr>
              </thead>
              <tbody>
                {cart.items.map((item) => (
                  <tr key={item.id}>
                    <th scope="row">
                      <Link to={`/products/${encodeURIComponent(item.product_id)}`}>
                        {item.product.name}
                      </Link>
                    </th>
                    <td>
                      {item.current_unit_price !== null && item.currency_code
                        ? `${item.currency_code} ${item.current_unit_price}`
                        : 'Unavailable'}
                    </td>
                    <td>
                      <span
                        className={`status-badge${item.availability_status === 'IN_STOCK' ? ' status-badge--success' : ' status-badge--danger'}`}
                      >
                        {item.availability_status === 'IN_STOCK'
                          ? 'In Stock'
                          : 'Out of Stock'}
                      </span>
                    </td>
                    <td>
                      <div className="quantity-stepper">
                        <button
                          className="button button--secondary"
                          type="button"
                          aria-label={`Decrease quantity for ${item.product.name}`}
                          disabled={busyItemId === item.id || item.quantity <= 1}
                          onClick={() =>
                            void handleUpdateQuantity(item, item.quantity - 1)
                          }
                        >
                          -
                        </button>
                        <span>{item.quantity}</span>
                        <button
                          className="button button--secondary"
                          type="button"
                          aria-label={`Increase quantity for ${item.product.name}`}
                          disabled={busyItemId === item.id || item.quantity >= 999}
                          onClick={() =>
                            void handleUpdateQuantity(item, item.quantity + 1)
                          }
                        >
                          +
                        </button>
                      </div>
                    </td>
                    <td>
                      {item.is_checkout_eligible ? (
                        <span className="status-badge status-badge--success">
                          Eligible
                        </span>
                      ) : (
                        <span className="field-message">
                          {item.reason
                            ? REASON_LABELS[item.reason]
                            : 'Not eligible for checkout.'}
                        </span>
                      )}
                    </td>
                    <td>
                      <button
                        className="button button--secondary"
                        type="button"
                        disabled={busyItemId === item.id}
                        onClick={() => void handleRemoveItem(item.id)}
                      >
                        Remove
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          <div className="status-card">
            <div>
              <p className="status-label">Checkout Readiness</p>
              <p className="status-value">
                {canProceedToCheckout
                  ? `${cart.items.length} eligible item(s) ready for checkout (${cart.currency_code ?? ''})`
                  : `${ineligibleItems.length} item(s) blocking checkout`}
              </p>
            </div>
            {canProceedToCheckout ? (
              <Link className="button button--primary" to="/checkout">
                Proceed to Checkout
              </Link>
            ) : (
              <button className="button button--primary" type="button" disabled>
                Proceed to Checkout
              </button>
            )}
          </div>
        </>
      )}
    </section>
  );
}

export default CartPage;
