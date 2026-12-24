import { apiClient } from './apiClient';
import type {
  SavedAddressListResponse,
  SavedAddressPayload,
  SavedAddressResponse,
} from './addressTypes';

export const addressService = {
  listAddresses(): Promise<SavedAddressListResponse> {
    return apiClient.get<SavedAddressListResponse>('/saved-addresses');
  },

  createAddress(payload: SavedAddressPayload): Promise<SavedAddressResponse> {
    return apiClient.post<SavedAddressResponse>('/saved-addresses', payload);
  },

  updateAddress(
    addressId: string,
    payload: SavedAddressPayload,
  ): Promise<SavedAddressResponse> {
    return apiClient.put<SavedAddressResponse>(
      `/saved-addresses/${encodeURIComponent(addressId)}`,
      payload,
    );
  },

  setDefaultAddress(addressId: string): Promise<SavedAddressResponse> {
    return apiClient.patch<SavedAddressResponse>(
      `/saved-addresses/${encodeURIComponent(addressId)}/default`,
    );
  },

  deleteAddress(addressId: string): Promise<null> {
    return apiClient.delete<null>(
      `/saved-addresses/${encodeURIComponent(addressId)}`,
    );
  },
};
