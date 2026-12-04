import { apiClient } from './apiClient';
import type {
  AdminManagerProduct,
  ProductCreatePayload,
  ProductId,
  ProductLifecycleResponse,
  ProductListQuery,
  ProductListResponse,
  ProductPriceCollectionResponse,
  ProductPriceCurrency,
  ProductPriceMutationResponse,
  ProductPriceUpdatePayload,
  ProductResponse,
  ProductUpdatePayload,
} from './productTypes';

export function getProducts(
  query: ProductListQuery = {},
): Promise<ProductListResponse> {
  const searchParams = new URLSearchParams();
  if (query.page !== undefined) {
    searchParams.set('page', String(query.page));
  }
  if (query.per_page !== undefined) {
    searchParams.set('per_page', String(query.per_page));
  }
  const search = searchParams.toString();

  return apiClient.get<ProductListResponse>(
    `/products${search ? `?${search}` : ''}`,
  );
}

export function getProduct(id: ProductId): Promise<ProductResponse> {
  return apiClient.get<ProductResponse>(`/products/${encodeURIComponent(id)}`);
}

export function createProduct(
  data: ProductCreatePayload,
): Promise<ProductResponse<AdminManagerProduct>> {
  return apiClient.post<ProductResponse<AdminManagerProduct>>(
    '/products',
    data,
  );
}

export function updateProduct(
  id: ProductId,
  data: ProductUpdatePayload,
): Promise<ProductResponse<AdminManagerProduct>> {
  return apiClient.put<ProductResponse<AdminManagerProduct>>(
    `/products/${encodeURIComponent(id)}`,
    data,
  );
}

export function archiveProduct(
  id: ProductId,
): Promise<ProductLifecycleResponse> {
  return apiClient.patch<ProductLifecycleResponse>(
    `/products/${encodeURIComponent(id)}/archive`,
  );
}

export function reactivateProduct(
  id: ProductId,
): Promise<ProductLifecycleResponse> {
  return apiClient.patch<ProductLifecycleResponse>(
    `/products/${encodeURIComponent(id)}/reactivate`,
  );
}

export function getProductPrices(
  id: ProductId,
): Promise<ProductPriceCollectionResponse> {
  return apiClient.get<ProductPriceCollectionResponse>(
    `/products/${encodeURIComponent(id)}/prices`,
  );
}

export function updateProductPrice(
  id: ProductId,
  currency: ProductPriceCurrency,
  data: ProductPriceUpdatePayload,
): Promise<ProductPriceMutationResponse> {
  return apiClient.put<ProductPriceMutationResponse>(
    `/products/${encodeURIComponent(id)}/prices/${encodeURIComponent(currency)}`,
    data,
  );
}
