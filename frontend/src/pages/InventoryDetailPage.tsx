import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import { Link, useParams } from 'react-router-dom';
import { hasAnyEffectiveRole, INVENTORY_ROUTE_ROLES } from '../app/authorization';
import { useAuth } from '../app/useAuth';
import { ApiError } from '../services/api/apiError';
import { createIdempotencyKey } from '../services/api/idempotency';
import { inventoryService } from '../services/api/inventoryService';
import type {
  InventoryRecord,
  InventoryTransactionRecord,
} from '../services/api/inventoryTypes';

type OperationKind = 'stock-in' | 'stock-out' | 'adjustment';

type DetailState =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'success'; inventory: InventoryRecord };

function extractApiError(error: unknown, fallback: string): string {
  if (error instanceof ApiError) {
    const fieldErrors = error.details?.errors;
    if (fieldErrors) {
      const first = Object.values(fieldErrors).flat()[0];
      if (first) {
        return first;
      }
    }

    if (error.code === 'INSUFFICIENT_STOCK') {
      return 'Insufficient stock available for this operation.';
    }
    if (error.code === 'STOCK_CAPACITY_EXCEEDED') {
      return 'Resulting stock exceeds maximum supported capacity.';
    }
    if (error.code === 'IDEMPOTENCY_CONFLICT') {
      return 'This submission conflicted with a previous idempotency key. Please submit again.';
    }

    return error.message;
  }

  return fallback;
}

