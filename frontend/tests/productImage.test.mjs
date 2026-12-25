import assert from 'node:assert/strict';
import { after, afterEach, before, beforeEach, test } from 'node:test';
import { JSDOM } from 'jsdom';
import { createServer } from 'vite';

const UUID_PNG = '550e8400-e29b-41d4-a716-446655440000.png';
const UUID_WEBP = '660e8400-e29b-41d4-a716-446655440001.webp';
const BIG_PRODUCT_ID = '18446744073709551615';

function makePngBytes(width = 16, height = 16) {
  const bytes = new Uint8Array(24);
  bytes.set([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a], 0);
  bytes.set([0x00, 0x00, 0x00, 0x0d, 0x49, 0x48, 0x44, 0x52], 8);
  const view = new DataView(bytes.buffer);
  view.setUint32(16, width, false);
  view.setUint32(20, height, false);
  return bytes;
}

function makeJpegBytes(width = 32, height = 24) {
  // Minimal SOI + SOF0 header carrying width & height
  const bytes = new Uint8Array([
    0xff, 0xd8,
    0xff, 0xc0, 0x00, 0x0b, 0x08,
    (height >> 8) & 0xff, height & 0xff,
    (width >> 8) & 0xff, width & 0xff,
    0x03, 0x01, 0x11, 0x00,
    0xff, 0xd9,
  ]);
  return bytes;
}

function makeWebpVp8lBytes(width = 20, height = 10) {
  const bytes = new Uint8Array(25);
  bytes.set([0x52, 0x49, 0x46, 0x46], 0); // RIFF
  bytes.set([0x57, 0x45, 0x42, 0x50], 8); // WEBP
  bytes.set([0x56, 0x50, 0x38, 0x4c], 12); // VP8L
  bytes[20] = 0x2f;
  const bits = ((width - 1) & 0x3fff) | (((height - 1) & 0x3fff) << 14);
  const view = new DataView(bytes.buffer);
  view.setUint32(21, bits, true);
  return bytes;
}

function makeFile(bytes, name, type) {
  const FileCtor = globalThis.File ?? dom.window.File;
  return new FileCtor([bytes], name, { type });
}

function jsonResponse(payload, status = 200) {
  return new Response(JSON.stringify(payload), {
    headers: { 'Content-Type': 'application/json' },
    status,
  });
}

let vite;
let dom;
let React;
let act;
let createRoot;
let MemoryRouter;
let AuthProvider;
let AppRouter;
let ProductImage;
let productService;
let productImageValidation;
let authService;
let root;
let originalGlobals;
let originalFetch;
let originalCreateObjectUrl;
let originalRevokeObjectUrl;
let savedAuthMethods;

const adminUser = {
  id: '2',
  name: 'QA Admin',
  email: 'admin@example.test',
  account_country: null,
  default_currency: null,
  roles: ['Admin'],
};

const sampleCategories = {
  data: [
    { id: 4, name: 'Lighting', is_active: true },
  ],
};

function makeProduct(imageReference = null, overrides = {}) {
  return {
    id: '42',
    name: 'Studio Desk Lamp',
    description: 'Adjustable LED lamp.',
    category: { id: 4, name: 'Lighting' },
    image_reference: imageReference,
    sku: 'LAMP-042',
    selling_prices: [
      { currency_code: 'MYR', selling_price: '49.90', cost_price: '20.00', price_version: 1 },
    ],
    is_active: true,
    ...overrides,
  };
}

