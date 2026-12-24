import { apiClient } from './apiClient';
import type {
  CreatePaymentAttemptPayload,
  PaymentAttemptListResponse,
  PaymentAttemptResponse,
  PaymentSuccessResponse,
  SimulatedFailureReason,
} from './paymentTypes';

export const paymentService = {
  listPaymentAttempts(orderId: string): Promise<PaymentAttemptListResponse> {
    return apiClient.get<PaymentAttemptListResponse>(
      `/orders/${encodeURIComponent(orderId)}/payments`,
    );
  },

  createPaymentAttempt(
    orderId: string,
    payload: CreatePaymentAttemptPayload,
  ): Promise<PaymentAttemptResponse> {
    return apiClient.post<PaymentAttemptResponse>(
      `/orders/${encodeURIComponent(orderId)}/payments`,
      payload,
    );
  },

  simulateSuccess(
    orderId: string,
    attemptId: string,
  ): Promise<PaymentSuccessResponse> {
    return apiClient.post<PaymentSuccessResponse>(
      `/orders/${encodeURIComponent(orderId)}/payments/${encodeURIComponent(attemptId)}/simulate-success`,
    );
  },

  simulateFailure(
    orderId: string,
    attemptId: string,
    failureReason?: SimulatedFailureReason,
  ): Promise<PaymentAttemptResponse> {
    const body = failureReason ? { failure_reason: failureReason } : undefined;
    return apiClient.post<PaymentAttemptResponse>(
      `/orders/${encodeURIComponent(orderId)}/payments/${encodeURIComponent(attemptId)}/simulate-failure`,
      body,
    );
  },
};
