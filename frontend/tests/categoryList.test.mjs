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
let originalServiceMethods;

const user = {
  id: 8,
  name: 'Test User',
  email: 'test@example.test',
  account_country: 'MY',
  default_currency: 'MYR',
  roles: ['Manager'],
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
  originalServiceMethods = {
    getCurrentUser: authService.getCurrentUser,
    login: authService.login,
    logout: authService.logout,
  };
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
  authService.login = async () => ({ message: 'Login successful.', data: user });
  authService.logout = async () => ({ message: 'Logout successful.' });
});

afterEach(async () => {
  await unmountApp();
  authService.getCurrentUser = originalServiceMethods.getCurrentUser;
  authService.login = originalServiceMethods.login;
  authService.logout = originalServiceMethods.logout;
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

async function mountApp(path = '/categories', strictMode = false) {
  const container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
  const app = strictMode
    ? React.createElement(
      React.StrictMode,
      null,
      React.createElement(AppRouter),
    )
    : React.createElement(AppRouter);

  await act(async () => {
    root.render(
      React.createElement(
        MemoryRouter,
        { initialEntries: [path] },
        React.createElement(
          AuthProvider,
          null,
          app,
        ),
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

async function changeCategoryName(value) {
  await act(async () => {
    const input = document.querySelector('#category-name');
    assert.ok(input, 'Category name input should be present');
    const setter = Object.getOwnPropertyDescriptor(
      dom.window.HTMLInputElement.prototype,
      'value',
    ).set;
    setter.call(input, value);
    input.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
  });
}

function mockCategoryApi(initialCategories, onMutation) {
  const categories = [...initialCategories];

  mockFetch(async ({ url, options = {} }) => {
    const method = options.method ?? 'GET';
    if (method === 'GET') {
      return jsonResponse({ data: categories });
    }

    const body =
      options.body === undefined ? undefined : JSON.parse(options.body);
    const result = await onMutation?.({ method, url, body });
    if (result) {
      return jsonResponse(result.payload, result.status);
    }

    if (method === 'POST') {
      const category = { id: 21, name: body.name, is_active: true };
      categories.push(category);
      return jsonResponse({ data: category }, 201);
    }

    if (method === 'PUT') {
      const categoryId = Number(url.match(/categories\/(\d+)$/)?.[1]);
      const category = categories.find((item) => item.id === categoryId);
      assert.ok(category, `Category ${categoryId} should exist`);
      category.name = body.name;
      return jsonResponse({ data: category });
    }

    const lifecycleMatch = url.match(/categories\/(\d+)\/(archive|reactivate)$/);
    assert.ok(lifecycleMatch, `Unexpected Category endpoint: ${url}`);
    const categoryId = Number(lifecycleMatch[1]);
    const category = categories.find((item) => item.id === categoryId);
    assert.ok(category, `Category ${categoryId} should exist`);
    category.is_active = lifecycleMatch[2] === 'reactivate';
    return jsonResponse({ data: category });
  });
}

async function clickButton(label) {
  const button = findButton(label);
  assert.ok(button, `${label} button should be present`);
  await act(async () => {
    button.click();
  });
  await flushUpdates();
}

async function navigateToDashboard() {
  const dashboardLink = [
    ...document.querySelectorAll('nav[aria-label="Primary navigation"] a'),
  ].find((link) => link.getAttribute('href') === '/');
  assert.ok(dashboardLink, 'Dashboard navigation link should be present');
  await act(async () => {
    dashboardLink.click();
  });
  await flushUpdates();
}

test('Category List loads and displays active and archived categories', async () => {
  mockFetch(() =>
    jsonResponse({
      data: [
        { id: 1, name: 'Office', is_active: true },
        { id: 2, name: 'Legacy', is_active: false },
      ],
    }),
  );

  await mountApp();

  assert.match(document.body.textContent, /Office/);
  assert.match(document.body.textContent, /Legacy/);
  assert.equal(document.querySelectorAll('.category-status')[0].textContent, 'Active');
  assert.equal(
    document.querySelectorAll('.category-status')[1].textContent,
    'Archived',
  );
  assert.equal(fetchCalls.length, 1);
  assert.equal(fetchCalls[0].url, 'http://localhost:8000/api/categories');
});

test('a public Category without is_active displays as Active', async () => {
  mockFetch(() => jsonResponse({ data: [{ id: 1, name: 'Public category' }] }));

  await mountApp();

  assert.match(document.body.textContent, /Public category/);
  assert.equal(document.querySelector('.category-status').textContent, 'Active');
});

test('an empty Category list displays its empty state', async () => {
  mockFetch(() => jsonResponse({ data: [] }));

  await mountApp();

  assert.match(document.body.textContent, /No Categories are available yet/);
  assert.equal(document.querySelector('table'), null);
});

test('loading state is displayed without showing the empty state', async () => {
  let completeFetch;
  mockFetch(() => new Promise((resolve) => {
    completeFetch = resolve;
  }));

  await mountApp();

  assert.match(document.body.textContent, /Loading Categories/);
  assert.doesNotMatch(document.body.textContent, /No Categories are available yet/);

  await act(async () => {
    completeFetch(jsonResponse({ data: [] }));
  });
  await flushUpdates();

  assert.match(document.body.textContent, /No Categories are available yet/);
});

test('Category API errors display safe messages for expected statuses', async () => {
  const cases = [
    { status: 401, message: /session may have expired/i },
    { status: 403, message: /do not have permission/i },
    { status: 404, message: /resource is not available/i },
    { status: 503, message: /Categories could not be loaded/i },
  ];

  for (const { status, message } of cases) {
    await unmountApp();
    mockFetch(() =>
      jsonResponse(
        { error: { code: 'REQUEST_ERROR', message: 'Internal details' } },
        status,
      ),
    );

    await mountApp();

    assert.match(document.body.textContent, message);
    assert.ok(findButton('Retry'));
    assert.doesNotMatch(document.body.textContent, /Internal details|stack trace/i);
  }
});

test('network failures show a retryable generic error', async () => {
  mockFetch(() => {
    throw new TypeError('private network detail');
  });

  await mountApp();

  assert.match(document.body.textContent, /Categories could not be loaded/i);
  assert.ok(findButton('Retry'));
  assert.doesNotMatch(document.body.textContent, /private network detail/i);
});

test('Retry fetches the Category list again', async () => {
  let categoryRequest = 0;
  mockFetch(() => {
    categoryRequest += 1;
    return categoryRequest === 1
      ? jsonResponse(
        { error: { code: 'INTERNAL_ERROR', message: 'Unavailable.' } },
        503,
      )
      : jsonResponse({ data: [{ id: 1, name: 'Recovered category' }] });
  });

  await mountApp();
  assert.ok(findButton('Retry'));

  await act(async () => {
    findButton('Retry').click();
  });
  await flushUpdates();

  assert.equal(categoryRequest, 2);
  assert.match(document.body.textContent, /Recovered category/);
});

test('authenticated roles and invalid assignments can see the Category navigation and list route', async () => {
  const assignments = [
    ['Admin'],
    ['Manager'],
    ['Admin', 'Manager'],
    ['Staff'],
    ['Viewer'],
    ['Customer'],
    ['Admin', 'Staff'],
    [],
  ];

  for (const roles of assignments) {
    await unmountApp();
    authService.getCurrentUser = async () => ({ data: { ...user, roles } });
    mockFetch(() => jsonResponse({ data: [{ id: 1, name: 'Visible category' }] }));

    await mountApp();

    const categoryLink = [
      ...document.querySelectorAll('nav[aria-label="Primary navigation"] a'),
    ].find((link) => link.getAttribute('href') === '/categories');

    assert.ok(categoryLink, `${roles.join(', ') || 'empty role set'} should see Categories`);
    assert.match(document.body.textContent, /Visible category/);
  }
});

test('only effective Admin and Manager role sets can see Category management actions', async () => {
  const assignments = [
    { roles: ['Admin'], canManage: true },
    { roles: ['Manager'], canManage: true },
    { roles: ['Admin', 'Manager'], canManage: true },
    { roles: ['Staff'], canManage: false },
    { roles: ['Viewer'], canManage: false },
    { roles: ['Customer'], canManage: false },
    { roles: ['Admin', 'Staff'], canManage: false },
    { roles: [], canManage: false },
  ];

  for (const { roles, canManage } of assignments) {
    await unmountApp();
    authService.getCurrentUser = async () => ({ data: { ...user, roles } });
    mockCategoryApi([
      { id: 1, name: 'Active category', is_active: true },
      { id: 2, name: 'Archived category', is_active: false },
    ]);

    await mountApp();

    assert.equal(Boolean(findButton('Create Category')), canManage);
    assert.equal(Boolean(findButton('Edit')), canManage);
    assert.equal(Boolean(findButton('Archive')), canManage);
    assert.equal(Boolean(findButton('Reactivate')), canManage);
  }
});

test('Create submits a trimmed name and refreshes the Category list', async () => {
  mockCategoryApi([], ({ method, url, body }) => {
    assert.equal(method, 'POST');
    assert.equal(url, 'http://localhost:8000/api/categories');
    assert.deepEqual(body, { name: 'New category' });
  });

  await mountApp();
  await clickButton('Create Category');
  await changeCategoryName('  New category  ');
  await clickButton('Save');

  assert.match(document.body.textContent, /Category created successfully/);
  assert.match(document.body.textContent, /New category/);
  assert.equal(
    fetchCalls.filter(
      ({ url, options }) =>
        url.endsWith('/api/categories') && (options.method ?? 'GET') === 'GET',
    ).length,
    2,
  );
  const createRequest = fetchCalls.find(({ options }) => options.method === 'POST');
  assert.deepEqual(JSON.parse(createRequest.options.body), { name: 'New category' });
});

test('Create rejects empty and whitespace-only names without calling the API', async () => {
  mockCategoryApi([]);

  await mountApp();
  await clickButton('Create Category');
  await clickButton('Save');
  assert.match(document.body.textContent, /Category name is required/);

  await changeCategoryName('   ');
  await clickButton('Save');
  assert.match(document.body.textContent, /Category name is required/);
  assert.equal(fetchCalls.some(({ options }) => options.method === 'POST'), false);

  await changeCategoryName('x'.repeat(256));
  await clickButton('Save');
  assert.match(document.body.textContent, /255 characters or fewer/);
  assert.equal(fetchCalls.some(({ options }) => options.method === 'POST'), false);
});

test('Create shows a useful conflict message for an active-name conflict', async () => {
  mockCategoryApi([], () => ({
    status: 409,
    payload: {
      error: { code: 'CONFLICT', message: 'The name is already in use.' },
    },
  }));

  await mountApp();
  await clickButton('Create Category');
  await changeCategoryName('Existing name');
  await clickButton('Save');

  assert.match(document.body.textContent, /active Category already uses this name/i);
  assert.ok(findButton('Save'));
});

test('Create displays Backend validation errors near the Category name field', async () => {
  mockCategoryApi([], () => ({
    status: 422,
    payload: {
      error: {
        code: 'VALIDATION_ERROR',
        message: 'The submitted data is invalid.',
        errors: { name: ['The name must be unique.'] },
      },
    },
  }));

  await mountApp();
  await clickButton('Create Category');
  await changeCategoryName('Duplicate');
  await clickButton('Save');

  assert.equal(
    document.querySelector('.field-message').textContent,
    'The name must be unique.',
  );
  assert.equal(document.querySelector('#category-name').getAttribute('aria-invalid'), 'true');
});

test('Create prevents duplicate submissions while the request is pending', async () => {
  let releaseCreate;
  let createCount = 0;
  const categories = [];
  mockFetch(({ options = {} }) => {
    if (options.method === 'POST') {
      createCount += 1;
      return new Promise((resolve) => {
        releaseCreate = resolve;
      });
    }

    return jsonResponse({ data: categories });
  });

  await mountApp();
  await clickButton('Create Category');
  await changeCategoryName('Once');

  await act(async () => {
    const saveButton = findButton('Save');
    saveButton.click();
    saveButton.click();
  });
  assert.equal(createCount, 1);
  assert.equal(
    document.querySelector('.category-form button[type="submit"]').disabled,
    true,
  );

  categories.push({ id: 21, name: 'Once', is_active: true });
  await act(async () => {
    releaseCreate(jsonResponse({ data: categories[0] }, 201));
  });
  await flushUpdates();

  assert.match(document.body.textContent, /Category created successfully/);
});

test('Edit prefills the name, updates archived categories, and refreshes the list', async () => {
  mockCategoryApi(
    [{ id: 4, name: 'Archived name', is_active: false }],
    ({ method, url, body }) => {
      assert.equal(method, 'PUT');
      assert.equal(url, 'http://localhost:8000/api/categories/4');
      assert.deepEqual(body, { name: 'Renamed archived category' });
    },
  );

  await mountApp();
  assert.equal(document.querySelector('.category-status').textContent, 'Archived');
  await clickButton('Edit');
  assert.equal(document.querySelector('#category-name').value, 'Archived name');
  await changeCategoryName('  Renamed archived category  ');
  await clickButton('Save');

  assert.match(document.body.textContent, /Category updated successfully/);
  assert.match(document.body.textContent, /Renamed archived category/);
  const updateRequest = fetchCalls.find(({ options }) => options.method === 'PUT');
  assert.deepEqual(JSON.parse(updateRequest.options.body), {
    name: 'Renamed archived category',
  });
});

test('Edit handles unavailable and conflicting Categories without losing the form', async () => {
  for (const { status, message } of [
    { status: 404, message: /Category is no longer available/i },
    { status: 409, message: /active Category already uses this name/i },
  ]) {
    await unmountApp();
    mockCategoryApi(
      [{ id: 4, name: 'Existing', is_active: true }],
      () => ({
        status,
        payload: {
          error: {
            code: status === 404 ? 'NOT_FOUND' : 'CONFLICT',
            message: 'Backend detail.',
          },
        },
      }),
    );

    await mountApp();
    await clickButton('Edit');
    await changeCategoryName('Requested name');
    await clickButton('Save');

    assert.match(document.body.textContent, message);
    assert.ok(findButton('Save'));
  }
});

test('Archive and Reactivate confirmation can be cancelled without sending requests', async () => {
  mockCategoryApi([
    { id: 1, name: 'Active category', is_active: true },
    { id: 2, name: 'Archived category', is_active: false },
  ]);

  await mountApp();
  await clickButton('Archive');
  assert.match(document.body.textContent, /Associated Products will not be deleted/);
  assert.equal(document.querySelectorAll('.category-status')[0].textContent, 'Active');
  await clickButton('Cancel');

  await clickButton('Reactivate');
  assert.match(document.body.textContent, /Reactivate Archived category/);
  assert.equal(document.querySelectorAll('.category-status')[1].textContent, 'Archived');
  await clickButton('Cancel');

  assert.equal(fetchCalls.some(({ options }) => options.method === 'PATCH'), false);
});

test('confirming Archive uses bodyless PATCH and refreshes the list', async () => {
  mockCategoryApi(
    [{ id: 1, name: 'Office', is_active: true }],
    ({ method, url, body }) => {
      assert.equal(method, 'PATCH');
      assert.equal(url, 'http://localhost:8000/api/categories/1/archive');
      assert.equal(body, undefined);
    },
  );

  await mountApp();
  await clickButton('Archive');
  assert.equal(fetchCalls.filter(({ options }) => options.method === 'PATCH').length, 0);
  await clickButton('Confirm Archive');

  assert.match(document.body.textContent, /Category archived successfully/);
  assert.equal(document.querySelector('.category-status').textContent, 'Archived');
  assert.equal(
    fetchCalls.filter(
      ({ url, options }) =>
        url.endsWith('/api/categories') && (options.method ?? 'GET') === 'GET',
    ).length,
    2,
  );
  const patch = fetchCalls.find(({ options }) => options.method === 'PATCH');
  assert.equal(patch.url, 'http://localhost:8000/api/categories/1/archive');
  assert.equal(patch.options.body, undefined);
});

test('confirming Reactivate uses bodyless PATCH and refreshes the list', async () => {
  mockCategoryApi(
    [{ id: 2, name: 'Archived category', is_active: false }],
    ({ method, url, body }) => {
      assert.equal(method, 'PATCH');
      assert.equal(url, 'http://localhost:8000/api/categories/2/reactivate');
      assert.equal(body, undefined);
    },
  );

  await mountApp();
  await clickButton('Reactivate');
  assert.equal(fetchCalls.filter(({ options }) => options.method === 'PATCH').length, 0);
  await clickButton('Confirm Reactivation');

  assert.match(document.body.textContent, /Category reactivated successfully/);
  assert.equal(document.querySelector('.category-status').textContent, 'Active');
  assert.equal(
    fetchCalls.filter(
      ({ url, options }) =>
        url.endsWith('/api/categories') && (options.method ?? 'GET') === 'GET',
    ).length,
    2,
  );
  const patch = fetchCalls.find(({ options }) => options.method === 'PATCH');
  assert.equal(patch.url, 'http://localhost:8000/api/categories/2/reactivate');
  assert.equal(patch.options.body, undefined);
});

test('lifecycle actions show pending state, prevent duplicates, and wait for confirmation', async () => {
  for (const action of ['archive', 'reactivate']) {
    await unmountApp();
    const category = {
      id: 3,
      name: 'Lifecycle category',
      is_active: action === 'archive',
    };
    let patchCount = 0;
    let completePatch;
    mockFetch(({ options = {} }) => {
      if ((options.method ?? 'GET') === 'GET') {
        return jsonResponse({ data: [category] });
      }

      patchCount += 1;
      return new Promise((resolve) => {
        completePatch = resolve;
      });
    });

    await mountApp();
    const initialStatus = action === 'archive' ? 'Active' : 'Archived';
    await clickButton(action === 'archive' ? 'Archive' : 'Reactivate');
    assert.equal(document.querySelector('.category-status').textContent, initialStatus);
    const confirmationLabel =
      action === 'archive' ? 'Confirm Archive' : 'Confirm Reactivation';
    const confirmationButton = findButton(confirmationLabel);

    await act(async () => {
      confirmationButton.click();
      confirmationButton.click();
    });

    assert.equal(patchCount, 1);
    const pendingLabel = action === 'archive' ? 'Archiving...' : 'Reactivating...';
    assert.equal(findButton(pendingLabel).disabled, true);
    assert.equal(document.querySelector('.category-status').textContent, initialStatus);

    category.is_active = action === 'reactivate';
    await act(async () => {
      completePatch(jsonResponse({ data: category }));
    });
    await flushUpdates();

    assert.equal(
      document.querySelector('.category-status').textContent,
      action === 'archive' ? 'Archived' : 'Active',
    );
    assert.match(
      document.body.textContent,
      action === 'archive'
        ? /Category archived successfully/
        : /Category reactivated successfully/,
    );
  }
});

test('Archive and Reactivate handle authorization, session, missing-resource, and server errors', async () => {
  const cases = [
    { status: 401, message: /session may have expired/i },
    { status: 403, message: /do not have permission/i },
    { status: 404, message: /Category is no longer available/i },
    { status: 503, message: /could not be (archived|reactivated).*try again/i },
  ];

  for (const action of ['archive', 'reactivate']) {
    for (const { status, message } of cases) {
      await unmountApp();
      const initialActive = action === 'archive';
      mockCategoryApi(
        [{ id: 5, name: 'Lifecycle category', is_active: initialActive }],
        () => ({
          status,
          payload: {
            error: {
              code: 'REQUEST_ERROR',
              message: 'Sensitive Backend detail.',
            },
          },
        }),
      );

      await mountApp();
      await clickButton(action === 'archive' ? 'Archive' : 'Reactivate');
      await clickButton(
        action === 'archive' ? 'Confirm Archive' : 'Confirm Reactivation',
      );

      assert.match(document.body.textContent, message);
      assert.doesNotMatch(document.body.textContent, /Sensitive Backend detail/);
      assert.equal(
        document.querySelector('.category-status').textContent,
        initialActive ? 'Active' : 'Archived',
      );
      assert.match(document.body.textContent, /Test User/);
      assert.equal(fetchCalls.filter(({ options }) => options.method === 'PATCH').length, 1);
      assert.equal(
        fetchCalls.filter(
          ({ url, options }) =>
            url.endsWith('/api/categories') && (options.method ?? 'GET') === 'GET',
        ).length,
        1,
      );
    }
  }
});

test('Reactivate conflict explains the active-name conflict without changing status', async () => {
  mockCategoryApi(
    [{ id: 8, name: 'Conflicting name', is_active: false }],
    () => ({
      status: 409,
      payload: {
        error: {
          code: 'CONFLICT',
          message: 'An active Category already uses this name.',
        },
      },
    }),
  );

  await mountApp();
  await clickButton('Reactivate');
  await clickButton('Confirm Reactivation');

  assert.match(
    document.body.textContent,
    /cannot be reactivated because another active Category already uses its name/i,
  );
  assert.equal(document.querySelector('.category-status').textContent, 'Archived');
  assert.equal(fetchCalls.filter(({ options }) => options.method === 'PATCH').length, 1);
  assert.equal(
    fetchCalls.filter(
      ({ url, options }) =>
        url.endsWith('/api/categories') && (options.method ?? 'GET') === 'GET',
    ).length,
    1,
  );
});

test('network failures are retryable and keep the displayed Category status unchanged', async () => {
  mockFetch(({ options = {} }) => {
    if (options.method === 'PATCH') {
      throw new TypeError('private network detail');
    }

    return jsonResponse({ data: [{ id: 9, name: 'Offline category', is_active: true }] });
  });

  await mountApp();
  await clickButton('Archive');
  await clickButton('Confirm Archive');

  assert.match(document.body.textContent, /could not be archived.*try again/i);
  assert.doesNotMatch(document.body.textContent, /private network detail/);
  assert.equal(document.querySelector('.category-status').textContent, 'Active');
  assert.ok(findButton('Archive'));
});

test('successful lifecycle operation remains distinct from a failed list refresh', async () => {
  let listRequests = 0;
  const category = { id: 10, name: 'Refresh failure category', is_active: true };
  mockFetch(({ options = {} }) => {
    if ((options.method ?? 'GET') === 'GET') {
      listRequests += 1;
      if (listRequests === 2) {
        return jsonResponse(
          { error: { code: 'INTERNAL_ERROR', message: 'Private refresh detail.' } },
          503,
        );
      }
      return jsonResponse({ data: [category] });
    }

    category.is_active = false;
    return jsonResponse({ data: category });
  });

  await mountApp();
  await clickButton('Archive');
  await clickButton('Confirm Archive');

  assert.match(document.body.textContent, /Category archived successfully/);
  assert.match(
    document.body.textContent,
    /Category change succeeded, but the list could not be refreshed/i,
  );
  assert.doesNotMatch(document.body.textContent, /Private refresh detail/);
  assert.ok(findButton('Retry'));

  await clickButton('Retry');
  assert.equal(listRequests, 3);
  assert.equal(document.querySelector('.category-status').textContent, 'Archived');
});

test('Create and Edit completions after page unmount do not refresh or update the page', async () => {
  const unhandledRejections = [];
  const captureUnhandledRejection = (reason) => unhandledRejections.push(reason);
  process.on('unhandledRejection', captureUnhandledRejection);

  try {
    for (const mode of ['create', 'edit']) {
      await unmountApp();
      const categories = [{ id: 11, name: 'Existing category', is_active: true }];
      let completeMutation;
      let rejectMutation;
      mockFetch(({ options = {} }) => {
        if ((options.method ?? 'GET') === 'GET') {
          return jsonResponse({ data: categories });
        }

        return new Promise((resolve, reject) => {
          completeMutation = resolve;
          rejectMutation = reject;
        });
      });

      await mountApp();
      if (mode === 'create') {
        await clickButton('Create Category');
        await changeCategoryName('Created after navigation');
      } else {
        await clickButton('Edit');
        await changeCategoryName('Edited after navigation');
      }
      await clickButton('Save');
      assert.ok(findButton('Saving...'));

      await navigateToDashboard();
      if (mode === 'create') {
        completeMutation(
          jsonResponse(
            { data: { id: 12, name: 'Created after navigation', is_active: true } },
            201,
          ),
        );
      } else {
        rejectMutation(new TypeError('private request failure'));
      }
      await flushUpdates();

      assert.match(document.body.textContent, /Welcome, Test User/);
      assert.equal(document.querySelector('.category-form'), null);
      assert.equal(
        fetchCalls.filter(
          ({ url, options }) =>
            url.endsWith('/api/categories') && (options.method ?? 'GET') === 'GET',
        ).length,
        1,
      );
    }

    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.deepEqual(unhandledRejections, []);
  } finally {
    process.off('unhandledRejection', captureUnhandledRejection);
  }
});

test('Archive and Reactivate completions after page unmount do not refresh the page', async () => {
  for (const action of ['archive', 'reactivate']) {
    await unmountApp();
    const category = {
      id: 13,
      name: 'Lifecycle after navigation',
      is_active: action === 'archive',
    };
    let completeMutation;
    mockFetch(({ options = {} }) => {
      if ((options.method ?? 'GET') === 'GET') {
        return jsonResponse({ data: [category] });
      }

      return new Promise((resolve) => {
        completeMutation = resolve;
      });
    });

    await mountApp();
    await clickButton(action === 'archive' ? 'Archive' : 'Reactivate');
    await clickButton(
      action === 'archive' ? 'Confirm Archive' : 'Confirm Reactivation',
    );
    assert.ok(
      findButton(action === 'archive' ? 'Archiving...' : 'Reactivating...'),
    );

    await navigateToDashboard();
    category.is_active = action === 'reactivate';
    completeMutation(jsonResponse({ data: category }));
    await flushUpdates();

    assert.match(document.body.textContent, /Welcome, Test User/);
    assert.equal(document.querySelector('.category-page'), null);
    assert.equal(
      fetchCalls.filter(
        ({ url, options }) =>
          url.endsWith('/api/categories') && (options.method ?? 'GET') === 'GET',
      ).length,
      1,
    );
  }
});

test('mounted mutation updates still work after StrictMode effect replay', async () => {
  mockCategoryApi([{ id: 14, name: 'StrictMode category', is_active: true }]);

  await mountApp('/categories', true);
  await clickButton('Archive');
  await clickButton('Confirm Archive');

  assert.equal(document.querySelector('.category-status').textContent, 'Archived');
  assert.match(document.body.textContent, /Category archived successfully/);
});

test('unauthenticated visitors are redirected by the existing protected application route', async () => {
  authService.getCurrentUser = async () => {
    throw new ApiError({ message: 'Authentication required.', status: 401 });
  };
  mockFetch(() => {
    throw new Error('Category API must not be requested');
  });

  await mountApp();

  assert.match(document.body.textContent, /Sign in to continue/);
  assert.equal(fetchCalls.length, 0);
});