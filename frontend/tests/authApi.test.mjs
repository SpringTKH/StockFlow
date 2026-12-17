import assert from 'node:assert/strict';
import { after, afterEach, before, test } from 'node:test';
import { createServer } from 'vite';

let vite;
let apiClient;
let authService;
let getXsrfToken;
let initializeCsrf;
let refreshCsrf;
let fetchCalls;
let originalFetch;
let originalDocument;

before(async () => {
  process.env.VITE_API_BASE_URL = 'http://localhost:8000/api';
  vite = await createServer({
    appType: 'custom',
    configFile: false,
    logLevel: 'error',
    root: process.cwd(),
    server: { hmr: false, middlewareMode: true },
  });

  ({ apiClient } = await vite.ssrLoadModule('/src/services/api/apiClient.ts'));
  ({ authService } = await vite.ssrLoadModule('/src/services/api/authService.ts'));
  ({ getXsrfToken, initializeCsrf, refreshCsrf } = await vite.ssrLoadModule(
    '/src/services/api/csrf.ts',
  ));
  originalFetch = globalThis.fetch;
  originalDocument = globalThis.document;
});

after(async () => {
  globalThis.fetch = originalFetch;

  if (originalDocument === undefined) {
    delete globalThis.document;
  } else {
    globalThis.document = originalDocument;
  }

  await vite.close();
});

afterEach(() => {
  globalThis.fetch = originalFetch;
});

function setCookie(value) {
  globalThis.document = { cookie: value };
}

function mockFetch(implementation) {
  fetchCalls = [];
  globalThis.fetch = async (input, options) => {
    const call = { url: String(input), options };
    fetchCalls.push(call);
    return implementation(call);
  };
}

function jsonResponse(payload, status = 200, extraHeaders = {}) {
  return new Response(JSON.stringify(payload), {
    headers: { 'Content-Type': 'application/json', ...extraHeaders },
    status,
  });
}

test('GET requests do not initialize CSRF', async () => {
  setCookie('');
  mockFetch(() => jsonResponse({ data: [] }));

  await apiClient.get('/me');

  assert.equal(fetchCalls.length, 1);
  assert.equal(fetchCalls[0].url, 'http://localhost:8000/api/me');
  assert.equal(fetchCalls[0].options.method, 'GET');
});

test('XSRF cookie extraction decodes only the XSRF-TOKEN value', () => {
  setCookie('theme=dark; XSRF-TOKEN=encoded%20csrf%2Fvalue');

  assert.equal(getXsrfToken(), 'encoded csrf/value');
});

test('missing XSRF cookie is reported explicitly', () => {
  setCookie('theme=dark');

  assert.throws(
    () => getXsrfToken(),
    (error) => error.name === 'ApiError' && error.message.includes('XSRF-TOKEN'),
  );
});

test('CSRF network errors are surfaced without exposing a token', async () => {
  setCookie('');
  mockFetch(() => {
    throw new TypeError('network unavailable');
  });

  await assert.rejects(
    initializeCsrf(),
    (error) =>
      error.name === 'ApiError' &&
      error.status === 0 &&
      error.message.includes('Unable to initialize CSRF protection'),
  );
});

test('CSRF HTTP errors preserve their status', async () => {
  setCookie('');
  mockFetch(() => new Response(null, { status: 503 }));

  await assert.rejects(
    initializeCsrf(),
    (error) => error.name === 'ApiError' && error.status === 503,
  );
});

test('CSRF initialization uses the Backend origin and credentials, deduplicating concurrent calls', async () => {
  setCookie('');
  mockFetch(async () => {
    await new Promise((resolve) => setTimeout(resolve, 5));
    setCookie('XSRF-TOKEN=csrf%2Fvalue');
    return new Response(null, { status: 204 });
  });

  await Promise.all([initializeCsrf(), initializeCsrf()]);

  assert.equal(fetchCalls.length, 1);
  assert.equal(
    fetchCalls[0].url,
    'http://localhost:8000/sanctum/csrf-cookie',
  );
  assert.equal(fetchCalls[0].options.method, 'GET');
  assert.equal(fetchCalls[0].options.credentials, 'include');
});

