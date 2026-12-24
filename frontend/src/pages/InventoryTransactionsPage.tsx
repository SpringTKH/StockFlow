import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { hasAnyEffectiveRole, INVENTORY_ROUTE_ROLES } from '../app/authorization';
import { useAuth } from '../app/useAuth';
import { ApiError } from '../services/api/apiError';
import { createIdempotencyKey } from '../services/api/idempotency';
import { inventoryService } from '../services/api/inventoryService';
import type {
  InventoryTransactionFilters,
  InventoryTransactionRecord,
  InventoryTransactionType,
  MovementDirection,
  PaginationMeta,
} from '../services/api/inventoryTypes';

const MANUAL_REVERSIBLE_TYPES: readonly InventoryTransactionType[] = [
  'Stock In',
  'Stock Out',
  'Stock Adjustment',
];

type LoadState =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | {
      status: 'success';
      items: InventoryTransactionRecord[];
      meta: PaginationMeta;
    };

function isEligibleForManualReversal(tx: InventoryTransactionRecord): boolean {
  return (
    MANUAL_REVERSIBLE_TYPES.includes(tx.transaction_type) &&
    tx.reversal_of_transaction_id === null
  );
}

function getReversalErrorMessage(error: unknown): string {
  if (error instanceof ApiError) {
    if (error.code === 'ALREADY_REVERSED') {
      return 'This transaction has already been reversed.';
    }
    if (error.code === 'REVERSAL_NOT_ALLOWED') {
      return 'This transaction cannot be manually reversed.';
    }
    if (error.code === 'INSUFFICIENT_STOCK') {
      return 'Reversing this transaction would result in negative inventory.';
    }
    if (error.code === 'STOCK_CAPACITY_EXCEEDED') {
      return 'Reversing this transaction exceeds maximum inventory capacity.';
    }
    const firstFieldError = error.details?.errors
      ? Object.values(error.details.errors).flat()[0]
      : undefined;
    return firstFieldError ?? error.message;
  }

  return 'Reversal could not be completed. Please try again.';
}

