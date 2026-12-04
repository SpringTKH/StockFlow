import assert from 'node:assert/strict';
import { after, afterEach, before, test } from 'node:test';
import { createServer } from 'vite';

let vite;
let productService;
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

  productService = await vite.ssrLoadModule(
    '/src/services/api/productService.ts',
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

const product = {
  id: '9007199254740993',
  name: 'Example product',
  description: null,
  category: { id: 8, name: 'Office' },
  image_reference: 'products/example.png',
};

const adminProduct = {
  ...product,
  sku: 'OFFICE-001',
  selling_prices: [],
  is_active: true,
};

test('list sends pagination query and preserves Product IDs and metadata', async () => {
  const response = {
    data: [product],
    meta: { current_page: 2, per_page: 25, total: 40, last_page: 2 },
  };
  mockFetch(() => jsonResponse(response));

  assert.deepEqual(await productService.getProducts({ page: 2, per_page: 25 }), response);
  assert.equal(
    fetchCalls[0].url,
    'http://localhost:8000/api/products?page=2&per_page=25',
  );
  assert.equal(typeof response.data[0].id, 'string');
  assert.equal(response.data[0].id, '9007199254740993');
});

test('list leaves omitted pagination values to Backend defaults', async () => {
  mockFetch(() => jsonResponse({
    data: [], meta: {
      current_page: 1,
      per_page: 20,
      total: 0,
      last_page: 1,
    }
  }));

  await productService.getProducts();

  assert.equal(fetchCalls[0].url, 'http://localhost:8000/api/products');
});

test('detail encodes a string Product ID without numeric conversion', async () => {
  const response = { data: product };
  mockFetch(() => jsonResponse(response));

  assert.deepEqual(
    await productService.getProduct('9007199254740993/a?b'),
    response,
  );
  assert.equal(
    fetchCalls[0].url,
    'http://localhost:8000/api/products/9007199254740993%2Fa%3Fb',
  );
});

test('create and update use their exact payload contracts', async () => {
  const createPayload = {
    name: 'Example product',
    sku: 'OFFICE-001',
    category_id: 8,
    description: null,
    image_reference: 'products/example.png',
  };
  const updatePayload = {
    name: 'Renamed product',
    category_id: 8,
    description: null,
    image_reference: null,
  };
  mockFetch(() => jsonResponse({ data: adminProduct }, 201));

  await productService.createProduct(createPayload);
  await productService.updateProduct('9007199254740993', updatePayload);

  assert.deepEqual(
    fetchCalls.map(({ url, options }) => [
      url,
      options.method,
      JSON.parse(options.body),
    ]),
    [
      [
        'http://localhost:8000/api/products',
        'POST',
        createPayload,
      ],
      [
        'http://localhost:8000/api/products/9007199254740993',
        'PUT',
        updatePayload,
      ],
    ],
  );
  assert.equal(Object.hasOwn(JSON.parse(fetchCalls[1].options.body), 'sku'), false);
});

test('archive and reactivate use bodyless PATCH requests', async () => {
  mockFetch(() => jsonResponse({ data: adminProduct }));

  await productService.archiveProduct('9007199254740993');
  await productService.reactivateProduct('9007199254740993');

  assert.deepEqual(
    fetchCalls.map(({ url, options }) => [url, options.method, options.body]),
    [
      ['http://localhost:8000/api/products/9007199254740993/archive', 'PATCH', undefined],
      ['http://localhost:8000/api/products/9007199254740993/reactivate', 'PATCH', undefined],
    ],
  );
});

test('Backend validation errors retain the shared ApiError details', async () => {
  mockFetch(() =>
    jsonResponse(
      {
        error: {
          code: 'VALIDATION_ERROR',
          message: 'The request is invalid.',
          errors: { image_reference: ['The image reference is invalid.'] },
        },
      },
      422,
    ),
  );

  await assert.rejects(
    productService.createProduct({
      name: '',
      sku: '',
      category_id: 8,
    }),
    (error) =>
      error.name === 'ApiError' &&
      error.status === 422 &&
      error.code === 'VALIDATION_ERROR' &&
      error.details.errors.image_reference[0] ===
      'The image reference is invalid.',
  );
});

test('price list uses the Product Prices endpoint and accepts omitted Cost Price', async () => {
  const response = {
    data: [
      {
        currency_code: 'MYR',
        selling_price: '100.00',
        price_version: 3,
      },
    ],
  };
  mockFetch(() => jsonResponse(response));

  assert.deepEqual(
    await productService.getProductPrices('9007199254740993'),
    response,
  );
  assert.equal(
    fetchCalls[0].url,
    'http://localhost:8000/api/products/9007199254740993/prices',
  );
  assert.equal(Object.hasOwn(response.data[0], 'cost_price'), false);
  assert.equal(typeof response.data[0].selling_price, 'string');
});

test('price list preserves an empty collection', async () => {
  mockFetch(() => jsonResponse({ data: [] }));

  assert.deepEqual(
    await productService.getProductPrices('42'),
    { data: [] },
  );
  assert.equal(
    fetchCalls[0].url,
    'http://localhost:8000/api/products/42/prices',
  );
});

test('price update sends decimal strings and handles create and update responses', async () => {
  const payload = {
    selling_price: '1234567890.12',
    cost_price: '9876543210.98',
  };
  const created = {
    data: {
      currency_code: 'MYR',
      selling_price: payload.selling_price,
      cost_price: payload.cost_price,
      price_version: 1,
    },
  };
  const updated = {
    data: {
      currency_code: 'MYR',
      selling_price: '1234567890.13',
      cost_price: payload.cost_price,
      price_version: 2,
    },
  };
  let requestCount = 0;
  mockFetch(() => {
    requestCount += 1;
    return jsonResponse(
      requestCount === 1 ? created : updated,
      requestCount === 1 ? 201 : 200,
    );
  });

  assert.deepEqual(
    await productService.updateProductPrice('9007199254740993', 'MYR', payload),
    created,
  );
  assert.deepEqual(
    await productService.updateProductPrice('9007199254740993', 'MYR', payload),
    updated,
  );
  assert.deepEqual(
    fetchCalls.map(({ url, options }) => [
      url,
      options.method,
      JSON.parse(options.body),
    ]),
    [
      [
        'http://localhost:8000/api/products/9007199254740993/prices/MYR',
        'PUT',
        payload,
      ],
      [
        'http://localhost:8000/api/products/9007199254740993/prices/MYR',
        'PUT',
        payload,
      ],
    ],
  );
  const sentPayload = JSON.parse(fetchCalls[0].options.body);
  assert.equal(typeof sentPayload.selling_price, 'string');
  assert.equal(typeof sentPayload.cost_price, 'string');
});

test('price methods safely encode Product ID and currency path segments', async () => {
  const payload = { selling_price: '1.00', cost_price: '0.50' };
  mockFetch(() => jsonResponse({ data: [] }));

  await productService.getProductPrices('9007199254740993/a?b');
  await productService.updateProductPrice(
    '9007199254740993/a?b',
    'MYR/extra',
    payload,
  );

  assert.equal(
    fetchCalls[0].url,
    'http://localhost:8000/api/products/9007199254740993%2Fa%3Fb/prices',
  );
  assert.equal(
    fetchCalls[1].url,
    'http://localhost:8000/api/products/9007199254740993%2Fa%3Fb/prices/MYR%2Fextra',
  );
});

test('price API errors propagate through the shared ApiError convention', async () => {
  mockFetch(() =>
    jsonResponse(
      {
        error: {
          code: 'CONFLICT',
          message: 'The concurrent Product Price update conflicted.',
        },
      },
      409,
    ),
  );

  await assert.rejects(
    productService.updateProductPrice(
      '9007199254740993',
      'USD',
      { selling_price: '10.00', cost_price: '5.00' },
    ),
    (error) =>
      error.name === 'ApiError' &&
      error.status === 409 &&
      error.code === 'CONFLICT' &&
      error.message === 'The concurrent Product Price update conflicted.',
  );
});
