export const PAYMENT_METHODS = ['card', 'bank_transfer', 'e_wallet'] as const;

export type PaymentMethod = (typeof PAYMENT_METHODS)[number];

export const SIMULATED_FAILURE_REASONS = [
  'simulated_failure',
  'insufficient_funds',
  'card_declined',
  'payment_gateway_timeout',
] as const;

export type SimulatedFailureReason = (typeof SIMULATED_FAILURE_REASONS)[number];

export type PaymentAttemptStatus = 'Pending' | 'Paid' | 'Failed';

export type PaymentAttempt = {
  id: string;
  order_id: string;
  attempt_number: number;
  method: PaymentMethod;
  attempt_status: PaymentAttemptStatus;
  attempted_at: string;
  success_confirmed_at: string | null;
  failure_reason: string | null;
};

export type PaymentAttemptListResponse = {
  data: PaymentAttempt[];
};

export type PaymentAttemptResponse = {
  data: PaymentAttempt;
};

export type PaymentSuccessResponse = {
  data: PaymentAttempt;
  meta: {
    finalization_status: 'finalized' | 'pending_finalization';
  };
};

export type CreatePaymentAttemptPayload = {
  method: PaymentMethod;
  idempotency_key: string;
};
