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
  if (root) {
    await act(async () => {
      root.unmount();
    });
    root = undefined;
  }

  authService.getCurrentUser = originalServiceMethods.getCurrentUser;
  authService.login = originalServiceMethods.login;
  authService.logout = originalServiceMethods.logout;
  document.body.replaceChildren();
});

function createApiError(
  status,
  message = 'Request failed.',
  details,
  retryAfterSeconds,
) {
  return new ApiError({ message, status, details, retryAfterSeconds });
}

async function mountApp(path = '/login') {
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
          React.createElement(AppRouter),
        ),
      ),
    );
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

async function flushUpdates() {
  await act(async () => {
    await new Promise((resolve) => setTimeout(resolve, 0));
  });
}

test('login form renders labeled fields and accessible password control', async () => {
  await mountApp();

  assert.match(document.body.textContent, /Sign in/);
  assert.ok(document.querySelector('label[for="login-email"]'));
  assert.ok(document.querySelector('label[for="login-password"]'));
  assert.equal(findButton('Sign in').type, 'submit');
  assert.equal(findButton('Show').getAttribute('aria-label'), 'Show password');
});

test('required fields show client-side validation messages', async () => {
  await mountApp();
  await submitLogin();

  assert.match(document.body.textContent, /Email is required\./);
  assert.match(document.body.textContent, /Password is required\./);
});

test('invalid email format is rejected before calling login', async () => {
  let loginCalls = 0;
  authService.login = async () => {
    loginCalls += 1;
    return { message: 'Login successful.', data: user };
  };
  await mountApp();

  await setInputValue('email', 'not-an-email');
  await setInputValue('password', 'some-password');
  await submitLogin();

  assert.match(document.body.textContent, /Enter a valid email address\./);
  assert.equal(loginCalls, 0);
});

test('password visibility can be toggled', async () => {
  await mountApp();
  const input = document.querySelector('#login-password');

  assert.equal(input.type, 'password');
  await act(async () => {
    findButton('Show').click();
  });

  assert.equal(input.type, 'text');
  assert.equal(findButton('Hide').getAttribute('aria-pressed'), 'true');
});

test('login submission uses AuthContext and navigates to the authenticated home', async () => {
  const loginCalls = [];
  let currentUserCalls = 0;
  authService.login = async (...args) => {
    loginCalls.push(args);
    return { message: 'Login successful.', data: user };
  };
  authService.getCurrentUser = async () => {
    currentUserCalls += 1;
    if (currentUserCalls === 1) {
      throw createApiError(401, 'Authentication required.');
    }

    return { data: user };
  };

  await mountApp();
  await setInputValue('email', 'test@example.test');
  await setInputValue('password', 'test-password');
  await submitLogin();
  await flushUpdates();

  assert.deepEqual(loginCalls, [['test@example.test', 'test-password']]);
  assert.match(document.body.textContent, /Welcome, Test User/);
});

test('login loading state prevents duplicate submissions', async () => {
  let completeLogin;
  let loginCalls = 0;
  let currentUserCalls = 0;
  authService.login = () => {
    loginCalls += 1;
    return new Promise((resolve) => {
      completeLogin = resolve;
    });
  };
  authService.getCurrentUser = async () => {
    currentUserCalls += 1;
    if (currentUserCalls === 1) {
      throw createApiError(401, 'Authentication required.');
    }

    return { data: user };
  };

  await mountApp();
  await setInputValue('email', 'test@example.test');
  await setInputValue('password', 'test-password');
  await submitLogin();

  const submitButton = findButton('Signing in...');
  assert.ok(submitButton);
  assert.equal(submitButton.disabled, true);

  await submitLogin();
  assert.equal(loginCalls, 1);

  await act(async () => {
    completeLogin({ message: 'Login successful.', data: user });
  });
  await flushUpdates();

  assert.match(document.body.textContent, /Welcome, Test User/);
});

test('invalid credentials display a safe user-facing message', async () => {
  authService.login = async () => {
    throw createApiError(401, 'Invalid email or password.');
  };
  await mountApp();

  await setInputValue('email', 'test@example.test');
  await setInputValue('password', 'bad-password');
  await submitLogin();
  await flushUpdates();

  assert.match(document.body.textContent, /The email or password is incorrect\./);
  assert.doesNotMatch(document.body.textContent, /stack|exception/i);
});

test('Backend validation details are displayed on the corresponding fields', async () => {
  authService.login = async () => {
    throw createApiError(422, 'The request is invalid.', {
      errors: { email: ['The email field is invalid.'] },
    });
  };
  await mountApp();

  await setInputValue('email', 'test@example.test');
  await setInputValue('password', 'test-password');
  await submitLogin();
  await flushUpdates();

  assert.match(document.body.textContent, /The email field is invalid\./);
  assert.equal(
    document.querySelector('#login-email').getAttribute('aria-invalid'),
    'true',
  );
});

test('HTTP 429 rate-limited login displays a user-friendly retry message with Retry-After seconds', async () => {
  authService.login = async () => {
    throw createApiError(
      429,
      'Too many requests. Please try again later.',
      { code: 'TOO_MANY_REQUESTS' },
      45,
    );
  };
  await mountApp();

  await setInputValue('email', 'test@example.test');
  await setInputValue('password', 'bad-password');
  await submitLogin();
  await flushUpdates();

  assert.match(
    document.body.textContent,
    /Too many sign-in attempts\. Please wait 45 seconds and try again\./,
  );
  assert.doesNotMatch(document.body.textContent, /stack|exception/i);
});

