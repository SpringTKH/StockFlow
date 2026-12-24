import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import { Link, useParams } from 'react-router-dom';
import {
  getEffectiveRoles,
  hasAnyEffectiveRole,
  ORDER_ROUTE_ROLES,
} from '../app/authorization';
import { useAuth } from '../app/useAuth';
import OrderPaymentsPanel from '../components/OrderPaymentsPanel';
import { ApiError } from '../services/api/apiError';
import { orderService } from '../services/api/orderService';
import type { OrderDetail, OrderTargetStatus } from '../services/api/orderTypes';

type DetailState =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'success'; order: OrderDetail };

function getOrderActionError(error: unknown, fallback: string): string {
  if (error instanceof ApiError) {
    if (error.code === 'ORDER_PAYMENT_NOT_PAID') {
      return 'Order payment status must be Paid before advancing to Processing.';
    }
    if (error.code === 'PAYMENT_CONFIRMATION_IN_PROGRESS') {
      return 'This order cannot be cancelled while a confirmed payment is awaiting finalization.';
    }
    if (error.code === 'ORDER_ALREADY_CANCELLED') {
      return 'This order has already been cancelled.';
    }
    if (error.code === 'ORDER_CANCELLATION_NOT_ALLOWED') {
      return 'This order cannot be cancelled in its current status.';
    }
    const firstField = error.details?.errors
      ? Object.values(error.details.errors).flat()[0]
      : undefined;
    return firstField ?? error.message;
  }

  return fallback;
}