before(async () => {
  process.env.VITE_API_BASE_URL = 'http://localhost:8000/api';
  dom = new JSDOM('<!doctype html><html><body></body></html>', {
    url: 'http://localhost:5173',
  });

  originalFetch = globalThis.fetch;
  originalCreateObjectUrl = URL.createObjectURL;
  originalRevokeObjectUrl = URL.revokeObjectURL;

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

  URL.createObjectURL = () => 'blob:http://localhost:5173/mock-preview';
  URL.revokeObjectURL = () => {};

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
  ({ default: ProductImage } = await vite.ssrLoadModule('/src/components/ProductImage.tsx'));
  productService = await vite.ssrLoadModule('/src/services/api/productService.ts');
  productImageValidation = await vite.ssrLoadModule('/src/services/api/productImageValidation.ts');
  ({ authService } = await vite.ssrLoadModule('/src/services/api/authService.ts'));

  savedAuthMethods = { ...authService };
});

after(async () => {
  await vite.close();
  dom.window.close();
  globalThis.fetch = originalFetch;
  URL.createObjectURL = originalCreateObjectUrl;
  URL.revokeObjectURL = originalRevokeObjectUrl;

  for (const [key, descriptor] of originalGlobals) {
    if (descriptor) {
      Object.defineProperty(globalThis, key, descriptor);
    } else {
      delete globalThis[key];
    }
  }
});

beforeEach(() => {
  document.cookie = 'XSRF-TOKEN=test%2Fcsrf';
  authService.getCurrentUser = async () => ({ data: adminUser });
});

afterEach(async () => {
  await unmountApp();
  globalThis.fetch = originalFetch;
  Object.assign(authService, savedAuthMethods);
});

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

async function mountApp(path) {
  const container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);

  await act(async () => {
    root.render(
      React.createElement(
        MemoryRouter,
        { initialEntries: [path] },
        React.createElement(AuthProvider, null, React.createElement(AppRouter)),
      ),
    );
  });

  await flushUpdates();
}

function findButton(label) {
  return [...document.querySelectorAll('button')].find(
    (button) => button.textContent.trim() === label,
  );
}

async function selectFileOnInput(file) {
  const input = document.querySelector('#product-image-file');
  assert.ok(input, 'Expected #product-image-file input');
  Object.defineProperty(input, 'files', {
    configurable: true,
    value: file ? [file] : [],
  });
  await act(async () => {
    input.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
  });
  await flushUpdates();
}

test('uploadProductImage and deleteProductImage use apiClient with multipart FormData, CSRF, 419 retry, and encoded IDs', async () => {
  const fetchCalls = [];
  let postAttempt = 0;
  document.cookie = 'XSRF-TOKEN=stale%2Ftoken';

  globalThis.fetch = async (input, options) => {
    const call = { url: String(input), options };
    fetchCalls.push(call);

    if (call.url === 'http://localhost:8000/sanctum/csrf-cookie') {
      document.cookie = 'XSRF-TOKEN=fresh%2Ftoken';
      return new Response(null, { status: 204 });
    }

    if (call.options.method === 'POST') {
      postAttempt += 1;
      if (postAttempt === 1) {
        return jsonResponse({ message: 'CSRF token mismatch.' }, 419);
      }
      return jsonResponse({ data: makeProduct(UUID_PNG, { id: BIG_PRODUCT_ID }) }, 200);
    }

    if (call.options.method === 'DELETE') {
      return jsonResponse({ data: makeProduct(null, { id: BIG_PRODUCT_ID }) }, 200);
    }

    return jsonResponse({}, 404);
  };

  const file = makeFile(makePngBytes(), 'lamp.png', 'image/png');
  const uploadResult = await productService.uploadProductImage(BIG_PRODUCT_ID, file);

  assert.equal(uploadResult.data.image_reference, UUID_PNG);
  assert.equal(fetchCalls.length, 3);
  assert.equal(
    fetchCalls[0].url,
    `http://localhost:8000/api/products/${BIG_PRODUCT_ID}/image`,
  );
  assert.ok(fetchCalls[0].options.body instanceof FormData);
  assert.equal(fetchCalls[0].options.body.get('image').name, 'lamp.png');
  assert.equal(new Headers(fetchCalls[0].options.headers).get('Content-Type'), null);
  assert.equal(fetchCalls[0].options.credentials, 'include');
  assert.equal(
    new Headers(fetchCalls[0].options.headers).get('X-XSRF-TOKEN'),
    'stale/token',
  );
  assert.equal(
    new Headers(fetchCalls[2].options.headers).get('X-XSRF-TOKEN'),
    'fresh/token',
  );

  const deleteResult = await productService.deleteProductImage(BIG_PRODUCT_ID);
  assert.equal(deleteResult.data.image_reference, null);
  assert.equal(
    fetchCalls[3].url,
    `http://localhost:8000/api/products/${BIG_PRODUCT_ID}/image`,
  );
  assert.equal(fetchCalls[3].options.method, 'DELETE');
});

