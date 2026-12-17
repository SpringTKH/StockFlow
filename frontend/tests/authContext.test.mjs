import assert from 'node:assert/strict';
import { after, afterEach, before, test } from 'node:test';
import { JSDOM } from 'jsdom';
import { createServer } from 'vite';

let vite;
let dom;
let React;
let createRoot;
let act;
let AuthProvider;
let useAuth;
let authService;
let ApiError;
let root;
let latestAuth;
let originalGlobals;
let originalServiceMethods;

const testUser = {
  id: 8,
  name: 'Test User',
  email: 'test@example.test',
  account_country: 'MY',
  default_currency: 'MYR',
  roles: ['Manager', 'Viewer'],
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

  vite = await createServer({
    appType: 'custom',
    configFile: false,
    logLevel: 'error',
    root: process.cwd(),
    server: { hmr: false, middlewareMode: true },
  });

  ({ AuthProvider } = await vite.ssrLoadModule('/src/app/AuthContext.tsx'));
  ({ useAuth } = await vite.ssrLoadModule('/src/app/useAuth.ts'));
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

afterEach(async () => {
  if (root) {
    await act(async () => {
      root.unmount();
    });
    root = undefined;
  }

  authService.getCurrentUser = originalServiceMethods.getCurrentUser;
  authService.login = originalServiceMethods.login;
  authService.logout = originalServiceMethods.logout;
  latestAuth = undefined;
  document.body.replaceChildren();
});

function createApiError(status, message = 'Request failed.') {
  return new ApiError({ message, status });
}

function Probe() {
  const context = useAuth();
  React.useEffect(() => {
    latestAuth = context;
  }, [context]);
  return null;
}

async function mountProvider() {
  const container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);

  await act(async () => {
    root.render(
      React.createElement(
        AuthProvider,
        null,
        React.createElement(Probe),
      ),
    );
  });
}

function setCurrentUserResult(result) {
  authService.getCurrentUser = () => Promise.resolve(result);
}

function setCurrentUserError(error) {
  authService.getCurrentUser = () => Promise.reject(error);
}

test('initial authentication success stores the current user', async () => {
  setCurrentUserResult({ data: testUser });

  await mountProvider();

  assert.equal(latestAuth.user, testUser);
  assert.equal(latestAuth.status, 'authenticated');
  assert.equal(latestAuth.isAuthenticated, true);
  assert.equal(latestAuth.authenticationError, null);
});

test('initial authentication 401 becomes unauthenticated', async () => {
  setCurrentUserError(createApiError(401, 'Authentication required.'));

  await mountProvider();

  assert.equal(latestAuth.user, null);
  assert.equal(latestAuth.status, 'unauthenticated');
  assert.equal(latestAuth.isAuthenticated, false);
  assert.equal(latestAuth.authenticationError, null);
});

test('initial network failure remains distinguishable from unauthenticated state', async () => {
  const networkError = new TypeError('network unavailable');
  setCurrentUserError(networkError);

  await mountProvider();

  assert.equal(latestAuth.user, null);
  assert.equal(latestAuth.status, 'loading');
  assert.equal(latestAuth.isAuthenticated, false);
  assert.equal(latestAuth.authenticationError, networkError);
});

test('initial server failure remains distinguishable from unauthenticated state', async () => {
  const serverError = createApiError(503, 'Service unavailable.');
  setCurrentUserError(serverError);

  await mountProvider();

  assert.equal(latestAuth.status, 'loading');
  assert.equal(latestAuth.authenticationError, serverError);
});

test('successful login refreshes and stores the current user', async () => {
  let currentUserCalls = 0;
  authService.getCurrentUser = () => {
    currentUserCalls += 1;
    return currentUserCalls === 1
      ? Promise.reject(createApiError(401))
      : Promise.resolve({ data: testUser });
  };
  authService.login = async () => ({ message: 'Login successful.', data: testUser });

  await mountProvider();
  await act(async () => {
    await latestAuth.login('test@example.test', 'test-password');
  });

  assert.equal(currentUserCalls, 2);
  assert.equal(latestAuth.user, testUser);
  assert.equal(latestAuth.status, 'authenticated');
  assert.equal(latestAuth.authenticationError, null);
});

test('failed login preserves the error and does not authenticate', async () => {
  const loginError = createApiError(401, 'Invalid email or password.');
  setCurrentUserError(createApiError(401));
  authService.login = () => Promise.reject(loginError);

  await mountProvider();
  let caughtError;
  await act(async () => {
    try {
      await latestAuth.login('test@example.test', 'bad-password');
    } catch (error) {
      caughtError = error;
    }
  });

  assert.equal(caughtError, loginError);
  assert.equal(latestAuth.user, null);
  assert.equal(latestAuth.status, 'unauthenticated');
  assert.equal(latestAuth.authenticationError, loginError);
});

test('successful logout clears authenticated state', async () => {
  setCurrentUserResult({ data: testUser });
  authService.logout = async () => ({ message: 'Logout successful.' });

  await mountProvider();
  await act(async () => {
    await latestAuth.logout();
  });

  assert.equal(latestAuth.user, null);
  assert.equal(latestAuth.status, 'unauthenticated');
  assert.equal(latestAuth.isAuthenticated, false);
  assert.equal(latestAuth.authenticationError, null);
});

test('failed logout preserves auth state and returns the original error', async () => {
  const logoutError = createApiError(500, 'Logout failed.');
  setCurrentUserResult({ data: testUser });
  authService.logout = () => Promise.reject(logoutError);

  await mountProvider();
  let caughtError;
  await act(async () => {
    try {
      await latestAuth.logout();
    } catch (error) {
      caughtError = error;
    }
  });

  assert.equal(caughtError, logoutError);
  assert.equal(latestAuth.user, testUser);
  assert.equal(latestAuth.status, 'authenticated');
  assert.equal(latestAuth.authenticationError, logoutError);
});

test('refreshUser replaces the context user and clears prior authenticationError', async () => {
  const transientError = createApiError(503, 'Service unavailable.');
  setCurrentUserError(transientError);
  await mountProvider();

  assert.equal(latestAuth.status, 'loading');
  assert.equal(latestAuth.authenticationError, transientError);

  const refreshedUser = { ...testUser, name: 'Refreshed User' };
  authService.getCurrentUser = async () => ({ data: refreshedUser });
  await act(async () => {
    await latestAuth.refreshUser();
  });

  assert.equal(latestAuth.user, refreshedUser);
  assert.equal(latestAuth.status, 'authenticated');
  assert.equal(latestAuth.authenticationError, null);
});

test('role helpers check the current user role names', async () => {
  setCurrentUserResult({ data: testUser });

  await mountProvider();

  assert.equal(latestAuth.hasRole('Manager'), true);
  assert.equal(latestAuth.hasRole('Admin'), false);
  assert.equal(latestAuth.hasAnyRole(['Admin', 'Viewer']), true);
  assert.equal(latestAuth.hasAnyRole(['Admin', 'Staff']), false);
});
