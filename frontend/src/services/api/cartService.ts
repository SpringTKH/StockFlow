import { apiClient } from './apiClient';
import type { CartResponse } from './cartTypes';

export const cartService = {
  getCart(): Promise<CartResponse> {
    return apiClient.get<CartResponse>('/cart');
  },

  addItem(productId: string, quantity: number): Promise<CartResponse> {
    return apiClient.post<CartResponse>('/cart/items', {
      product_id: productId,
      quantity,
    });
  },

  updateItem(cartItemId: string, quantity: number): Promise<CartResponse> {
    return apiClient.patch<CartResponse>(
      `/cart/items/${encodeURIComponent(cartItemId)}`,
      { quantity },
    );
  },

  removeItem(cartItemId: string): Promise<null> {
    return apiClient.delete<null>(
      `/cart/items/${encodeURIComponent(cartItemId)}`,
    );
  },

  clearCart(): Promise<null> {
    return apiClient.delete<null>('/cart/items');
  },
};
