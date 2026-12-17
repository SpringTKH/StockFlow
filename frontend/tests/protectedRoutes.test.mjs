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
let Route;
let Routes;
let useLocation;
let AuthProvider;
let AppLayout;
let AppRouter;
let ProtectedRoute;
let LoginPage;
let UnauthorizedPage;
let latestLocation;
let PRODUCT_ROUTE_ROLES;
let INVENTORY_ROUTE_ROLES;
let authService;
let ApiError;
let root;
let originalGlobals;
let originalServiceMethods;

const user = {
  id: 8,
  name: 'Test User',
  email: 'test@example.test',
  account_country: 'MY',
  default_currency: 'MYR',
  roles: ['Admin'],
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
  ({ MemoryRouter, Route, Routes, useLocation } = await import('react-router-dom'));

  vite = await createServer({
    appType: 'custom',
    configFile: false,
    logLevel: 'error',
    root: process.cwd(),
    server: { hmr: false, middlewareMode: true },
  });

  ({ AuthProvider } = await vite.ssrLoadModule('/src/app/AuthContext.tsx'));
  ({ default: AppLayout } = await vite.ssrLoadModule(
    '/src/components/layouts/AppLayout.tsx',
  ));
  ({ default: AppRouter } = await vite.ssrLoadModule('/src/app/router.tsx'));
  ({ default: ProtectedRoute } = await vite.ssrLoadModule(
    '/src/app/ProtectedRoute.tsx',
  ));
  ({ default: LoginPage } = await vite.ssrLoadModule('/src/pages/LoginPage.tsx'));
  ({ default: UnauthorizedPage } = await vite.ssrLoadModule(
    '/src/pages/UnauthorizedPage.tsx',
  ));
  ({ PRODUCT_ROUTE_ROLES, INVENTORY_ROUTE_ROLES } = await vite.ssrLoadModule(
    '/src/app/authorization.ts',
  ));
  ({ authService } = await vite.ssrLoadModule('/src/services/api/authService.ts'));
  ({ ApiError } = await vite.ssrLoadModule('/src/services/api/apiError.ts'));
  originalServiceMethods = {
    getCurrentUser: authService.getCurrentUser,
    login: authService.login,
    logout: authService.logout,
  };
});

after(async () => {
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
  authService.getCurrentUser = () => Promise.reject(new ApiError({
    message: 'Authentication required.',
    status: 401,
  }));
  authService.login = async () => ({ message: 'Login successful.', data: user });
  authService.logout = async () => ({ message: 'Logout successful.' });
});

afterEach(async () => {
  await unmountApp();
  latestLocation = undefined;
  authService.getCurrentUser = originalServiceMethods.getCurrentUser;
  authService.login = originalServiceMethods.login;
  authService.logout = originalServiceMethods.logout;
});

function createGuardRoutes(allowedRoles) {
  function PrivateContent() {
    const location = useLocation();

    return React.createElement(
      'p',
      null,
      `Protected ${location.pathname}${location.search}${location.hash}`,
    );
  }

  return function GuardRoutes() {
    return React.createElement(
      Routes,
      null,
      React.createElement(Route, {
        path: '/private',
        element: React.createElement(
          ProtectedRoute,
          { allowedRoles },
          React.createElement(PrivateContent),
        ),
      }),
      React.createElement(Route, {
        path: '/login',
        element: React.createElement(LoginPage),
      }),
      React.createElement(Route, {
        path: '/unauthorized',
        element: React.createElement(
          ProtectedRoute,
          null,
          React.createElement(UnauthorizedPage),
        ),
      }),
      React.createElement(Route, {
        path: '*',
        element: React.createElement('p', null, 'Page not found'),
      }),
    );
  };
}

async function mountGuard(path = '/private', allowedRoles = ['Admin']) {
  const container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);

  await act(async () => {
    root.render(
      React.createElement(
        MemoryRouter,
        { initialEntries: [path] },
        React.createElement(
          AuthProvider,
          null,
          React.createElement(createGuardRoutes(allowedRoles)),
        ),
      ),
    );
  });

  await flushUpdates();
}

