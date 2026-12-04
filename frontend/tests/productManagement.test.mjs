import assert from 'node:assert/strict';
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
  roles: ['Admin'],
};

const categories = [
  { id: 4, name: 'Lighting', is_active: true },
  { id: 5, name: 'Furniture', is_active: true },
  { id: 6, name: 'Archived Category', is_active: false },
];

const product = {
  id: '9007199254740993',
  name: 'Desk Lamp',
  description: 'Adjustable task lighting.',
  category: { id: 6, name: 'Archived Category' },
  image_reference: 'products/desk-lamp.webp',
  sku: 'LAMP-001',
  selling_prices: [
    { currency_code: 'MYR', selling_price: '18.50', cost_price: '11.00' },
  ],
  is_active: true,
};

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
  authService.getCurrentUser = async () => ({ data: user });
  mockFetch(({ url }) => {
    const path = new URL(url).pathname;
    if (path === '/api/categories') {
      return jsonResponse({ data: categories });
    }
    if (path === '/api/products') {
      return jsonResponse({ data: [], meta: emptyMeta });
    }
    if (path === `/api/products/${product.id}`) {
      return jsonResponse({ data: product });
    }
    return jsonResponse({ error: { code: 'NOT_FOUND', message: 'Not found.' } }, 404);
  });
});

afterEach(async () => {
  await unmountApp();
  authService.getCurrentUser = originalGetCurrentUser;
  document.cookie = 'XSRF-TOKEN=; Max-Age=0; path=/';
  globalThis.fetch = originalFetch;
});

const emptyMeta = {
  current_page: 1,
  per_page: 20,
  total: 0,
  last_page: 1,
};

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