test('getProductImageUrl works with both absolute and relative /api base URLs and safely encodes parameters', async () => {
  // Absolute URL (from outer vite instance)
  assert.equal(
    productService.getProductImageUrl('42', UUID_PNG),
    `http://localhost:8000/api/products/42/image?v=${encodeURIComponent(UUID_PNG)}`,
  );
  assert.equal(
    productService.getProductImageUrl('a/b?c', 'ref&x=1'),
    'http://localhost:8000/api/products/a%2Fb%3Fc/image?v=ref%26x%3D1',
  );

  // Relative same-origin /api
  const previousBase = process.env.VITE_API_BASE_URL;
  process.env.VITE_API_BASE_URL = '/api';
  const relativeVite = await createServer({
    appType: 'custom',
    configFile: false,
    logLevel: 'error',
    root: process.cwd(),
    server: { hmr: false, middlewareMode: true },
  });

  try {
    const relProductService = await relativeVite.ssrLoadModule(
      '/src/services/api/productService.ts',
    );
    const { default: RelProductImage } = await relativeVite.ssrLoadModule(
      '/src/components/ProductImage.tsx',
    );

    assert.equal(
      relProductService.getProductImageUrl(BIG_PRODUCT_ID, UUID_WEBP),
      `/api/products/${BIG_PRODUCT_ID}/image?v=${encodeURIComponent(UUID_WEBP)}`,
    );

    // Same-origin relative /api does not need crossOrigin="use-credentials"
    const container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    await act(async () => {
      root.render(
        React.createElement(RelProductImage, {
          productId: '42',
          productName: 'Same Origin Lamp',
          imageReference: UUID_WEBP,
        }),
      );
    });
    const img = container.querySelector('img');
    assert.ok(img);
    assert.equal(
      img.getAttribute('src'),
      `/api/products/42/image?v=${encodeURIComponent(UUID_WEBP)}`,
    );
    assert.equal(img.getAttribute('crossorigin'), null);
  } finally {
    await relativeVite.close();
    process.env.VITE_API_BASE_URL = previousBase;
  }
});

