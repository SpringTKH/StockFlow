import { apiClient } from './apiClient';
import type {
  CheckoutRequestPayload,
  OrderDetailResponse,
  OrderListResponse,
  OrderTargetStatus,
  StaffOrderFulfilmentResponse,
} from './orderTypes';

export const orderService = {
  listOrders(params?: {
    page?: number;
    per_page?: number;
  }): Promise<OrderListResponse> {
    const searchParams = new URLSearchParams();
    if (params?.page !== undefined) {
      searchParams.set('page', String(params.page));
    }
    if (params?.per_page !== undefined) {
      searchParams.set('per_page', String(params.per_page));
    }
    const query = searchParams.toString();
    return apiClient.get<OrderListResponse>(`/orders${query ? `?${query}` : ''}`);
  },

  getOrder(orderId: string): Promise<OrderDetailResponse> {
    return apiClient.get<OrderDetailResponse>(
      `/orders/${encodeURIComponent(orderId)}`,
    );
  },

  getStaffFulfilment(orderId: string): Promise<StaffOrderFulfilmentResponse> {
    return apiClient.get<StaffOrderFulfilmentResponse>(
      `/staff/orders/${encodeURIComponent(orderId)}/fulfilment`,
    );
  },

  updateOrderStatus(
    orderId: string,
    status: OrderTargetStatus,
  ): Promise<OrderDetailResponse> {
    return apiClient.patch<OrderDetailResponse>(
      `/orders/${encodeURIComponent(orderId)}/status`,
      { status },
    );
  },

  cancelOrder(
    orderId: string,
    cancellationReason: string,
  ): Promise<OrderDetailResponse> {
    return apiClient.post<OrderDetailResponse>(
      `/orders/${encodeURIComponent(orderId)}/cancel`,
      { cancellation_reason: cancellationReason },
    );
  },

  checkout(payload: CheckoutRequestPayload): Promise<OrderDetailResponse> {
    return apiClient.post<OrderDetailResponse>('/orders/checkout', payload);
  },
};
