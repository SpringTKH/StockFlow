import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import {
  after,
  afterEach,
  before,
  beforeEach,
  test,
} from 'node:test';
import { JSDOM } from 'jsdom';
import { createServer } from 'vite';

let vite;
let dom;
let React;
let createRoot;
let act;
let MemoryRouter;
let AuthProvider;
let AppRouter;
let authService;
let ApiError;
let root;
let fetchCalls;
let originalFetch;
let originalGlobals;
let originalGetCurrentUser;

const user = {
  id: 8,
  name: 'Test User',
  email: 'test@example.test',
  account_country: 'MY',
  default_currency: 'MYR',
  roles: ['Customer'],
};

const publicProduct = {
  id: '9007199254740993',
  name: 'Desk Lamp',
  description: 'Adjustable task lighting.',
  category: { id: 4, name: 'Lighting' },
  image_reference: 'products/desk-lamp.webp',
};

function response(data, meta = {}) {
  return {
    data,
    meta: {
      current_page: 1,
      per_page: 20,
      total: data.length,
      last_page: 1,
      ...meta,
    },
  };
}

before(async () => {
  process.env.VITE_API_BASE_URL = 'http://localhost:8000/api';
  dom = new JSDOM('<!doctype html><html><body></body></html>', {
    url: 'http://localhost:5173',
  });

  originalGlobals = new Map(
    ['window', 'document', 'navigator', 'HTMLElement', 'IS_REACT_ACT_ENVIRONMENT'].map(
      (key) => [key, Object.getOwnPropertyDescriptor(globalThis, key)],
    ),
  );
  Object.defineProperties(globalThis, {
    window: { configurable: true, value: dom.window },
    document: { configurable: true, value: dom.window.document },
    navigator: { configurable: true, value: dom.window.navigator },
    HTMLElement: { configurable: true, value: dom.window.HTMLElement },
    IS_REACT_ACT_ENVIRONMENT: { configurable: true, value: true },
  });

  React = await import('react');
  ({ act } = React);
  ({ createRoot } = await import('react-dom/client'));
  ({ MemoryRouter } = await import('react-router-dom'));

  vite = await createServer({
    appType: 'custom',
    configFile: false,
    logLevel: 'error',
    root: process.cwd(),
    server: { hmr: false, middlewareMode: true },
  });

  ({ AuthProvider } = await vite.ssrLoadModule('/src/app/AuthContext.tsx'));
  ({ default: AppRouter } = await vite.ssrLoadModule('/src/app/router.tsx'));
  ({ authService } = await vite.ssrLoadModule('/src/services/api/authService.ts'));
  ({ ApiError } = await vite.ssrLoadModule('/src/services/api/apiError.ts'));
  originalFetch = globalThis.fetch;
  originalGetCurrentUser = authService.getCurrentUser;
});

after(async () => {
  globalThis.fetch = originalFetch;
  await vite.close();
  dom.window.close();

  for (const [key, descriptor] of originalGlobals) {
    if (descriptor) {
      Object.defineProperty(globalThis, key, descriptor);
    } else {
      delete globalThis[key];
    }
  }
});

beforeEach(() => {
  document.cookie = 'XSRF-TOKEN=test-token; path=/';
  authService.getCurrentUser = async () => {
    throw new ApiError({ message: 'Authentication required.', status: 401 });
  };
  mockFetch(() => jsonResponse(response([publicProduct])));
});

afterEach(async () => {
  await unmountApp();
  authService.getCurrentUser = originalGetCurrentUser;
  document.cookie = 'XSRF-TOKEN=; Max-Age=0; path=/';
  globalThis.fetch = originalFetch;
});