async function mountApp(path = '/products/create', strictMode = false) {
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
        React.createElement(AuthProvider, null, app),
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

async function setField(selector, value) {
  await act(async () => {
    const field = document.querySelector(selector);
    assert.ok(field, `${selector} should be present`);
    const tagName = field.tagName.toLowerCase();
    const prototype =
      tagName === 'textarea'
        ? dom.window.HTMLTextAreaElement.prototype
        : tagName === 'select'
          ? dom.window.HTMLSelectElement.prototype
          : dom.window.HTMLInputElement.prototype;
    const setter = Object.getOwnPropertyDescriptor(prototype, 'value').set;
    setter.call(field, value);
    field.dispatchEvent(
      new dom.window.Event(tagName === 'select' ? 'change' : 'input', {
        bubbles: true,
      }),
    );
  });
}

async function fillCreateForm() {
  await setField('#product-name', ' Desk Lamp ');
  await setField('#product-sku', ' LAMP-002 ');
  await setField('#product-category', '4');
  await setField('#product-description', ' Adjustable light. ');
  await setField('#product-image-reference', ' products/new-lamp.webp ');
}

test('only Admin and Manager can access Product Create and Edit routes', async () => {
  for (const role of ['Admin', 'Manager']) {
    await unmountApp();
    authService.getCurrentUser = async () => ({
      data: { ...user, roles: [role] },
    });
    await mountApp('/products/create');
    assert.match(document.body.textContent, /Create Product/);
  }

  for (const role of ['Staff', 'Viewer', 'Customer']) {
    await unmountApp();
    authService.getCurrentUser = async () => ({
      data: { ...user, roles: [role] },
    });
    await mountApp('/products/create');
    assert.match(document.body.textContent, /Access denied/);
    assert.doesNotMatch(document.body.textContent, /Loading Categories/);
  }

  await unmountApp();
  authService.getCurrentUser = async () => {
    throw new ApiError({ message: 'Authentication required.', status: 401 });
  };
  await mountApp('/products/9007199254740993/edit');
  assert.match(document.body.textContent, /Sign in/);
  assert.doesNotMatch(document.body.textContent, /Loading Product and Categories/);
});

test('Create offers only Active Categories and submits the contract payload', async () => {
  let submitted;
  mockFetch(({ url, options = {} }) => {
    const path = new URL(url).pathname;
    if (path === '/api/categories') {
      return jsonResponse({ data: categories });
    }
    if (path === '/api/products' && options.method === 'POST') {
      submitted = JSON.parse(options.body);
      return jsonResponse({ data: { ...product, ...submitted } }, 201);
    }
    if (path === '/api/products') {
      return jsonResponse({ data: [], meta: emptyMeta });
    }
    return jsonResponse({ error: { code: 'NOT_FOUND', message: 'Not found.' } }, 404);
  });

  await mountApp();
  const options = [...document.querySelectorAll('#product-category option')];
  assert.deepEqual(options.map((option) => option.value), ['', '4', '5']);

  await fillCreateForm();
  await clickButton('Create Product');

  assert.deepEqual(submitted, {
    name: 'Desk Lamp',
    sku: 'LAMP-002',
    category_id: 4,
    description: 'Adjustable light.',
    image_reference: 'products/new-lamp.webp',
  });
  assert.match(document.body.textContent, /Product created successfully/);
});

test('Create validation blocks an incomplete or non-ASCII SKU without a request', async () => {
  await mountApp();
  await clickButton('Create Product');
  assert.match(document.body.textContent, /Product name is required/);
  assert.match(document.body.textContent, /SKU is required/);
  assert.match(document.body.textContent, /Select a Category/);
  assert.equal(fetchCalls.some(({ options }) => options?.method === 'POST'), false);

  await setField('#product-name', 'Desk Lamp');
  await setField('#product-sku', 'LAMP-ë');
  await setField('#product-category', '4');
  await clickButton('Create Product');
  assert.match(document.body.textContent, /SKU must contain ASCII characters only/);
  assert.equal(fetchCalls.some(({ options }) => options?.method === 'POST'), false);
});

test('Create displays Backend field validation errors and can be retried', async () => {
  let attempts = 0;
  mockFetch(({ url, options = {} }) => {
    const path = new URL(url).pathname;
    if (path === '/api/categories') {
      return jsonResponse({ data: categories });
    }
    if (path === '/api/products' && options.method === 'POST') {
      attempts += 1;
      return attempts === 1
        ? jsonResponse(
            {
              error: {
                code: 'VALIDATION_ERROR',
                message: 'The given data was invalid.',
                errors: { sku: ['The SKU has already been taken.'] },
              },
            },
            422,
          )
        : jsonResponse({ data: product }, 201);
    }
    return jsonResponse({ data: [], meta: emptyMeta });
  });

  await mountApp();
  await fillCreateForm();
  await clickButton('Create Product');
  assert.match(document.body.textContent, /The SKU has already been taken/);

  await setField('#product-sku', 'LAMP-003');
  await clickButton('Create Product');
  assert.equal(attempts, 2);
  assert.match(document.body.textContent, /Product created successfully/);
});

test('Create explains an SKU conflict without claiming success', async () => {
  mockFetch(({ url, options = {} }) => {
    const path = new URL(url).pathname;
    if (path === '/api/categories') {
      return jsonResponse({ data: categories });
    }
    if (path === '/api/products' && options.method === 'POST') {
      return jsonResponse(
        {
          error: {
            code: 'PRODUCT_SKU_CONFLICT',
            message: 'A Product already uses this SKU.',
          },
        },
        409,
      );
    }
    return jsonResponse({ data: [], meta: emptyMeta });
  });

  await mountApp();
  await fillCreateForm();
  await clickButton('Create Product');

  assert.match(document.body.textContent, /A Product already uses this SKU/);
  assert.doesNotMatch(document.body.textContent, /Product created successfully/);
});

test('Create category loading errors offer a working retry', async () => {
  let attempts = 0;
  mockFetch(({ url }) => {
    if (new URL(url).pathname === '/api/categories') {
      attempts += 1;
      return attempts === 1
        ? jsonResponse(
            { error: { code: 'INTERNAL_ERROR', message: 'Unavailable.' } },
            503,
          )
        : jsonResponse({ data: categories });
    }
    return jsonResponse({ data: [], meta: emptyMeta });
  });

  await mountApp();
  assert.match(document.body.textContent, /Categories could not be loaded/);
  await clickButton('Retry');
  assert.equal(attempts, 2);
  assert.ok(document.querySelector('#product-category'));
});

test('Create prevents duplicate submissions while the request is pending', async () => {
  let resolveMutation;
  mockFetch(({ url, options = {} }) => {
    const path = new URL(url).pathname;
    if (path === '/api/categories') {
      return jsonResponse({ data: categories });
    }
    if (path === '/api/products' && options.method === 'POST') {
      return new Promise((resolve) => {
        resolveMutation = resolve;
      });
    }
    if (path === '/api/products') {
      return jsonResponse({ data: [], meta: emptyMeta });
    }
    return jsonResponse({ data: product });
  });

  await mountApp();
  await fillCreateForm();
  await clickButton('Create Product');
  const savingButton = findButton('Saving...');
  assert.ok(savingButton?.disabled);
  assert.equal(
    fetchCalls.filter(({ options }) => options?.method === 'POST').length,
    1,
  );

  await act(async () => {
    savingButton.click();
    resolveMutation(jsonResponse({ data: product }, 201));
  });
  await flushUpdates();
  assert.match(document.body.textContent, /Product created successfully/);
});

test('Edit retains its archived Category and updates without sending SKU', async () => {
  let submitted;
  let updateUrl;
  mockFetch(({ url, options = {} }) => {
    const parsedUrl = new URL(url);
    if (parsedUrl.pathname === '/api/categories') {
      return jsonResponse({ data: categories });
    }
    if (
      parsedUrl.pathname === `/api/products/${product.id}` &&
      (!options.method || options.method === 'GET')
    ) {
      return jsonResponse({ data: product });
    }
    if (parsedUrl.pathname.startsWith('/api/products/') && options.method === 'PUT') {
      updateUrl = parsedUrl.pathname;
      submitted = JSON.parse(options.body);
      return jsonResponse({ data: product });
    }
    if (parsedUrl.pathname === '/api/products') {
      return jsonResponse({ data: [], meta: emptyMeta });
    }
    return jsonResponse({ error: { code: 'NOT_FOUND', message: 'Not found.' } }, 404);
  });

  await mountApp(`/products/${product.id}/edit`);
  assert.match(document.body.textContent, /LAMP-001/);
  assert.equal(document.querySelector('#product-sku'), null);
  const options = [...document.querySelectorAll('#product-category option')];
  assert.deepEqual(options.map((option) => option.value), ['', '4', '5', '6']);
  assert.match(options.at(-1).textContent, /current, archived/);

  await setField('#product-name', 'Updated Lamp');
  await setField('#product-category', '6');
  await clickButton('Save Changes');

  assert.equal(updateUrl, `/api/products/${product.id}`);
  assert.deepEqual(submitted, {
    name: 'Updated Lamp',
    category_id: 6,
    description: 'Adjustable task lighting.',
    image_reference: 'products/desk-lamp.webp',
  });
  assert.equal(Object.hasOwn(submitted, 'sku'), false);
  assert.match(document.body.textContent, /Product updated successfully/);
});

test('Edit keeps a BIGINT Product ID as a string and shows a missing Product error', async () => {
  const requestedUrls = [];
  mockFetch(({ url }) => {
    requestedUrls.push(new URL(url).pathname);
    if (new URL(url).pathname === '/api/categories') {
      return jsonResponse({ data: categories });
    }
    if (new URL(url).pathname === `/api/products/${product.id}`) {
      return jsonResponse(
        { error: { code: 'NOT_FOUND', message: 'Not found.' } },
        404,
      );
    }
    return jsonResponse({ data: [], meta: emptyMeta });
  });

  await mountApp(`/products/${product.id}/edit`);
  assert.ok(requestedUrls.includes(`/api/products/${product.id}`));
  assert.match(
    document.body.textContent,
    /This Product or one of its Categories is no longer available/,
  );
});

test('StrictMode does not duplicate the Category request for Create', async () => {
  await mountApp('/products/create', true);
  assert.equal(
    fetchCalls.filter(
      ({ url }) => new URL(url).pathname === '/api/categories',
    ).length,
    1,
  );
});
