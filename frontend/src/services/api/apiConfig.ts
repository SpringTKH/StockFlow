import { ApiError } from './apiError';

const API_BASE_URL = import.meta.env.VITE_API_BASE_URL?.replace(/\/+$/, '');

export function getApiBaseUrl(): string {
  if (!API_BASE_URL) {
    throw new ApiError({
      message: 'VITE_API_BASE_URL is not configured.',
      status: 0,
    });
  }

  return API_BASE_URL;
}

export function getBackendOrigin(): string {
  try {
    const url = new URL(getApiBaseUrl());

    if (url.protocol !== 'http:' && url.protocol !== 'https:') {
      throw new TypeError('The API URL must use HTTP or HTTPS.');
    }

    return url.origin;
  } catch (error) {
    if (error instanceof ApiError) {
      throw error;
    }

    throw new ApiError({
      message: 'VITE_API_BASE_URL must be an absolute HTTP(S) URL.',
      status: 0,
    });
  }
}