function InventoryTransactionsPage() {
  const { user } = useAuth();
  const canReverse = hasAnyEffectiveRole(
    user?.roles,
    INVENTORY_ROUTE_ROLES.manualReversal,
  );
  const [searchParams, setSearchParams] = useSearchParams();

  const [productIdFilter, setProductIdFilter] = useState(
    () => searchParams.get('product_id') ?? '',
  );
  const [typeFilter, setTypeFilter] = useState<InventoryTransactionType | ''>('');
  const [directionFilter, setDirectionFilter] = useState<MovementDirection | ''>('');
  const [referenceFilter, setReferenceFilter] = useState('');
  const [dateFromFilter, setDateFromFilter] = useState('');
  const [dateToFilter, setDateToFilter] = useState('');
  const [appliedFilters, setAppliedFilters] = useState<InventoryTransactionFilters>(
    () => ({
      product_id: searchParams.get('product_id') ?? undefined,
      page: 1,
      per_page: 20,
    }),
  );

  const [state, setState] = useState<LoadState>({ status: 'loading' });
  const [selectedTx, setSelectedTx] = useState<InventoryTransactionRecord | null>(null);
  const [reversingTx, setReversingTx] = useState<InventoryTransactionRecord | null>(null);
  const [reversalReason, setReversalReason] = useState('');
  const [reversalError, setReversalError] = useState<string | null>(null);
  const [isReversing, setIsReversing] = useState(false);
  const [pageBanner, setPageBanner] = useState<string | null>(null);

  const reversalLock = useRef(false);
  const reversalKeyRef = useRef<string>(createIdempotencyKey('rev'));

  const loadTransactions = useCallback(async (filters: InventoryTransactionFilters) => {
    setState({ status: 'loading' });
    try {
      const response = await inventoryService.listTransactions(filters);
      setState({
        status: 'success',
        items: response.data,
        meta: response.meta,
      });
    } catch (error) {
      setState({
        status: 'error',
        message:
          error instanceof ApiError
            ? error.message
            : 'Transaction history could not be loaded.',
      });
    }
  }, []);

  useEffect(() => {
    let active = true;

    inventoryService
      .listTransactions(appliedFilters)
      .then((response) => {
        if (active) {
          setState({
            status: 'success',
            items: response.data,
            meta: response.meta,
          });
        }
      })
      .catch((error) => {
        if (active) {
          setState({
            status: 'error',
            message:
              error instanceof ApiError
                ? error.message
                : 'Transaction history could not be loaded.',
          });
        }
      });

    return () => {
      active = false;
    };
  }, [appliedFilters]);

  useEffect(() => {
    if (!reversingTx) {
      return;
    }

    const handleEscape = (event: KeyboardEvent) => {
      if (event.key === 'Escape' && !isReversing) {
        setReversingTx(null);
      }
    };
    window.addEventListener('keydown', handleEscape);
    return () => window.removeEventListener('keydown', handleEscape);
  }, [reversingTx, isReversing]);

  const handleFilterSubmit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    setPageBanner(null);

    const nextParams = new URLSearchParams();
    if (productIdFilter.trim()) {
      nextParams.set('product_id', productIdFilter.trim());
    }
    setSearchParams(nextParams, { replace: true });

    setAppliedFilters({
      product_id: productIdFilter.trim() || undefined,
      transaction_type: typeFilter || undefined,
      movement_direction: directionFilter || undefined,
      reference_number: referenceFilter.trim() || undefined,
      date_from: dateFromFilter || undefined,
      date_to: dateToFilter || undefined,
      page: 1,
      per_page: 20,
    });
  };

  const handleClearFilters = () => {
    setProductIdFilter('');
    setTypeFilter('');
    setDirectionFilter('');
    setReferenceFilter('');
    setDateFromFilter('');
    setDateToFilter('');
    setSearchParams(new URLSearchParams(), { replace: true });
    setAppliedFilters({ page: 1, per_page: 20 });
  };

  const openReversalModal = (tx: InventoryTransactionRecord) => {
    setReversingTx(tx);
    setReversalReason('');
    setReversalError(null);
    reversalKeyRef.current = createIdempotencyKey(`rev-${tx.id}`);
  };

  const handleReversalSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!reversingTx || reversalLock.current) {
      return;
    }

    const trimmedReason = reversalReason.trim();
    if (!trimmedReason || trimmedReason.length > 500) {
      setReversalError('Correction reason is required (1-500 characters).');
      return;
    }

    reversalLock.current = true;
    setIsReversing(true);
    setReversalError(null);

    try {
      const response = await inventoryService.reverseTransaction(reversingTx.id, {
        reason: trimmedReason,
        idempotency_key: reversalKeyRef.current,
      });

      setPageBanner(
        `Reversed ${reversingTx.reference_number}. Created reversal transaction ${response.data.reference_number}.`,
      );
      setReversingTx(null);
      setSelectedTx(response.data);
      await loadTransactions(appliedFilters);
    } catch (error) {
      setReversalError(getReversalErrorMessage(error));
      if (error instanceof ApiError && error.status >= 400 && error.status < 500) {
        reversalKeyRef.current = createIdempotencyKey(`rev-${reversingTx.id}`);
      }
    } finally {
      reversalLock.current = false;
      setIsReversing(false);
    }
  };

  return (
    <section className="page" aria-labelledby="tx-history-heading">
      <div className="category-page__title">
        <div className="page-heading">
          <p className="eyebrow">Inventory Audit Log</p>
          <h2 id="tx-history-heading">Inventory Transaction History</h2>
          <p className="page-description">
            Immutable audit trail of stock movements, sales deductions, restorations, and reversals.
          </p>
        </div>
        <Link className="button button--secondary" to="/inventory">
          Back to Inventory
        </Link>
      </div>

      {pageBanner && (
        <p className="category-feedback" role="status">
          {pageBanner}
        </p>
      )}

      <form className="filter-panel" onSubmit={handleFilterSubmit}>
        <div className="filter-grid">
          <div className="form-field">
            <label htmlFor="tx-filter-product">Product ID</label>
            <input
              id="tx-filter-product"
              type="text"
              inputMode="numeric"
              placeholder="e.g. 1"
              value={productIdFilter}
              onChange={(event) => setProductIdFilter(event.target.value)}
            />
          </div>

          <div className="form-field">
            <label htmlFor="tx-filter-type">Transaction Type</label>
            <select
              id="tx-filter-type"
              value={typeFilter}
              onChange={(event) =>
                setTypeFilter(event.target.value as InventoryTransactionType | '')
              }
            >
              <option value="">All types</option>
              <option value="Stock In">Stock In</option>
              <option value="Stock Out">Stock Out</option>
              <option value="Stock Adjustment">Stock Adjustment</option>
              <option value="Sales Deduction">Sales Deduction</option>
              <option value="Cancellation Restoration">Cancellation Restoration</option>
            </select>
          </div>

          <div className="form-field">
            <label htmlFor="tx-filter-direction">Direction</label>
            <select
              id="tx-filter-direction"
              value={directionFilter}
              onChange={(event) =>
                setDirectionFilter(event.target.value as MovementDirection | '')
              }
            >
              <option value="">All</option>
              <option value="IN">IN</option>
              <option value="OUT">OUT</option>
            </select>
          </div>

          <div className="form-field">
            <label htmlFor="tx-filter-ref">Reference Number</label>
            <input
              id="tx-filter-ref"
              type="text"
              placeholder="INV-YYYYMMDD-NNNNNN"
              value={referenceFilter}
              onChange={(event) => setReferenceFilter(event.target.value)}
            />
          </div>

          <div className="form-field">
            <label htmlFor="tx-filter-from">Date From (UTC)</label>
            <input
              id="tx-filter-from"
              type="date"
              value={dateFromFilter}
              onChange={(event) => setDateFromFilter(event.target.value)}
            />
          </div>

          <div className="form-field">
            <label htmlFor="tx-filter-to">Date To (UTC)</label>
            <input
              id="tx-filter-to"
              type="date"
              value={dateToFilter}
              onChange={(event) => setDateToFilter(event.target.value)}
            />
          </div>
        </div>

        <div className="category-form__actions">
          <button className="button button--primary" type="submit">
            Apply Filters
          </button>
          <button
            className="button button--secondary"
            type="button"
            onClick={handleClearFilters}
          >
            Reset
          </button>
        </div>
      </form>

      {state.status === 'loading' && (
        <p className="category-state" role="status">
          Loading transaction history...
        </p>
      )}

      {state.status === 'error' && (
        <div className="category-state category-state--error" role="alert">
          <p>{state.message}</p>
          <button
            className="button button--secondary"
            type="button"
            onClick={() => void loadTransactions(appliedFilters)}
          >
            Retry
          </button>
        </div>
      )}

      {state.status === 'success' && state.items.length === 0 && (
        <p className="category-state">No inventory transactions match the current filters.</p>
      )}

      {state.status === 'success' && state.items.length > 0 && (
        <>
          <div className="category-table-wrap">
            <table className="category-table">
              <thead>
                <tr>
                  <th scope="col">Reference</th>
                  <th scope="col">Product</th>
                  <th scope="col">Type</th>
                  <th scope="col">Direction</th>
                  <th scope="col">Qty</th>
                  <th scope="col">Actor</th>
                  <th scope="col">Date (UTC)</th>
                  <th scope="col">Actions</th>
                </tr>
              </thead>
              <tbody>
                {state.items.map((tx) => (
                  <tr key={tx.id}>
                    <th scope="row">{tx.reference_number}</th>
                    <td>
                      <Link to={`/inventory/${encodeURIComponent(tx.product_id)}`}>
                        {tx.product.name} ({tx.product.sku})
                      </Link>
                    </td>
                    <td>
                      {tx.transaction_type}
                      {tx.reversal_of_transaction_id && (
                        <span className="status-badge status-badge--muted"> Reversal</span>
                      )}
                    </td>
                    <td>{tx.movement_direction}</td>
                    <td>{tx.quantity}</td>
                    <td>{tx.performed_by?.name ?? 'System'}</td>
                    <td>{tx.created_at}</td>
                    <td>
                      <div className="category-row-actions">
                        <button
                          className="button button--secondary"
                          type="button"
                          onClick={() => setSelectedTx(tx)}
                        >
                          Details
                        </button>
                        {canReverse && isEligibleForManualReversal(tx) && (
                          <button
                            className="button button--secondary"
                            type="button"
                            onClick={() => openReversalModal(tx)}
                          >
                            Reverse
                          </button>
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
                disabled={(appliedFilters.page ?? 1) <= 1}
                onClick={() =>
                  setAppliedFilters((current) => ({
                    ...current,
                    page: Math.max(1, (current.page ?? 1) - 1),
                  }))
                }
              >
                Previous
              </button>
              <button
                className="button button--secondary"
                type="button"
                disabled={(appliedFilters.page ?? 1) >= state.meta.last_page}
                onClick={() =>
                  setAppliedFilters((current) => ({
                    ...current,
                    page: (current.page ?? 1) + 1,
                  }))
                }
              >
                Next
              </button>
            </div>
          </div>
        </>
      )}

      {selectedTx && (
        <section className="panel-card" aria-labelledby="tx-detail-heading">
          <div className="category-page__title">
            <h3 id="tx-detail-heading">
              Transaction Details — {selectedTx.reference_number}
            </h3>
            <button
              className="button button--secondary"
              type="button"
              onClick={() => setSelectedTx(null)}
            >
              Close
            </button>
          </div>
          <dl className="detail-list">
            <div>
              <dt>Transaction ID</dt>
              <dd>{selectedTx.id}</dd>
            </div>
            <div>
              <dt>Product</dt>
              <dd>
                {selectedTx.product.name} ({selectedTx.product.sku})
              </dd>
            </div>
            <div>
              <dt>Type / Direction</dt>
              <dd>
                {selectedTx.transaction_type} ({selectedTx.movement_direction})
              </dd>
            </div>
            <div>
              <dt>Quantity</dt>
              <dd>{selectedTx.quantity}</dd>
            </div>
            <div>
              <dt>Reason</dt>
              <dd>{selectedTx.reason ?? '—'}</dd>
            </div>
            <div>
              <dt>Performed By</dt>
              <dd>{selectedTx.performed_by?.name ?? 'System'}</dd>
            </div>
            <div>
              <dt>Linked Order ID</dt>
              <dd>{selectedTx.order_id ?? '—'}</dd>
            </div>
            <div>
              <dt>Reversal Of Transaction ID</dt>
              <dd>{selectedTx.reversal_of_transaction_id ?? '—'}</dd>
            </div>
            <div>
              <dt>Restores Transaction ID</dt>
              <dd>{selectedTx.restores_transaction_id ?? '—'}</dd>
            </div>
            <div>
              <dt>Created At (UTC)</dt>
              <dd>{selectedTx.created_at}</dd>
            </div>
          </dl>
        </section>
      )}

      {reversingTx && (
        <div className="modal-backdrop" role="presentation">
          <div
            className="modal-dialog"
            role="dialog"
            aria-modal="true"
            aria-labelledby="reversal-modal-title"
          >
            <h3 id="reversal-modal-title">
              Reverse Transaction {reversingTx.reference_number}
            </h3>
            <p className="page-description">
              This will create a permanent opposite movement (
              {reversingTx.movement_direction === 'IN' ? 'OUT' : 'IN'}{' '}
              {reversingTx.quantity} units for {reversingTx.product.name}). The
              original transaction remains immutable.
            </p>

            {reversalError && (
              <p className="form-message form-message--error" role="alert">
                {reversalError}
              </p>
            )}

            <form className="auth-form" onSubmit={handleReversalSubmit} noValidate>
              <div className="form-field">
                <label htmlFor="reversal-reason">Correction Reason</label>
                <textarea
                  id="reversal-reason"
                  name="reason"
                  maxLength={500}
                  required
                  value={reversalReason}
                  onChange={(event) => {
                    setReversalReason(event.target.value);
                    setReversalError(null);
                  }}
                />
              </div>

              <div className="category-form__actions">
                <button
                  className="button button--primary"
                  type="submit"
                  disabled={isReversing}
                >
                  {isReversing ? 'Reversing...' : 'Confirm Reversal'}
                </button>
                <button
                  className="button button--secondary"
                  type="button"
                  disabled={isReversing}
                  onClick={() => setReversingTx(null)}
                >
                  Cancel
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </section>
  );
}

export default InventoryTransactionsPage;