test('state-changing requests attach X-XSRF-TOKEN and preserve caller headers', async () => {
  setCookie('XSRF-TOKEN=csrf%2Fvalue');
  mockFetch(() => jsonResponse({ ok: true }));

  await apiClient.post('/example', { value: 1 }, {
    headers: { 'X-Client-Trace': 'trace-value' },
  });

  assert.equal(fetchCalls.length, 1);
  assert.equal(fetchCalls[0].options.credentials, 'include');
  assert.equal(
    new Headers(fetchCalls[0].options.headers).get('X-XSRF-TOKEN'),
    'csrf/value',
  );
  assert.equal(
    new Headers(fetchCalls[0].options.headers).get('X-Client-Trace'),
    'trace-value',
  );
});

test('login sends the Backend contract through the centralized client', async () => {
  setCookie('XSRF-TOKEN=csrf%2Fvalue');
  mockFetch(() => jsonResponse({ message: 'Login successful.', data: { id: 1 } }));

  await authService.login('test@example.test', 'test-password');

  assert.equal(fetchCalls[0].url, 'http://localhost:8000/api/login');
  assert.equal(fetchCalls[0].options.method, 'POST');
  assert.deepEqual(JSON.parse(fetchCalls[0].options.body), {
    email: 'test@example.test',
    password: 'test-password',
  });
});

test('logout sends a credentialed POST without an unnecessary JSON body', async () => {
  setCookie('XSRF-TOKEN=csrf%2Fvalue');
  mockFetch(() => jsonResponse({ message: 'Logout successful.' }));

  await authService.logout();

  assert.equal(fetchCalls[0].url, 'http://localhost:8000/api/logout');
  assert.equal(fetchCalls[0].options.method, 'POST');
  assert.equal(fetchCalls[0].options.body, undefined);
  assert.equal(fetchCalls[0].options.credentials, 'include');
});

test('current-user retrieval uses GET /api/me', async () => {
  setCookie('');
  mockFetch(() => jsonResponse({ data: { id: 1, roles: ['Customer'] } }));

  await authService.getCurrentUser();

  assert.equal(fetchCalls[0].url, 'http://localhost:8000/api/me');
  assert.equal(fetchCalls[0].options.method, 'GET');
});

test('API errors preserve HTTP status and Backend validation details', async () => {
  setCookie('XSRF-TOKEN=csrf%2Fvalue');
  mockFetch(() =>
    jsonResponse(
      {
        error: {
          code: 'VALIDATION_ERROR',
          message: 'The request is invalid.',
          errors: { email: ['The email field is required.'] },
        },
      },
      422,
    ),
  );

  await assert.rejects(
    authService.login('', ''),
    (error) =>
      error.name === 'ApiError' &&
      error.status === 422 &&
      error.code === 'VALIDATION_ERROR' &&
      error.details.errors.email[0] === 'The email field is required.',
  );
});

test('refreshCsrf forces a fresh CSRF cookie fetch even when a stale cookie exists and deduplicates concurrent refreshes', async () => {
  setCookie('XSRF-TOKEN=stale%2Ftoken');
  mockFetch(async () => {
    await new Promise((resolve) => setTimeout(resolve, 5));
    setCookie('XSRF-TOKEN=fresh%2Ftoken');
    return new Response(null, { status: 204 });
  });

  await Promise.all([refreshCsrf(), refreshCsrf()]);

  assert.equal(fetchCalls.length, 1);
  assert.equal(
    fetchCalls[0].url,
    'http://localhost:8000/sanctum/csrf-cookie',
  );
  assert.equal(getXsrfToken(), 'fresh/token');
});

test('state-changing requests refresh CSRF and retry once on HTTP 419', async () => {
  setCookie('XSRF-TOKEN=stale%2Ftoken');
  let attempt = 0;

  mockFetch((call) => {
    if (call.url === 'http://localhost:8000/sanctum/csrf-cookie') {
      setCookie('XSRF-TOKEN=fresh%2Ftoken');
      return new Response(null, { status: 204 });
    }

    attempt += 1;

    if (attempt === 1) {
      return jsonResponse({ message: 'CSRF token mismatch.' }, 419);
    }

    return jsonResponse({ ok: true });
  });

  const result = await apiClient.post(
    '/example',
    { value: 42 },
    { headers: { 'X-Client-Trace': 'retry-trace' } },
  );

  assert.deepEqual(result, { ok: true });
  assert.equal(fetchCalls.length, 3);
  assert.equal(fetchCalls[0].url, 'http://localhost:8000/api/example');
  assert.equal(
    new Headers(fetchCalls[0].options.headers).get('X-XSRF-TOKEN'),
    'stale/token',
  );
  assert.equal(
    fetchCalls[1].url,
    'http://localhost:8000/sanctum/csrf-cookie',
  );
  assert.equal(fetchCalls[2].url, 'http://localhost:8000/api/example');
  assert.equal(
    new Headers(fetchCalls[2].options.headers).get('X-XSRF-TOKEN'),
    'fresh/token',
  );
  assert.equal(
    new Headers(fetchCalls[2].options.headers).get('X-Client-Trace'),
    'retry-trace',
  );
  assert.deepEqual(JSON.parse(fetchCalls[2].options.body), { value: 42 });
});

