import { ApiError } from './apiError';

export function normalizeApiBaseUrl(rawValue: string | undefined): string {
  const trimmed = rawValue?.trim();

  if (!trimmed) {
    throw new ApiError({
      message: 'VITE_API_BASE_URL is not configured.',
      status: 0,
    });
  }

  if (trimmed.startsWith('/')) {
    if (
      trimmed.startsWith('//') ||
      trimmed.includes('\\') ||
      trimmed.includes('?') ||
      trimmed.includes('#') ||
      /\s/.test(trimmed)
    ) {
      throw new ApiError({
        message:
          'VITE_API_BASE_URL must be a valid relative path (such as /api) or an absolute HTTP(S) URL.',
        status: 0,
      });
    }

    const stripped = trimmed.replace(/\/+$/, '');
    if (!stripped) {
      throw new ApiError({
        message:
          'VITE_API_BASE_URL must be a valid relative path (such as /api) or an absolute HTTP(S) URL.',
        status: 0,
      });
    }

    return stripped;
  }

  try {
    const url = new URL(trimmed);

    if (url.protocol !== 'http:' && url.protocol !== 'https:') {
      throw new TypeError('The API URL must use HTTP or HTTPS.');
    }

    if (url.search || url.hash) {
      throw new TypeError('The API URL must not include query parameters or fragments.');
    }

    return trimmed.replace(/\/+$/, '');
  } catch (error) {
    if (error instanceof ApiError) {
      throw error;
    }

    throw new ApiError({
      message:
        'VITE_API_BASE_URL must be a valid relative path (such as /api) or an absolute HTTP(S) URL.',
      status: 0,
    });
  }
}

export function resolveBackendOrigin(baseUrl: string): string {
  const normalized = normalizeApiBaseUrl(baseUrl);

  if (normalized.startsWith('/')) {
    return '';
  }

  return new URL(normalized).origin;
}

const RAW_API_BASE_URL = import.meta.env.VITE_API_BASE_URL;

export function getApiBaseUrl(): string {
  return normalizeApiBaseUrl(RAW_API_BASE_URL);
}

export function getBackendOrigin(): string {
  return resolveBackendOrigin(getApiBaseUrl());
}

export function getCsrfCookieUrl(): string {
  const origin = getBackendOrigin();
  return origin ? `${origin}/sanctum/csrf-cookie` : '/sanctum/csrf-cookie';
}
