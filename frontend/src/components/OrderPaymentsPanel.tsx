import { useCallback, useEffect, useRef, useState } from 'react';
import { ApiError } from '../services/api/apiError';
import { createIdempotencyKey } from '../services/api/idempotency';
import type { OrderPaymentStatus, OrderStatus } from '../services/api/orderTypes';
import { paymentService } from '../services/api/paymentService';
import {
  PAYMENT_METHODS,
  SIMULATED_FAILURE_REASONS,
  type PaymentAttempt,
  type PaymentMethod,
  type SimulatedFailureReason,
} from '../services/api/paymentTypes';

type OrderPaymentsPanelProps = {
  orderId: string;
  orderStatus: OrderStatus;
  paymentStatus: OrderPaymentStatus;
  canSimulate: boolean;
  onPaymentStateChanged: () => void;
};

const METHOD_LABELS: Record<PaymentMethod, string> = {
  card: 'Card',
  bank_transfer: 'Bank Transfer',
  e_wallet: 'E-Wallet',
};

const FAILURE_REASON_LABELS: Record<SimulatedFailureReason, string> = {
  simulated_failure: 'Simulated Failure (Default)',
  insufficient_funds: 'Insufficient Funds',
  card_declined: 'Card Declined',
  payment_gateway_timeout: 'Payment Gateway Timeout',
};

function getPaymentError(error: unknown, fallback: string): string {
  if (error instanceof ApiError) {
    if (error.code === 'ORDER_PAYMENT_EXPIRED') {
      return 'The 24-hour payment window for this order has expired.';
    }
    if (error.code === 'ORDER_NOT_PAYABLE') {
      return 'This order is no longer eligible for payment.';
    }
    if (error.code === 'PENDING_PAYMENT_EXISTS') {
      return 'A pending payment attempt already exists for this order.';
    }
    if (error.code === 'PAYMENT_ATTEMPT_FINALIZED') {
      return 'This payment attempt has already been finalized.';
    }
    return error.message;
  }

  return fallback;
}