function LocationTracker() {
  const location = useLocation();
  React.useEffect(() => {
    latestLocation = location;
  }, [location]);
  return null;
}

async function mountApplication(path) {
  const container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);

  await act(async () => {
    root.render(
      React.createElement(
        MemoryRouter,
        { initialEntries: [path] },
        React.createElement(
          AuthProvider,
          null,
          React.createElement(LocationTracker),
          React.createElement(AppRouter),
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

function createApiError(status, message = 'Request failed.') {
  return new ApiError({ message, status });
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

async function setInputValue(name, value) {
  const input = document.querySelector(`[name="${name}"]`);
  const setter = Object.getOwnPropertyDescriptor(
    dom.window.HTMLInputElement.prototype,
    'value',
  ).set;

  await act(async () => {
    setter.call(input, value);
    input.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
  });
}

async function submitLogin() {
  await act(async () => {
    document
      .querySelector('.auth-form')
      .dispatchEvent(
        new dom.window.Event('submit', { bubbles: true, cancelable: true }),
      );
  });
}

test('protected route shows a loading state while the session check is pending', async () => {
  let completeRequest;
  authService.getCurrentUser = () => new Promise((resolve) => {
    completeRequest = resolve;
  });

  await mountGuard();
  assert.match(document.body.textContent, /Checking your session/);

  await act(async () => {
    completeRequest({ data: user });
  });
  await flushUpdates();

  assert.match(document.body.textContent, /Protected \/private/);
});

test('unauthenticated users are sent to login', async () => {
  await mountGuard();

  assert.match(document.body.textContent, /Sign in to continue/);
});

test('login returns to the originally requested path, query, and hash', async () => {
  let currentUserCalls = 0;
  authService.getCurrentUser = async () => {
    currentUserCalls += 1;
    if (currentUserCalls === 1) {
      throw createApiError(401, 'Authentication required.');
    }

    return { data: user };
  };

  await mountGuard('/private?tab=stock#selected');
  await setInputValue('email', 'test@example.test');
  await setInputValue('password', 'test-password');
  await submitLogin();
  await flushUpdates();

  assert.match(
    document.body.textContent,
    /Protected \/private\?tab=stock#selected/,
  );
});

test('authenticated users with an allowed single role can access the route', async () => {
  authService.getCurrentUser = async () => ({
    data: { ...user, roles: ['Manager'] },
  });

  await mountGuard('/private', ['Manager']);

  assert.match(document.body.textContent, /Protected \/private/);
});

test('the approved Admin plus Manager combination grants effective access', async () => {
  authService.getCurrentUser = async () => ({
    data: { ...user, roles: ['Admin', 'Manager'] },
  });

  await mountGuard('/private', ['Admin']);

  assert.match(document.body.textContent, /Protected \/private/);
});

test('authenticated users without an allowed role see the Unauthorized page', async () => {
  authService.getCurrentUser = async () => ({
    data: { ...user, roles: ['Manager'] },
  });

  await mountGuard('/private', ['Admin']);

  assert.match(document.body.textContent, /You do not have permission/);
  assert.ok([...document.querySelectorAll('a')].some((link) => link.href.endsWith('/')));
});

test('invalid complete role sets grant no protected route access', async () => {
  const invalidRoleSets = [
    [],
    ['Admin', 'Staff'],
    ['Staff', 'Viewer'],
    ['Customer', 'Manager'],
    ['Admin', 'Viewer'],
    ['Admin', 'Admin'],
    ['Unknown'],
  ];

  for (const roles of invalidRoleSets) {
    await unmountApp();
    authService.getCurrentUser = async () => ({
      data: { ...user, roles },
    });

    await mountGuard('/private', ['Admin']);

    assert.match(document.body.textContent, /You do not have permission/, roles.join(', '));
  }
});

test('Customer users are denied access to an internal role-protected route', async () => {
  authService.getCurrentUser = async () => ({
    data: { ...user, roles: ['Customer'] },
  });

  await mountGuard('/private', INVENTORY_ROUTE_ROLES.view);

  assert.match(document.body.textContent, /You do not have permission/);
});

test('confirmed Product and Inventory role boundaries are enforced by the guard', async () => {
  const cases = [
    { roles: ['Staff'], allowed: INVENTORY_ROUTE_ROLES.stockInOut, canAccess: true },
    { roles: ['Viewer'], allowed: INVENTORY_ROUTE_ROLES.view, canAccess: true },
    { roles: ['Viewer'], allowed: INVENTORY_ROUTE_ROLES.stockInOut, canAccess: false },
    { roles: ['Staff'], allowed: INVENTORY_ROUTE_ROLES.stockAdjustment, canAccess: false },
    { roles: ['Admin'], allowed: PRODUCT_ROUTE_ROLES.manage, canAccess: true },
    { roles: ['Staff'], allowed: PRODUCT_ROUTE_ROLES.manage, canAccess: false },
    { roles: ['Viewer'], allowed: PRODUCT_ROUTE_ROLES.internalView, canAccess: true },
  ];

  for (const { roles, allowed, canAccess } of cases) {
    await unmountApp();
    authService.getCurrentUser = async () => ({
      data: { ...user, roles },
    });

    await mountGuard('/private', allowed);

    assert.equal(
      document.body.textContent.includes('Protected /private'),
      canAccess,
      `${roles.join(', ')} access mismatch`,
    );
    if (!canAccess) {
      assert.match(document.body.textContent, /You do not have permission/);
    }
  }
});

test('authentication errors remain retryable and are not redirected to login', async () => {
  let requests = 0;
  authService.getCurrentUser = async () => {
    requests += 1;
    if (requests === 1) {
      throw createApiError(503, 'Service unavailable.');
    }

    return { data: user };
  };

  await mountGuard();
  assert.match(document.body.textContent, /Session check unavailable/);
  assert.ok(findButton('Try again'));
  assert.doesNotMatch(document.body.textContent, /Sign in to continue/);

  await act(async () => {
    findButton('Try again').click();
  });
  await flushUpdates();

  assert.equal(requests, 2);
  assert.match(document.body.textContent, /Protected \/private/);
});

test('Unauthorized route keeps the shared topbar logout action available', async () => {
  authService.getCurrentUser = async () => ({
    data: { ...user, roles: ['Manager'] },
  });
  authService.logout = async () => {
    throw createApiError(503, 'Service unavailable.');
  };

  await mountApplication('/unauthorized');
  assert.match(document.body.textContent, /You do not have permission/);

  await act(async () => {
    findButton('Sign out').click();
  });
  await flushUpdates();

  assert.match(document.body.textContent, /Logout could not be completed/);
  assert.match(document.body.textContent, /You do not have permission/);
});

test('explicit logout from a protected route clears navigation state so the next user lands on Dashboard', async () => {
  const managerUser = {
    ...user,
    id: 3,
    name: 'QA Manager',
    email: 'manager@example.test',
    roles: ['Manager'],
  };
  const staffUser = {
    ...user,
    id: 4,
    name: 'QA Staff',
    email: 'staff@example.test',
    roles: ['Staff'],
  };

  let activeUser = managerUser;
  authService.getCurrentUser = async () => {
    if (!activeUser) {
      throw createApiError(401, 'Authentication required.');
    }

    return { data: activeUser };
  };
  authService.logout = async () => {
    activeUser = null;
    return { message: 'Logout successful.' };
  };
  authService.login = async () => {
    activeUser = staffUser;
    return { message: 'Login successful.', data: staffUser };
  };

  const container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);

  await act(async () => {
    root.render(
      React.createElement(
        MemoryRouter,
        { initialEntries: ['/products/1/prices'] },
        React.createElement(
          AuthProvider,
          null,
          React.createElement(LocationTracker),
          React.createElement(
            Routes,
            null,
            React.createElement(Route, {
              path: '/login',
              element: React.createElement(LoginPage),
            }),
            React.createElement(
              Route,
              {
                element: React.createElement(
                  ProtectedRoute,
                  { allowedRoles: PRODUCT_ROUTE_ROLES.internalView },
                  React.createElement(AppLayout),
                ),
              },
              React.createElement(Route, {
                path: '/products/:productId/prices',
                element: React.createElement('p', null, 'Protected Pricing View'),
              }),
            ),
            React.createElement(
              Route,
              {
                element: React.createElement(
                  ProtectedRoute,
                  null,
                  React.createElement(AppLayout),
                ),
              },
              React.createElement(Route, {
                index: true,
                element: React.createElement('p', null, 'Dashboard Home'),
              }),
            ),
          ),
        ),
      ),
    );
  });
  await flushUpdates();

  assert.equal(latestLocation.pathname, '/products/1/prices');
  assert.match(document.body.textContent, /QA Manager/);
  assert.match(document.body.textContent, /Protected Pricing View/);

  await act(async () => {
    findButton('Sign out').click();
  });
  await flushUpdates();

  assert.equal(latestLocation.pathname, '/login');
  assert.equal(latestLocation.state, null);
  assert.match(document.body.textContent, /Sign in to continue/);
  assert.doesNotMatch(document.body.textContent, /QA Manager/);

  await setInputValue('email', 'staff@example.test');
  await setInputValue('password', 'staff-password');
  await submitLogin();
  await flushUpdates();

  assert.equal(latestLocation.pathname, '/');
  assert.match(document.body.textContent, /QA Staff/);
  assert.match(document.body.textContent, /Dashboard Home/);
  assert.doesNotMatch(document.body.textContent, /Protected Pricing View/);
});

test('explicit logout from /unauthorized does not carry /unauthorized to the next user', async () => {
  const managerUser = {
    ...user,
    id: 3,
    name: 'QA Manager',
    email: 'manager@example.test',
    roles: ['Manager'],
  };
  const customerUser = {
    ...user,
    id: 6,
    name: 'QA Customer',
    email: 'customer@example.test',
    roles: ['Customer'],
  };

  let activeUser = managerUser;
  authService.getCurrentUser = async () => {
    if (!activeUser) {
      throw createApiError(401, 'Authentication required.');
    }

    return { data: activeUser };
  };
  authService.logout = async () => {
    activeUser = null;
    return { message: 'Logout successful.' };
  };
  authService.login = async () => {
    activeUser = customerUser;
    return { message: 'Login successful.', data: customerUser };
  };

  await mountApplication('/unauthorized');
  assert.equal(latestLocation.pathname, '/unauthorized');
  assert.match(document.body.textContent, /You do not have permission/);
  assert.match(document.body.textContent, /QA Manager/);

  await act(async () => {
    findButton('Sign out').click();
  });
  await flushUpdates();

  assert.equal(latestLocation.pathname, '/login');
  assert.equal(latestLocation.state, null);
  assert.match(document.body.textContent, /Sign in to continue/);
  assert.doesNotMatch(document.body.textContent, /QA Manager/);

  await setInputValue('email', 'customer@example.test');
  await setInputValue('password', 'customer-password');
  await submitLogin();
  await flushUpdates();

  assert.equal(latestLocation.pathname, '/');
  assert.match(document.body.textContent, /Welcome, QA Customer/);
  assert.doesNotMatch(document.body.textContent, /You do not have permission/);
});

test('unauthenticated redirect from /unauthorized lands on Dashboard after login', async () => {
  let currentUserCalls = 0;
  authService.getCurrentUser = async () => {
    currentUserCalls += 1;
    if (currentUserCalls === 1) {
      throw createApiError(401, 'Authentication required.');
    }

    return { data: user };
  };

  await mountApplication('/unauthorized');
  assert.equal(latestLocation.pathname, '/login');

  await setInputValue('email', 'test@example.test');
  await setInputValue('password', 'test-password');
  await submitLogin();
  await flushUpdates();

  assert.equal(latestLocation.pathname, '/');
  assert.match(document.body.textContent, /Welcome, Test User/);
});
