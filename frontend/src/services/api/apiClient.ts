import { ApiError, type BackendErrorDetails } from './apiError';
import { getApiBaseUrl } from './apiConfig';
import { getXsrfToken, initializeCsrf } from './csrf';

type ApiRequestOptions = Omit<RequestInit, 'body'> & {
  body?: unknown;
};

function normalizeUrl(path: string): string {
  return `${getApiBaseUrl()}${path.startsWith('/') ? path : `/${path}`}`;
}

async function parseResponse(response: Response): Promise<unknown> {
  const text = await response.text();

  if (!text) {
    return null;
  }

  try {
    return JSON.parse(text) as unknown;
  } catch {
    return text;
  }
}

function headersFor(
  body: unknown,
  headers?: HeadersInit,
  xsrfToken?: string,
): Headers {
  const headersObject = new Headers(headers);
  headersObject.set('Accept', 'application/json');

  if (body !== undefined) {
    headersObject.set('Content-Type', 'application/json');
  }

  if (xsrfToken && !headersObject.has('X-XSRF-TOKEN')) {
    headersObject.set('X-XSRF-TOKEN', xsrfToken);
  }

  return headersObject;
}

function isStateChangingMethod(method: string): boolean {
  return ['POST', 'PUT', 'PATCH', 'DELETE'].includes(method.toUpperCase());
}

async function request<T>(
  method: string,
  path: string,
  options: ApiRequestOptions = {},
): Promise<T> {
  const { body, headers, ...requestOptions } = options;
  let xsrfToken: string | undefined;

  if (isStateChangingMethod(method)) {
    await initializeCsrf();
    xsrfToken = getXsrfToken();
  }

  let response: Response;

  try {
    response = await fetch(normalizeUrl(path), {
      ...requestOptions,
      method,
      credentials: 'include',
      headers: headersFor(body, headers, xsrfToken),
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch (error) {
    if (error instanceof ApiError) {
      throw error;
    }

    throw new ApiError({
      status: 0,
      message:
        error instanceof Error
          ? `Unable to reach the API: ${error.message}`
          : 'Unable to reach the API.',
    });
  }

  const payload = await parseResponse(response);

  if (!response.ok) {
    const details =
      typeof payload === 'object' &&
      payload !== null &&
      'error' in payload &&
      typeof payload.error === 'object' &&
      payload.error !== null
        ? (payload as { error: BackendErrorDetails }).error
        : undefined;

    throw new ApiError({
      status: response.status,
      code: details?.code,
      details,
      message:
        details?.message ??
        (typeof payload === 'string' && payload
          ? payload
          : 'The API request failed.'),
    });
  }

  return payload as T;
}

export const apiClient = {
  get<T>(path: string, options?: ApiRequestOptions): Promise<T> {
    return request<T>('GET', path, options);
  },
  post<T>(path: string, body?: unknown, options?: ApiRequestOptions): Promise<T> {
    return request<T>('POST', path, { ...options, body });
  },
  put<T>(path: string, body?: unknown, options?: ApiRequestOptions): Promise<T> {
    return request<T>('PUT', path, { ...options, body });
  },
  patch<T>(path: string, body?: unknown, options?: ApiRequestOptions): Promise<T> {
    return request<T>('PATCH', path, { ...options, body });
  },
  delete<T>(path: string, options?: ApiRequestOptions): Promise<T> {
    return request<T>('DELETE', path, options);
  },
};