function OrderPaymentsPanel({
  orderId,
  orderStatus,
  paymentStatus,
  canSimulate,
  onPaymentStateChanged,
}: OrderPaymentsPanelProps) {
  const [attempts, setAttempts] = useState<PaymentAttempt[]>([]);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [selectedMethod, setSelectedMethod] = useState<PaymentMethod>('card');
  const [selectedFailureReason, setSelectedFailureReason] =
    useState<SimulatedFailureReason>('simulated_failure');
  const [busyAction, setBusyAction] = useState<string | null>(null);
  const [feedback, setFeedback] = useState<{
    type: 'success' | 'info' | 'error';
    message: string;
  } | null>(null);

  const actionLock = useRef(false);
  const createKeyRef = useRef<string>(createIdempotencyKey(`pay-${orderId}`));

  const loadAttempts = useCallback(async () => {
    setLoading(true);
    setLoadError(null);
    try {
      const response = await paymentService.listPaymentAttempts(orderId);
      setAttempts(response.data);
    } catch (error) {
      setLoadError(getPaymentError(error, 'Payment attempts could not be loaded.'));
    } finally {
      setLoading(false);
    }
  }, [orderId]);

  useEffect(() => {
    createKeyRef.current = createIdempotencyKey(`pay-${orderId}`);
    let active = true;

    paymentService
      .listPaymentAttempts(orderId)
      .then((response) => {
        if (active) {
          setAttempts(response.data);
          setLoadError(null);
        }
      })
      .catch((error) => {
        if (active) {
          setLoadError(
            getPaymentError(error, 'Payment attempts could not be loaded.'),
          );
        }
      })
      .finally(() => {
        if (active) {
          setLoading(false);
        }
      });

    return () => {
      active = false;
    };
  }, [orderId]);

  const activePendingAttempt = attempts.find(
    (attempt) => attempt.attempt_status === 'Pending',
  );
  const canCreateNewAttempt =
    canSimulate &&
    orderStatus === 'Pending' &&
    paymentStatus !== 'Paid' &&
    !activePendingAttempt;

  const handleCreateAttempt = async () => {
    if (actionLock.current) {
      return;
    }

    actionLock.current = true;
    setBusyAction('create');
    setFeedback(null);

    try {
      const response = await paymentService.createPaymentAttempt(orderId, {
        method: selectedMethod,
        idempotency_key: createKeyRef.current,
      });
      createKeyRef.current = createIdempotencyKey(`pay-${orderId}`);
      setFeedback({
        type: 'info',
        message: `Payment attempt #${response.data.attempt_number} created (${METHOD_LABELS[response.data.method]}). Choose a simulation outcome below.`,
      });
      await loadAttempts();
      onPaymentStateChanged();
    } catch (error) {
      if (error instanceof ApiError && error.status >= 400 && error.status < 500) {
        createKeyRef.current = createIdempotencyKey(`pay-${orderId}`);
      }
      setFeedback({
        type: 'error',
        message: getPaymentError(error, 'Could not start a payment attempt.'),
      });
    } finally {
      actionLock.current = false;
      setBusyAction(null);
    }
  };

  const handleSimulateSuccess = async (attemptId: string) => {
    if (actionLock.current) {
      return;
    }

    actionLock.current = true;
    setBusyAction(`success-${attemptId}`);
    setFeedback(null);

    try {
      const response = await paymentService.simulateSuccess(orderId, attemptId);
      if (response.meta?.finalization_status === 'pending_finalization') {
        setFeedback({
          type: 'info',
          message:
            'Payment confirmation was recorded and is awaiting finalization. You may refresh shortly or retry finalization.',
        });
      } else {
        setFeedback({
          type: 'success',
          message: 'Payment finalized as Paid.',
        });
      }
      await loadAttempts();
      onPaymentStateChanged();
    } catch (error) {
      setFeedback({
        type: 'error',
        message: getPaymentError(error, 'Payment success simulation failed.'),
      });
      await loadAttempts();
      onPaymentStateChanged();
    } finally {
      actionLock.current = false;
      setBusyAction(null);
    }
  };

  const handleSimulateFailure = async (attemptId: string) => {
    if (actionLock.current) {
      return;
    }

    actionLock.current = true;
    setBusyAction(`failure-${attemptId}`);
    setFeedback(null);

    try {
      const response = await paymentService.simulateFailure(
        orderId,
        attemptId,
        selectedFailureReason,
      );
      setFeedback({
        type: 'info',
        message: `Payment attempt #${response.data.attempt_number} marked Failed (${response.data.failure_reason ?? 'simulated_failure'}). You can retry while within the 24-hour payment window.`,
      });
      await loadAttempts();
      onPaymentStateChanged();
    } catch (error) {
      setFeedback({
        type: 'error',
        message: getPaymentError(error, 'Payment failure simulation could not be completed.'),
      });
      await loadAttempts();
      onPaymentStateChanged();
    } finally {
      actionLock.current = false;
      setBusyAction(null);
    }
  };

  return (
    <section className="panel-card" aria-labelledby="payment-attempts-heading">
      <div className="category-page__title">
        <div>
          <h3 id="payment-attempts-heading">Payment Attempts</h3>
          <p className="page-description">
            Simulated payment history for this order. No real money transfer is performed.
          </p>
        </div>
        <button
          className="button button--secondary"
          type="button"
          disabled={loading}
          onClick={() => void loadAttempts()}
        >
          Refresh
        </button>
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

      {canCreateNewAttempt && (
        <div className="payment-controls">
          <div className="form-field">
            <label htmlFor="payment-method-select">Payment Method</label>
            <select
              id="payment-method-select"
              value={selectedMethod}
              onChange={(event) =>
                setSelectedMethod(event.target.value as PaymentMethod)
              }
              disabled={busyAction !== null}
            >
              {PAYMENT_METHODS.map((method) => (
                <option key={method} value={method}>
                  {METHOD_LABELS[method]}
                </option>
              ))}
            </select>
          </div>
          <button
            className="button button--primary"
            type="button"
            disabled={busyAction !== null}
            onClick={() => void handleCreateAttempt()}
          >
            {busyAction === 'create' ? 'Starting Attempt...' : 'Start Payment Attempt'}
          </button>
        </div>
      )}

      {canSimulate && activePendingAttempt && (
        <div className="payment-simulation-box">
          <p className="status-label">
            Active Pending Attempt #{activePendingAttempt.attempt_number} (
            {METHOD_LABELS[activePendingAttempt.method]})
          </p>
          {activePendingAttempt.success_confirmed_at !== null && (
            <p className="page-description">
              Payment confirmation is recorded and awaiting finalization.
            </p>
          )}
          <div className="payment-controls">
            <button
              className="button button--primary"
              type="button"
              disabled={busyAction !== null}
              onClick={() => void handleSimulateSuccess(activePendingAttempt.id)}
            >
              {busyAction === `success-${activePendingAttempt.id}`
                ? 'Processing...'
                : activePendingAttempt.success_confirmed_at !== null
                  ? 'Finalize Payment'
                  : 'Simulate Success'}
            </button>

            {activePendingAttempt.success_confirmed_at === null && (
              <>
                <div className="form-field">
                  <label htmlFor="failure-reason-select">Failure Reason</label>
                  <select
                    id="failure-reason-select"
                    value={selectedFailureReason}
                    onChange={(event) =>
                      setSelectedFailureReason(
                        event.target.value as SimulatedFailureReason,
                      )
                    }
                    disabled={busyAction !== null}
                  >
                    {SIMULATED_FAILURE_REASONS.map((reason) => (
                      <option key={reason} value={reason}>
                        {FAILURE_REASON_LABELS[reason]}
                      </option>
                    ))}
                  </select>
                </div>
                <button
                  className="button button--secondary"
                  type="button"
                  disabled={busyAction !== null}
                  onClick={() => void handleSimulateFailure(activePendingAttempt.id)}
                >
                  {busyAction === `failure-${activePendingAttempt.id}`
                    ? 'Processing...'
                    : 'Simulate Failure'}
                </button>
              </>
            )}
          </div>
        </div>
      )}

      {loading && (
        <p className="category-state" role="status">
          Loading payment attempts...
        </p>
      )}

      {loadError && (
        <div className="category-state category-state--error" role="alert">
          <p>{loadError}</p>
        </div>
      )}

      {!loading && !loadError && attempts.length === 0 && (
        <p className="category-state">No payment attempts have been recorded for this order.</p>
      )}

      {!loading && !loadError && attempts.length > 0 && (
        <div className="category-table-wrap">
          <table className="category-table">
            <thead>
              <tr>
                <th scope="col">#</th>
                <th scope="col">Method</th>
                <th scope="col">Status</th>
                <th scope="col">Failure Reason</th>
                <th scope="col">Confirmed At (UTC)</th>
                <th scope="col">Attempted At (UTC)</th>
              </tr>
            </thead>
            <tbody>
              {attempts.map((attempt) => (
                <tr key={attempt.id}>
                  <th scope="row">{attempt.attempt_number}</th>
                  <td>{METHOD_LABELS[attempt.method] ?? attempt.method}</td>
                  <td>
                    <span
                      className={`status-badge${attempt.attempt_status === 'Paid' ? ' status-badge--success' : attempt.attempt_status === 'Failed' ? ' status-badge--danger' : ''}`}
                    >
                      {attempt.attempt_status}
                    </span>
                  </td>
                  <td>{attempt.failure_reason ?? '—'}</td>
                  <td>{attempt.success_confirmed_at ?? '—'}</td>
                  <td>{attempt.attempted_at}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  );
}

export default OrderPaymentsPanel;
