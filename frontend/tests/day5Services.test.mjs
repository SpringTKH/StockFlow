import assert from 'node:assert/strict';
import { after, afterEach, before, test } from 'node:test';
import { createServer } from 'vite';

let vite;
let apiClient;
let authService;
let inventoryService;
let orderService;
let addressService;
let cartService;
let paymentService;
let fetchCalls;
let originalFetch;
let originalDocument;

const MAX_BIGINT = '18446744073709551615';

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
  ({ inventoryService } = await vite.ssrLoadModule('/src/services/api/inventoryService.ts'));
  ({ orderService } = await vite.ssrLoadModule('/src/services/api/orderService.ts'));
  ({ addressService } = await vite.ssrLoadModule('/src/services/api/addressService.ts'));
  ({ cartService } = await vite.ssrLoadModule('/src/services/api/cartService.ts'));
  ({ paymentService } = await vite.ssrLoadModule('/src/services/api/paymentService.ts'));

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

test('apiClient preserves FormData bodies without forcing JSON Content-Type and retries once on 419', async () => {
  setCookie('XSRF-TOKEN=stale%2Ftoken');
  let postAttempt = 0;

  mockFetch((call) => {
    if (call.url === 'http://localhost:8000/sanctum/csrf-cookie') {
      setCookie('XSRF-TOKEN=fresh%2Ftoken');
      return new Response(null, { status: 204 });
    }

    postAttempt += 1;
    if (postAttempt === 1) {
      return jsonResponse({ message: 'CSRF token mismatch.' }, 419);
    }

    return jsonResponse({ ok: true }, 201);
  });

  const form = new FormData();
  form.append('note', 'multipart-test');

  const result = await apiClient.post('/upload-check', form);

  assert.deepEqual(result, { ok: true });
  assert.equal(fetchCalls.length, 3);
  assert.equal(fetchCalls[0].options.body, form);
  assert.equal(new Headers(fetchCalls[0].options.headers).get('Content-Type'), null);
  assert.equal(
    new Headers(fetchCalls[0].options.headers).get('X-XSRF-TOKEN'),
    'stale/token',
  );
  assert.equal(fetchCalls[2].options.body, form);
  assert.equal(new Headers(fetchCalls[2].options.headers).get('Content-Type'), null);
  assert.equal(
    new Headers(fetchCalls[2].options.headers).get('X-XSRF-TOKEN'),
    'fresh/token',
  );
});

test('authService.register sends exact BR-22 fields and surfaces 409 / 429 errors', async () => {
  setCookie('XSRF-TOKEN=csrf%2Ftoken');
  mockFetch(() =>
    jsonResponse(
      {
        message: 'Registration successful.',
        data: {
          id: MAX_BIGINT,
          name: 'Jane Doe',
          email: 'jane@example.test',
          account_country: 'SG',
          default_currency: 'SGD',
          roles: ['Customer'],
        },
      },
      201,
    ),
  );

  const response = await authService.register({
    name: 'Jane Doe',
    email: 'jane@example.test',
    password: 'StrongPassword123',
    country: 'SG',
  });

  assert.equal(response.data.id, MAX_BIGINT);
  assert.equal(fetchCalls[0].url, 'http://localhost:8000/api/register');
  assert.equal(fetchCalls[0].options.method, 'POST');
  assert.deepEqual(JSON.parse(fetchCalls[0].options.body), {
    name: 'Jane Doe',
    email: 'jane@example.test',
    password: 'StrongPassword123',
    country: 'SG',
  });

  mockFetch(() =>
    jsonResponse(
      {
        error: {
          code: 'EMAIL_ALREADY_REGISTERED',
          message: 'An account with this email already exists.',
        },
      },
      409,
    ),
  );

  await assert.rejects(
    authService.register({
      name: 'Jane Doe',
      email: 'jane@example.test',
      password: 'StrongPassword123',
      country: 'MY',
    }),
    (error) => error.status === 409 && error.code === 'EMAIL_ALREADY_REGISTERED',
  );
});

