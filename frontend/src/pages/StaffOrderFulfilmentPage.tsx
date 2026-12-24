import { useCallback, useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { ApiError } from '../services/api/apiError';
import { orderService } from '../services/api/orderService';
import type { StaffOrderFulfilment } from '../services/api/orderTypes';

type FulfilmentState =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'success'; fulfilment: StaffOrderFulfilment };

function StaffOrderFulfilmentPage() {
  const { orderId } = useParams<{ orderId: string }>();
  const [state, setState] = useState<FulfilmentState>({ status: 'loading' });

  const loadFulfilment = useCallback(async () => {
    if (!orderId) {
      setState({ status: 'error', message: 'Order not found.' });
      return;
    }

    setState({ status: 'loading' });
    try {
      const response = await orderService.getStaffFulfilment(orderId);
      setState({ status: 'success', fulfilment: response.data });
    } catch (error) {
      setState({
        status: 'error',
        message:
          error instanceof ApiError && error.status === 404
            ? 'Order not found.'
            : error instanceof ApiError
              ? error.message
              : 'Fulfilment details could not be loaded.',
      });
    }
  }, [orderId]);

  useEffect(() => {
    if (!orderId) {
      return;
    }

    let active = true;
    orderService
      .getStaffFulfilment(orderId)
      .then((response) => {
        if (active) {
          setState({ status: 'success', fulfilment: response.data });
        }
      })
      .catch((error) => {
        if (active) {
          setState({
            status: 'error',
            message:
              error instanceof ApiError && error.status === 404
                ? 'Order not found.'
                : error instanceof ApiError
                  ? error.message
                  : 'Fulfilment details could not be loaded.',
          });
        }
      });

    return () => {
      active = false;
    };
  }, [orderId]);

  const effectiveState: FulfilmentState = !orderId
    ? { status: 'error', message: 'Order not found.' }
    : state;

  return (
    <section className="page" aria-labelledby="fulfilment-heading">
      <div className="category-page__title">
        <div className="page-heading">
          <p className="eyebrow">Warehouse Fulfilment</p>
          <h2 id="fulfilment-heading">
            Order Fulfilment {orderId ? `#${orderId}` : ''}
          </h2>
          <p className="page-description">
            Packing slip details with shipping destination and SKU quantities only.
          </p>
        </div>
        <div className="category-row-actions">
          <Link className="button button--secondary" to="/orders">
            Back to Orders
          </Link>
          {orderId && (
            <Link
              className="button button--secondary"
              to={`/orders/${encodeURIComponent(orderId)}`}
            >
              Order Details
            </Link>
          )}
        </div>
      </div>

      {effectiveState.status === 'loading' && (
        <p className="category-state" role="status">
          Loading fulfilment details...
        </p>
      )}

      {effectiveState.status === 'error' && (
        <div className="category-state category-state--error" role="alert">
          <p>{effectiveState.message}</p>
          <button
            className="button button--secondary"
            type="button"
            onClick={() => void loadFulfilment()}
          >
            Retry
          </button>
        </div>
      )}

      {effectiveState.status === 'success' && (
        <>
          <div className="status-card">
            <div>
              <p className="status-label">Order Status</p>
              <p className="status-value">{effectiveState.fulfilment.order_status}</p>
            </div>
            <div>
              <p className="status-label">Order ID</p>
              <p className="status-value">#{effectiveState.fulfilment.order_id}</p>
            </div>
          </div>

          <section className="panel-card" aria-labelledby="fulfilment-address-heading">
            <h3 id="fulfilment-address-heading">Shipping Destination</h3>
            {effectiveState.fulfilment.shipping_address ? (
              <address className="address-block">
                <strong>
                  {effectiveState.fulfilment.shipping_address.recipient_full_name}
                </strong>
                <span>
                  {effectiveState.fulfilment.shipping_address.contact_phone_number}
                </span>
                <span>{effectiveState.fulfilment.shipping_address.address_line_1}</span>
                {effectiveState.fulfilment.shipping_address.address_line_2 && (
                  <span>{effectiveState.fulfilment.shipping_address.address_line_2}</span>
                )}
                <span>
                  {effectiveState.fulfilment.shipping_address.city_or_town},{' '}
                  {effectiveState.fulfilment.shipping_address.state_or_province}{' '}
                  {effectiveState.fulfilment.shipping_address.postal_code}
                </span>
                <span>{effectiveState.fulfilment.shipping_address.country}</span>
              </address>
            ) : (
              <p className="page-description">No shipping address snapshot recorded.</p>
            )}
          </section>

          <section className="page" aria-labelledby="fulfilment-items-heading">
            <h3 id="fulfilment-items-heading">Items to Fulfil</h3>
            <div className="category-table-wrap">
              <table className="category-table">
                <thead>
                  <tr>
                    <th scope="col">Product</th>
                    <th scope="col">SKU</th>
                    <th scope="col">Quantity</th>
                  </tr>
                </thead>
                <tbody>
                  {effectiveState.fulfilment.items.map((item) => (
                    <tr key={item.id}>
                      <th scope="row">{item.product_name_snapshot}</th>
                      <td>{item.sku_snapshot ?? '—'}</td>
                      <td>
                        <strong>{item.quantity}</strong>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </section>
        </>
      )}
    </section>
  );
}

export default StaffOrderFulfilmentPage;