test('HTTP 429 rate-limited login displays a fallback retry message when Retry-After is absent', async () => {
  authService.login = async () => {
    throw createApiError(429, 'Too many requests. Please try again later.');
  };
  await mountApp();

  await setInputValue('email', 'test@example.test');
  await setInputValue('password', 'bad-password');
  await submitLogin();
  await flushUpdates();

  assert.match(
    document.body.textContent,
    /Too many sign-in attempts\. Please wait a moment and try again\./,
  );
});

test('authenticated users visiting /login are redirected to the home page', async () => {
  authService.getCurrentUser = async () => ({ data: user });

  await mountApp('/login');

  assert.match(document.body.textContent, /Welcome, Test User/);
  assert.doesNotMatch(document.body.textContent, /Sign in to continue/);
});

test('unauthenticated users visiting / are redirected to /login', async () => {
  await mountApp('/');

  assert.match(document.body.textContent, /Sign in to continue/);
});

test('dashboard layout renders the protected outlet and only implemented navigation', async () => {
  authService.getCurrentUser = async () => ({ data: user });

  await mountApp('/');

  assert.match(document.querySelector('.dashboard-topbar').textContent, /Dashboard/);
  assert.match(document.querySelector('.dashboard-topbar').textContent, /Test User/);
  assert.match(document.querySelector('.dashboard-content').textContent, /Welcome, Test User/);

  const navigation = document.querySelector('nav[aria-label="Primary navigation"]');
  const links = [...navigation.querySelectorAll('a')];
  assert.deepEqual(
    links.map((link) => [link.textContent.trim(), link.getAttribute('href')]),
    [
      ['Dashboard', '/'],
      ['Products', '/products'],
      ['Categories', '/categories'],
      ['Inventory', '/inventory'],
      ['Transactions', '/inventory/transactions'],
      ['Orders', '/orders'],
    ],
  );
  assert.equal(links[0].getAttribute('aria-current'), 'page');
  assert.equal(document.querySelector('nav[aria-label="Breadcrumb"]') !== null, true);
});

test('invalid role assignments do not expose unimplemented navigation destinations', async () => {
  authService.getCurrentUser = async () => ({
    data: { ...user, roles: ['Admin', 'Staff'] },
  });

  await mountApp('/');

  const links = [
    ...document.querySelectorAll('nav[aria-label="Primary navigation"] a'),
  ];
  assert.deepEqual(
    links.map((link) => link.getAttribute('href')),
    ['/', '/products', '/categories'],
  );
});

test('mobile navigation opens and closes accessibly with Escape', async () => {
  authService.getCurrentUser = async () => ({ data: user });

  await mountApp('/');
  const menuButton = findButton('Menu');
  assert.equal(menuButton.getAttribute('aria-expanded'), 'false');

  await act(async () => {
    menuButton.click();
  });

  assert.equal(menuButton.getAttribute('aria-expanded'), 'true');
  assert.ok(
    document
      .querySelector('#dashboard-sidebar')
      .classList.contains('dashboard-sidebar--open'),
  );
  assert.equal(document.activeElement.getAttribute('aria-label'), 'Close navigation');

  await act(async () => {
    document.dispatchEvent(
      new dom.window.KeyboardEvent('keydown', {
        key: 'Escape',
        bubbles: true,
      }),
    );
  });

  assert.equal(menuButton.getAttribute('aria-expanded'), 'false');
  assert.equal(document.activeElement, menuButton);

  await act(async () => {
    menuButton.click();
  });
  await act(async () => {
    document
      .querySelector('.dashboard-navigation__link')
      .click();
  });
  assert.equal(menuButton.getAttribute('aria-expanded'), 'false');
});

test('successful logout uses AuthContext and returns to /login', async () => {
  let logoutCalls = 0;
  authService.getCurrentUser = async () => ({ data: user });
  authService.logout = async () => {
    logoutCalls += 1;
    return { message: 'Logout successful.' };
  };

  await mountApp('/');
  await act(async () => {
    findButton('Sign out').click();
  });
  await flushUpdates();

  assert.equal(logoutCalls, 1);
  assert.match(document.body.textContent, /Sign in to continue/);
});

test('logout loading state prevents duplicate requests', async () => {
  let completeLogout;
  let logoutCalls = 0;
  authService.getCurrentUser = async () => ({ data: user });
  authService.logout = () => {
    logoutCalls += 1;
    return new Promise((resolve) => {
      completeLogout = resolve;
    });
  };

  await mountApp('/');
  await act(async () => {
    findButton('Sign out').click();
  });

  const pendingButton = findButton('Signing out...');
  assert.ok(pendingButton);
  assert.equal(pendingButton.disabled, true);

  await act(async () => {
    pendingButton.click();
  });
  assert.equal(logoutCalls, 1);

  await act(async () => {
    completeLogout({ message: 'Logout successful.' });
  });
  await flushUpdates();

  assert.match(document.body.textContent, /Sign in to continue/);
});

test('logout failure remains visible and does not claim success', async () => {
  authService.getCurrentUser = async () => ({ data: user });
  authService.logout = async () => {
    throw createApiError(503, 'Service unavailable.');
  };

  await mountApp('/');
  await act(async () => {
    findButton('Sign out').click();
  });
  await flushUpdates();

  assert.match(document.body.textContent, /Welcome, Test User/);
  assert.match(document.body.textContent, /Logout could not be completed/);
  assert.ok(findButton('Sign out'));
});

test('the existing not-found route remains available', async () => {
  authService.getCurrentUser = async () => ({ data: user });

  await mountApp('/missing-page');

  assert.match(document.body.textContent, /Page not found/);
});