function mockFetch(implementation) {
  fetchCalls = [];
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

async function mountApp(path = '/products', strictMode = false, observer = null) {
  const container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
  const app = strictMode
    ? React.createElement(React.StrictMode, null, React.createElement(AppRouter))
    : React.createElement(AppRouter);

  await act(async () => {
    root.render(
      React.createElement(
        MemoryRouter,
        { initialEntries: [path] },
        React.createElement(AuthProvider, null, app, observer),
      ),
    );
  });

  await flushUpdates();
}

async function unmountApp() {
  if (root) {
    await act(async () => {
      root.unmount();
    });
    root = undefined;
  }

  document.body.replaceChildren();
}

async function flushUpdates() {
  await act(async () => {
    await new Promise((resolve) => setTimeout(resolve, 0));
  });
}

function findButton(label) {
  return [...document.querySelectorAll('button')].find(
    (button) => button.textContent.trim() === label,
  );
}

async function clickButton(label) {
  const button = findButton(label);
  assert.ok(button, `${label} button should be present`);
  await act(async () => {
    button.click();
  });
  await flushUpdates();
}

async function clickLink(label) {
  const link = [...document.querySelectorAll('a')].find(
    (item) => item.textContent.trim() === label,
  );
  assert.ok(link, `${label} link should be present`);
  await act(async () => {
    link.dispatchEvent(new window.MouseEvent('click', {
      bubbles: true,
      cancelable: true,
      button: 0,
    }));
  });
  await flushUpdates();
}

function internalProduct({ cost = false, active = true } = {}) {
  const sellingPrice = {
    currency_code: 'MYR',
    selling_price: '18.50',
    price_version: 2,
  };
  return {
    ...publicProduct,
    sku: 'LAMP-001',
    selling_prices: [
      cost ? { ...sellingPrice, cost_price: '11.00' } : sellingPrice,
    ],
    is_active: active,
  };
}

test('Visitor can load public Products without seeing internal fields', async () => {
  await mountApp();

  assert.match(document.body.textContent, /Desk Lamp/);
  assert.match(document.body.textContent, /Lighting/);
  assert.match(document.body.textContent, /Adjustable task lighting/);
  assert.doesNotMatch(document.body.textContent, /LAMP-001|Selling price|Cost price|In stock/);
  assert.equal(document.querySelector('nav[aria-label="Application sidebar"]'), null);
  assert.equal(
    fetchCalls.filter(({ url }) => new URL(url).pathname === '/api/products')
      .length,
    1,
  );
});

test('Product list cards allow long unbroken names and descriptions to wrap', async () => {
  const name = 'LongProductName'.repeat(14);
  const description = 'LongDescription'.repeat(35);
  mockFetch(() => jsonResponse(response([{ ...publicProduct, name, description }])));
  const style = document.createElement('style');
  style.textContent = (await readFile(new URL('../src/styles/globals.css', import.meta.url), 'utf8'))
    .replace(/^@import[^\n]*\n/, '');
  document.head.append(style);

  try {
    await mountApp();
    const card = document.querySelector('.product-grid .product-card');
    assert.equal(card.querySelector('h3').textContent, name);
    assert.equal(card.querySelector('.product-card__description').textContent, description);
    assert.equal(window.getComputedStyle(card).overflowWrap, 'anywhere');
  } finally {
    style.remove();
  }
});

test('Visitor never renders price fields from an unexpected Product response', async () => {
  mockFetch(() => jsonResponse(response([{
    ...internalProduct({ cost: true }),
    selling_price: {
      currency_code: 'USD',
      selling_price: '42.75',
      price_version: 1,
    },
    availability_status: 'IN_STOCK',
  }])));

  await mountApp();

  assert.match(document.body.textContent, /Desk Lamp/);
  assert.doesNotMatch(document.body.textContent, /selling price|cost price|18\.50|11\.00|42\.75|\bin stock\b|LAMP-001/i);
  assert.equal(document.querySelector('.product-status'), null);
  assert.equal(document.querySelector('.product-card__price'), null);
});

test('signing out hides cached Product prices immediately', async () => {
  authService.getCurrentUser = async () => ({
    data: { ...user, roles: ['Admin'] },
  });
  mockFetch(({ options }) =>
    options?.method === 'POST'
      ? jsonResponse({ message: 'Signed out.' })
      : jsonResponse(response([internalProduct({ cost: true })])),
  );

  await mountApp();
  assert.match(document.body.textContent, /18\.50/);
  assert.match(document.body.textContent, /11\.00/);
  await clickButton('Sign out');

  assert.match(document.body.textContent, /Desk Lamp/);
  assert.doesNotMatch(document.body.textContent, /selling price|cost price|18\.50|11\.00/i);
});

test('signing out hides the prior catalogue until the public list reloads', async () => {
  authService.getCurrentUser = async () => ({ data: user });
  let signedOut = false;
  let resolvePublicList;
  mockFetch(({ options }) => {
    if (options?.method === 'POST') {
      signedOut = true;
      return jsonResponse({ message: 'Signed out.' });
    }
    if (signedOut) {
      return new Promise((resolve) => {
        resolvePublicList = resolve;
      });
    }
    return jsonResponse(response([{
      ...publicProduct,
      selling_price: { currency_code: 'MYR', selling_price: '18.50', price_version: 1 },
      availability_status: 'OUT_OF_STOCK',
    }]));
  });

  await mountApp();
  assert.match(document.body.textContent, /Out of stock/);
  await clickButton('Sign out');
  assert.match(document.body.textContent, /Loading Products/);
  assert.doesNotMatch(document.body.textContent, /18\.50|out of stock|Desk Lamp/i);

  await act(async () => {
    resolvePublicList(jsonResponse(response([publicProduct])));
  });
  await flushUpdates();
  assert.match(document.body.textContent, /Desk Lamp/);
  assert.doesNotMatch(document.body.textContent, /18\.50|out of stock/i);
});

test('Product list remains available while the initial session check is pending', async () => {
  let resolveSession;
  authService.getCurrentUser = () => new Promise((resolve) => {
    resolveSession = resolve;
  });
  mockFetch(() => jsonResponse(response([{
    ...publicProduct,
    selling_price: {
      currency_code: 'MYR',
      selling_price: '18.50',
      price_version: 2,
    },
  }])));

  await mountApp();

  assert.match(document.body.textContent, /Desk Lamp/);
  assert.doesNotMatch(document.body.textContent, /Checking your session/);
  assert.doesNotMatch(document.body.textContent, /Selling price|18\.50/i);

  await act(async () => {
    resolveSession({ data: user });
  });
  await flushUpdates();
  assert.match(document.body.textContent, /MYR 18\.50/);
});

test('Product list remains available when the session check returns a server error', async () => {
  authService.getCurrentUser = async () => {
    throw new ApiError({ message: 'Service unavailable.', status: 503 });
  };

  await mountApp();

  assert.match(document.body.textContent, /Desk Lamp/);
  assert.doesNotMatch(document.body.textContent, /Session check unavailable/);
  assert.doesNotMatch(document.body.textContent, /Service unavailable/);
});

test('Customer sees only the supplied default-currency price and availability', async () => {
  authService.getCurrentUser = async () => ({ data: user });
  mockFetch(() =>
    jsonResponse(response([{
      ...publicProduct,
      selling_price: {
        currency_code: 'MYR',
        selling_price: '18.50',
        price_version: 2,
      },
      availability_status: 'OUT_OF_STOCK',
    }])),
  );

  await mountApp();

  assert.match(document.body.textContent, /MYR 18\.50/);
  assert.match(document.body.textContent, /Out of stock/);
  assert.doesNotMatch(document.body.textContent, /LAMP-001|Cost price|USD/);
  assert.equal(document.querySelector('nav[aria-label="Application sidebar"]'), null);
});

test('Customer displays only the matching Backend price and hides internal fields', async () => {
  for (const currency of ['MYR', 'SGD', 'USD']) {
    await unmountApp();
    authService.getCurrentUser = async () => ({
      data: { ...user, default_currency: currency },
    });
    mockFetch(() => jsonResponse(response([{
      ...internalProduct({ cost: true, active: false }),
      selling_price: {
        currency_code: currency,
        selling_price: '1234567890.12',
        price_version: 3,
      },
      selling_prices: [
        { currency_code: 'EUR', selling_price: '99.00', cost_price: '88.00' },
      ],
      availability_status: 'IN_STOCK',
    }])));

    await mountApp();

    assert.match(document.body.textContent, new RegExp(`${currency} 1234567890\\.12`));
    assert.match(document.body.textContent, /In stock/);
    assert.doesNotMatch(document.body.textContent, /LAMP-001|Archived|EUR|99\.00|88\.00|cost price/i);
    assert.equal(document.querySelector('.product-card__price'), null);
  }
});

test('Customer does not display a Selling Price in another currency', async () => {
  authService.getCurrentUser = async () => ({ data: user });
  mockFetch(() => jsonResponse(response([{
    ...publicProduct,
    selling_price: { currency_code: 'USD', selling_price: '42.75', price_version: 1 },
    availability_status: 'OUT_OF_STOCK',
  }])));

  await mountApp();

  assert.match(document.body.textContent, /Out of stock/);
  assert.doesNotMatch(document.body.textContent, /USD|42\.75|selling price/i);
  assert.match(document.querySelector('[role="alert"]').textContent, /Price unavailable/);
});

test('Customer pagination preserves Backend price strings and availability', async () => {
  authService.getCurrentUser = async () => ({ data: user });
  mockFetch(({ url }) => {
    const page = Number(new URL(url).searchParams.get('page'));
    return jsonResponse(response([{
      ...publicProduct,
      id: String(page),
      name: `Customer Product ${page}`,
      selling_price: {
        currency_code: 'MYR',
        selling_price: page === 1 ? '10.00' : '20.00',
        price_version: 1,
      },
      availability_status: page === 1 ? 'IN_STOCK' : 'OUT_OF_STOCK',
    }], { current_page: page, total: 2, last_page: 2 }));
  });

  await mountApp();
  assert.match(document.body.textContent, /Customer Product 1/);
  assert.match(document.body.textContent, /MYR 10\.00/);
  assert.match(document.body.textContent, /In stock/);

  await clickButton('Next');
  assert.match(document.body.textContent, /Customer Product 2/);
  assert.match(document.body.textContent, /MYR 20\.00/);
  assert.match(document.body.textContent, /Out of stock/);
  assert.equal(findButton('Next').disabled, true);

  await clickButton('Previous');
  assert.match(document.body.textContent, /Customer Product 1/);
});

test('authentication resolution reloads Products and ignores a late public response', async () => {
  let resolveSession;
  let resolvePublicList;
  let requests = 0;
  authService.getCurrentUser = () => new Promise((resolve) => {
    resolveSession = resolve;
  });
  mockFetch(() => {
    requests += 1;
    if (requests === 1) {
      return new Promise((resolve) => {
        resolvePublicList = resolve;
      });
    }
    return jsonResponse(response([{
      ...publicProduct,
      name: 'Customer Product',
      selling_price: { currency_code: 'MYR', selling_price: '18.50', price_version: 1 },
      availability_status: 'OUT_OF_STOCK',
    }]));
  });

  await mountApp();
  await act(async () => {
    resolveSession({ data: user });
  });
  await flushUpdates();
  assert.equal(requests, 2);
  assert.match(document.body.textContent, /Customer Product/);
  assert.match(document.body.textContent, /MYR 18\.50/);
  assert.match(document.body.textContent, /Out of stock/);

  await act(async () => {
    resolvePublicList(jsonResponse(response([{ ...publicProduct, name: 'Stale public Product' }])));
  });
  await flushUpdates();
  assert.match(document.body.textContent, /Customer Product/);
  assert.doesNotMatch(document.body.textContent, /Stale public Product/);
});

test('a refreshed Customer currency reloads the catalogue without showing the old price', async () => {
  const { useAuth } = await vite.ssrLoadModule('/src/app/useAuth.ts');
  let latestAuth;
  function AuthObserver() {
    latestAuth = useAuth();
    return null;
  }

  let currentUser = user;
  let resolveNewList;
  authService.getCurrentUser = async () => ({ data: currentUser });
  mockFetch(() => {
    if (currentUser.default_currency === 'SGD') {
      return new Promise((resolve) => {
        resolveNewList = resolve;
      });
    }
    return jsonResponse(response([{
      ...publicProduct,
      selling_price: { currency_code: 'MYR', selling_price: '18.50', price_version: 1 },
      availability_status: 'IN_STOCK',
    }]));
  });

  await mountApp('/products', false, React.createElement(AuthObserver));
  assert.match(document.body.textContent, /MYR 18\.50/);
  currentUser = { ...user, account_country: 'SG', default_currency: 'SGD' };
  await act(async () => {
    await latestAuth.refreshUser();
  });
  assert.match(document.body.textContent, /Loading Products/);
  assert.doesNotMatch(document.body.textContent, /MYR|18\.50/);

  await act(async () => {
    resolveNewList(jsonResponse(response([{
      ...publicProduct,
      selling_price: { currency_code: 'SGD', selling_price: '24.00', price_version: 2 },
      availability_status: 'OUT_OF_STOCK',
    }])));
  });
  await flushUpdates();
  assert.match(document.body.textContent, /SGD 24\.00/);
  assert.match(document.body.textContent, /Out of stock/);
});

test('Customer opens Product Details from the list and returns to Products', async () => {
  authService.getCurrentUser = async () => ({ data: user });
  const product = {
    ...internalProduct({ cost: true, active: false }),
    selling_price: { currency_code: 'MYR', selling_price: '18.50', price_version: 2 },
    selling_prices: [{ currency_code: 'USD', selling_price: '99.00', cost_price: '88.00' }],
    availability_status: 'OUT_OF_STOCK',
  };
  mockFetch(({ url }) =>
    new URL(url).pathname === '/api/products'
      ? jsonResponse(response([product]))
      : jsonResponse({ data: product }),
  );

  await mountApp();
  const detailLink = [...document.querySelectorAll('a')].find(
    (link) => link.textContent.trim() === 'View Details',
  );
  assert.equal(detailLink.getAttribute('href'), `/products/${publicProduct.id}`);
  await clickLink('View Details');

  assert.match(document.body.textContent, /Product Details/);
  assert.match(document.body.textContent, /Desk Lamp/);
  assert.match(document.body.textContent, /Lighting/);
  assert.match(document.body.textContent, /Adjustable task lighting/);
  assert.match(document.body.textContent, /MYR 18\.50/);
  assert.match(document.body.textContent, /Out of stock/);
  assert.match(document.body.textContent, /Image preview unavailable/);
  assert.doesNotMatch(document.body.textContent, /LAMP-001|Archived|USD|99\.00|88\.00|cost price/i);
  assert.ok(document.querySelector('.dashboard-shell'));
  assert.equal(document.querySelectorAll('img').length, 0);
  assert.equal(
    document.querySelector('nav[aria-label="Breadcrumb"] [aria-current="page"]').textContent,
    'Product Details',
  );
  assert.ok(fetchCalls.some(({ url }) =>
    new URL(url).pathname === `/api/products/${publicProduct.id}`));

  await clickLink('Back to Products');
  assert.ok(document.querySelector('.product-grid'));
});

test('Visitor detail navigation encodes a string ID and hides unexpected restricted fields', async () => {
  const id = '9007199254740993/a?b';
  const product = {
    ...internalProduct({ cost: true, active: false }),
    id,
    selling_price: { currency_code: 'USD', selling_price: '42.75', price_version: 1 },
    availability_status: 'IN_STOCK',
  };
  mockFetch(({ url }) =>
    new URL(url).pathname === '/api/products'
      ? jsonResponse(response([product]))
      : jsonResponse({ data: product }),
  );

  await mountApp();
  const detailLink = [...document.querySelectorAll('a')].find(
    (link) => link.textContent.trim() === 'View Details',
  );
  assert.equal(detailLink.getAttribute('href'), `/products/${encodeURIComponent(id)}`);
  await clickLink('View Details');
  assert.ok(document.querySelector('.public-shell'));
  assert.match(document.body.textContent, /Desk Lamp/);
  assert.doesNotMatch(document.body.textContent, /LAMP-001|Archived|selling price|cost price|42\.75|18\.50|11\.00|\bin stock\b/i);
  assert.ok(fetchCalls.some(({ url }) =>
    new URL(url).pathname === `/api/products/${encodeURIComponent(id)}`));
  await clickLink('Back to Products');
  assert.ok(document.querySelector('.product-grid'));
});

test('Detail hides restricted fields while authentication is unresolved and reloads afterward', async () => {
  let resolveSession;
  authService.getCurrentUser = () => new Promise((resolve) => {
    resolveSession = resolve;
  });
  const product = {
    ...internalProduct({ cost: true, active: false }),
    selling_price: { currency_code: 'MYR', selling_price: '18.50', price_version: 1 },
    availability_status: 'IN_STOCK',
  };
  mockFetch(() => jsonResponse({ data: product }));

  await mountApp('/products/42');
  assert.match(document.body.textContent, /Desk Lamp/);
  assert.doesNotMatch(document.body.textContent, /LAMP-001|Archived|18\.50|11\.00|\bin stock\b/i);
  await act(async () => {
    resolveSession({ data: user });
  });
  await flushUpdates();
  assert.equal(fetchCalls.length, 2);
  assert.match(document.body.textContent, /MYR 18\.50/);
  assert.equal(document.querySelector('.product-availability').textContent, 'In stock');
  assert.doesNotMatch(document.body.textContent, /LAMP-001|Archived|11\.00/i);
});

test('Detail ignores a late response from a previous authentication context', async () => {
  let resolveSession;
  let resolvePublicDetail;
  let requests = 0;
  authService.getCurrentUser = () => new Promise((resolve) => {
    resolveSession = resolve;
  });
  mockFetch(() => {
    requests += 1;
    if (requests === 1) {
      return new Promise((resolve) => {
        resolvePublicDetail = resolve;
      });
    }
    return jsonResponse({ data: {
      ...publicProduct,
      name: 'Customer Product',
      selling_price: { currency_code: 'MYR', selling_price: '18.50', price_version: 1 },
      availability_status: 'OUT_OF_STOCK',
    } });
  });

  await mountApp('/products/42');
  assert.match(document.body.textContent, /Loading Product/);
  await act(async () => {
    resolveSession({ data: user });
  });
  await flushUpdates();
  assert.match(document.body.textContent, /Customer Product/);
  await act(async () => {
    resolvePublicDetail(jsonResponse({ data: { ...publicProduct, name: 'Stale Product' } }));
  });
  await flushUpdates();
  assert.match(document.body.textContent, /Customer Product/);
  assert.doesNotMatch(document.body.textContent, /Stale Product/);
});

test('Detail hides Customer data during sign-out and reloads the public response', async () => {
  authService.getCurrentUser = async () => ({ data: user });
  let signedOut = false;
  let resolvePublicDetail;
  mockFetch(({ options }) => {
    if (options?.method === 'POST') {
      signedOut = true;
      return jsonResponse({ message: 'Signed out.' });
    }
    if (signedOut) {
      return new Promise((resolve) => {
        resolvePublicDetail = resolve;
      });
    }
    return jsonResponse({ data: {
      ...publicProduct,
      selling_price: { currency_code: 'MYR', selling_price: '18.50', price_version: 1 },
      availability_status: 'OUT_OF_STOCK',
    } });
  });

  await mountApp('/products/42');
  assert.match(document.body.textContent, /MYR 18\.50/);
  await clickButton('Sign out');
  assert.match(document.body.textContent, /Loading Product/);
  assert.doesNotMatch(document.body.textContent, /18\.50|out of stock|Desk Lamp/i);
  await act(async () => {
    resolvePublicDetail(jsonResponse({ data: publicProduct }));
  });
  await flushUpdates();
  assert.match(document.body.textContent, /Desk Lamp/);
  assert.doesNotMatch(document.body.textContent, /18\.50|out of stock/i);
});

test('Detail StrictMode effect replay does not duplicate its request', async () => {
  mockFetch(() => jsonResponse({ data: publicProduct }));
  await mountApp('/products/42', true);
  assert.equal(fetchCalls.length, 1);
});

test('Detail hides a Customer price in the wrong currency', async () => {
  authService.getCurrentUser = async () => ({ data: user });
  mockFetch(() => jsonResponse({ data: {
    ...publicProduct,
    selling_price: { currency_code: 'USD', selling_price: '42.75', price_version: 1 },
    availability_status: 'OUT_OF_STOCK',
  } }));

  await mountApp('/products/42');
  assert.match(document.body.textContent, /Price unavailable/);
  assert.match(document.body.textContent, /Out of stock/);
  assert.doesNotMatch(document.body.textContent, /USD|42\.75/);
});

test('Detail preserves internal role visibility without exposing Cost Price to Staff or Viewer', async () => {
  for (const role of ['Admin', 'Manager', 'Staff', 'Viewer']) {
    await unmountApp();
    authService.getCurrentUser = async () => ({ data: { ...user, roles: [role] } });
    mockFetch(() => jsonResponse({ data: internalProduct({ cost: true, active: false }) }));

    await mountApp('/products/42');
    assert.ok(document.querySelector('.dashboard-shell'));
    assert.match(document.body.textContent, /LAMP-001/);
    assert.match(document.body.textContent, /Archived/);
    assert.match(document.body.textContent, /MYR selling price/);
    if (role === 'Admin' || role === 'Manager') {
      assert.match(document.body.textContent, /cost price|11\.00/i);
    } else {
      assert.doesNotMatch(document.body.textContent, /cost price|11\.00/i);
    }
  }
});

test('Detail handles invalid, missing, and ineligible Product responses as not found', async () => {
  for (const id of ['invalid', '999999999999999999', '42']) {
    await unmountApp();
    mockFetch(() => jsonResponse({ error: { message: 'Private details' } }, 404));
    await mountApp(`/products/${id}`);
    assert.match(document.body.textContent, /Product not found/);
    assert.doesNotMatch(document.body.textContent, /Private details|Desk Lamp/);
    assert.ok([...document.querySelectorAll('a')].some((link) =>
      link.textContent.trim() === 'Back to Products'));
  }
});

test('Detail reports safe authorization and server errors and allows retry', async () => {
  for (const [status, message] of [
    [401, /session may have expired/i],
    [403, /do not have permission/i],
    [500, /could not be loaded/i],
  ]) {
    await unmountApp();
    let attempts = 0;
    mockFetch(() => {
      attempts += 1;
      return attempts === 1
        ? jsonResponse({ error: { message: 'Private server details' } }, status)
        : jsonResponse({ data: publicProduct });
    });
    await mountApp('/products/42');
    assert.match(document.body.textContent, message);
    assert.doesNotMatch(document.body.textContent, /Private server details/);
    await clickButton('Retry');
    assert.match(document.body.textContent, /Desk Lamp/);
  }
});

test('Detail shows loading and retries after a network failure', async () => {
  let completeRequest;
  let attempts = 0;
  mockFetch(() => {
    attempts += 1;
    return attempts === 1
      ? new Promise((resolve) => { completeRequest = resolve; })
      : Promise.reject(new Error('Private connection detail'));
  });
  await mountApp('/products/42');
  assert.match(document.body.textContent, /Loading Product/);
  await act(async () => {
    completeRequest(jsonResponse({ error: { message: 'Private' } }, 500));
  });
  await flushUpdates();
  await clickButton('Retry');
  assert.match(document.body.textContent, /could not be loaded/i);
  assert.doesNotMatch(document.body.textContent, /Private/);
  assert.ok(findButton('Retry'));
});

test('Staff and Viewer see SKU and selling price without Cost Price', async () => {
  for (const role of ['Staff', 'Viewer']) {
    await unmountApp();
    authService.getCurrentUser = async () => ({
      data: { ...user, roles: [role] },
    });
    mockFetch(() =>
      jsonResponse(response([internalProduct({ active: false })])),
    );

    await mountApp();

    assert.match(document.body.textContent, /LAMP-001/);
    assert.match(document.body.textContent, /MYR selling price/);
    assert.match(document.body.textContent, /18\.50/);
    assert.match(document.body.textContent, /Archived/);
    assert.doesNotMatch(document.body.textContent, /Cost price|11\.00/);
    assert.ok(
      [...document.querySelectorAll('nav[aria-label="Primary navigation"] a')]
        .some((link) => link.getAttribute('href') === '/products'),
    );
  }
});

test('Admin and Manager see Cost Price and lifecycle status supplied by Backend', async () => {
  for (const role of ['Admin', 'Manager']) {
    await unmountApp();
    authService.getCurrentUser = async () => ({
      data: { ...user, roles: [role] },
    });
    mockFetch(() =>
      jsonResponse(response([internalProduct({ cost: true, active: false })])),
    );

    await mountApp();

    assert.match(document.body.textContent, /LAMP-001/);
    assert.match(document.body.textContent, /MYR selling price/);
    assert.match(document.body.textContent, /MYR cost price/);
    assert.match(document.body.textContent, /11\.00/);
    assert.match(document.body.textContent, /Archived/);
  }
});

test('loading and empty Product states are distinct', async () => {
  let completeRequest;
  mockFetch(() => new Promise((resolve) => {
    completeRequest = resolve;
  }));

  await mountApp();
  assert.match(document.body.textContent, /Loading Products/);
  assert.doesNotMatch(document.body.textContent, /No Products are available yet/);

  await act(async () => {
    completeRequest(jsonResponse(response([])));
  });
  await flushUpdates();

  assert.match(document.body.textContent, /No Products are available yet/);
  assert.match(document.body.textContent, /0 Products total/);
});

test('Product API errors show safe retryable errors', async () => {
  let attempts = 0;
  mockFetch(() => {
    attempts += 1;
    return attempts === 1
      ? jsonResponse(
          { error: { code: 'INTERNAL_ERROR', message: 'Private server details.' } },
          503,
        )
      : jsonResponse(response([publicProduct]));
  });

  await mountApp();
  assert.match(document.body.textContent, /Products could not be loaded/);
  assert.doesNotMatch(document.body.textContent, /Private server details/);

  await clickButton('Retry');

  assert.equal(attempts, 2);
  assert.match(document.body.textContent, /Desk Lamp/);
});

test('pagination uses Backend metadata and enforces Previous and Next boundaries', async () => {
  mockFetch(({ url }) => {
    const requestedPage = Number(new URL(url).searchParams.get('page') ?? 1);
    const pageProduct = {
      ...publicProduct,
      id: String(requestedPage),
      name: `Product page ${requestedPage}`,
    };
    return jsonResponse(response([pageProduct], {
      current_page: requestedPage,
      total: 45,
      last_page: 3,
    }));
  });

  await mountApp();
  assert.match(document.body.textContent, /Product page 1/);
  assert.match(document.body.textContent, /45 Products total/);
  assert.match(document.body.textContent, /Page 1 of 3/);
  assert.equal(findButton('Previous').disabled, true);
  assert.equal(findButton('Next').disabled, false);

  await clickButton('Next');
  assert.match(document.body.textContent, /Product page 2/);
  assert.match(document.body.textContent, /Page 2 of 3/);
  assert.equal(findButton('Previous').disabled, false);

  await clickButton('Next');
  assert.match(document.body.textContent, /Product page 3/);
  assert.match(document.body.textContent, /Page 3 of 3/);
  assert.equal(findButton('Next').disabled, true);

  await clickButton('Previous');
  assert.match(document.body.textContent, /Product page 2/);
  await clickButton('Previous');
  assert.match(document.body.textContent, /Product page 1/);

  assert.deepEqual(
    fetchCalls.map(({ url }) => new URL(url).searchParams.get('page')),
    ['1', '2', '3', '2', '1'],
  );
});

test('StrictMode effect replay does not duplicate the initial Product request', async () => {
  await mountApp('/products', true);

  assert.equal(
    fetchCalls.filter(({ url }) => new URL(url).pathname === '/api/products')
      .length,
    1,
  );
});

test('Visitor cannot enter the protected Dashboard route', async () => {
  await mountApp('/');

  assert.match(document.body.textContent, /Sign in to continue/);
  assert.doesNotMatch(document.body.textContent, /Welcome, Test User/);
});

test('only Admin and Manager see lifecycle and Edit controls for internal Products', async () => {
  for (const role of ['Admin', 'Manager', 'Staff', 'Viewer', 'Customer', 'Visitor']) {
    await unmountApp();
    authService.getCurrentUser = role === 'Visitor'
      ? async () => {
          throw new ApiError({ message: 'Authentication required.', status: 401 });
        }
      : async () => ({ data: { ...user, roles: [role] } });

    const products = role === 'Visitor' || role === 'Customer'
      ? [publicProduct]
      : [
          internalProduct({ cost: role === 'Admin' || role === 'Manager' }),
          { ...internalProduct({ active: false }), id: '2', name: 'Archived Lamp' },
        ];
    mockFetch(() => jsonResponse(response(products)));
    await mountApp();

    const canManage = role === 'Admin' || role === 'Manager';
    const canViewPrices = ['Admin', 'Manager', 'Staff', 'Viewer'].includes(role);
    assert.equal(Boolean(findButton('Archive')), canManage, role);
    assert.equal(Boolean(findButton('Reactivate')), canManage, role);
    assert.equal(document.querySelectorAll('a[href$="/edit"]').length, canManage ? 2 : 0, role);
    assert.equal(Boolean(document.querySelector('a[href="/products/create"]')), canManage, role);
    const pricingLink = [...document.querySelectorAll('a')].find(
      (link) => link.textContent.trim() === 'View Prices',
    );
    assert.equal(
      pricingLink?.getAttribute('href') ?? null,
      canViewPrices
        ? `/products/${encodeURIComponent(publicProduct.id)}/prices`
        : null,
      `${role} Product Pricing entry`,
    );
    if (role === 'Staff' || role === 'Viewer') {
      assert.match(document.body.textContent, /Active/);
      assert.match(document.body.textContent, /Archived/);
    }
    if (role === 'Visitor' || role === 'Customer') {
      assert.equal(document.querySelector('.product-status'), null);
    }
  }
});

test('Archive requires confirmation, supports cancellation, and uses the authoritative response', async () => {
  authService.getCurrentUser = async () => ({ data: { ...user, roles: ['Admin'] } });
  const active = internalProduct({ cost: true });
  const other = { ...active, id: '2', name: 'Other Product' };
  mockFetch(({ options = {} }) =>
    options.method === 'PATCH'
      ? jsonResponse({ data: { ...active, name: 'Server updated lamp', is_active: false } })
      : jsonResponse(response([active, other])),
  );

  await mountApp();
  await clickButton('Archive');
  assert.match(document.body.textContent, /Archive Desk Lamp\?/);
  assert.match(document.body.textContent, /not permanently delete/);
  assert.equal(fetchCalls.filter(({ options }) => options?.method === 'PATCH').length, 0);
  await clickButton('Cancel');
  assert.equal(fetchCalls.filter(({ options }) => options?.method === 'PATCH').length, 0);

  await clickButton('Archive');
  await clickButton('Confirm Archive');
  const mutation = fetchCalls.find(({ options }) => options?.method === 'PATCH');
  assert.equal(new URL(mutation.url).pathname, `/api/products/${publicProduct.id}/archive`);
  assert.equal(mutation.options.body, undefined);
  assert.match(document.body.textContent, /Product archived successfully/);
  assert.match(document.body.textContent, /Server updated lamp/);
  assert.match(document.body.textContent, /Other Product/);
  const card = [...document.querySelectorAll('.product-card')].find(
    (element) => element.textContent.includes('Server updated lamp'),
  );
  assert.match(card.textContent, /Archived/);
  assert.ok([...card.querySelectorAll('button')].some((button) => button.textContent === 'Reactivate'));
  assert.ok(card.querySelector('a[href$="/edit"]'));
  assert.match(document.body.textContent, /2 Products total/);
});

test('Reactivate confirms and replaces the archived state from the response', async () => {
  authService.getCurrentUser = async () => ({ data: { ...user, roles: ['Manager'] } });
  const archived = internalProduct({ cost: true, active: false });
  mockFetch(({ options = {} }) =>
    options.method === 'PATCH'
      ? jsonResponse({ data: { ...archived, is_active: true } })
      : jsonResponse(response([archived])),
  );

  await mountApp();
  await clickButton('Reactivate');
  assert.match(document.body.textContent, /Reactivate Desk Lamp\?/);
  assert.equal(fetchCalls.filter(({ options }) => options?.method === 'PATCH').length, 0);
  await clickButton('Confirm Reactivation');

  const mutation = fetchCalls.find(({ options }) => options?.method === 'PATCH');
  assert.equal(new URL(mutation.url).pathname, `/api/products/${publicProduct.id}/reactivate`);
  assert.equal(mutation.options.body, undefined);
  assert.match(document.body.textContent, /Product reactivated successfully/);
  assert.equal(document.querySelector('.product-status').textContent, 'Active');
  assert.ok(findButton('Archive'));
  assert.equal(findButton('Reactivate'), undefined);
});

test('reactivation conflict explains archived Category and preserves state for retry or edit', async () => {
  authService.getCurrentUser = async () => ({ data: { ...user, roles: ['Manager'] } });
  const archived = internalProduct({ cost: true, active: false });
  let attempts = 0;
  mockFetch(({ options = {} }) => {
    if (options.method !== 'PATCH') {
      return jsonResponse(response([archived]));
    }
    attempts += 1;
    return attempts === 1
      ? jsonResponse({ error: { code: 'CONFLICT', message: 'private details' } }, 409)
      : jsonResponse({ data: { ...archived, is_active: true } });
  });

  await mountApp();
  await clickButton('Reactivate');
  await clickButton('Confirm Reactivation');
  assert.match(document.body.textContent, /Category is archived/);
  assert.match(document.body.textContent, /reassign it to an Active Category/);
  assert.doesNotMatch(document.body.textContent, /private details/);
  assert.equal(document.querySelector('.product-status').textContent, 'Archived');
  assert.ok(document.querySelector(`a[href="/products/${publicProduct.id}/edit"]`));
  await clickButton('Confirm Reactivation');
  assert.equal(attempts, 2);
  assert.equal(document.querySelector('.product-status').textContent, 'Active');
});

test('archive errors retain Active state and surface safe actionable messages', async () => {
  for (const [status, message] of [
    [401, /session may have expired/],
    [403, /do not have permission/],
    [404, /no longer available/],
    [409, /because of a conflict/],
    [422, /request was rejected/],
    [500, /could not be archived/],
  ]) {
    await unmountApp();
    authService.getCurrentUser = async () => ({ data: { ...user, roles: ['Admin'] } });
    mockFetch(({ options = {} }) =>
      options.method === 'PATCH'
        ? jsonResponse({ error: { code: 'ERROR', message: 'private details' } }, status)
        : jsonResponse(response([internalProduct({ cost: true })])),
    );
    await mountApp();
    await clickButton('Archive');
    await clickButton('Confirm Archive');
    assert.match(document.body.textContent, message);
    assert.doesNotMatch(document.body.textContent, /private details/);
    assert.equal(document.querySelector('.product-status').textContent, 'Active');
    assert.ok(findButton('Confirm Archive'));
    await clickButton('Cancel');
    assert.ok(findButton('Archive'));
  }
});

test('pending lifecycle requests block duplicates and pagination for both actions', async () => {
  for (const active of [true, false]) {
    await unmountApp();
    authService.getCurrentUser = async () => ({ data: { ...user, roles: ['Admin'] } });
    const item = internalProduct({ cost: true, active });
    let resolveMutation;
    mockFetch(({ url, options = {} }) =>
      options.method === 'PATCH'
        ? new Promise((resolve) => { resolveMutation = resolve; })
        : jsonResponse(response([item], {
            current_page: Number(new URL(url).searchParams.get('page')),
            total: 21,
            last_page: 2,
          })),
    );
    await mountApp('/products', true);
    await clickButton(active ? 'Archive' : 'Reactivate');
    assert.equal(findButton('Next').disabled, true);
    const confirmButton = findButton(active ? 'Confirm Archive' : 'Confirm Reactivation');
    await act(async () => {
      confirmButton.click();
      confirmButton.click();
    });
    await flushUpdates();
    assert.equal(fetchCalls.filter(({ options }) => options?.method === 'PATCH').length, 1);
    assert.ok(findButton(active ? 'Archiving...' : 'Reactivating...').disabled);
    assert.equal(findButton('Next').disabled, true);
    await act(async () => {
      resolveMutation(jsonResponse({ data: { ...item, is_active: !active } }));
    });
    await flushUpdates();
    assert.equal(findButton('Next').disabled, false);
    await clickButton('Next');
    assert.match(document.body.textContent, /Page 2 of 2/);
    assert.equal(
      new URL(fetchCalls.filter(({ options }) => options?.method === 'GET').at(-1).url)
        .searchParams.get('page'),
      '2',
    );
  }
});

test('a later list load reflects the persisted lifecycle state', async () => {
  authService.getCurrentUser = async () => ({ data: { ...user, roles: ['Admin'] } });
  let item = internalProduct({ cost: true });
  mockFetch(({ options = {} }) => {
    if (options.method === 'PATCH') {
      item = { ...item, is_active: false };
      return jsonResponse({ data: item });
    }
    return jsonResponse(response([item]));
  });

  await mountApp();
  await clickButton('Archive');
  await clickButton('Confirm Archive');
  await unmountApp();
  await mountApp();
  assert.equal(document.querySelector('.product-status').textContent, 'Archived');
  assert.ok(findButton('Reactivate'));
});

test('safe numeric Backend IDs can be managed without changing Product identity', async () => {
  authService.getCurrentUser = async () => ({ data: { ...user, roles: ['Admin'] } });
  const item = { ...internalProduct({ cost: true }), id: 42 };
  mockFetch(({ options = {} }) =>
    options.method === 'PATCH'
      ? jsonResponse({ data: { ...item, is_active: false } })
      : jsonResponse(response([item])),
  );
  await mountApp();
  await clickButton('Archive');
  await clickButton('Confirm Archive');
  assert.equal(document.querySelector('.product-status').textContent, 'Archived');
  assert.ok(findButton('Reactivate'));
  assert.equal(
    new URL(fetchCalls.find(({ options }) => options?.method === 'PATCH').url).pathname,
    '/api/products/42/archive',
  );
});

test('unsafe numeric Backend IDs cannot trigger Product management actions', async () => {
  authService.getCurrentUser = async () => ({ data: { ...user, roles: ['Admin'] } });
  mockFetch(() => jsonResponse(response([
    { ...internalProduct({ cost: true }), id: 9007199254740992 },
  ])));
  await mountApp();
  assert.match(document.body.textContent, /Product ID cannot be represented safely/);
  assert.equal(findButton('Archive'), undefined);
  assert.equal(document.querySelector('a[href$="/edit"]'), null);
  assert.equal(fetchCalls.some(({ options }) => options?.method === 'PATCH'), false);
});

test('a lifecycle response after unmount does not reload the Product list', async () => {
  authService.getCurrentUser = async () => ({ data: { ...user, roles: ['Admin'] } });
  const item = internalProduct({ cost: true });
  let resolveMutation;
  mockFetch(({ options = {} }) =>
    options.method === 'PATCH'
      ? new Promise((resolve) => { resolveMutation = resolve; })
      : jsonResponse(response([item])),
  );
  await mountApp();
  await clickButton('Archive');
  await clickButton('Confirm Archive');
  const callsBeforeUnmount = fetchCalls.length;
  await unmountApp();
  await act(async () => {
    resolveMutation(jsonResponse({ data: { ...item, is_active: false } }));
  });
  await flushUpdates();
  assert.equal(fetchCalls.length, callsBeforeUnmount);
  assert.equal(document.body.textContent, '');
});