function InventoryDetailPage() {
  const { productId } = useParams<{ productId: string }>();
  const { user } = useAuth();
  const canStockInOut = hasAnyEffectiveRole(
    user?.roles,
    INVENTORY_ROUTE_ROLES.stockInOut,
  );
  const canAdjust = hasAnyEffectiveRole(
    user?.roles,
    INVENTORY_ROUTE_ROLES.stockAdjustment,
  );

  const [detail, setDetail] = useState<DetailState>({ status: 'loading' });
  const [recentTransactions, setRecentTransactions] = useState<
    InventoryTransactionRecord[]
  >([]);
  const [activeOperation, setActiveOperation] = useState<OperationKind>('stock-in');
  const [quantityInput, setQuantityInput] = useState('');
  const [reasonInput, setReasonInput] = useState('');
  const [confirmNegativeAdjust, setConfirmNegativeAdjust] = useState(false);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [feedback, setFeedback] = useState<{ type: 'success' | 'error'; message: string } | null>(
    null,
  );

  const submitLock = useRef(false);
  const idempotencyKeyRef = useRef<string>(createIdempotencyKey('inv'));

  const loadData = useCallback(async () => {
    if (!productId) {
      setDetail({ status: 'error', message: 'Inventory record not found.' });
      return;
    }

    setDetail({ status: 'loading' });
    try {
      const [invResp, txResp] = await Promise.all([
        inventoryService.getInventory(productId),
        inventoryService.listTransactions({ product_id: productId, per_page: 10 }),
      ]);
      setDetail({ status: 'success', inventory: invResp.data });
      setRecentTransactions(txResp.data);
    } catch (error) {
      setDetail({
        status: 'error',
        message: extractApiError(error, 'Inventory details could not be loaded.'),
      });
    }
  }, [productId]);

  useEffect(() => {
    if (!productId) {
      return;
    }

    let active = true;
    Promise.all([
      inventoryService.getInventory(productId),
      inventoryService.listTransactions({ product_id: productId, per_page: 10 }),
    ])
      .then(([invResp, txResp]) => {
        if (active) {
          setDetail({ status: 'success', inventory: invResp.data });
          setRecentTransactions(txResp.data);
        }
      })
      .catch((error) => {
        if (active) {
          setDetail({
            status: 'error',
            message: extractApiError(error, 'Inventory details could not be loaded.'),
          });
        }
      });

    return () => {
      active = false;
    };
  }, [productId]);

  const selectOperation = (kind: OperationKind) => {
    setActiveOperation(kind);
    setQuantityInput('');
    setReasonInput('');
    setConfirmNegativeAdjust(false);
    setFeedback(null);
    idempotencyKeyRef.current = createIdempotencyKey(kind);
  };

  const handleOperationSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!productId || submitLock.current) {
      return;
    }

    const trimmedQty = quantityInput.trim();
    const trimmedReason = reasonInput.trim();

    if (!/^-?\d+$/.test(trimmedQty)) {
      setFeedback({ type: 'error', message: 'Quantity must be a whole integer.' });
      return;
    }

    const parsedQuantity = Number(trimmedQty);
    if (!Number.isSafeInteger(parsedQuantity)) {
      setFeedback({ type: 'error', message: 'Quantity is out of supported range.' });
      return;
    }

    if (activeOperation !== 'adjustment' && parsedQuantity <= 0) {
      setFeedback({
        type: 'error',
        message: 'Quantity must be a positive integer.',
      });
      return;
    }

    if (activeOperation === 'adjustment' && parsedQuantity === 0) {
      setFeedback({
        type: 'error',
        message: 'Adjustment quantity must be a non-zero signed integer.',
      });
      return;
    }

    if (!trimmedReason || trimmedReason.length > 500) {
      setFeedback({
        type: 'error',
        message: 'Reason is required and must be at most 500 characters.',
      });
      return;
    }

    if (
      activeOperation === 'adjustment' &&
      parsedQuantity < 0 &&
      !confirmNegativeAdjust
    ) {
      setFeedback({
        type: 'error',
        message: 'Please confirm this negative stock adjustment before submitting.',
      });
      return;
    }

    submitLock.current = true;
    setIsSubmitting(true);
    setFeedback(null);

    const payload = {
      quantity: parsedQuantity,
      reason: trimmedReason,
      idempotency_key: idempotencyKeyRef.current,
    };

    try {
      const response =
        activeOperation === 'stock-in'
          ? await inventoryService.stockIn(productId, payload)
          : activeOperation === 'stock-out'
            ? await inventoryService.stockOut(productId, payload)
            : await inventoryService.adjustStock(productId, payload);

      setDetail({ status: 'success', inventory: response.data.inventory });
      setRecentTransactions((prev) => [
        response.data.transaction,
        ...prev.filter((tx) => tx.id !== response.data.transaction.id),
      ]);
      setQuantityInput('');
      setReasonInput('');
      setConfirmNegativeAdjust(false);
      idempotencyKeyRef.current = createIdempotencyKey(activeOperation);
      setFeedback({
        type: 'success',
        message: `${response.data.transaction.transaction_type} recorded (${response.data.transaction.reference_number}). Current stock is now ${response.data.inventory.current_stock}.`,
      });
    } catch (error) {
      const message = extractApiError(
        error,
        'Stock operation could not be completed.',
      );
      if (error instanceof ApiError && error.status >= 400 && error.status < 500) {
        idempotencyKeyRef.current = createIdempotencyKey(activeOperation);
      }
      setFeedback({ type: 'error', message });
    } finally {
      submitLock.current = false;
      setIsSubmitting(false);
    }
  };

  return (
    <section className="page" aria-labelledby="inventory-detail-heading">
      <div className="category-page__title">
        <div className="page-heading">
          <p className="eyebrow">Inventory Detail</p>
          <h2 id="inventory-detail-heading">
            {detail.status === 'success'
              ? detail.inventory.product.name
              : 'Product Inventory'}
          </h2>
        </div>
        <div className="category-row-actions">
          <Link className="button button--secondary" to="/inventory">
            Back to Inventory
          </Link>
          {productId && (
            <Link
              className="button button--secondary"
              to={`/inventory/transactions?product_id=${encodeURIComponent(productId)}`}
            >
              Full Transaction History
            </Link>
          )}
        </div>
      </div>

      {detail.status === 'loading' && (
        <p className="category-state" role="status">
          Loading inventory details...
        </p>
      )}

      {detail.status === 'error' && (
        <div className="category-state category-state--error" role="alert">
          <p>{detail.message}</p>
          <button
            className="button button--secondary"
            type="button"
            onClick={() => void loadData()}
          >
            Retry
          </button>
        </div>
      )}

      {detail.status === 'success' && (
        <>
          <div className="summary-grid">
            <div className="status-card">
              <div>
                <p className="status-label">SKU</p>
                <p className="status-value">{detail.inventory.product.sku}</p>
              </div>
            </div>
            <div className="status-card">
              <div>
                <p className="status-label">Current Stock</p>
                <p className="status-value" data-testid="current-stock">
                  {detail.inventory.current_stock}
                </p>
              </div>
            </div>
            <div className="status-card">
              <div>
                <p className="status-label">Product Status</p>
                <p className="status-value">
                  {detail.inventory.product.is_active ? 'Active' : 'Archived'}
                </p>
              </div>
            </div>
          </div>

          {(canStockInOut || canAdjust) && (
            <section className="panel-card" aria-labelledby="stock-op-heading">
              <h3 id="stock-op-heading">Record Stock Movement</h3>
              <div className="tab-strip" role="tablist" aria-label="Stock operations">
                {canStockInOut && (
                  <>
                    <button
                      type="button"
                      role="tab"
                      aria-selected={activeOperation === 'stock-in'}
                      className={`button ${activeOperation === 'stock-in' ? 'button--primary' : 'button--secondary'}`}
                      onClick={() => selectOperation('stock-in')}
                    >
                      Stock In
                    </button>
                    <button
                      type="button"
                      role="tab"
                      aria-selected={activeOperation === 'stock-out'}
                      className={`button ${activeOperation === 'stock-out' ? 'button--primary' : 'button--secondary'}`}
                      onClick={() => selectOperation('stock-out')}
                    >
                      Stock Out
                    </button>
                  </>
                )}
                {canAdjust && (
                  <button
                    type="button"
                    role="tab"
                    aria-selected={activeOperation === 'adjustment'}
                    className={`button ${activeOperation === 'adjustment' ? 'button--primary' : 'button--secondary'}`}
                    onClick={() => selectOperation('adjustment')}
                  >
                    Stock Adjustment
                  </button>
                )}
              </div>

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

              <form className="auth-form" onSubmit={handleOperationSubmit} noValidate>
                <div className="form-field">
                  <label htmlFor="inventory-quantity">
                    {activeOperation === 'adjustment'
                      ? 'Signed Quantity (e.g. +10 or -5)'
                      : 'Quantity (positive whole number)'}
                  </label>
                  <input
                    id="inventory-quantity"
                    name="quantity"
                    type="number"
                    step="1"
                    required
                    value={quantityInput}
                    onChange={(event) => {
                      setQuantityInput(event.target.value);
                      setConfirmNegativeAdjust(false);
                      setFeedback(null);
                    }}
                  />
                </div>

                <div className="form-field">
                  <label htmlFor="inventory-reason">Reason</label>
                  <textarea
                    id="inventory-reason"
                    name="reason"
                    maxLength={500}
                    required
                    value={reasonInput}
                    onChange={(event) => {
                      setReasonInput(event.target.value);
                      setFeedback(null);
                    }}
                  />
                </div>

                {activeOperation === 'adjustment' &&
                  /^-?\d+$/.test(quantityInput.trim()) &&
                  Number(quantityInput.trim()) < 0 && (
                    <label className="checkbox-field">
                      <input
                        type="checkbox"
                        checked={confirmNegativeAdjust}
                        onChange={(event) =>
                          setConfirmNegativeAdjust(event.target.checked)
                        }
                      />
                      <span>
                        Confirm stock deduction of {Math.abs(Number(quantityInput.trim()))} units
                      </span>
                    </label>
                  )}

                <div className="category-form__actions">
                  <button
                    className="button button--primary"
                    type="submit"
                    disabled={isSubmitting}
                  >
                    {isSubmitting
                      ? 'Submitting...'
                      : activeOperation === 'stock-in'
                        ? 'Submit Stock In'
                        : activeOperation === 'stock-out'
                          ? 'Submit Stock Out'
                          : 'Submit Stock Adjustment'}
                  </button>
                </div>
              </form>
            </section>
          )}

          <section className="page" aria-labelledby="recent-tx-heading">
            <h3 id="recent-tx-heading">Recent Transactions</h3>
            {recentTransactions.length === 0 ? (
              <p className="category-state">No transactions recorded for this product yet.</p>
            ) : (
              <div className="category-table-wrap">
                <table className="category-table">
                  <thead>
                    <tr>
                      <th scope="col">Reference</th>
                      <th scope="col">Type</th>
                      <th scope="col">Direction</th>
                      <th scope="col">Quantity</th>
                      <th scope="col">Reason</th>
                      <th scope="col">Performed By</th>
                      <th scope="col">Date (UTC)</th>
                    </tr>
                  </thead>
                  <tbody>
                    {recentTransactions.map((tx) => (
                      <tr key={tx.id}>
                        <th scope="row">{tx.reference_number}</th>
                        <td>{tx.transaction_type}</td>
                        <td>{tx.movement_direction}</td>
                        <td>{tx.quantity}</td>
                        <td>{tx.reason ?? '—'}</td>
                        <td>{tx.performed_by?.name ?? 'System'}</td>
                        <td>{tx.created_at}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </section>
        </>
      )}
    </section>
  );
}

export default InventoryDetailPage;