test('client-side image validation accepts valid JPEG/PNG/WebP and rejects SVG, unsupported types, >2 MB, and out-of-range dimensions', async () => {
  // Valid formats
  assert.equal(
    await productImageValidation.validateProductImageFile(
      makeFile(makePngBytes(1, 1), 'min.png', 'image/png'),
    ),
    null,
  );
  assert.equal(
    await productImageValidation.validateProductImageFile(
      makeFile(makePngBytes(4096, 4096), 'max.png', 'image/png'),
    ),
    null,
  );
  assert.equal(
    await productImageValidation.validateProductImageFile(
      makeFile(makeJpegBytes(32, 24), 'photo.jpg', 'image/jpeg'),
    ),
    null,
  );
  assert.equal(
    await productImageValidation.validateProductImageFile(
      makeFile(makeWebpVp8lBytes(20, 10), 'photo.webp', 'image/webp'),
    ),
    null,
  );

  // Unsupported types & SVG
  assert.match(
    await productImageValidation.validateProductImageFile(
      makeFile(new TextEncoder().encode('<svg></svg>'), 'icon.svg', 'image/svg+xml'),
    ),
    /SVG images are not supported/i,
  );
  assert.match(
    await productImageValidation.validateProductImageFile(
      makeFile(new TextEncoder().encode('<svg xmlns="http://www.w3.org/2000/svg"></svg>'), 'fake.png', 'image/png'),
    ),
    /SVG images are not supported/i,
  );
  assert.match(
    await productImageValidation.validateProductImageFile(
      makeFile(new Uint8Array([0x47, 0x49, 0x46, 0x38]), 'anim.gif', 'image/gif'),
    ),
    /Only JPEG, PNG, and WebP/i,
  );

  // > 2 MB
  const oversized = new Uint8Array(2 * 1024 * 1024 + 1);
  oversized.set(makePngBytes(16, 16), 0);
  assert.match(
    await productImageValidation.validateProductImageFile(
      makeFile(oversized, 'huge.png', 'image/png'),
    ),
    /must not exceed 2 MB/i,
  );

  // Dimensions outside 1..4096
  assert.match(
    await productImageValidation.validateProductImageFile(
      makeFile(makePngBytes(4097, 16), 'wide.png', 'image/png'),
    ),
    /1x1 and 4096x4096/i,
  );
  assert.match(
    await productImageValidation.validateProductImageFile(
      makeFile(makePngBytes(16, 4097), 'tall.png', 'image/png'),
    ),
    /1x1 and 4096x4096/i,
  );
  assert.match(
    await productImageValidation.validateProductImageFile(
      makeFile(makePngBytes(0, 16), 'zero.png', 'image/png'),
    ),
    /1x1 and 4096x4096/i,
  );
});

test('client-side image validation rejects MIME/binary format mismatches while accepting matching formats', async () => {
  // Mismatched binary vs declared MIME type
  assert.match(
    await productImageValidation.validateProductImageFile(
      makeFile(makePngBytes(16, 16), 'disguised.jpg', 'image/jpeg'),
    ),
    /does not match its declared image type/i,
  );
  assert.match(
    await productImageValidation.validateProductImageFile(
      makeFile(makeJpegBytes(32, 24), 'disguised.png', 'image/png'),
    ),
    /does not match its declared image type/i,
  );
  assert.match(
    await productImageValidation.validateProductImageFile(
      makeFile(makeWebpVp8lBytes(20, 10), 'disguised.jpg', 'image/jpeg'),
    ),
    /does not match its declared image type/i,
  );
  assert.match(
    await productImageValidation.validateProductImageFile(
      makeFile(new TextEncoder().encode('not-an-image-payload'), 'broken.png', 'image/png'),
    ),
    /could not be read as a valid JPEG, PNG, or WebP image/i,
  );

  // Matching binary + declared MIME remain accepted
  assert.equal(
    await productImageValidation.validateProductImageFile(
      makeFile(makePngBytes(16, 16), 'valid.png', 'image/png'),
    ),
    null,
  );
  assert.equal(
    await productImageValidation.validateProductImageFile(
      makeFile(makeJpegBytes(32, 24), 'valid.jpg', 'image/jpeg'),
    ),
    null,
  );
  assert.equal(
    await productImageValidation.validateProductImageFile(
      makeFile(makeWebpVp8lBytes(20, 10), 'valid.webp', 'image/webp'),
    ),
    null,
  );
});

