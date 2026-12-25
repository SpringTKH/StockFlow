import assert from 'node:assert/strict';
import { afterEach, test } from 'node:test';
import { createServer } from 'vite';

const originalFetch = globalThis.fetch;
const originalDocument = globalThis.document;
const originalBaseUrl = process.env.VITE_API_BASE_URL;

afterEach(() => {
  globalThis.fetch = originalFetch;

  if (originalDocument === undefined) {
    delete globalThis.document;
  } else {
    globalThis.document = originalDocument;
  }

  if (originalBaseUrl === undefined) {
    delete process.env.VITE_API_BASE_URL;
  } else {
    process.env.VITE_API_BASE_URL = originalBaseUrl;
  }
});

async function loadModulesWithBaseUrl(baseUrl) {
  if (baseUrl === undefined) {
    delete process.env.VITE_API_BASE_URL;
  } else {
    process.env.VITE_API_BASE_URL = baseUrl;
  }

  const vite = await createServer({
    appType: 'custom',
    configFile: false,
    logLevel: 'error',
    root: process.cwd(),
    server: { hmr: false, middlewareMode: true },
  });

  const apiConfig = await vite.ssrLoadModule('/src/services/api/apiConfig.ts');
  const csrf = await vite.ssrLoadModule('/src/services/api/csrf.ts');
  const { apiClient } = await vite.ssrLoadModule('/src/services/api/apiClient.ts');

  return { vite, apiConfig, csrf, apiClient };
}

function setCookie(value) {
  globalThis.document = { cookie: value };
}

function jsonResponse(payload, status = 200, extraHeaders = {}) {
  return new Response(JSON.stringify(payload), {
    headers: { 'Content-Type': 'application/json', ...extraHeaders },
    status,
  });
}

test('apiConfig normalizes relative and absolute base URLs and rejects invalid values', async () => {
  const { vite, apiConfig } = await loadModulesWithBaseUrl('/api');

  try {
    assert.equal(apiConfig.normalizeApiBaseUrl('/api'), '/api');
    assert.equal(apiConfig.normalizeApiBaseUrl('/api/'), '/api');
    assert.equal(apiConfig.normalizeApiBaseUrl('/stockflow/api///'), '/stockflow/api');
    assert.equal(apiConfig.resolveBackendOrigin('/api'), '');
    assert.equal(apiConfig.getApiBaseUrl(), '/api');
    assert.equal(apiConfig.getBackendOrigin(), '');
    assert.equal(apiConfig.getCsrfCookieUrl(), '/sanctum/csrf-cookie');

    assert.equal(
      apiConfig.normalizeApiBaseUrl('http://localhost:8000/api/'),
      'http://localhost:8000/api',
    );
    assert.equal(
      apiConfig.resolveBackendOrigin('http://localhost:8000/api'),
      'http://localhost:8000',
    );
    assert.equal(
      apiConfig.resolveBackendOrigin('https://shop.example.com/api'),
      'https://shop.example.com',
    );

    const invalidValues = [
      undefined,
      '',
      '   ',
      '/',
      '//evil.example/api',
      '/api?foo=bar',
      '/api#hash',
      '/api\\path',
      '/api with space',
      'api',
      'ftp://localhost:8000/api',
      'javascript:alert(1)',
      'http://localhost:8000/api?foo=bar',
    ];

    for (const invalid of invalidValues) {
      assert.throws(
        () => apiConfig.normalizeApiBaseUrl(invalid),
        (error) => error.name === 'ApiError' && error.status === 0,
        `Expected ${String(invalid)} to be rejected`,
      );
    }
  } finally {
    await vite.close();
  }
});