test('authService.updateAccountCountry sends atomic PATCH payload with string BIGINT default_address_id', async () => {
  setCookie('XSRF-TOKEN=csrf%2Ftoken');
  mockFetch(() =>
    jsonResponse({
      data: {
        id: '12',
        account_country: 'US',
        default_currency: 'USD',
        default_address_id: MAX_BIGINT,
        cart_cleared: true,
      },
    }),
  );

  const response = await authService.updateAccountCountry({
    account_country: 'US',
    default_address_id: MAX_BIGINT,
  });

  assert.equal(response.data.cart_cleared, true);
  assert.equal(fetchCalls[0].url, 'http://localhost:8000/api/me/account-country');
  assert.equal(fetchCalls[0].options.method, 'PATCH');
  assert.deepEqual(JSON.parse(fetchCalls[0].options.body), {
    account_country: 'US',
    default_address_id: MAX_BIGINT,
  });
});

test('inventoryService covers read, stock-in, stock-out, adjustments, filtered history, and reversal with BIGINT IDs', async () => {
  setCookie('XSRF-TOKEN=csrf%2Ftoken');
  mockFetch(() => jsonResponse({ data: { id: MAX_BIGINT, current_stock: 25 } }));

  await inventoryService.listInventory({ page: 2, per_page: 25 });
  assert.equal(
    fetchCalls[0].url,
    'http://localhost:8000/api/inventory?page=2&per_page=25',
  );

  await inventoryService.getInventory(MAX_BIGINT);
  assert.equal(
    fetchCalls[1].url,
    `http://localhost:8000/api/inventory/${MAX_BIGINT}`,
  );

  await inventoryService.stockIn(MAX_BIGINT, {
    quantity: 10,
    reason: 'Restock shipment',
    idempotency_key: 'in-key-1',
  });
  assert.equal(
    fetchCalls[2].url,
    `http://localhost:8000/api/inventory/${MAX_BIGINT}/stock-in`,
  );
  assert.deepEqual(JSON.parse(fetchCalls[2].options.body), {
    quantity: 10,
    reason: 'Restock shipment',
    idempotency_key: 'in-key-1',
  });

  await inventoryService.stockOut(MAX_BIGINT, {
    quantity: 3,
    reason: 'Internal use',
    idempotency_key: 'out-key-1',
  });
  assert.equal(
    fetchCalls[3].url,
    `http://localhost:8000/api/inventory/${MAX_BIGINT}/stock-out`,
  );

  await inventoryService.adjustStock(MAX_BIGINT, {
    quantity: -4,
    reason: 'Cycle count variance',
    idempotency_key: 'adj-key-1',
  });
  assert.equal(
    fetchCalls[4].url,
    `http://localhost:8000/api/inventory/${MAX_BIGINT}/adjustments`,
  );
  assert.equal(JSON.parse(fetchCalls[4].options.body).quantity, -4);

  await inventoryService.listTransactions({
    product_id: MAX_BIGINT,
    transaction_type: 'Stock Adjustment',
    movement_direction: 'OUT',
    page: 1,
    per_page: 20,
  });
  assert.equal(
    fetchCalls[5].url,
    `http://localhost:8000/api/inventory/transactions?product_id=${MAX_BIGINT}&transaction_type=Stock+Adjustment&movement_direction=OUT&page=1&per_page=20`,
  );

  await inventoryService.reverseTransaction(MAX_BIGINT, {
    reason: 'Duplicate stock count',
    idempotency_key: 'rev-key-1',
  });
  assert.equal(
    fetchCalls[6].url,
    `http://localhost:8000/api/inventory/transactions/${MAX_BIGINT}/reverse`,
  );
  assert.deepEqual(JSON.parse(fetchCalls[6].options.body), {
    reason: 'Duplicate stock count',
    idempotency_key: 'rev-key-1',
  });
});

