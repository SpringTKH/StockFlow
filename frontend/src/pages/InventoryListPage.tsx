import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { ApiError } from '../services/api/apiError';
import { inventoryService } from '../services/api/inventoryService';
import type { InventoryRecord, PaginationMeta } from '../services/api/inventoryTypes';

type LoadState =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'success'; items: InventoryRecord[]; meta: PaginationMeta };

function getErrorMessage(error: unknown): string {
  if (error instanceof ApiError) {
    if (error.status === 401) {
      return 'Your session has expired. Please sign in again.';
    }
    if (error.status === 403) {
      return 'You do not have permission to view inventory.';
    }
    return error.message;
  }

  return 'Inventory could not be loaded. Check your connection and try again.';
}

function InventoryListPage() {
  const [page, setPage] = useState(1);
  const [retryCount, setRetryCount] = useState(0);
  const [state, setState] = useState<LoadState>({ status: 'loading' });

  useEffect(() => {
    let active = true;

    void inventoryService.listInventory({ page, per_page: 20 }).then(
      (response) => {
        if (active) {
          setState({
            status: 'success',
            items: response.data,
            meta: response.meta,
          });
        }
      },
      (error: unknown) => {
        if (active) {
          setState({ status: 'error', message: getErrorMessage(error) });
        }
      },
    );

    return () => {
      active = false;
    };
  }, [page, retryCount]);

  return (
    <section className="page" aria-labelledby="inventory-list-heading">
      <div className="category-page__title">
        <div className="page-heading">
          <p className="eyebrow">Operations</p>
          <h2 id="inventory-list-heading">Inventory</h2>
          <p className="page-description">
            Monitor product stock levels and open an item to record stock movements.
          </p>
        </div>
        <Link className="button button--secondary" to="/inventory/transactions">
          Transaction History
        </Link>
      </div>

      {state.status === 'loading' && (
        <p className="category-state" role="status">
          Loading inventory...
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

      {state.status === 'success' && state.items.length === 0 && (
        <p className="category-state">No inventory records exist yet.</p>
      )}

      {state.status === 'success' && state.items.length > 0 && (
        <>
          <div className="category-table-wrap">
            <table className="category-table">
              <thead>
                <tr>
                  <th scope="col">Product</th>
                  <th scope="col">SKU</th>
                  <th scope="col">Status</th>
                  <th scope="col">Current Stock</th>
                  <th scope="col">Actions</th>
                </tr>
              </thead>
              <tbody>
                {state.items.map((record) => (
                  <tr key={record.id}>
                    <th scope="row">{record.product.name}</th>
                    <td>{record.product.sku}</td>
                    <td>
                      <span
                        className={`status-badge${record.product.is_active ? ' status-badge--success' : ' status-badge--muted'}`}
                      >
                        {record.product.is_active ? 'Active' : 'Archived'}
                      </span>
                    </td>
                    <td>
                      <strong>{record.current_stock}</strong>
                    </td>
                    <td>
                      <Link
                        className="button button--secondary"
                        to={`/inventory/${encodeURIComponent(record.product_id)}`}
                      >
                        Manage
                      </Link>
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

export default InventoryListPage;
