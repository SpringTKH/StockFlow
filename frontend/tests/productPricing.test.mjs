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

const productId = '9007199254740993';
const pricingPath = `/products/${productId}/prices`;
const product = {
  id: productId,
  name: 'Desk Lamp',
  description: 'Adjustable task lighting.',
  category: { id: 4, name: 'Lighting' },
  image_reference: 'products/desk-lamp.webp',
  sku: 'LAMP-001',
  selling_prices: [],
  is_active: true,
};
const prices = [
  {
    currency_code: 'MYR',
    selling_price: '18.50',
    cost_price: '11.00',
    price_version: 2,
  },
  {
    currency_code: 'SGD',
    selling_price: '5.25',
    cost_price: '3.10',
    price_version: 1,
  },
  {
    currency_code: 'USD',
    selling_price: '4.00',
    cost_price: '2.50',
    price_version: 3,
  },
];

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

async function setInputValue(name, value, currency = 'MYR') {
  const form = document.querySelector(
    `.product-price-form[aria-label="${currency} Price"]`,
  );
  const input = form?.querySelector(`[name="${name}"]`);
  assert.ok(input, `${name} input should be present`);
  const setter = Object.getOwnPropertyDescriptor(
    dom.window.HTMLInputElement.prototype,
    'value',
  ).set;

  await act(async () => {
    setter.call(input, value);
    input.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
  });
}

async function submitPriceForm(currency) {
  const form = document.querySelector(
    `.product-price-form[aria-label="${currency} Price"]`,
  );
  assert.ok(form, `${currency} Price form should be present`);
  await act(async () => {
    form.dispatchEvent(
      new dom.window.Event('submit', { bubbles: true, cancelable: true }),
    );
  });
  await flushUpdates();
}

function setCurrentRole(role) {
  authService.getCurrentUser = async () => ({
    data: {
      id: 8,
      name: 'Test User',
      email: 'test@example.test',
      account_country: 'MY',
      default_currency: 'MYR',
      roles: [role],
    },
  });
}