test('ProductFormPage Edit supports upload, replacement, deletion, preserves image_reference on metadata save, and handles API errors safely', async () => {
  let serverProduct = makeProduct(null);
  let putPayloads = [];
  let failNextUpload = false;
  let failNextDelete = false;

  globalThis.fetch = async (input, options) => {
    const url = String(input);
    const method = options?.method ?? 'GET';

    if (url.endsWith('/api/categories') && method === 'GET') {
      return jsonResponse(sampleCategories);
    }
    if (url.endsWith('/api/products/42') && method === 'GET') {
      return jsonResponse({ data: serverProduct });
    }
    if (url.endsWith('/api/products/42/image') && method === 'POST') {
      if (failNextUpload) {
        failNextUpload = false;
        return jsonResponse(
          {
            error: {
              code: 'VALIDATION_ERROR',
              message: 'The request is invalid.',
              errors: { image: ['The uploaded image failed backend inspection.'] },
            },
          },
          422,
        );
      }
      const nextKey = serverProduct.image_reference === UUID_PNG ? UUID_WEBP : UUID_PNG;
      serverProduct = makeProduct(nextKey);
      return jsonResponse({ data: serverProduct }, 200);
    }
    if (url.endsWith('/api/products/42/image') && method === 'DELETE') {
      if (failNextDelete) {
        failNextDelete = false;
        return jsonResponse(
          { error: { code: 'INTERNAL_ERROR', message: 'Storage unavailable.' } },
          500,
        );
      }
      serverProduct = makeProduct(null);
      return jsonResponse({ data: serverProduct }, 200);
    }
    if (url.endsWith('/api/products/42') && method === 'PUT') {
      const body = JSON.parse(options.body);
      putPayloads.push(body);
      serverProduct = makeProduct(body.image_reference, {
        name: body.name,
        description: body.description,
      });
      return jsonResponse({ data: serverProduct }, 200);
    }
    if (url.endsWith('/api/products') && method === 'GET') {
      return jsonResponse({
        data: [serverProduct],
        meta: { current_page: 1, per_page: 20, total: 1, last_page: 1 },
      });
    }

    return jsonResponse({}, 404);
  };

  await mountApp('/products/42/edit');
  assert.match(document.body.textContent, /Product Image/);
  assert.match(document.body.textContent, /Image preview unavailable/);
  assert.equal(document.querySelector('#product-image-reference'), null);

  // 1. Failed upload surfaces backend error and keeps null image_reference
  failNextUpload = true;
  await selectFileOnInput(makeFile(makePngBytes(), 'bad.png', 'image/png'));
  assert.ok(document.querySelector('img[alt="Selected preview for Studio Desk Lamp"]'));
  await act(async () => {
    findButton('Upload Image').click();
  });
  await flushUpdates();
  assert.match(document.body.textContent, /failed backend inspection/);
  assert.equal(serverProduct.image_reference, null);

  // 2. Successful upload updates displayed managed image and clears selection
  await act(async () => {
    findButton('Upload Image').click();
  });
  await flushUpdates();
  assert.match(document.body.textContent, /Product image uploaded successfully/);
  const currentImg1 = document.querySelector(`img[src*="${encodeURIComponent(UUID_PNG)}"]`);
  assert.ok(currentImg1);
  assert.equal(currentImg1.getAttribute('crossorigin'), 'use-credentials');
  assert.equal(document.querySelector('img[alt="Selected preview for Studio Desk Lamp"]'), null);

  // 3. Replace existing image with WebP
  await selectFileOnInput(makeFile(makeWebpVp8lBytes(), 'replace.webp', 'image/webp'));
  await act(async () => {
    findButton('Replace Image').click();
  });
  await flushUpdates();
  assert.match(document.body.textContent, /Product image replaced successfully/);
  assert.ok(document.querySelector(`img[src*="${encodeURIComponent(UUID_WEBP)}"]`));

  // 4. Failed delete surfaces error and keeps existing managed image
  failNextDelete = true;
  await act(async () => {
    findButton('Delete Image').click();
  });
  await act(async () => {
    findButton('Confirm Remove Image').click();
  });
  await flushUpdates();
  assert.match(document.body.textContent, /could not be deleted/i);
  assert.ok(document.querySelector(`img[src*="${encodeURIComponent(UUID_WEBP)}"]`));

  // 5. Ordinary metadata edit preserves current managed image_reference without sending image bytes
  const nameInput = document.querySelector('#product-name');
  const setter = Object.getOwnPropertyDescriptor(
    dom.window.HTMLInputElement.prototype,
    'value',
  ).set;
  await act(async () => {
    setter.call(nameInput, 'Studio Desk Lamp V2');
    nameInput.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
  });
  await act(async () => {
    document
      .querySelector('.product-form')
      .dispatchEvent(new dom.window.Event('submit', { bubbles: true, cancelable: true }));
  });
  await flushUpdates();
  assert.equal(putPayloads.length, 1);
  assert.equal(putPayloads[0].name, 'Studio Desk Lamp V2');
  assert.equal(putPayloads[0].image_reference, UUID_WEBP);

  // 6. Successful deletion clears image and returns to fallback
  await unmountApp();
  await mountApp('/products/42/edit');
  await act(async () => {
    findButton('Delete Image').click();
  });
  await act(async () => {
    findButton('Confirm Remove Image').click();
  });
  await flushUpdates();
  assert.match(document.body.textContent, /Product image removed successfully/);
  assert.equal(document.querySelectorAll('img').length, 0);
  assert.match(document.body.textContent, /Image preview unavailable/);
});

