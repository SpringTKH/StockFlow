import { apiClient } from './apiClient';
import type {
  InventoryDetailResponse,
  InventoryListResponse,
  InventoryTransactionFilters,
  InventoryTransactionListResponse,
  ReverseTransactionRequest,
  ReverseTransactionResponse,
  StockOperationRequest,
  StockOperationResponse,
} from './inventoryTypes';

function buildQuery(params: Record<string, string | number | undefined>): string {
  const searchParams = new URLSearchParams();

  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined && String(value).trim() !== '') {
      searchParams.set(key, String(value).trim());
    }
  }

  const query = searchParams.toString();
  return query ? `?${query}` : '';
}

export const inventoryService = {
  listInventory(params?: {
    page?: number;
    per_page?: number;
  }): Promise<InventoryListResponse> {
    const query = buildQuery({
      page: params?.page,
      per_page: params?.per_page,
    });
    return apiClient.get<InventoryListResponse>(`/inventory${query}`);
  },

  getInventory(productId: string): Promise<InventoryDetailResponse> {
    return apiClient.get<InventoryDetailResponse>(
      `/inventory/${encodeURIComponent(productId)}`,
    );
  },

  stockIn(
    productId: string,
    payload: StockOperationRequest,
  ): Promise<StockOperationResponse> {
    return apiClient.post<StockOperationResponse>(
      `/inventory/${encodeURIComponent(productId)}/stock-in`,
      payload,
    );
  },

  stockOut(
    productId: string,
    payload: StockOperationRequest,
  ): Promise<StockOperationResponse> {
    return apiClient.post<StockOperationResponse>(
      `/inventory/${encodeURIComponent(productId)}/stock-out`,
      payload,
    );
  },

  adjustStock(
    productId: string,
    payload: StockOperationRequest,
  ): Promise<StockOperationResponse> {
    return apiClient.post<StockOperationResponse>(
      `/inventory/${encodeURIComponent(productId)}/adjustments`,
      payload,
    );
  },

  listTransactions(
    filters?: InventoryTransactionFilters,
  ): Promise<InventoryTransactionListResponse> {
    const query = buildQuery({
      product_id: filters?.product_id,
      transaction_type: filters?.transaction_type || undefined,
      movement_direction: filters?.movement_direction || undefined,
      reference_number: filters?.reference_number,
      date_from: filters?.date_from,
      date_to: filters?.date_to,
      page: filters?.page,
      per_page: filters?.per_page,
    });
    return apiClient.get<InventoryTransactionListResponse>(
      `/inventory/transactions${query}`,
    );
  },

  reverseTransaction(
    transactionId: string,
    payload: ReverseTransactionRequest,
  ): Promise<ReverseTransactionResponse> {
    return apiClient.post<ReverseTransactionResponse>(
      `/inventory/transactions/${encodeURIComponent(transactionId)}/reverse`,
      payload,
    );
  },
};