beforeEach(() => {
  document.cookie = 'XSRF-TOKEN=test-token; path=/';
  authService.getCurrentUser = async () => ({
    data: {
      id: 8,
      name: 'Test User',
      email: 'test@example.test',
      account_country: 'MY',
      default_currency: 'MYR',
      roles: ['Admin'],
    },
  });
  mockFetch(({ url }) => {
    const path = new URL(url).pathname;
    if (path === `/api/products/${productId}`) {
      return jsonResponse({ data: product });
    }
    if (path === `/api/products/${productId}/prices`) {
      return jsonResponse({ data: prices });
    }
    return jsonResponse(
      { error: { code: 'NOT_FOUND', message: 'Not found.' } },
      404,
    );
  });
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

async function mountApp(path = pricingPath, strictMode = false) {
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

async function clickButton(label) {
  const button = [...document.querySelectorAll('button')].find(
    (candidate) => candidate.textContent.trim() === label,
  );
  assert.ok(button, `${label} button should be present`);
  await act(async () => {
    button.click();
  });
  await flushUpdates();
}

test('Admin and Manager can manage prices while Staff and Viewer remain read-only', async () => {
  for (const role of ['Admin', 'Manager', 'Staff', 'Viewer']) {
    await unmountApp();
    authService.getCurrentUser = async () => ({
      data: {
        id: 8,
        name: 'Test User',
        email: 'test@example.test',
        account_country: 'MY',
        default_currency: 'MYR',
        roles: [role],
      },
    });
    mockFetch(({ url }) => {
      const path = new URL(url).pathname;
      return path.endsWith('/prices')
        ? jsonResponse({ data: prices })
        : jsonResponse({ data: product });
    });

    await mountApp();

    assert.match(document.body.textContent, /Product Pricing/, role);
    assert.match(document.body.textContent, /Desk Lamp/, role);
    assert.match(document.body.textContent, /Lighting/, role);
    assert.match(document.body.textContent, /Price version 2/, role);
    assert.deepEqual(
      fetchCalls.map(({ url }) => new URL(url).pathname).sort(),
      [
        `/api/products/${productId}`,
        `/api/products/${productId}/prices`,
      ],
      role,
    );
    assert.match(document.body.textContent, /MYR/);
    assert.match(document.body.textContent, /SGD/);
    assert.match(document.body.textContent, /USD/);
    assert.ok(
      [...document.querySelectorAll('a')].some(
        (link) => link.getAttribute('href') === '/products',
      ),
    );
    if (role === 'Admin' || role === 'Manager') {
      assert.match(document.body.textContent, /Cost Price/);
      assert.equal(
        document.querySelector(
          '.product-price-form[aria-label="MYR Price"] [name="cost_price"]',
        ).value,
        '11.00',
      );
      assert.equal(
        document.querySelectorAll('.product-pricing-page form').length,
        3,
      );
      assert.equal(
        document.querySelectorAll('.product-pricing-page input[type="text"]').length,
        6,
      );
    } else {
      assert.doesNotMatch(document.body.textContent, /Cost Price|11\.00/);
      assert.equal(document.querySelectorAll('.product-pricing-page form').length, 0);
    }
  }
});

test('Pricing breadcrumb is unique and the Products return link navigates back', async () => {
  mockFetch(({ url }) => {
    const path = new URL(url).pathname;
    if (path === `/api/products/${productId}`) {
      return jsonResponse({ data: product });
    }
    if (path === `/api/products/${productId}/prices`) {
      return jsonResponse({ data: prices });
    }
    if (path === '/api/products') {
      return jsonResponse({
        data: [product],
        meta: { current_page: 1, per_page: 20, total: 1, last_page: 1 },
      });
    }
    return jsonResponse(
      { error: { code: 'NOT_FOUND', message: 'Not found.' } },
      404,
    );
  });

  await mountApp();

  const breadcrumb = document.querySelector('nav[aria-label="Breadcrumb"]');
  assert.ok(breadcrumb);
  assert.deepEqual(
    [...breadcrumb.querySelectorAll('li')].map((item) => item.textContent.trim()),
    ['Home', 'Products', 'Pricing'],
  );
  assert.equal(
    [...document.querySelectorAll('h1, h2')].filter(
      (heading) => heading.textContent.trim() === 'Product Pricing',
    ).length,
    1,
  );

  const backLink = [...document.querySelectorAll('a')].find(
    (link) => link.textContent.trim() === 'Back to Products',
  );
  assert.equal(backLink?.getAttribute('href'), '/products');
  await act(async () => {
    backLink.click();
  });
  await flushUpdates();

  assert.match(document.querySelector('#products-heading').textContent, /Products/);
  assert.deepEqual(
    [...document.querySelector('nav[aria-label="Breadcrumb"]').querySelectorAll('li')]
      .map((item) => item.textContent.trim()),
    ['Home', 'Products'],
  );
});

test('all returned currencies are displayed without inventing missing records', async () => {
  setCurrentRole('Viewer');
  mockFetch(({ url }) => {
    const path = new URL(url).pathname;
    return path.endsWith('/prices')
      ? jsonResponse({ data: [prices[0], prices[2]] })
      : jsonResponse({ data: product });
  });

  await mountApp();

  assert.match(document.body.textContent, /MYR/);
  assert.match(document.body.textContent, /USD/);
  assert.doesNotMatch(document.body.textContent, /SGD/);
  assert.match(document.body.textContent, /18\.50/);
  assert.match(document.body.textContent, /4\.00/);
  assert.equal(document.querySelectorAll('.product-pricing__item').length, 2);
});

test('empty Product Price collection displays an empty state', async () => {
  setCurrentRole('Viewer');
  mockFetch(({ url }) =>
    new URL(url).pathname.endsWith('/prices')
      ? jsonResponse({ data: [] })
      : jsonResponse({ data: product }),
  );

  await mountApp();

  assert.match(document.body.textContent, /No prices are configured for this Product/);
  assert.equal(document.querySelectorAll('.product-pricing__item').length, 0);
});

test('Customer is denied Pricing route and Visitor is redirected to sign in', async () => {
  authService.getCurrentUser = async () => ({
    data: {
      id: 8,
      name: 'Test User',
      email: 'test@example.test',
      account_country: 'MY',
      default_currency: 'MYR',
      roles: ['Customer'],
    },
  });
  await mountApp();
  assert.match(document.body.textContent, /You do not have permission/);
  assert.equal(fetchCalls.length, 0);

  await unmountApp();
  authService.getCurrentUser = async () => {
    throw new ApiError({ message: 'Authentication required.', status: 401 });
  };
  await mountApp();
  assert.match(document.body.textContent, /Sign in/);
  assert.equal(fetchCalls.length, 0);
});

test('public Product Catalogue and protected Dashboard routes remain available as before', async () => {
  await mountApp('/products');
  assert.match(document.body.textContent, /Products/);
  assert.equal(
    fetchCalls.some(({ url }) => new URL(url).pathname === '/api/products'),
    true,
  );

  await unmountApp();
  authService.getCurrentUser = async () => {
    throw new ApiError({ message: 'Authentication required.', status: 401 });
  };
  await mountApp('/');
  assert.match(document.body.textContent, /Sign in to continue/);
});

test('Product and Price requests expose independent loading states', async () => {
  let resolveProduct;
  let resolvePrices;
  mockFetch(({ url }) =>
    new Promise((resolve) => {
      if (new URL(url).pathname.endsWith('/prices')) {
        resolvePrices = resolve;
      } else {
        resolveProduct = resolve;
      }
    }),
  );

  await mountApp();
  assert.match(document.body.textContent, /Loading Product\.\.\./);
  assert.match(document.body.textContent, /Loading Product Prices\.\.\./);

  await act(async () => {
    resolveProduct(jsonResponse({ data: product }));
    resolvePrices(jsonResponse({ data: prices }));
  });
  await flushUpdates();

  assert.match(document.body.textContent, /Desk Lamp/);
  assert.match(document.body.textContent, /MYR/);
});

test('Product not found and Product request failures are retryable', async () => {
  let productAttempts = 0;
  mockFetch(({ url }) => {
    if (new URL(url).pathname.endsWith('/prices')) {
      return jsonResponse({ data: prices });
    }
    productAttempts += 1;
    return productAttempts === 1
      ? jsonResponse(
          { error: { code: 'NOT_FOUND', message: 'Private detail.' } },
          404,
        )
      : jsonResponse({ data: product });
  });

  await mountApp();
  assert.match(document.body.textContent, /Product not found/);
  assert.doesNotMatch(document.body.textContent, /Private detail/);
  await clickButton('Retry Product');
  assert.match(document.body.textContent, /Desk Lamp/);
  assert.equal(productAttempts, 2);
});

test('Product loading failure shows a safe retryable error', async () => {
  let productAttempts = 0;
  mockFetch(({ url }) => {
    if (new URL(url).pathname.endsWith('/prices')) {
      return jsonResponse({ data: prices });
    }
    productAttempts += 1;
    return productAttempts === 1
      ? jsonResponse(
          { error: { code: 'INTERNAL_ERROR', message: 'Sensitive backend detail.' } },
          503,
        )
      : jsonResponse({ data: product });
  });

  await mountApp();
  assert.match(document.body.textContent, /Product details could not be loaded/);
  assert.doesNotMatch(document.body.textContent, /Sensitive backend detail/);

  await clickButton('Retry Product');

  assert.match(document.body.textContent, /Desk Lamp/);
  assert.equal(productAttempts, 2);
});

test('Price request failure is not shown as empty and can be retried independently', async () => {
  let priceAttempts = 0;
  let productAttempts = 0;
  mockFetch(({ url }) => {
    if (new URL(url).pathname.endsWith('/prices')) {
      priceAttempts += 1;
      return priceAttempts === 1
        ? jsonResponse(
            { error: { code: 'INTERNAL_ERROR', message: 'Private detail.' } },
            503,
          )
        : jsonResponse({ data: [prices[0]] });
    }
    productAttempts += 1;
    return jsonResponse({ data: product });
  });

  await mountApp();
  assert.match(document.body.textContent, /Product Prices could not be loaded/);
  assert.doesNotMatch(document.body.textContent, /No prices are configured/);
  assert.doesNotMatch(document.body.textContent, /Private detail/);

  await clickButton('Retry Prices');

  assert.match(document.body.textContent, /MYR/);
  assert.equal(priceAttempts, 2);
  assert.equal(productAttempts, 1);
});

test('StrictMode does not duplicate Product or Price requests', async () => {
  await mountApp(pricingPath, true);

  assert.equal(
    fetchCalls.filter(({ url }) => new URL(url).pathname === `/api/products/${productId}`).length,
    1,
  );
  assert.equal(
    fetchCalls.filter(({ url }) => new URL(url).pathname === `/api/products/${productId}/prices`).length,
    1,
  );
});

test('requests preserve the BIGINT Product ID string and late results after unmount are ignored', async () => {
  let resolveProduct;
  let resolvePrices;
  mockFetch(({ url }) =>
    new Promise((resolve) => {
      if (new URL(url).pathname.endsWith('/prices')) {
        resolvePrices = resolve;
      } else {
        resolveProduct = resolve;
      }
    }),
  );

  await mountApp();
  assert.ok(fetchCalls.every(({ url }) => new URL(url).pathname.includes(productId)));
  await unmountApp();

  await act(async () => {
    resolveProduct(jsonResponse({ data: product }));
    resolvePrices(jsonResponse({ data: prices }));
  });
  await flushUpdates();
  assert.equal(document.body.textContent, '');
});

test('Admin and Manager can create each supported currency with string values and authoritative versions', async () => {
  for (const role of ['Admin', 'Manager']) {
    await unmountApp();
    setCurrentRole(role);
    const savedPrices = [];
    mockFetch(({ url, options }) => {
      const path = new URL(url).pathname;
      if (path.endsWith('/prices') && options?.method !== 'PUT') {
        return jsonResponse({ data: savedPrices });
      }
      if (options?.method === 'PUT') {
        const currency = path.split('/').pop();
        const payload = JSON.parse(options.body);
        const saved = {
          ...payload,
          currency_code: currency,
          price_version: 1,
        };
        savedPrices.push(saved);
        return jsonResponse({ data: saved }, 201);
      }
      return jsonResponse({ data: product });
    });

    await mountApp();
    for (const currency of ['MYR', 'SGD', 'USD']) {
      assert.match(
        document.querySelector(
          `.product-price-form[aria-label="${currency} Price"]`,
        ).parentElement.textContent,
        /Not configured/,
      );
      await setInputValue('selling_price', '18.50', currency);
      await setInputValue('cost_price', '11.00', currency);
      await submitPriceForm(currency);

      const put = fetchCalls.find(
        ({ url, options }) =>
          options?.method === 'PUT' &&
          new URL(url).pathname.endsWith(`/prices/${currency}`),
      );
      assert.ok(put, `${currency} must be submitted with PUT`);
      assert.equal(put.options.method, 'PUT');
      assert.deepEqual(JSON.parse(put.options.body), {
        selling_price: '18.50',
        cost_price: '11.00',
      });
      assert.match(document.body.textContent, new RegExp(`${currency} Price saved successfully`));
      assert.match(
        document.querySelector(
          `.product-price-form[aria-label="${currency} Price"]`,
        ).parentElement.textContent,
        /Price version 1/,
      );
    }

    assert.equal(
      fetchCalls.filter(({ options }) => options?.method === 'PUT').length,
      3,
      `${role} should create each currency once`,
    );
  }
});

test('Admin and Manager updates use returned values and preserve other currencies', async () => {
  for (const role of ['Admin', 'Manager']) {
    await unmountApp();
    setCurrentRole(role);
    let updatedPayload;
    mockFetch(({ url, options }) => {
      const path = new URL(url).pathname;
      if (options?.method === 'PUT') {
        updatedPayload = JSON.parse(options.body);
        return jsonResponse(
          {
            data: {
              currency_code: 'MYR',
              selling_price: '20.00',
              cost_price: '12.00',
              price_version: 8,
            },
          },
          200,
        );
      }
      return path.endsWith('/prices')
        ? jsonResponse({ data: prices })
        : jsonResponse({ data: product });
    });

    await mountApp();
    const myrForm = document.querySelector(
      '.product-price-form[aria-label="MYR Price"]',
    );
    assert.equal(myrForm.querySelector('[name="selling_price"]').value, '18.50');
    assert.equal(myrForm.querySelector('[name="cost_price"]').value, '11.00');
    await setInputValue('selling_price', '20.00');
    await setInputValue('cost_price', '12.00');
    await submitPriceForm('MYR');

    assert.deepEqual(updatedPayload, {
      selling_price: '20.00',
      cost_price: '12.00',
    });
    const updatedForm = document.querySelector(
      '.product-price-form[aria-label="MYR Price"]',
    );
    assert.equal(updatedForm.querySelector('[name="selling_price"]').value, '20.00');
    assert.equal(updatedForm.querySelector('[name="cost_price"]').value, '12.00');
    assert.match(updatedForm.parentElement.textContent, /Price version 8/);
    assert.equal(
      document.querySelector(
        '.product-price-form[aria-label="SGD Price"] [name="selling_price"]',
      ).value,
      '5.25',
    );
    assert.equal(
      document.querySelector(
        '.product-price-form[aria-label="USD Price"] [name="selling_price"]',
      ).value,
      '4.00',
    );
  }
});

test('client validation rejects required, malformed, negative, excessive precision and over-limit values', async () => {
  await mountApp();
  const invalidSellingPrices = ['', '1e2', '-1.00', '1.001', '10000000000.00'];

  for (const invalid of invalidSellingPrices) {
    await setInputValue('selling_price', invalid);
    await setInputValue('cost_price', '1.00');
    await submitPriceForm('MYR');
    assert.match(
      document.querySelector(
        '.product-price-form[aria-label="MYR Price"]',
      ).textContent,
      invalid === '' ? /This field is required/ : /non-negative decimal|must not exceed/,
      `expected validation for ${JSON.stringify(invalid)}`,
    );
  }

  assert.equal(
    fetchCalls.some(({ options }) => options?.method === 'PUT'),
    false,
  );
});

test('422 validation errors are shown safely and do not replace existing price data', async () => {
  mockFetch(({ url, options }) => {
    const path = new URL(url).pathname;
    if (options?.method === 'PUT') {
      return jsonResponse(
        {
          error: {
            code: 'VALIDATION_ERROR',
            message: 'Sensitive validation detail.',
            errors: { selling_price: ['Selling Price is invalid.'] },
          },
        },
        422,
      );
    }
    return path.endsWith('/prices')
      ? jsonResponse({ data: prices })
      : jsonResponse({ data: product });
  });

  await mountApp();
  await setInputValue('selling_price', '21.00');
  await submitPriceForm('MYR');

  assert.match(document.body.textContent, /Selling Price is invalid/);
  assert.doesNotMatch(document.body.textContent, /Sensitive validation detail/);
  assert.equal(
    document.querySelector(
      '.product-price-form[aria-label="MYR Price"] [name="selling_price"]',
    ).value,
    '21.00',
  );
  assert.equal(
    document.querySelector(
      '.product-price-form[aria-label="SGD Price"] [name="selling_price"]',
    ).value,
    '5.25',
  );
  assert.match(
    document.querySelector(
      '.product-price-form[aria-label="MYR Price"]',
    ).parentElement.textContent,
    /Price version 2/,
  );
});

test('401, 403, 404 and 500 mutation errors show safe actionable messages', async () => {
  const cases = [
    [401, /session may have expired/],
    [403, /do not have permission to manage/],
    [404, /Product or Price is no longer available/],
    [500, /Price could not be saved/],
  ];

  for (const [status, message] of cases) {
    await unmountApp();
    mockFetch(({ url, options }) => {
      const path = new URL(url).pathname;
      return options?.method === 'PUT'
        ? jsonResponse(
            { error: { code: 'INTERNAL', message: 'Private server detail.' } },
            status,
          )
        : path.endsWith('/prices')
          ? jsonResponse({ data: prices })
          : jsonResponse({ data: product });
    });
    await mountApp();
    await setInputValue('selling_price', '19.00');
    await submitPriceForm('MYR');
    assert.match(document.body.textContent, message);
    assert.doesNotMatch(document.body.textContent, /Private server detail/);
    assert.equal(
      document.querySelector(
        '.product-price-form[aria-label="MYR Price"] [name="selling_price"]',
      ).value,
      '19.00',
    );
  }
});

test('409 preserves entered values, blocks blind resubmission and refreshes only on request', async () => {
  let putCount = 0;
  let pricesGetCount = 0;
  mockFetch(({ url, options }) => {
    const path = new URL(url).pathname;
    if (options?.method === 'PUT') {
      putCount += 1;
      return jsonResponse(
        { error: { code: 'CONFLICT', message: 'Internal conflict detail.' } },
        409,
      );
    }
    if (path.endsWith('/prices')) {
      pricesGetCount += 1;
      return jsonResponse({
        data: pricesGetCount === 1 ? prices : [ { ...prices[0], selling_price: '22.00' }, ...prices.slice(1) ],
      });
    }
    return jsonResponse({ data: product });
  });

  await mountApp();
  await setInputValue('selling_price', '25.00');
  await submitPriceForm('MYR');
  assert.match(document.body.textContent, /may have been changed or created/);
  assert.doesNotMatch(document.body.textContent, /Internal conflict detail/);
  assert.equal(
    document.querySelector(
      '.product-price-form[aria-label="MYR Price"] [name="selling_price"]',
    ).value,
    '25.00',
  );
  assert.equal(
    document.querySelector(
      '.product-price-form[aria-label="MYR Price"] button[type="submit"]',
    ).disabled,
    true,
  );
  assert.equal(putCount, 1);

  await clickButton('Refresh MYR Price data');
  assert.equal(
    document.querySelector(
      '.product-price-form[aria-label="MYR Price"] [name="selling_price"]',
    ).value,
    '22.00',
  );
  assert.match(document.body.textContent, /Price data refreshed/);
  assert.equal(pricesGetCount, 2);
});

test('duplicate submissions are locked per currency and a mutation completing after unmount is ignored', async () => {
  let resolveMutation;
  mockFetch(({ url, options }) => {
    const path = new URL(url).pathname;
    if (options?.method === 'PUT') {
      return new Promise((resolve) => {
        resolveMutation = resolve;
      });
    }
    return path.endsWith('/prices')
      ? jsonResponse({ data: prices })
      : jsonResponse({ data: product });
  });

  await mountApp();
  const form = document.querySelector(
    '.product-price-form[aria-label="MYR Price"]',
  );
  await act(async () => {
    form.dispatchEvent(
      new dom.window.Event('submit', { bubbles: true, cancelable: true }),
    );
    form.dispatchEvent(
      new dom.window.Event('submit', { bubbles: true, cancelable: true }),
    );
  });
  await flushUpdates();
  assert.equal(
    fetchCalls.filter(({ options }) => options?.method === 'PUT').length,
    1,
  );
  assert.equal(form.querySelector('button[type="submit"]').disabled, true);

  await unmountApp();
  await act(async () => {
    resolveMutation(
      jsonResponse({
        data: {
          currency_code: 'MYR',
          selling_price: '18.50',
          cost_price: '11.00',
          price_version: 2,
        },
      }),
    );
  });
  await flushUpdates();
  assert.equal(document.body.textContent, '');
});