test('repeated HTTP 419 stops after a single retry instead of looping indefinitely', async () => {
  setCookie('XSRF-TOKEN=stale%2Ftoken');

  mockFetch((call) => {
    if (call.url === 'http://localhost:8000/sanctum/csrf-cookie') {
      setCookie('XSRF-TOKEN=fresh%2Ftoken');
      return new Response(null, { status: 204 });
    }

    return jsonResponse({ message: 'CSRF token mismatch.' }, 419);
  });

  await assert.rejects(
    apiClient.patch('/example', { name: 'Updated' }),
    (error) => error.name === 'ApiError' && error.status === 419,
  );

  assert.equal(fetchCalls.length, 3);
  assert.equal(fetchCalls[0].url, 'http://localhost:8000/api/example');
  assert.equal(
    fetchCalls[1].url,
    'http://localhost:8000/sanctum/csrf-cookie',
  );
  assert.equal(fetchCalls[2].url, 'http://localhost:8000/api/example');
});

test('CSRF refresh failure after HTTP 419 propagates without retrying the mutation', async () => {
  setCookie('XSRF-TOKEN=stale%2Ftoken');

  mockFetch((call) => {
    if (call.url === 'http://localhost:8000/sanctum/csrf-cookie') {
      return new Response(null, { status: 503 });
    }

    return jsonResponse({ message: 'CSRF token mismatch.' }, 419);
  });

  await assert.rejects(
    apiClient.post('/example', { value: 1 }),
    (error) => error.name === 'ApiError' && error.status === 503,
  );

  assert.equal(fetchCalls.length, 2);
});

test('non-419 mutation errors and GET 419 responses are not retried', async () => {
  setCookie('XSRF-TOKEN=csrf%2Fvalue');
  mockFetch(() =>
    jsonResponse(
      {
        error: {
          code: 'UNAUTHENTICATED',
          message: 'Authentication required.',
        },
      },
      401,
    ),
  );

  await assert.rejects(
    apiClient.post('/example', { value: 1 }),
    (error) => error.name === 'ApiError' && error.status === 401,
  );
  assert.equal(fetchCalls.length, 1);

  mockFetch(() => jsonResponse({ message: 'Unexpected 419.' }, 419));

  await assert.rejects(
    apiClient.get('/example'),
    (error) => error.name === 'ApiError' && error.status === 419,
  );
  assert.equal(fetchCalls.length, 1);
});

test('HTTP 429 API errors capture numeric Retry-After seconds', async () => {
  setCookie('XSRF-TOKEN=csrf%2Fvalue');
  mockFetch(() =>
    jsonResponse(
      {
        error: {
          code: 'TOO_MANY_REQUESTS',
          message: 'Too many requests. Please try again later.',
        },
      },
      429,
      { 'Retry-After': '45' },
    ),
  );

  await assert.rejects(
    authService.login('test@example.test', 'bad-password'),
    (error) =>
      error.name === 'ApiError' &&
      error.status === 429 &&
      error.code === 'TOO_MANY_REQUESTS' &&
      error.retryAfterSeconds === 45,
  );

  mockFetch(() =>
    jsonResponse(
      {
        error: {
          code: 'TOO_MANY_REQUESTS',
          message: 'Too many requests. Please try again later.',
        },
      },
      429,
      { 'Retry-After': 'invalid-value' },
    ),
  );

  await assert.rejects(
    authService.login('test@example.test', 'bad-password'),
    (error) =>
      error.name === 'ApiError' &&
      error.status === 429 &&
      error.retryAfterSeconds === undefined,
  );
});
