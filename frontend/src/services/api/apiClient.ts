import { ApiError, type BackendErrorDetails } from './apiError';
import { getApiBaseUrl } from './apiConfig';
import { getXsrfToken, initializeCsrf, refreshCsrf } from './csrf';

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

function parseRetryAfterSeconds(headerValue: string | null): number | undefined {
  if (!headerValue) {
    return undefined;
  }

  const trimmed = headerValue.trim();

  if (!/^\d+$/.test(trimmed)) {
    return undefined;
  }

  const seconds = Number(trimmed);
  return Number.isSafeInteger(seconds) ? seconds : undefined;
}

function headersFor(
  hasJsonBody: boolean,
  headers?: HeadersInit,
  xsrfToken?: string,
): Headers {
  const headersObject = new Headers(headers);
  headersObject.set('Accept', 'application/json');

  if (hasJsonBody) {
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

async function sendRequest(
  method: string,
  url: string,
  serializedBody: BodyInit | undefined,
  isJsonBody: boolean,
  headers: HeadersInit | undefined,
  requestOptions: Omit<RequestInit, 'body' | 'headers'>,
  xsrfToken: string | undefined,
): Promise<Response> {
  try {
    return await fetch(url, {
      ...requestOptions,
      method,
      credentials: 'include',
      headers: headersFor(isJsonBody, headers, xsrfToken),
      body: serializedBody,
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
}

async function request<T>(
  method: string,
  path: string,
  options: ApiRequestOptions = {},
): Promise<T> {
  const { body, headers, ...requestOptions } = options;
  const stateChanging = isStateChangingMethod(method);
  const url = normalizeUrl(path);
  const isFormData = typeof FormData !== 'undefined' && body instanceof FormData;
  const isJsonBody = body !== undefined && !isFormData;
  const serializedBody: BodyInit | undefined =
    body === undefined ? undefined : isFormData ? body : JSON.stringify(body);
  let xsrfToken: string | undefined;

  if (stateChanging) {
    await initializeCsrf();
    xsrfToken = getXsrfToken();
  }

  let response = await sendRequest(
    method,
    url,
    serializedBody,
    isJsonBody,
    headers,
    requestOptions,
    xsrfToken,
  );

  if (stateChanging && response.status === 419) {
    await refreshCsrf();
    xsrfToken = getXsrfToken();
    response = await sendRequest(
      method,
      url,
      serializedBody,
      isJsonBody,
      headers,
      requestOptions,
      xsrfToken,
    );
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
      retryAfterSeconds: parseRetryAfterSeconds(
        response.headers.get('Retry-After'),
      ),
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
