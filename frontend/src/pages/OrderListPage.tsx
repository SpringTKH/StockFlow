import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import {
  getEffectiveRoles,
  hasAnyEffectiveRole,
  ORDER_ROUTE_ROLES,
} from '../app/authorization';
import { useAuth } from '../app/useAuth';
import { ApiError } from '../services/api/apiError';
import type { PaginationMeta } from '../services/api/inventoryTypes';
import { orderService } from '../services/api/orderService';
import type { OrderSummary } from '../services/api/orderTypes';

type LoadState =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'success'; orders: OrderSummary[]; meta: PaginationMeta };

function OrderListPage() {
  const { user } = useAuth();
  const effectiveRoles = getEffectiveRoles(user?.roles);
  const isCustomer = effectiveRoles.length === 1 && effectiveRoles[0] === 'Customer';
  const canViewStaffFulfilment = hasAnyEffectiveRole(
    user?.roles,
    ORDER_ROUTE_ROLES.staffFulfilment,
  );

  const [page, setPage] = useState(1);
  const [retryCount, setRetryCount] = useState(0);
  const [state, setState] = useState<LoadState>({ status: 'loading' });

  useEffect(() => {
    let active = true;

    void orderService.listOrders({ page, per_page: 20 }).then(
      (response) => {
        if (active) {
          setState({
            status: 'success',
            orders: response.data,
            meta: response.meta,
          });
        }
      },
      (error: unknown) => {
        if (active) {
          setState({
            status: 'error',
            message:
              error instanceof ApiError
                ? error.message
                : 'Orders could not be loaded.',
          });
        }
      },
    );

    return () => {
      active = false;
    };
  }, [page, retryCount]);

  return (
    <section className="page" aria-labelledby="orders-list-heading">
      <div className="category-page__title">
        <div className="page-heading">
          <p className="eyebrow">{isCustomer ? 'Customer Account' : 'Operations'}</p>
          <h2 id="orders-list-heading">{isCustomer ? 'My Orders' : 'Orders'}</h2>
          <p className="page-description">
            {isCustomer
              ? 'View your order history, payment status, and complete simulated payments.'
              : 'Review customer orders, track payment status, and manage fulfilment.'}
          </p>
        </div>
        {isCustomer && (
          <Link className="button button--primary" to="/cart">
            Go to Cart
          </Link>
        )}
      </div>

      {state.status === 'loading' && (
        <p className="category-state" role="status">
          Loading orders...
        </p>
      )}

      {state.status === 'error' && (
        <div className="category-state category-state--error" role="alert">
          <p>{state.message}</p>
          <button
            className="button button--secondary"
            type="button"
            onClick={() => {
              setState({ status: 'loading' });
              setRetryCount((count) => count + 1);
            }}
          >
            Retry
          </button>
        </div>
      )}

      {state.status === 'success' && state.orders.length === 0 && (
        <p className="category-state">
          {isCustomer
            ? 'You have not placed any orders yet.'
            : 'No orders have been placed yet.'}
        </p>
      )}

      {state.status === 'success' && state.orders.length > 0 && (
        <>
          <div className="category-table-wrap">
            <table className="category-table">
              <thead>
                <tr>
                  <th scope="col">Order ID</th>
                  <th scope="col">Order Status</th>
                  <th scope="col">Payment Status</th>
                  <th scope="col">Total</th>
                  <th scope="col">Created (UTC)</th>
                  <th scope="col">Actions</th>
                </tr>
              </thead>
              <tbody>
                {state.orders.map((order) => (
                  <tr key={order.id}>
                    <th scope="row">#{order.id}</th>
                    <td>
                      <span className="status-badge">{order.order_status}</span>
                    </td>
                    <td>
                      <span
                        className={`status-badge${order.payment_status === 'Paid' ? ' status-badge--success' : order.payment_status === 'Failed' ? ' status-badge--danger' : ''}`}
                      >
                        {order.payment_status}
                      </span>
                    </td>
                    <td>
                      {order.order_currency} {order.total}
                    </td>
                    <td>{order.created_at}</td>
                    <td>
                      <div className="category-row-actions">
                        <Link
                          className="button button--secondary"
                          to={`/orders/${encodeURIComponent(order.id)}`}
                        >
                          View Details
                        </Link>
                        {canViewStaffFulfilment && (
                          <Link
                            className="button button--secondary"
                            to={`/staff/orders/${encodeURIComponent(order.id)}/fulfilment`}
                          >
                            Fulfilment
                          </Link>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          <div className="pagination-bar">
            <span className="product-list-summary">
              Page {state.meta.current_page} of {state.meta.last_page} ({state.meta.total} total)
            </span>
            <div className="category-row-actions">
              <button
                className="button button--secondary"
                type="button"
                disabled={page <= 1}
                onClick={() => {
                  setState({ status: 'loading' });
                  setPage((current) => Math.max(1, current - 1));
                }}
              >
                Previous
              </button>
              <button
                className="button button--secondary"
                type="button"
                disabled={page >= state.meta.last_page}
                onClick={() => {
                  setState({ status: 'loading' });
                  setPage((current) => current + 1);
                }}
              >
                Next
              </button>
            </div>
          </div>
        </>
      )}
    </section>
  );
}

export default OrderListPage;