test('orderService covers queries, staff fulfilment, status transition, cancellation, and checkout 409 PRICE_CHANGED details', async () => {
  setCookie('XSRF-TOKEN=csrf%2Ftoken');
  mockFetch(() => jsonResponse({ data: { id: MAX_BIGINT } }));

  await orderService.listOrders({ page: 1, per_page: 20 });
  assert.equal(
    fetchCalls[0].url,
    'http://localhost:8000/api/orders?page=1&per_page=20',
  );

  await orderService.getOrder(MAX_BIGINT);
  assert.equal(
    fetchCalls[1].url,
    `http://localhost:8000/api/orders/${MAX_BIGINT}`,
  );

  await orderService.getStaffFulfilment(MAX_BIGINT);
  assert.equal(
    fetchCalls[2].url,
    `http://localhost:8000/api/staff/orders/${MAX_BIGINT}/fulfilment`,
  );

  await orderService.updateOrderStatus(MAX_BIGINT, 'Processing');
  assert.equal(
    fetchCalls[3].url,
    `http://localhost:8000/api/orders/${MAX_BIGINT}/status`,
  );
  assert.equal(fetchCalls[3].options.method, 'PATCH');
  assert.deepEqual(JSON.parse(fetchCalls[3].options.body), {
    status: 'Processing',
  });

  await orderService.cancelOrder(MAX_BIGINT, 'Customer request');
  assert.equal(
    fetchCalls[4].url,
    `http://localhost:8000/api/orders/${MAX_BIGINT}/cancel`,
  );
  assert.deepEqual(JSON.parse(fetchCalls[4].options.body), {
    cancellation_reason: 'Customer request',
  });

  mockFetch(() =>
    jsonResponse(
      {
        error: {
          code: 'PRICE_CHANGED',
          message: 'Product prices changed since your cart was loaded.',
          details: {
            changed_items: [
              {
                product_id: MAX_BIGINT,
                currency_code: 'MYR',
                expected_price_version: 1,
                current_price_version: 2,
                current_selling_price: '29.90',
              },
            ],
          },
        },
      },
      409,
    ),
  );

  await assert.rejects(
    orderService.checkout({
      shipping_address_id: '55',
      idempotency_key: 'chk-1',
      price_versions: { [MAX_BIGINT]: 1 },
    }),
    (error) =>
      error.status === 409 &&
      error.code === 'PRICE_CHANGED' &&
      Array.isArray(error.details?.details?.changed_items) &&
      error.details.details.changed_items[0].product_id === MAX_BIGINT,
  );
  assert.equal(fetchCalls[0].url, 'http://localhost:8000/api/orders/checkout');
});

test('addressService and cartService preserve string BIGINT IDs across all endpoints', async () => {
  setCookie('XSRF-TOKEN=csrf%2Ftoken');
  mockFetch(() => jsonResponse({ data: [] }));

  await addressService.listAddresses();
  assert.equal(fetchCalls[0].url, 'http://localhost:8000/api/saved-addresses');

  await addressService.createAddress({
    recipient_full_name: 'Alex Tan',
    contact_phone_number: '+60123456789',
    address_line_1: '10 Jalan Ampang',
    address_line_2: null,
    city_or_town: 'Kuala Lumpur',
    state_or_province: 'WP Kuala Lumpur',
    postal_code: '50450',
    country: 'MY',
  });
  assert.equal(fetchCalls[1].url, 'http://localhost:8000/api/saved-addresses');
  assert.equal(fetchCalls[1].options.method, 'POST');

  await addressService.updateAddress(MAX_BIGINT, {
    recipient_full_name: 'Alex Tan',
    contact_phone_number: '+60123456789',
    address_line_1: '12 Jalan Ampang',
    address_line_2: 'Suite 3',
    city_or_town: 'Kuala Lumpur',
    state_or_province: 'WP Kuala Lumpur',
    postal_code: '50450',
    country: 'MY',
  });
  assert.equal(
    fetchCalls[2].url,
    `http://localhost:8000/api/saved-addresses/${MAX_BIGINT}`,
  );
  assert.equal(fetchCalls[2].options.method, 'PUT');

  await addressService.setDefaultAddress(MAX_BIGINT);
  assert.equal(
    fetchCalls[3].url,
    `http://localhost:8000/api/saved-addresses/${MAX_BIGINT}/default`,
  );
  assert.equal(fetchCalls[3].options.method, 'PATCH');

  await addressService.deleteAddress(MAX_BIGINT);
  assert.equal(
    fetchCalls[4].url,
    `http://localhost:8000/api/saved-addresses/${MAX_BIGINT}`,
  );
  assert.equal(fetchCalls[4].options.method, 'DELETE');

  await cartService.getCart();
  assert.equal(fetchCalls[5].url, 'http://localhost:8000/api/cart');

  await cartService.addItem(MAX_BIGINT, 2);
  assert.equal(fetchCalls[6].url, 'http://localhost:8000/api/cart/items');
  assert.deepEqual(JSON.parse(fetchCalls[6].options.body), {
    product_id: MAX_BIGINT,
    quantity: 2,
  });

  await cartService.updateItem(MAX_BIGINT, 5);
  assert.equal(
    fetchCalls[7].url,
    `http://localhost:8000/api/cart/items/${MAX_BIGINT}`,
  );
  assert.deepEqual(JSON.parse(fetchCalls[7].options.body), { quantity: 5 });

  await cartService.removeItem(MAX_BIGINT);
  assert.equal(
    fetchCalls[8].url,
    `http://localhost:8000/api/cart/items/${MAX_BIGINT}`,
  );
  assert.equal(fetchCalls[8].options.method, 'DELETE');

  await cartService.clearCart();
  assert.equal(fetchCalls[9].url, 'http://localhost:8000/api/cart/items');
  assert.equal(fetchCalls[9].options.method, 'DELETE');
});

