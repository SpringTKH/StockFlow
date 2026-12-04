import assert from 'node:assert/strict';
import { after, afterEach, before, test } from 'node:test';
import { createServer } from 'vite';

let vite;
let categoryService;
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

  categoryService = await vite.ssrLoadModule(
    '/src/services/api/categoryService.ts',
  );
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

function mockFetch(implementation) {
  fetchCalls = [];
  globalThis.document = { cookie: 'XSRF-TOKEN=test-token' };
  globalThis.fetch = async (input, options) => {
    const call = { url: String(input), options };
    fetchCalls.push(call);
    return implementation(call);
  };
}

function jsonResponse(payload, status = 200) {
  return new Response(JSON.stringify(payload), {
    headers: { 'Content-Type': 'application/json' },
    status,
  });
}

test('all Category service functions use their expected methods, paths, and envelopes', async () => {
  const listResponse = {
    data: [
      { id: 3, name: 'Active category' },
      { id: 4, name: 'Archived category', is_active: false },
    ],
  };
  const categoryResponse = {
    data: { id: 3, name: 'Active category', is_active: true },
  };
  const responses = [
    listResponse,
    categoryResponse,
    categoryResponse,
    categoryResponse,
    categoryResponse,
    categoryResponse,
  ];

  mockFetch(() => jsonResponse(responses.shift()));

  assert.deepEqual(await categoryService.getCategories(), listResponse);
  assert.deepEqual(await categoryService.getCategory(3), categoryResponse);
  assert.deepEqual(
    await categoryService.createCategory({ name: 'New category' }),
    categoryResponse,
  );
  assert.deepEqual(
    await categoryService.updateCategory(3, { name: 'Updated category' }),
    categoryResponse,
  );
  assert.deepEqual(await categoryService.archiveCategory(3), categoryResponse);
  assert.deepEqual(
    await categoryService.reactivateCategory(3),
    categoryResponse,
  );

  assert.deepEqual(
    fetchCalls.map(({ url, options }) => [url, options.method]),
    [
      ['http://localhost:8000/api/categories', 'GET'],
      ['http://localhost:8000/api/categories/3', 'GET'],
      ['http://localhost:8000/api/categories', 'POST'],
      ['http://localhost:8000/api/categories/3', 'PUT'],
      ['http://localhost:8000/api/categories/3/archive', 'PATCH'],
      ['http://localhost:8000/api/categories/3/reactivate', 'PATCH'],
    ],
  );
});

test('create and update send only the Category name request body', async () => {
  mockFetch(() => jsonResponse({ data: { id: 3, name: 'Office' } }));

  await categoryService.createCategory({ name: 'Office' });
  await categoryService.updateCategory(3, { name: 'Supplies' });

  assert.deepEqual(
    fetchCalls.map(({ options }) => JSON.parse(options.body)),
    [{ name: 'Office' }, { name: 'Supplies' }],
  );
});

test('archive and reactivate send no request body', async () => {
  mockFetch(() => jsonResponse({ data: { id: 3, name: 'Office' } }));

  await categoryService.archiveCategory(3);
  await categoryService.reactivateCategory(3);

  assert.deepEqual(
    fetchCalls.map(({ options }) => options.body),
    [undefined, undefined],
  );
});

test('Backend API errors are propagated with status and validation details', async () => {
  mockFetch(() =>
    jsonResponse(
      {
        error: {
          code: 'VALIDATION_ERROR',
          message: 'The request is invalid.',
          errors: { name: ['The name field is required.'] },
        },
      },
      422,
    ),
  );

  await assert.rejects(
    categoryService.createCategory({ name: '' }),
    (error) =>
      error.name === 'ApiError' &&
      error.status === 422 &&
      error.code === 'VALIDATION_ERROR' &&
      error.details.errors.name[0] === 'The name field is required.',
  );
});
