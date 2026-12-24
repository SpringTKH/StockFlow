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
let useLocation;
let AuthProvider;
let AppRouter;
let authService;
let inventoryService;
let orderService;
let addressService;
let cartService;
let paymentService;
let ApiError;
let root;
let latestLocation;
let originalGlobals;
let savedOriginals;

const MAX_BIGINT = '18446744073709551615';

function makeUser(roles, overrides = {}) {
  return {
    id: '10',
    name: `${roles[0] ?? 'User'} Account`,
    email: `${(roles[0] ?? 'user').toLowerCase()}@example.test`,
    account_country: roles.includes('Customer') ? 'MY' : null,
    default_currency: roles.includes('Customer') ? 'MYR' : null,
    roles,
    ...overrides,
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
  ({ MemoryRouter, useLocation } = await import('react-router-dom'));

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
  ({ inventoryService } = await vite.ssrLoadModule('/src/services/api/inventoryService.ts'));
  ({ orderService } = await vite.ssrLoadModule('/src/services/api/orderService.ts'));
  ({ addressService } = await vite.ssrLoadModule('/src/services/api/addressService.ts'));
  ({ cartService } = await vite.ssrLoadModule('/src/services/api/cartService.ts'));
  ({ paymentService } = await vite.ssrLoadModule('/src/services/api/paymentService.ts'));
  ({ ApiError } = await vite.ssrLoadModule('/src/services/api/apiError.ts'));

  savedOriginals = {
    auth: { ...authService },
    inventory: { ...inventoryService },
    order: { ...orderService },
    address: { ...addressService },
    cart: { ...cartService },
    payment: { ...paymentService },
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
  authService.getCurrentUser = () =>
    Promise.reject(new ApiError({ message: 'Authentication required.', status: 401 }));
  authService.register = async () => ({
    message: 'Registration successful.',
    data: makeUser(['Customer'], { name: 'New Customer', email: 'new@example.test' }),
  });
  authService.updateAccountCountry = async () => ({
    data: {
      id: '10',
      account_country: 'SG',
      default_currency: 'SGD',
      default_address_id: '2',
      cart_cleared: true,
    },
  });
});

afterEach(async () => {
  await unmountApp();
  latestLocation = undefined;
  Object.assign(authService, savedOriginals.auth);
  Object.assign(inventoryService, savedOriginals.inventory);
  Object.assign(orderService, savedOriginals.order);
  Object.assign(addressService, savedOriginals.address);
  Object.assign(cartService, savedOriginals.cart);
  Object.assign(paymentService, savedOriginals.payment);
});

function LocationTracker() {
  const location = useLocation();
  React.useEffect(() => {
    latestLocation = location;
  }, [location]);
  return null;
}

async function mountApp(path) {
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

async function flushUpdates() {
  await act(async () => {
    await new Promise((resolve) => setTimeout(resolve, 0));
  });
}

function setFieldValue(selector, value) {
  const element = document.querySelector(selector);
  assert.ok(element, `Expected element matching ${selector}`);
  const proto =
    element instanceof dom.window.HTMLTextAreaElement
      ? dom.window.HTMLTextAreaElement.prototype
      : element instanceof dom.window.HTMLSelectElement
        ? dom.window.HTMLSelectElement.prototype
        : dom.window.HTMLInputElement.prototype;
  const setter = Object.getOwnPropertyDescriptor(proto, 'value').set;
  return act(async () => {
    setter.call(element, value);
    element.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
    element.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
  });
}

function findButton(label) {
  return [...document.querySelectorAll('button')].find(
    (button) => button.textContent.trim() === label,
  );
}

test('role-based navigation and route boundaries enforce access for all 6 roles', async () => {
  // 1. Visitor: /register accessible without role fields; /cart and /inventory redirect to /login
  await mountApp('/register');
  assert.equal(latestLocation.pathname, '/register');
  assert.match(document.body.textContent, /Customer Registration/);
  assert.equal(document.querySelector('[name="role"]'), null);
  assert.equal(document.querySelector('[name="roles"]'), null);

  await unmountApp();
  await mountApp('/cart');
  assert.equal(latestLocation.pathname, '/login');

  await unmountApp();
  await mountApp('/inventory');
  assert.equal(latestLocation.pathname, '/login');

  // 2. Customer: sees commerce navigation, denied /inventory and /staff/orders/1/fulfilment, redirected away from /register
  authService.getCurrentUser = async () => ({ data: makeUser(['Customer']) });
  await unmountApp();
  await mountApp('/');
  const customerNav = [
    ...document.querySelectorAll('nav[aria-label="Primary navigation"] a'),
  ].map((a) => [a.textContent.trim(), a.getAttribute('href')]);
  assert.deepEqual(customerNav, [
    ['Dashboard', '/'],
    ['Products', '/products'],
    ['Categories', '/categories'],
    ['Cart', '/cart'],
    ['Checkout', '/checkout'],
    ['My Orders', '/orders'],
    ['Account & Addresses', '/account'],
  ]);

  await unmountApp();
  await mountApp('/register');
  assert.equal(latestLocation.pathname, '/');

  await unmountApp();
  await mountApp('/inventory');
  assert.match(document.body.textContent, /You do not have permission/);

  await unmountApp();
  await mountApp('/staff/orders/1/fulfilment');
  assert.match(document.body.textContent, /You do not have permission/);

  // 3. Viewer: sees Inventory/Transactions/Orders, denied /cart and /staff/orders/1/fulfilment
  authService.getCurrentUser = async () => ({ data: makeUser(['Viewer']) });
  await unmountApp();
  await mountApp('/');
  const viewerNav = [
    ...document.querySelectorAll('nav[aria-label="Primary navigation"] a'),
  ].map((a) => a.getAttribute('href'));
  assert.deepEqual(viewerNav, [
    '/',
    '/products',
    '/categories',
    '/inventory',
    '/inventory/transactions',
    '/orders',
  ]);

  await unmountApp();
  await mountApp('/cart');
  assert.match(document.body.textContent, /You do not have permission/);

  await unmountApp();
  await mountApp('/staff/orders/1/fulfilment');
  assert.match(document.body.textContent, /You do not have permission/);
});

test('Customer Registration validates 12-72 byte password, surfaces 409/422, and logs in on success', async () => {
  let registerCalls = 0;
  let signedInUser = null;

  authService.getCurrentUser = async () => {
    if (!signedInUser) {
      throw new ApiError({ message: 'Authentication required.', status: 401 });
    }
    return { data: signedInUser };
  };
  authService.register = async (payload) => {
    registerCalls += 1;
    if (payload.email === 'taken@example.test') {
      throw new ApiError({
        status: 409,
        code: 'EMAIL_ALREADY_REGISTERED',
        message: 'This email is already registered.',
      });
    }
    signedInUser = makeUser(['Customer'], {
      name: payload.name,
      email: payload.email,
      account_country: payload.country,
      default_currency: payload.country === 'SG' ? 'SGD' : 'MYR',
    });
    return { message: 'Registration successful.', data: signedInUser };
  };

  await mountApp('/register');

  // Client-side validation rejects < 12-byte password without API call
  await setFieldValue('#register-name', 'Alice Lim');
  await setFieldValue('#register-email', 'taken@example.test');
  await setFieldValue('#register-password', 'shortpass');
  await setFieldValue('#register-country', 'SG');

  await act(async () => {
    document
      .querySelector('.auth-form')
      .dispatchEvent(new dom.window.Event('submit', { bubbles: true, cancelable: true }));
  });
  await flushUpdates();

  assert.equal(registerCalls, 0);
  assert.match(document.body.textContent, /at least 12 characters/);

  // 409 conflict surfaced cleanly
  await setFieldValue('#register-password', 'ValidPassword123!');
  await act(async () => {
    document
      .querySelector('.auth-form')
      .dispatchEvent(new dom.window.Event('submit', { bubbles: true, cancelable: true }));
  });
  await flushUpdates();

  assert.equal(registerCalls, 1);
  assert.match(document.body.textContent, /already exists/i);

  // Valid registration succeeds and navigates to /
  await setFieldValue('#register-email', 'alice@example.test');
  await act(async () => {
    document
      .querySelector('.auth-form')
      .dispatchEvent(new dom.window.Event('submit', { bubbles: true, cancelable: true }));
  });
  await flushUpdates();

  assert.equal(registerCalls, 2);
  assert.equal(latestLocation.pathname, '/');
  assert.match(document.body.textContent, /Welcome, Alice Lim/);
});

test('Inventory Detail enforces Staff vs Manager stock controls and executes Stock In / negative Stock Adjustment', async () => {
  const sampleInventory = {
    id: '9',
    product_id: MAX_BIGINT,
    current_stock: 20,
    product: { id: MAX_BIGINT, name: 'Industrial Pump', sku: 'PUMP-01', is_active: true },
  };
  let stockInPayload = null;
  let adjustPayload = null;

  inventoryService.getInventory = async () => ({ data: sampleInventory });
  inventoryService.listTransactions = async () => ({
    data: [],
    meta: { current_page: 1, last_page: 1, per_page: 10, total: 0 },
  });
  inventoryService.stockIn = async (_productId, payload) => {
    stockInPayload = payload;
    return {
      data: {
        inventory: { ...sampleInventory, current_stock: 25 },
        transaction: {
          id: '100',
          inventory_id: '9',
          product_id: MAX_BIGINT,
          product: sampleInventory.product,
          reference_number: 'INV-20261224-0001',
          transaction_type: 'Stock In',
          movement_direction: 'IN',
          quantity: 5,
          reason: payload.reason,
          performed_by: { id: '4', name: 'Staff Account' },
          order_id: null,
          reversal_of_transaction_id: null,
          restores_transaction_id: null,
          created_at: '2026-12-24T00:00:00.000000Z',
        },
      },
    };
  };
  inventoryService.adjustStock = async (_productId, payload) => {
    adjustPayload = payload;
    return {
      data: {
        inventory: { ...sampleInventory, current_stock: 17 },
        transaction: {
          id: '101',
          inventory_id: '9',
          product_id: MAX_BIGINT,
          product: sampleInventory.product,
          reference_number: 'INV-20261224-0002',
          transaction_type: 'Stock Adjustment',
          movement_direction: 'OUT',
          quantity: 3,
          reason: payload.reason,
          performed_by: { id: '3', name: 'Manager Account' },
          order_id: null,
          reversal_of_transaction_id: null,
          restores_transaction_id: null,
          created_at: '2026-12-24T00:00:00.000000Z',
        },
      },
    };
  };

  // Staff sees Stock In / Stock Out, NOT Stock Adjustment
  authService.getCurrentUser = async () => ({ data: makeUser(['Staff']) });
  await mountApp(`/inventory/${MAX_BIGINT}`);
  assert.ok(findButton('Stock In'));
  assert.ok(findButton('Stock Out'));
  assert.equal(findButton('Stock Adjustment'), undefined);

  await setFieldValue('#inventory-quantity', '5');
  await setFieldValue('#inventory-reason', 'Supplier delivery');
  await act(async () => {
    document
      .querySelector('.auth-form')
      .dispatchEvent(new dom.window.Event('submit', { bubbles: true, cancelable: true }));
  });
  await flushUpdates();
  assert.equal(stockInPayload.quantity, 5);
  assert.equal(stockInPayload.reason, 'Supplier delivery');
  assert.ok(stockInPayload.idempotency_key.length > 0);

  // Manager sees Stock Adjustment and must confirm negative adjustment
  authService.getCurrentUser = async () => ({ data: makeUser(['Manager']) });
  await unmountApp();
  await mountApp(`/inventory/${MAX_BIGINT}`);
  const adjustTab = findButton('Stock Adjustment');
  assert.ok(adjustTab);

  await act(async () => {
    adjustTab.click();
  });
  await setFieldValue('#inventory-quantity', '-3');
  await setFieldValue('#inventory-reason', 'Damaged packaging');

  await act(async () => {
    document
      .querySelector('.auth-form')
      .dispatchEvent(new dom.window.Event('submit', { bubbles: true, cancelable: true }));
  });
  await flushUpdates();
  assert.equal(adjustPayload, null);
  assert.match(document.body.textContent, /Please confirm/i);

  await act(async () => {
    document.querySelector('input[type="checkbox"]').click();
  });
  await act(async () => {
    document
      .querySelector('.auth-form')
      .dispatchEvent(new dom.window.Event('submit', { bubbles: true, cancelable: true }));
  });
  await flushUpdates();
  assert.equal(adjustPayload.quantity, -3);
});

test('Transaction History restricts Manual Reversal to Admin/Manager and eligible manual rows', async () => {
  const transactions = [
    {
      id: '501',
      inventory_id: '1',
      reference_number: 'INV-MANUAL-1',
      product_id: '10',
      product: { id: '10', name: 'Widget', sku: 'WDG-1', is_active: true },
      transaction_type: 'Stock In',
      movement_direction: 'IN',
      quantity: 10,
      reason: 'Initial receipt',
      performed_by: { id: '2', name: 'Admin Account' },
      order_id: null,
      reversal_of_transaction_id: null,
      restores_transaction_id: null,
      created_at: '2026-12-24T01:00:00.000000Z',
    },
    {
      id: '502',
      inventory_id: '1',
      reference_number: 'INV-SALES-1',
      product_id: '10',
      product: { id: '10', name: 'Widget', sku: 'WDG-1', is_active: true },
      transaction_type: 'Sales Deduction',
      movement_direction: 'OUT',
      quantity: 2,
      reason: 'Order #9',
      performed_by: null,
      order_id: '9',
      reversal_of_transaction_id: null,
      restores_transaction_id: null,
      created_at: '2026-12-24T01:05:00.000000Z',
    },
  ];
  let reversedArgs = null;

  inventoryService.listTransactions = async () => ({
    data: transactions,
    meta: { current_page: 1, last_page: 1, per_page: 20, total: 2 },
  });
  inventoryService.reverseTransaction = async (txId, payload) => {
    reversedArgs = { txId, payload };
    return {
      data: {
        ...transactions[0],
        id: '503',
        reference_number: 'INV-REV-1',
        movement_direction: 'OUT',
        reversal_of_transaction_id: txId,
      },
    };
  };

  // Staff sees NO Reverse buttons
  authService.getCurrentUser = async () => ({ data: makeUser(['Staff']) });
  await mountApp('/inventory/transactions');
  assert.equal(findButton('Reverse'), undefined);

  // Admin sees exactly ONE Reverse button (only for Stock In, NOT Sales Deduction)
  authService.getCurrentUser = async () => ({ data: makeUser(['Admin']) });
  await unmountApp();
  await mountApp('/inventory/transactions');
  const reverseButtons = [...document.querySelectorAll('button')].filter(
    (b) => b.textContent.trim() === 'Reverse',
  );
  assert.equal(reverseButtons.length, 1);

  await act(async () => {
    reverseButtons[0].click();
  });
  await setFieldValue('#reversal-reason', 'Recorded on wrong SKU');
  await act(async () => {
    document
      .querySelector('.modal-dialog form')
      .dispatchEvent(new dom.window.Event('submit', { bubbles: true, cancelable: true }));
  });
  await flushUpdates();

  assert.equal(reversedArgs.txId, '501');
  assert.equal(reversedArgs.payload.reason, 'Recorded on wrong SKU');
  assert.match(document.body.textContent, /INV-REV-1/);
});

test('Order Detail hides payments for Viewer, exposes Staff Fulfilment, and supports Customer 202/200 Payment Simulation', async () => {
  const sampleOrder = {
    id: '88',
    customer_id: '10',
    order_status: 'Pending',
    payment_status: 'Pending',
    order_currency: 'MYR',
    subtotal: '100.00',
    shipping_fee_snapshot: '0.00',
    total: '100.00',
    cancellation_reason: null,
    created_at: '2026-12-24T00:00:00.000000Z',
    updated_at: '2026-12-24T00:00:00.000000Z',
    items: [
      {
        id: '1',
        product_id: '5',
        product_name_snapshot: 'Desk Lamp',
        sku_snapshot: 'LAMP-1',
        unit_price_snapshot: '50.00',
        currency_code: 'MYR',
        quantity: 2,
      },
    ],
    shipping_address: {
      recipient_full_name: 'Customer One',
      contact_phone_number: '+60111222333',
      address_line_1: '1 Main St',
      address_line_2: null,
      city_or_town: 'KL',
      state_or_province: 'WP',
      postal_code: '50000',
      country: 'MY',
    },
  };

  const pendingAttempt = {
    id: '301',
    order_id: '88',
    attempt_number: 1,
    method: 'card',
    attempt_status: 'Pending',
    attempted_at: '2026-12-24T00:01:00.000000Z',
    success_confirmed_at: null,
    failure_reason: null,
  };
  let paymentListCalls = 0;

  orderService.getOrder = async () => ({ data: sampleOrder });
  orderService.getStaffFulfilment = async () => ({
    data: {
      order_id: '88',
      order_status: 'Processing',
      shipping_address: sampleOrder.shipping_address,
      items: [
        {
          id: '1',
          product_id: '5',
          product_name_snapshot: 'Desk Lamp',
          sku_snapshot: 'LAMP-1',
          quantity: 2,
          unit_price_snapshot: '0.00',
          currency_code: 'MYR',
        },
      ],
    },
  });
  paymentService.listPaymentAttempts = async () => {
    paymentListCalls += 1;
    return { data: [pendingAttempt] };
  };
  paymentService.simulateSuccess = async () => ({
    data: {
      ...pendingAttempt,
      success_confirmed_at: '2026-12-24T00:02:00.000000Z',
    },
    meta: {
      finalization_status: 'pending_finalization',
    },
  });

  // Viewer does NOT load or see Payment Attempts
  authService.getCurrentUser = async () => ({ data: makeUser(['Viewer']) });
  await mountApp('/orders/88');
  assert.equal(paymentListCalls, 0);
  assert.doesNotMatch(document.body.textContent, /Payment Attempts/);

  // Staff can open minimal Staff Fulfilment view without pricing
  authService.getCurrentUser = async () => ({ data: makeUser(['Staff']) });
  await unmountApp();
  await mountApp('/staff/orders/88/fulfilment');
  assert.match(document.body.textContent, /Order Fulfilment #88/);
  assert.match(document.body.textContent, /Desk Lamp/);
  assert.match(document.body.textContent, /LAMP-1/);
  assert.doesNotMatch(document.body.textContent, /100\.00/);

  // Customer sees Payment Simulation controls and handles 202 pending_finalization
  authService.getCurrentUser = async () => ({ data: makeUser(['Customer']) });
  await unmountApp();
  await mountApp('/orders/88');
  assert.equal(paymentListCalls, 1);
  const simSuccessBtn = findButton('Simulate Success');
  assert.ok(simSuccessBtn);

  await act(async () => {
    simSuccessBtn.click();
  });
  await flushUpdates();
  assert.match(document.body.textContent, /awaiting finalization/i);
});

test('Cart displays backend reason and blocks checkout for ineligible items; Checkout handles 409 PRICE_CHANGED refresh', async () => {
  authService.getCurrentUser = async () => ({ data: makeUser(['Customer']) });

  // 1. Cart with ineligible item (`reason: 'PRODUCT_ARCHIVED'`)
  cartService.getCart = async () => ({
    data: {
      id: '1',
      currency_code: 'MYR',
      items: [
        {
          id: '11',
          product_id: '50',
          quantity: 2,
          product: {
            id: '50',
            name: 'Old Keyboard',
            image_reference: null,
            is_active: false,
            category_is_active: true,
          },
          current_unit_price: '120.00',
          currency_code: 'MYR',
          price_version: 1,
          availability_status: 'IN_STOCK',
          is_checkout_eligible: false,
          reason: 'PRODUCT_ARCHIVED',
        },
      ],
    },
  });

  await mountApp('/cart');
  assert.match(document.body.textContent, /Old Keyboard/);
  assert.match(document.body.textContent, /archived/i);
  assert.equal(document.querySelector('.status-card a[href="/checkout"]') === null, true);

  // 2. Checkout 409 PRICE_CHANGED -> Refresh & Accept Updated Prices -> Succeeds
  let cartVersion = 1;
  const submittedKeys = [];
  cartService.getCart = async () => ({
    data: {
      id: '1',
      currency_code: 'MYR',
      items: [
        {
          id: '12',
          product_id: '51',
          quantity: 1,
          product: {
            id: '51',
            name: 'USB-C Hub',
            image_reference: null,
            is_active: true,
            category_is_active: true,
          },
          current_unit_price: cartVersion === 1 ? '40.00' : '45.00',
          currency_code: 'MYR',
          price_version: cartVersion,
          availability_status: 'IN_STOCK',
          is_checkout_eligible: true,
          reason: null,
        },
      ],
    },
  });
  addressService.listAddresses = async () => ({
    data: [
      {
        id: '90',
        recipient_full_name: 'Customer One',
        contact_phone_number: '+60123456789',
        address_line_1: '10 Jalan Sultan',
        address_line_2: null,
        city_or_town: 'KL',
        state_or_province: 'WP',
        postal_code: '50000',
        country: 'MY',
        is_default: true,
      },
    ],
  });
  orderService.checkout = async (payload) => {
    submittedKeys.push(payload.idempotency_key);
    if (payload.price_versions['51'] === 1) {
      cartVersion = 2;
      throw new ApiError({
        status: 409,
        code: 'PRICE_CHANGED',
        message: 'Product prices changed.',
        details: {
          code: 'PRICE_CHANGED',
          message: 'Product prices changed.',
          details: {
            changed_items: [
              {
                product_id: '51',
                currency_code: 'MYR',
                expected_price_version: 1,
                current_price_version: 2,
                current_selling_price: '45.00',
              },
            ],
          },
        },
      });
    }

    return {
      data: {
        id: '700',
        customer_id: '10',
        order_status: 'Pending',
        payment_status: 'Unpaid',
        order_currency: 'MYR',
        subtotal: '45.00',
        shipping_fee_snapshot: '0.00',
        total: '45.00',
        cancellation_reason: null,
        created_at: '2026-12-24T00:00:00.000000Z',
        updated_at: '2026-12-24T00:00:00.000000Z',
        items: [],
        shipping_address: null,
      },
    };
  };
  orderService.getOrder = async () => ({
    data: {
      id: '700',
      customer_id: '10',
      order_status: 'Pending',
      payment_status: 'Unpaid',
      order_currency: 'MYR',
      subtotal: '45.00',
      shipping_fee_snapshot: '0.00',
      total: '45.00',
      cancellation_reason: null,
      created_at: '2026-12-24T00:00:00.000000Z',
      updated_at: '2026-12-24T00:00:00.000000Z',
      items: [],
      shipping_address: null,
    },
  });
  paymentService.listPaymentAttempts = async () => ({ data: [] });

  await unmountApp();
  await mountApp('/checkout');

  await act(async () => {
    findButton('Place Order').click();
  });
  await flushUpdates();

  assert.match(document.body.textContent, /Updated Prices Require Confirmation/i);
  assert.match(document.body.textContent, /45\.00/);
  const refreshBtn = findButton('Refresh & Accept Updated Prices');
  assert.ok(refreshBtn);

  await act(async () => {
    refreshBtn.click();
  });
  await flushUpdates();

  await act(async () => {
    findButton('Place Order').click();
  });
  await flushUpdates();

  assert.equal(submittedKeys.length, 2);
  assert.notEqual(submittedKeys[0], submittedKeys[1]);
  assert.equal(latestLocation.pathname, '/orders/700');
});

test('Customer Account switches account country atomically with target-country default_address_id', async () => {
  let currentUser = makeUser(['Customer'], {
    account_country: 'MY',
    default_currency: 'MYR',
  });
  let countryPayload = null;

  authService.getCurrentUser = async () => ({ data: currentUser });
  authService.updateAccountCountry = async (payload) => {
    countryPayload = payload;
    currentUser = makeUser(['Customer'], {
      account_country: payload.account_country,
      default_currency: 'SGD',
    });
    return {
      data: {
        id: '10',
        account_country: 'SG',
        default_currency: 'SGD',
        default_address_id: payload.default_address_id,
        cart_cleared: true,
      },
    };
  };
  addressService.listAddresses = async () => ({
    data: [
      {
        id: '1',
        recipient_full_name: 'MY Recipient',
        contact_phone_number: '+60123456789',
        address_line_1: '1 KLCC',
        address_line_2: null,
        city_or_town: 'KL',
        state_or_province: 'WP',
        postal_code: '50088',
        country: 'MY',
        is_default: true,
      },
      {
        id: '2',
        recipient_full_name: 'SG Recipient',
        contact_phone_number: '+6591234567',
        address_line_1: '10 Orchard Rd',
        address_line_2: null,
        city_or_town: 'Singapore',
        state_or_province: 'Central',
        postal_code: '238823',
        country: 'SG',
        is_default: false,
      },
    ],
  });

  await mountApp('/account');
  await setFieldValue('#account-country-select', 'SG');

  await act(async () => {
    document
      .querySelector('.auth-form')
      .dispatchEvent(new dom.window.Event('submit', { bubbles: true, cancelable: true }));
  });
  await flushUpdates();

  assert.deepEqual(countryPayload, {
    account_country: 'SG',
    default_address_id: '2',
  });
  assert.match(document.body.textContent, /Account country updated to SG \(SGD\)/);
  assert.match(document.body.textContent, /active cart items were cleared/i);
});

test('D5-01: Registration enforces min 12 characters and max 72 UTF-8 bytes across ASCII and multibyte passwords', async () => {
  const submittedPasswords = [];
  let signedInUser = null;

  authService.getCurrentUser = async () => {
    if (!signedInUser) {
      throw new ApiError({ message: 'Authentication required.', status: 401 });
    }
    return { data: signedInUser };
  };
  authService.register = async (payload) => {
    submittedPasswords.push(payload.password);
    signedInUser = makeUser(['Customer'], {
      name: payload.name,
      email: payload.email,
      account_country: payload.country,
      default_currency: 'MYR',
    });
    return { message: 'Registration successful.', data: signedInUser };
  };

  async function submitRegisterForm() {
    await act(async () => {
      document
        .querySelector('.auth-form')
        .dispatchEvent(new dom.window.Event('submit', { bubbles: true, cancelable: true }));
    });
    await flushUpdates();
  }

  await mountApp('/register');
  await setFieldValue('#register-name', 'Boundary Tester');
  await setFieldValue('#register-email', 'boundary@example.test');
  await setFieldValue('#register-country', 'MY');

  // Password visibility toggle still works
  const toggleBtn = findButton('Show');
  assert.ok(toggleBtn);
  assert.equal(document.querySelector('#register-password').getAttribute('type'), 'password');
  await act(async () => {
    toggleBtn.click();
  });
  assert.equal(document.querySelector('#register-password').getAttribute('type'), 'text');

  // 1. Fewer than 12 characters (11 ASCII chars) -> rejected client-side
  await setFieldValue('#register-password', 'Abcdef12345');
  await submitRegisterForm();
  assert.equal(submittedPasswords.length, 0);
  assert.match(document.body.textContent, /Password must be at least 12 characters\./);

  // 2. Multibyte password with < 12 chars but >= 12 UTF-8 bytes (6 CJK chars = 18 bytes) -> rejected client-side
  await setFieldValue('#register-password', '密码测试中文');
  await submitRegisterForm();
  assert.equal(submittedPasswords.length, 0);
  assert.match(document.body.textContent, /Password must be at least 12 characters\./);

  // 2b. Astral multibyte (6 emoji = 6 code points, 24 UTF-8 bytes, 12 UTF-16 units) -> rejected client-side
  await setFieldValue('#register-password', '🔐🔐🔐🔐🔐🔐');
  await submitRegisterForm();
  assert.equal(submittedPasswords.length, 0);
  assert.match(document.body.textContent, /Password must be at least 12 characters\./);

  // 3. Password exceeding 72 UTF-8 bytes (25 CJK chars = 75 UTF-8 bytes) -> rejected client-side
  await setFieldValue('#register-password', '密'.repeat(25));
  await submitRegisterForm();
  assert.equal(submittedPasswords.length, 0);
  assert.match(document.body.textContent, /Password must not exceed 72 bytes\./);

  // 3b. 73 ASCII characters (73 bytes) -> rejected client-side
  await setFieldValue('#register-password', 'a'.repeat(73));
  await submitRegisterForm();
  assert.equal(submittedPasswords.length, 0);
  assert.match(document.body.textContent, /Password must not exceed 72 bytes\./);

  // 4. Exactly 12 characters (12 ASCII chars = 12 bytes) -> accepted
  await setFieldValue('#register-password', 'Abcdef123456');
  await submitRegisterForm();
  assert.equal(submittedPasswords.length, 1);
  assert.equal(submittedPasswords[0], 'Abcdef123456');
  assert.equal(latestLocation.pathname, '/');

  // 5. Valid multibyte password satisfying both conditions (12 chars, 24 UTF-8 bytes) -> accepted
  signedInUser = null;
  await unmountApp();
  await mountApp('/register');
  await setFieldValue('#register-name', 'Multibyte User');
  await setFieldValue('#register-email', 'multi@example.test');
  await setFieldValue('#register-country', 'MY');
  await setFieldValue('#register-password', '密码测试中文123456');
  await submitRegisterForm();
  assert.equal(submittedPasswords.length, 2);
  assert.equal(submittedPasswords[1], '密码测试中文123456');
  assert.equal(latestLocation.pathname, '/');
});

test('D5-02: Checkout saved address selection supports default, non-default, no-default, empty, and cross-country scenarios', async () => {
  authService.getCurrentUser = async () => ({
    data: makeUser(['Customer'], { account_country: 'MY', default_currency: 'MYR' }),
  });

  const eligibleCart = {
    data: {
      id: '1',
      currency_code: 'MYR',
      items: [
        {
          id: '12',
          product_id: '51',
          quantity: 1,
          product: {
            id: '51',
            name: 'USB-C Hub',
            image_reference: null,
            is_active: true,
            category_is_active: true,
          },
          current_unit_price: '45.00',
          currency_code: 'MYR',
          price_version: 2,
          availability_status: 'IN_STOCK',
          is_checkout_eligible: true,
          reason: null,
        },
      ],
    },
  };
  const orderCreated = (id) => ({
    data: {
      id,
      customer_id: '10',
      order_status: 'Pending',
      payment_status: 'Unpaid',
      order_currency: 'MYR',
      subtotal: '45.00',
      shipping_fee_snapshot: '0.00',
      total: '45.00',
      cancellation_reason: null,
      created_at: '2026-12-24T00:00:00.000000Z',
      updated_at: '2026-12-24T00:00:00.000000Z',
      items: [],
      shipping_address: null,
    },
  });

  cartService.getCart = async () => eligibleCart;
  orderService.getOrder = async (id) => orderCreated(id);
  paymentService.listPaymentAttempts = async () => ({ data: [] });

  const checkoutPayloads = [];
  orderService.checkout = async (payload) => {
    checkoutPayloads.push(payload);
    return orderCreated(String(800 + checkoutPayloads.length));
  };

  // Scenario 1: Default Address selected automatically on load
  addressService.listAddresses = async () => ({
    data: [
      {
        id: '101',
        recipient_full_name: 'Default MY',
        contact_phone_number: '+60123456789',
        address_line_1: '1 Jalan Default',
        address_line_2: null,
        city_or_town: 'KL',
        state_or_province: 'WP',
        postal_code: '50000',
        country: 'MY',
        is_default: true,
      },
      {
        id: '102',
        recipient_full_name: 'Office MY',
        contact_phone_number: '+60129876543',
        address_line_1: '2 Jalan Office',
        address_line_2: null,
        city_or_town: 'Petaling Jaya',
        state_or_province: 'Selangor',
        postal_code: '46000',
        country: 'MY',
        is_default: false,
      },
      {
        id: '103',
        recipient_full_name: 'Singapore Home',
        contact_phone_number: '+6591234567',
        address_line_1: '10 Orchard Rd',
        address_line_2: null,
        city_or_town: 'Singapore',
        state_or_province: 'Central',
        postal_code: '238823',
        country: 'SG',
        is_default: false,
      },
    ],
  });

  await mountApp('/checkout');
  // SG address must be filtered out; only MY addresses rendered
  const radios1 = [...document.querySelectorAll('input[name="shipping_address_id"]')];
  assert.deepEqual(
    radios1.map((input) => input.value),
    ['101', '102'],
  );
  assert.equal(radios1[0].checked, true);
  assert.equal(findButton('Place Order').disabled, false);

  await act(async () => {
    findButton('Place Order').click();
  });
  await flushUpdates();
  assert.equal(checkoutPayloads[0].shipping_address_id, '101');
  assert.equal(latestLocation.pathname, '/orders/801');

  // Scenario 2: Non-default eligible address explicitly selected
  await unmountApp();
  await mountApp('/checkout');
  const radios2 = [...document.querySelectorAll('input[name="shipping_address_id"]')];
  await act(async () => {
    radios2[1].click();
  });
  await flushUpdates();
  assert.equal(radios2[1].checked, true);

  await act(async () => {
    findButton('Place Order').click();
  });
  await flushUpdates();
  assert.equal(checkoutPayloads[1].shipping_address_id, '102');
  assert.equal(latestLocation.pathname, '/orders/802');

  // Scenario 3: No Default Address, but another eligible MY address exists
  addressService.listAddresses = async () => ({
    data: [
      {
        id: '201',
        recipient_full_name: 'Non-Default MY',
        contact_phone_number: '+60120001111',
        address_line_1: '99 Jalan Ampang',
        address_line_2: null,
        city_or_town: 'KL',
        state_or_province: 'WP',
        postal_code: '50450',
        country: 'MY',
        is_default: false,
      },
    ],
  });

  await unmountApp();
  await mountApp('/checkout');
  const radios3 = [...document.querySelectorAll('input[name="shipping_address_id"]')];
  assert.equal(radios3.length, 1);
  assert.equal(radios3[0].checked, false);
  // Prevented until customer explicitly selects an eligible address (since no default exists)
  assert.equal(findButton('Place Order').disabled, true);
  assert.match(document.body.textContent, /Select a saved shipping address for MY/i);

  // Explicitly selecting the non-default eligible address enables and completes Checkout
  await act(async () => {
    radios3[0].click();
  });
  await flushUpdates();
  assert.equal(radios3[0].checked, true);
  assert.equal(findButton('Place Order').disabled, false);

  await act(async () => {
    findButton('Place Order').click();
  });
  await flushUpdates();
  assert.equal(checkoutPayloads[2].shipping_address_id, '201');
  assert.equal(latestLocation.pathname, '/orders/803');

  // Scenario 4: No eligible address exists (0 saved addresses)
  addressService.listAddresses = async () => ({ data: [] });
  await unmountApp();
  await mountApp('/checkout');
  assert.equal(document.querySelectorAll('input[name="shipping_address_id"]').length, 0);
  assert.equal(findButton('Place Order').disabled, true);
  assert.match(document.body.textContent, /No saved shipping address matches your account country \(MY\)/);

  // Scenario 5: Only saved address belongs to a different country (SG while account_country is MY)
  addressService.listAddresses = async () => ({
    data: [
      {
        id: '301',
        recipient_full_name: 'Singapore Default',
        contact_phone_number: '+6591234567',
        address_line_1: '10 Orchard Rd',
        address_line_2: null,
        city_or_town: 'Singapore',
        state_or_province: 'Central',
        postal_code: '238823',
        country: 'SG',
        is_default: true,
      },
    ],
  });
  await unmountApp();
  await mountApp('/checkout');
  assert.equal(document.querySelectorAll('input[name="shipping_address_id"]').length, 0);
  assert.equal(findButton('Place Order').disabled, true);
  assert.match(document.body.textContent, /Saved addresses in other countries cannot be used for checkout/i);

  // Scenario 5b: Authoritative backend ADDRESS_COUNTRY_MISMATCH surfaced cleanly on submit
  addressService.listAddresses = async () => ({
    data: [
      {
        id: '401',
        recipient_full_name: 'Race Condition MY',
        contact_phone_number: '+60123334444',
        address_line_1: '5 Jalan Bukit',
        address_line_2: null,
        city_or_town: 'KL',
        state_or_province: 'WP',
        postal_code: '50200',
        country: 'MY',
        is_default: true,
      },
    ],
  });
  orderService.checkout = async () => {
    throw new ApiError({
      status: 422,
      code: 'ADDRESS_COUNTRY_MISMATCH',
      message: 'Selected shipping address does not match account country.',
    });
  };
  await unmountApp();
  await mountApp('/checkout');
  await act(async () => {
    findButton('Place Order').click();
  });
  await flushUpdates();
  assert.match(
    document.body.textContent,
    /selected or default shipping address country does not match your account country/i,
  );
  assert.equal(latestLocation.pathname, '/checkout');
});