test('ProductImage, ProductListPage, and ProductDetailPage render authorized managed images and fall back cleanly on null, legacy, or onError', async () => {
  // 1. Direct ProductImage fallback & single onError transition
  const container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);

  await act(async () => {
    root.render(
      React.createElement(
        'div',
        null,
        React.createElement(ProductImage, {
          productId: '1',
          productName: 'Null Image Product',
          imageReference: null,
        }),
        React.createElement(ProductImage, {
          productId: '2',
          productName: 'Legacy Ref Product',
          imageReference: 'products/legacy-file.webp',
        }),
        React.createElement(ProductImage, {
          productId: '3',
          productName: 'Managed Image Product',
          imageReference: UUID_PNG,
        }),
      ),
    );
  });

  // Only the managed UUID product renders an <img>
  const imgs = [...container.querySelectorAll('img')];
  assert.equal(imgs.length, 1);
  assert.equal(imgs[0].getAttribute('alt'), 'Managed Image Product');
  assert.equal(imgs[0].getAttribute('crossorigin'), 'use-credentials');

  // Triggering onError switches cleanly to fallback with zero <img> elements
  await act(async () => {
    imgs[0].dispatchEvent(new dom.window.Event('error'));
  });
  assert.equal(container.querySelectorAll('img').length, 0);
  assert.equal(
    (container.textContent.match(/Image preview unavailable/g) ?? []).length,
    3,
  );

  // 2. ProductListPage & ProductDetailPage render managed image
  await unmountApp();
  globalThis.fetch = async (input) => {
    const url = String(input);
    if (url.includes('/api/products/42')) {
      return jsonResponse({ data: makeProduct(UUID_PNG) });
    }
    return jsonResponse({
      data: [makeProduct(UUID_PNG)],
      meta: { current_page: 1, per_page: 20, total: 1, last_page: 1 },
    });
  };

  await mountApp('/products');
  assert.ok(document.querySelector(`img[src*="/api/products/42/image?v=${encodeURIComponent(UUID_PNG)}"]`));

  await unmountApp();
  await mountApp('/products/42');
  assert.ok(document.querySelector(`img[src*="/api/products/42/image?v=${encodeURIComponent(UUID_PNG)}"]`));
});

test('non-Admin/Manager roles cannot access Product Edit image management controls', async () => {
  for (const roles of [['Staff'], ['Viewer'], ['Customer']]) {
    await unmountApp();
    authService.getCurrentUser = async () => ({
      data: {
        ...adminUser,
        roles,
        account_country: roles[0] === 'Customer' ? 'MY' : null,
        default_currency: roles[0] === 'Customer' ? 'MYR' : null,
      },
    });

    await mountApp('/products/42/edit');
    assert.match(document.body.textContent, /You do not have permission/);
    assert.equal(document.querySelector('#product-image-file'), null);
  }
});