test('relative /api configuration resolves same-origin API calls, /sanctum/csrf-cookie, X-XSRF-TOKEN, and single 419 retry', async () => {
  const { vite, apiClient, csrf } = await loadModulesWithBaseUrl('/api');

  try {
    const fetchCalls = [];
    let postAttempt = 0;

    setCookie('');
    globalThis.fetch = async (input, options) => {
      const call = { url: String(input), options };
      fetchCalls.push(call);

      if (call.url === '/sanctum/csrf-cookie') {
        setCookie(postAttempt === 0 ? 'XSRF-TOKEN=initial%2Fcsrf' : 'XSRF-TOKEN=fresh%2Fcsrf');
        return new Response(null, { status: 204 });
      }

      if (call.options.method === 'GET') {
        return jsonResponse({ data: { id: '1' } });
      }

      postAttempt += 1;
      if (postAttempt === 1) {
        return jsonResponse({ message: 'CSRF token mismatch.' }, 419);
      }

      return jsonResponse({ ok: true }, 200);
    };

    // 1. GET does not trigger CSRF init and hits /api/me
    await apiClient.get('/me');
    assert.equal(fetchCalls.length, 1);
    assert.equal(fetchCalls[0].url, '/api/me');
    assert.equal(fetchCalls[0].options.credentials, 'include');

    // 2. POST initializes CSRF at /sanctum/csrf-cookie, sends X-XSRF-TOKEN, retries once on 419
    const postResult = await apiClient.post('/example', { count: 2 });
    assert.deepEqual(postResult, { ok: true });
    assert.equal(fetchCalls.length, 5);
    assert.equal(fetchCalls[1].url, '/sanctum/csrf-cookie');
    assert.equal(fetchCalls[1].options.credentials, 'include');
    assert.equal(fetchCalls[2].url, '/api/example');
    assert.equal(
      new Headers(fetchCalls[2].options.headers).get('X-XSRF-TOKEN'),
      'initial/csrf',
    );
    assert.equal(fetchCalls[3].url, '/sanctum/csrf-cookie');
    assert.equal(fetchCalls[4].url, '/api/example');
    assert.equal(
      new Headers(fetchCalls[4].options.headers).get('X-XSRF-TOKEN'),
      'fresh/csrf',
    );

    // 3. Repeated 419 stops after a single retry (no infinite retry)
    const retryCalls = [];
    setCookie('XSRF-TOKEN=stale%2Fcsrf');
    globalThis.fetch = async (input, options) => {
      const call = { url: String(input), options };
      retryCalls.push(call);

      if (call.url === '/sanctum/csrf-cookie') {
        setCookie('XSRF-TOKEN=refreshed%2Fcsrf');
        return new Response(null, { status: 204 });
      }

      return jsonResponse({ message: 'CSRF token mismatch.' }, 419);
    };

    await assert.rejects(
      apiClient.patch('/example', { name: 'Updated' }),
      (error) => error.name === 'ApiError' && error.status === 419,
    );
    assert.equal(retryCalls.length, 3);
    assert.equal(retryCalls[1].url, '/sanctum/csrf-cookie');
    assert.equal(csrf.getXsrfToken(), 'refreshed/csrf');

    // 4. HTTP 429 is NOT retried and preserves Retry-After seconds
    const rateLimitCalls = [];
    globalThis.fetch = async (input, options) => {
      rateLimitCalls.push({ url: String(input), options });
      return jsonResponse(
        { error: { code: 'TOO_MANY_REQUESTS', message: 'Slow down.' } },
        429,
        { 'Retry-After': '30' },
      );
    };

    await assert.rejects(
      apiClient.post('/login', { email: 'a@b.test', password: 'x' }),
      (error) =>
        error.name === 'ApiError' &&
        error.status === 429 &&
        error.retryAfterSeconds === 30,
    );
    assert.equal(rateLimitCalls.length, 1);
  } finally {
    await vite.close();
  }
});

test('absolute http://localhost:8000/api configuration continues resolving origin-qualified API and CSRF URLs', async () => {
  const { vite, apiConfig, apiClient } = await loadModulesWithBaseUrl(
    'http://localhost:8000/api',
  );

  try {
    assert.equal(apiConfig.getApiBaseUrl(), 'http://localhost:8000/api');
    assert.equal(apiConfig.getBackendOrigin(), 'http://localhost:8000');
    assert.equal(
      apiConfig.getCsrfCookieUrl(),
      'http://localhost:8000/sanctum/csrf-cookie',
    );

    const fetchCalls = [];
    setCookie('');
    globalThis.fetch = async (input, options) => {
      const call = { url: String(input), options };
      fetchCalls.push(call);

      if (call.url === 'http://localhost:8000/sanctum/csrf-cookie') {
        setCookie('XSRF-TOKEN=local%2Fcsrf');
        return new Response(null, { status: 204 });
      }

      return jsonResponse({ ok: true });
    };

    await apiClient.post('/example', { ok: true });

    assert.equal(fetchCalls.length, 2);
    assert.equal(fetchCalls[0].url, 'http://localhost:8000/sanctum/csrf-cookie');
    assert.equal(fetchCalls[1].url, 'http://localhost:8000/api/example');
    assert.equal(
      new Headers(fetchCalls[1].options.headers).get('X-XSRF-TOKEN'),
      'local/csrf',
    );
  } finally {
    await vite.close();
  }
});
