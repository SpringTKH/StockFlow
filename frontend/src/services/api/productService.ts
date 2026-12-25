import { apiClient } from './apiClient';
import { getApiBaseUrl } from './apiConfig';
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

const MANAGED_PRODUCT_IMAGE_KEY_PATTERN =
  /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\.(?:jpg|png|webp)$/;

export function isManagedProductImageKey(
  imageReference: string | null | undefined,
): imageReference is string {
  return (
    typeof imageReference === 'string' &&
    MANAGED_PRODUCT_IMAGE_KEY_PATTERN.test(imageReference)
  );
}

export function getProductImageUrl(
  id: ProductId,
  imageReference: string,
): string {
  return `${getApiBaseUrl()}/products/${encodeURIComponent(id)}/image?v=${encodeURIComponent(imageReference)}`;
}

export function uploadProductImage(
  id: ProductId,
  file: File,
): Promise<ProductResponse<AdminManagerProduct>> {
  const formData = new FormData();
  formData.append('image', file);

  return apiClient.post<ProductResponse<AdminManagerProduct>>(
    `/products/${encodeURIComponent(id)}/image`,
    formData,
  );
}

export function deleteProductImage(
  id: ProductId,
): Promise<ProductResponse<AdminManagerProduct>> {
  return apiClient.delete<ProductResponse<AdminManagerProduct>>(
    `/products/${encodeURIComponent(id)}/image`,
  );
}
