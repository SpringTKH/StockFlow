import { ApiError } from './apiError';
import { getBackendOrigin } from './apiConfig';

let csrfInitialization: Promise<void> | undefined;

function encodedXsrfCookie(): string | undefined {
  if (typeof document === 'undefined') {
    return undefined;
  }

  for (const cookie of document.cookie.split(';')) {
    const separatorIndex = cookie.indexOf('=');

    if (separatorIndex === -1) {
      continue;
    }

    const name = cookie.slice(0, separatorIndex).trim();

    if (name === 'XSRF-TOKEN') {
      return cookie.slice(separatorIndex + 1);
    }
  }

  return undefined;
}

export function getXsrfToken(): string {
  const encodedToken = encodedXsrfCookie();

  if (!encodedToken) {
    throw new ApiError({
      message: 'The XSRF-TOKEN cookie is missing.',
      status: 0,
    });
  }

  try {
    return decodeURIComponent(encodedToken);
  } catch {
    throw new ApiError({
      message: 'The XSRF-TOKEN cookie could not be decoded.',
      status: 0,
    });
  }
}

async function requestCsrfCookie(): Promise<void> {
  let response: Response;

  try {
    response = await fetch(`${getBackendOrigin()}/sanctum/csrf-cookie`, {
      method: 'GET',
      credentials: 'include',
      headers: {
        Accept: 'application/json',
      },
    });
  } catch (error) {
    throw new ApiError({
      message:
        error instanceof Error
          ? `Unable to initialize CSRF protection: ${error.message}`
          : 'Unable to initialize CSRF protection.',
      status: 0,
    });
  }

  if (!response.ok) {
    throw new ApiError({
      message: `CSRF initialization failed with HTTP ${response.status}.`,
      status: response.status,
    });
  }

  getXsrfToken();
}

function startCsrfRequest(): Promise<void> {
  if (csrfInitialization) {
    return csrfInitialization;
  }

  const initialization = requestCsrfCookie();
  csrfInitialization = initialization.finally(() => {
    csrfInitialization = undefined;
  });

  return csrfInitialization;
}

export function initializeCsrf(): Promise<void> {
  if (csrfInitialization) {
    return csrfInitialization;
  }

  if (encodedXsrfCookie() !== undefined) {
    getXsrfToken();
    return Promise.resolve();
  }

  return startCsrfRequest();
}

export function refreshCsrf(): Promise<void> {
  return startCsrfRequest();
}