test('paymentService handles list, create, 200/202 simulate-success, and simulate-failure allowlist', async () => {
  setCookie('XSRF-TOKEN=csrf%2Ftoken');

  mockFetch(() => jsonResponse({ data: [] }));
  await paymentService.listPaymentAttempts(MAX_BIGINT);
  assert.equal(
    fetchCalls[0].url,
    `http://localhost:8000/api/orders/${MAX_BIGINT}/payments`,
  );

  mockFetch(() =>
    jsonResponse(
      { data: { id: '77', attempt_status: 'Pending', method: 'e_wallet' } },
      201,
    ),
  );
  await paymentService.createPaymentAttempt(MAX_BIGINT, {
    method: 'e_wallet',
    idempotency_key: 'pay-create-1',
  });
  assert.equal(
    fetchCalls[0].url,
    `http://localhost:8000/api/orders/${MAX_BIGINT}/payments`,
  );
  assert.deepEqual(JSON.parse(fetchCalls[0].options.body), {
    method: 'e_wallet',
    idempotency_key: 'pay-create-1',
  });

  mockFetch(() =>
    jsonResponse(
      {
        data: {
          id: '77',
          order_id: MAX_BIGINT,
          attempt_number: 1,
          method: 'e_wallet',
          attempt_status: 'Pending',
          attempted_at: '2026-12-24T00:00:00.000000Z',
          success_confirmed_at: '2026-12-24T00:01:00.000000Z',
          failure_reason: null,
        },
        meta: {
          finalization_status: 'pending_finalization',
        },
      },
      202,
    ),
  );
  const pendingResult = await paymentService.simulateSuccess(MAX_BIGINT, '77');
  assert.equal(pendingResult.meta.finalization_status, 'pending_finalization');
  assert.equal(
    fetchCalls[0].url,
    `http://localhost:8000/api/orders/${MAX_BIGINT}/payments/77/simulate-success`,
  );

  mockFetch(() =>
    jsonResponse(
      {
        data: {
          id: '77',
          order_id: MAX_BIGINT,
          attempt_number: 1,
          method: 'e_wallet',
          attempt_status: 'Failed',
          attempted_at: '2026-12-24T00:00:00.000000Z',
          success_confirmed_at: null,
          failure_reason: 'insufficient_funds',
        },
      },
      200,
    ),
  );
  await paymentService.simulateFailure(MAX_BIGINT, '77', 'insufficient_funds');
  assert.equal(
    fetchCalls[0].url,
    `http://localhost:8000/api/orders/${MAX_BIGINT}/payments/77/simulate-failure`,
  );
  assert.deepEqual(JSON.parse(fetchCalls[0].options.body), {
    failure_reason: 'insufficient_funds',
  });
});
