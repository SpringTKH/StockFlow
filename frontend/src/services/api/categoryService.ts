import { apiClient } from './apiClient';
import type {
  CategoryInput,
  CategoryListResponse,
  CategoryResponse,
} from './categoryTypes';

export function getCategories(): Promise<CategoryListResponse> {
  return apiClient.get<CategoryListResponse>('/categories');
}

export function getCategory(id: number): Promise<CategoryResponse> {
  return apiClient.get<CategoryResponse>(`/categories/${id}`);
}

export function createCategory(data: CategoryInput): Promise<CategoryResponse> {
  return apiClient.post<CategoryResponse>('/categories', data);
}

export function updateCategory(
  id: number,
  data: CategoryInput,
): Promise<CategoryResponse> {
  return apiClient.put<CategoryResponse>(`/categories/${id}`, data);
}

export function archiveCategory(id: number): Promise<CategoryResponse> {
  return apiClient.patch<CategoryResponse>(`/categories/${id}/archive`);
}

export function reactivateCategory(id: number): Promise<CategoryResponse> {
  return apiClient.patch<CategoryResponse>(`/categories/${id}/reactivate`);
}