function OrderDetailPage() {
  const { orderId } = useParams<{ orderId: string }>();
  const { user } = useAuth();
  const effectiveRoles = getEffectiveRoles(user?.roles);
  const isCustomer = effectiveRoles.length === 1 && effectiveRoles[0] === 'Customer';
  const canAdvanceStatus = hasAnyEffectiveRole(
    user?.roles,
    ORDER_ROUTE_ROLES.advanceStatus,
  );
  const canCancelRole = hasAnyEffectiveRole(
    user?.roles,
    ORDER_ROUTE_ROLES.cancel,
  );
  const canViewStaffFulfilment = hasAnyEffectiveRole(
    user?.roles,
    ORDER_ROUTE_ROLES.staffFulfilment,
  );
  const canViewPayments = hasAnyEffectiveRole(
    user?.roles,
    ORDER_ROUTE_ROLES.viewPayments,
  );
  const canSimulatePayments = hasAnyEffectiveRole(
    user?.roles,
    ORDER_ROUTE_ROLES.processPayments,
  );

  const [detail, setDetail] = useState<DetailState>({ status: 'loading' });
  const [actionFeedback, setActionFeedback] = useState<{
    type: 'success' | 'error';
    message: string;
  } | null>(null);
  const [isUpdatingStatus, setIsUpdatingStatus] = useState(false);
  const [showCancelForm, setShowCancelForm] = useState(false);
  const [cancellationReason, setCancellationReason] = useState('');
  const [isCancelling, setIsCancelling] = useState(false);
  const actionLock = useRef(false);

  const loadOrder = useCallback(async () => {
    if (!orderId) {
      setDetail({ status: 'error', message: 'Order not found.' });
      return;
    }

    try {
      const response = await orderService.getOrder(orderId);
      setDetail({ status: 'success', order: response.data });
    } catch (error) {
      setDetail({
        status: 'error',
        message:
          error instanceof ApiError && error.status === 404
            ? 'Order not found.'
            : error instanceof ApiError
              ? error.message
              : 'Order details could not be loaded.',
      });
    }
  }, [orderId]);

  useEffect(() => {
    if (!orderId) {
      return;
    }

    let active = true;
    orderService
      .getOrder(orderId)
      .then((response) => {
        if (active) {
          setDetail({ status: 'success', order: response.data });
        }
      })
      .catch((error) => {
        if (active) {
          setDetail({
            status: 'error',
            message:
              error instanceof ApiError && error.status === 404
                ? 'Order not found.'
                : error instanceof ApiError
                  ? error.message
                  : 'Order details could not be loaded.',
          });
        }
      });

    return () => {
      active = false;
    };
  }, [orderId]);

  const handleAdvanceStatus = async (targetStatus: OrderTargetStatus) => {
    if (!orderId || actionLock.current) {
      return;
    }

    actionLock.current = true;
    setIsUpdatingStatus(true);
    setActionFeedback(null);

    try {
      const response = await orderService.updateOrderStatus(orderId, targetStatus);
      setDetail({ status: 'success', order: response.data });
      setActionFeedback({
        type: 'success',
        message: `Order status updated to ${response.data.order_status}.`,
      });
    } catch (error) {
      setActionFeedback({
        type: 'error',
        message: getOrderActionError(error, 'Order status could not be updated.'),
      });
    } finally {
      actionLock.current = false;
      setIsUpdatingStatus(false);
    }
  };

  const handleCancelSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!orderId || actionLock.current) {
      return;
    }

    const trimmedReason = cancellationReason.trim();
    if (!trimmedReason || trimmedReason.length > 500) {
      setActionFeedback({
        type: 'error',
        message: 'Cancellation reason is required (1-500 characters).',
      });
      return;
    }

    actionLock.current = true;
    setIsCancelling(true);
    setActionFeedback(null);

    try {
      const response = await orderService.cancelOrder(orderId, trimmedReason);
      setDetail({ status: 'success', order: response.data });
      setShowCancelForm(false);
      setCancellationReason('');
      setActionFeedback({
        type: 'success',
        message: 'Order cancelled and inventory restored.',
      });
    } catch (error) {
      setActionFeedback({
        type: 'error',
        message: getOrderActionError(error, 'Order cancellation could not be completed.'),
      });
    } finally {
      actionLock.current = false;
      setIsCancelling(false);
    }
  };

  const order = detail.status === 'success' ? detail.order : null;
  const canCancelCurrentOrder =
    order !== null &&
    canCancelRole &&
    (isCustomer
      ? order.order_status === 'Pending'
      : order.order_status === 'Pending' || order.order_status === 'Processing');

  return (
    <section className="page" aria-labelledby="order-detail-heading">
      <div className="category-page__title">
        <div className="page-heading">
          <p className="eyebrow">{isCustomer ? 'My Orders' : 'Order Management'}</p>
          <h2 id="order-detail-heading">
            Order {order ? `#${order.id}` : orderId ? `#${orderId}` : ''}
          </h2>
        </div>
        <div className="category-row-actions">
          <Link className="button button--secondary" to="/orders">
            Back to Orders
          </Link>
          {order && canViewStaffFulfilment && (
            <Link
              className="button button--secondary"
              to={`/staff/orders/${encodeURIComponent(order.id)}/fulfilment`}
            >
              Staff Fulfilment View
            </Link>
          )}
        </div>
      </div>

      {actionFeedback && (
        <p
          className={
            actionFeedback.type === 'error'
              ? 'form-message form-message--error'
              : 'category-feedback'
          }
          role={actionFeedback.type === 'error' ? 'alert' : 'status'}
        >
          {actionFeedback.message}
        </p>
      )}

      {detail.status === 'loading' && (
        <p className="category-state" role="status">
          Loading order details...
        </p>
      )}

      {detail.status === 'error' && (
        <div className="category-state category-state--error" role="alert">
          <p>{detail.message}</p>
          <button
            className="button button--secondary"
            type="button"
            onClick={() => void loadOrder()}
          >
            Retry
          </button>
        </div>
      )}

      {order && (
        <>
          <div className="summary-grid">
            <div className="status-card">
              <div>
                <p className="status-label">Order Status</p>
                <p className="status-value">{order.order_status}</p>
              </div>
            </div>
            <div className="status-card">
              <div>
                <p className="status-label">Payment Status</p>
                <p className="status-value">{order.payment_status}</p>
              </div>
            </div>
            <div className="status-card">
              <div>
                <p className="status-label">Total ({order.order_currency})</p>
                <p className="status-value">
                  {order.order_currency} {order.total}
                </p>
              </div>
            </div>
          </div>

          <section className="panel-card" aria-labelledby="order-summary-heading">
            <h3 id="order-summary-heading">Order Summary</h3>
            <dl className="detail-list">
              <div>
                <dt>Subtotal</dt>
                <dd>
                  {order.order_currency} {order.subtotal}
                </dd>
              </div>
              <div>
                <dt>Shipping Fee</dt>
                <dd>
                  {order.order_currency} {order.shipping_fee_snapshot}
                </dd>
              </div>
              <div>
                <dt>Total</dt>
                <dd>
                  <strong>
                    {order.order_currency} {order.total}
                  </strong>
                </dd>
              </div>
              <div>
                <dt>Created At (UTC)</dt>
                <dd>{order.created_at}</dd>
              </div>
              <div>
                <dt>Updated At (UTC)</dt>
                <dd>{order.updated_at}</dd>
              </div>
              {order.cancellation_reason && (
                <div>
                  <dt>Cancellation Reason</dt>
                  <dd>{order.cancellation_reason}</dd>
                </div>
              )}
            </dl>

            {(canAdvanceStatus || canCancelCurrentOrder) && (
              <div className="category-form__actions">
                {canAdvanceStatus && order.order_status === 'Pending' && (
                  <button
                    className="button button--primary"
                    type="button"
                    disabled={isUpdatingStatus || order.payment_status !== 'Paid'}
                    title={
                      order.payment_status !== 'Paid'
                        ? 'Order payment must be Paid before advancing to Processing.'
                        : undefined
                    }
                    onClick={() => void handleAdvanceStatus('Processing')}
                  >
                    {isUpdatingStatus ? 'Updating...' : 'Advance to Processing'}
                  </button>
                )}
                {canAdvanceStatus && order.order_status === 'Processing' && (
                  <button
                    className="button button--primary"
                    type="button"
                    disabled={isUpdatingStatus}
                    onClick={() => void handleAdvanceStatus('Completed')}
                  >
                    {isUpdatingStatus ? 'Updating...' : 'Mark as Completed'}
                  </button>
                )}
                {canCancelCurrentOrder && !showCancelForm && (
                  <button
                    className="button button--secondary"
                    type="button"
                    onClick={() => {
                      setShowCancelForm(true);
                      setActionFeedback(null);
                    }}
                  >
                    Cancel Order
                  </button>
                )}
              </div>
            )}

            {showCancelForm && canCancelCurrentOrder && (
              <form
                className="category-confirmation"
                onSubmit={handleCancelSubmit}
                noValidate
              >
                <p>
                  <strong>Confirm Order Cancellation:</strong> Cancelling restores
                  reserved stock and cannot be undone.
                </p>
                <div className="form-field">
                  <label htmlFor="order-cancel-reason">Cancellation Reason</label>
                  <textarea
                    id="order-cancel-reason"
                    name="cancellation_reason"
                    maxLength={500}
                    required
                    value={cancellationReason}
                    onChange={(event) => {
                      setCancellationReason(event.target.value);
                      setActionFeedback(null);
                    }}
                  />
                </div>
                <div className="category-form__actions">
                  <button
                    className="button button--primary"
                    type="submit"
                    disabled={isCancelling}
                  >
                    {isCancelling ? 'Cancelling...' : 'Confirm Cancellation'}
                  </button>
                  <button
                    className="button button--secondary"
                    type="button"
                    disabled={isCancelling}
                    onClick={() => {
                      setShowCancelForm(false);
                      setCancellationReason('');
                    }}
                  >
                    Keep Order
                  </button>
                </div>
              </form>
            )}
          </section>

          {order.items && (
            <section className="page" aria-labelledby="order-items-heading">
              <h3 id="order-items-heading">Order Items</h3>
              <div className="category-table-wrap">
                <table className="category-table">
                  <thead>
                    <tr>
                      <th scope="col">Product</th>
                      {order.items.some((item) => item.sku_snapshot !== undefined) && (
                        <th scope="col">SKU</th>
                      )}
                      <th scope="col">Quantity</th>
                      <th scope="col">Unit Price</th>
                    </tr>
                  </thead>
                  <tbody>
                    {order.items.map((item) => (
                      <tr key={item.id}>
                        <th scope="row">{item.product_name_snapshot}</th>
                        {order.items?.some((row) => row.sku_snapshot !== undefined) && (
                          <td>{item.sku_snapshot ?? '—'}</td>
                        )}
                        <td>{item.quantity}</td>
                        <td>
                          {item.currency_code} {item.unit_price_snapshot}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </section>
          )}

          {order.shipping_address && (
            <section className="panel-card" aria-labelledby="order-address-heading">
              <h3 id="order-address-heading">Shipping Address Snapshot</h3>
              <address className="address-block">
                <strong>{order.shipping_address.recipient_full_name}</strong>
                <span>{order.shipping_address.contact_phone_number}</span>
                <span>{order.shipping_address.address_line_1}</span>
                {order.shipping_address.address_line_2 && (
                  <span>{order.shipping_address.address_line_2}</span>
                )}
                <span>
                  {order.shipping_address.city_or_town},{' '}
                  {order.shipping_address.state_or_province}{' '}
                  {order.shipping_address.postal_code}
                </span>
                <span>{order.shipping_address.country}</span>
              </address>
            </section>
          )}

          {canViewPayments && (
            <OrderPaymentsPanel
              orderId={order.id}
              orderStatus={order.order_status}
              paymentStatus={order.payment_status}
              canSimulate={canSimulatePayments}
              onPaymentStateChanged={() => void loadOrder()}
            />
          )}
        </>
      )}
    </section>
  );
}

export default OrderDetailPage;
