# StockFlow Backend API

**Status:** Implemented Laravel 13 API, synchronized 2026-12-26 (Week 7 Final Closeout). This
describes the registered production Backend routes in `backend/routes/api.php`,
resources, authorization rules, and error contracts. See
[IMPLEMENTATION_STATUS.md](./IMPLEMENTATION_STATUS.md),
[WEEK_6_REVIEW.md](./WEEK_6_REVIEW.md), and
[WEEK_7_REVIEW.md](./WEEK_7_REVIEW.md)
for implementation scope and verification evidence.

## Conventions and authentication

Business routes use `/api` (plus Laravel liveness `GET /up`). Requests expecting
JSON should send `Accept: application/json`. The backend uses Sanctum stateful
cookie/session authentication for protected routes; the SPA CSRF-cookie endpoint
is `GET /sanctum/csrf-cookie`. Multi-role browser verification (Week 6 Stage 2)
and live same-origin Docker Demo acceptance testing (WP-6.9) verified CSRF,
Sanctum session cookies, RBAC, and CORS across roles.

Protected operations require an authenticated session and backend authorization.
An invalid or empty role set receives Visitor-equivalent public reads, not
protected grants. Registration, login, role, Category, Product, Price,
Inventory, Saved Address, Cart, Checkout, Order, and Payment requests reject
unknown fields or query parameters where validated; mutation FormRequests read
strictly from the request body (`validationData()` query-string isolation).
Global `TrimStrings` middleware excludes `idempotency_key` (and
`POST /api/products`) so idempotency keys are preserved verbatim. Errors use:

```json
{"error":{"code":"VALIDATION_ERROR","message":"The request is invalid.","errors":{"name":["The name field is required."]}}}
```

`errors` is included when validation details exist. Common outcomes are
401 `UNAUTHENTICATED`, 403 `FORBIDDEN`, 404 `NOT_FOUND`, 409 `CONFLICT`,
413 `PAYLOAD_TOO_LARGE`, 422 `VALIDATION_ERROR`, 429 `TOO_MANY_REQUESTS`
(preserving `Retry-After` and `X-RateLimit-*`), and 500 `INTERNAL_ERROR`
(sanitized under `APP_DEBUG=false`); registration returns 503 if the canonical
Customer role is missing, and `GET /api/ready` returns `503 {"status":"unavailable"}`
when unhealthy. Domain-specific 409 error codes in `bootstrap/app.php` include:
`REVERSAL_NOT_ALLOWED`, `ALREADY_REVERSED`, `INSUFFICIENT_STOCK`,
`STOCK_CAPACITY_EXCEEDED`, `IDEMPOTENCY_CONFLICT`, `ORDER_PAYMENT_NOT_PAID`,
`INVALID_ORDER_STATUS_TRANSITION`, `ORDER_ALREADY_CANCELLED`,
`ORDER_CANCELLATION_NOT_ALLOWED`, `ORDER_NOT_PAYABLE`, `ORDER_PAYMENT_EXPIRED`,
`PENDING_PAYMENT_EXISTS`, `PAYMENT_ATTEMPT_FINALIZED`,
`PAYMENT_CONFIRMATION_IN_PROGRESS`, `INVENTORY_RESTORATION_CONFLICT`,
`INVENTORY_RESTORATION_INVALID`, `ADDRESS_COUNTRY_MISMATCH`,
`DEFAULT_ADDRESS_REQUIRED`, `PRODUCT_UNAVAILABLE`, `EMPTY_CART`,
`CART_ITEM_INELIGIBLE`, and `PRICE_CHANGED` (returning latest price details).
For protected routes, Sanctum authentication (`401`) and route policy
authorization (`403`) execute before FormRequest validation (`422`) and
controller/service lookups (`404`/`409`).

## Health, readiness, registration and session

| Method and path | Access | Request / success |
|---|---|---|
| `GET /up` | Public | 200 Laravel liveness probe (separate from `/api/ready`). |
| `GET /api/health` | Public | 200: `{"status":"ok","application":"StockFlow"}` |
| `GET /api/ready` | Public | 200: `{"status":"ready"}` when MySQL `SELECT 1` and private `product_images` disk writability pass; otherwise 503 `{"status":"unavailable"}` with no internal details. |
| `POST /api/register` | Public (`throttle:register`) | 201: `data` profile and `message`; registers, assigns Customer and signs in. |
| `POST /api/login` | Public (`throttle:login`) | 200: `data` profile and `message`; regenerates session. Invalid credentials: 401. |
| `GET /api/me` | Authenticated | 200: `data` profile using current roles. |
| `PATCH /api/me/account-country` | Authenticated Customer | 200: atomically updates `account_country` (`MY`/`SG`/`US`) + target-country `default_address_id` and clears active cart items when default currency changes. |
| `POST /api/logout` | Authenticated | 200: `{"message":"Logout successful."}`; invalidates session. |

Registration requires string `name` (maximum 255), valid string `email`
(maximum 255), string `password` (`min:12` characters, max `72` UTF-8 bytes),
and `country` (`MY`, `SG` or `US`); no role field is accepted. Duplicate email
returns 409. Login requires valid string `email` (maximum 255) and string
`password`. Application-level rate limiting enforces `5/min` failed attempts
per normalized `email + IP` (cleared on success) plus `20/min` IP guard on
`POST /api/login`, and `5/min` IP on `POST /api/register`, returning
`429 TOO_MANY_REQUESTS` with `Retry-After` exposed via CORS. The profile `data`
contains `id`, `name`, `email`, `account_country`, `default_currency`, and
`roles`; `default_currency` comes from `MY` → `MYR`, `SG` → `SGD`, `US` → `USD`.

## Role assignment

`PUT /api/users/{userId}/roles` requires a valid Admin session. The required
`roles` field is a list of distinct canonical strings: `Admin`, `Manager`,
`Staff`, `Viewer`, `Customer`. Empty and single-role sets are allowed subject
to Last Admin protection; the only supported multi-role set is
`["Admin","Manager"]`. Other combinations return 422.

The request replaces the complete set. The 200 response is **not** a `data`
envelope: `{"id":123,"roles":["Admin","Manager"]}`. Roles are returned in
canonical order. An Admin cannot remove their own Admin role; legacy invalid
assignments may be corrected only by another valid Admin. A change that would
leave no effective Admin returns 409; a missing User returns 404. Changes are
transactional and use the canonical Admin Role row as a mutex.

## Category

| Method and path | Access | Success |
|---|---|---|
| `GET /api/categories` | Public | 200: `data` array ordered by ID |
| `GET /api/categories/{category}` | Public | 200: `data` object |
| `POST /api/categories` | Admin or Manager | 201: `data` object |
| `PUT /api/categories/{category}` | Admin or Manager | 200: `data` object |
| `PATCH /api/categories/{category}/archive` | Admin or Manager | 200: `data` object |
| `PATCH /api/categories/{category}/reactivate` | Admin or Manager | 200: `data` object |

Create and update require only `name`, a trimmed nonempty string of at most
255 characters. Lifecycle requests accept no body fields. Active names are
unique case-insensitively and accent-sensitively after trimming; archived names
may be reused. Duplicate active names and conflicting reactivation return 409.
Lifecycle operations are idempotent.

Visitor, Customer, and invalid/empty-role public reads see active Categories
only, with `id` and `name`. Internal Admin, Manager, Staff and Viewer reads
include archived Categories and `is_active`. An inaccessible detail is 404.

## Product

| Method and path | Access | Success |
|---|---|---|
| `GET /api/products` | Public | 200: `data` array and `meta` pagination |
| `GET /api/products/{productId}` | Public | 200: `data` object |
| `GET /api/products/{productId}/image` | Public (respects product visibility) | 200: binary image with verified `Content-Type`, `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff`; 404 if product hidden or image absent |
| `POST /api/products` | Admin or Manager | 201: `data` object |
| `PUT /api/products/{product}` | Admin or Manager | 200: `data` object |
| `POST /api/products/{product}/image` | Admin or Manager | 200: `data` Product object with updated UUID v4 `image_reference` (multipart `image`, JPEG/PNG/WebP only via `finfo` + `getimagesize()`, SVG rejected, max 2 MB, 1×1–4096×4096; `413 PAYLOAD_TOO_LARGE` above server limit) |
| `DELETE /api/products/{product}/image` | Admin or Manager | 200: `data` Product object with `image_reference: null` (previous managed image deleted via `DB::afterCommit()`) |
| `PATCH /api/products/{product}/archive` | Admin or Manager | 200: `data` object |
| `PATCH /api/products/{product}/reactivate` | Admin or Manager | 200: `data` object |

List accepts `page` (integer, minimum 1) and `per_page` (integer 1–100,
default 20). Results are ordered by ID. `meta` contains `current_page`,
`per_page`, `total`, and `last_page`; unknown list parameters are rejected.

Create requires `name` (string, maximum 255), `sku` (ASCII string, 1–64
characters after edge trimming) and `category_id` (existing active Category).
Optional `description` is nullable, maximum 65,535 characters;
`image_reference` is a nullable relative storage key, maximum 512 characters,
not an absolute path, URL or traversal path. SKU is case-insensitively unique,
immutable and remains reserved after archival; duplicate SKU is 409.

Update is full replacement: `name`, `category_id`, `description` and
`image_reference` must be present; the latter two may be null. SKU is not
accepted. Assigning a different Category requires it to be active. Lifecycle
requests accept no body fields; Product reactivation under an archived Category
returns 409. Product creation does not create Inventory.

Common Product fields are `id`, `name`, `description`, `category` (`id`,
`name`), and `image_reference`. Product `id` is a decimal string so the full
unsigned BIGINT identifier is preserved by JavaScript clients; the nested
`category.id` remains a JSON number. Visitors and invalid/empty-role users see
only active Products in active Categories, without SKU, prices or availability.
Customers additionally require a matching country-currency Price and receive
`selling_price` (`currency_code`, `selling_price`, `price_version`) and
`availability_status` (`IN_STOCK` or `OUT_OF_STOCK`). No SKU, Cost Price or
other currency is returned. Missing/zero Inventory is `OUT_OF_STOCK` and does
not hide an eligible Product or create a row.

Admin and Manager see active and archived Products, `sku`, `is_active`, and
`selling_prices` including Cost Price. Staff and Viewer see the same lifecycle
and SKU/Selling Price information without Cost Price. Inaccessible Product
detail is 404.

## Product Price

| Method and path | Access | Success |
|---|---|---|
| `GET /api/products/{productId}/prices` | Public, role-filtered | 200: `data` array; nonexistent Product returns 404 |
| `PUT /api/products/{product}/prices/{currency}` | Admin or Manager | 201 on create, 200 on update: `data` Price object |

`currency` on PUT must be uppercase `MYR`, `SGD` or `USD` and present in
currency reference data. Both `selling_price` and `cost_price` are required
decimal **strings** from `0` through `9999999999.99` with at most two decimal
places. Numbers, negatives, excess precision, invalid strings and unknown
fields are rejected with 422. Responses use two-decimal strings.

Each Price contains `currency_code`, `selling_price`, and `price_version`;
Admin and Manager also receive `cost_price`. Staff and Viewer can read
supported currencies without Cost Price. A Customer receives only the
matching currency for an active Product in an active Category; otherwise
`data` is empty. Visitors and invalid/empty-role users receive an empty array
for an existing Product. This deliberately preserves the accepted distinction
between an existing and a nonexistent Product ID.

Version starts at 1 and increments exactly once when Selling Price changes,
including reverting to an earlier amount; Cost Price-only and identical
updates do not increment it. Existing rows are locked and updated atomically;
the Product/Currency unique constraint is the final creation safeguard.
Duplicate creation races map to 409, but the Day 7 independent-process race
was blocked and is not claimed verified by that run.

## Inventory

All registered Inventory endpoints require Sanctum authentication
(`auth:sanctum`). Unauthorized roles (including `Customer`), empty role sets,
and unapproved role combinations receive `403 FORBIDDEN` before query/body
validation or database lookups.

| Method and path | Access | Policy / Ability | Success |
|---|---|---|---|
| `GET /api/inventory` | Admin, Manager, Admin + Manager, Staff, Viewer | `InventoryPolicy::viewAny` (`inventory.view`) | 200: paginated `data` array and `meta` |
| `GET /api/inventory/{productId}` | Admin, Manager, Admin + Manager, Staff, Viewer | `InventoryPolicy::viewAny` (`inventory.view`) | 200: `data` Inventory object |
| `POST /api/inventory/{productId}/stock-in` | Admin, Manager, Admin + Manager, Staff | `InventoryPolicy::stockIn` (`inventory.stock_in`) | 201 on new movement, 200 on idempotent replay: `data` InventoryTransaction |
| `POST /api/inventory/{productId}/stock-out` | Admin, Manager, Admin + Manager, Staff | `InventoryPolicy::stockOut` (`inventory.stock_out`) | 201 on new movement, 200 on idempotent replay: `data` InventoryTransaction |
| `POST /api/inventory/{productId}/adjustments` | Admin, Manager, Admin + Manager | `InventoryPolicy::adjust` (`inventory.adjust`) | 201 on new adjustment, 200 on idempotent replay: `data` InventoryTransaction |
| `GET /api/inventory/transactions` | Admin, Manager, Admin + Manager, Staff, Viewer | `InventoryPolicy::viewAny` (`inventory.view`) | 200: paginated `data` array and `meta` |
| `POST /api/inventory/transactions/{transactionId}/reverse` | Admin, Manager, Admin + Manager | `InventoryPolicy::reverseManual` (`inventory.reverse_manual`) | 201 on new reversal, 200 on idempotent replay: `data` InventoryTransaction object |

### Inventory list and detail

- `GET /api/inventory` returns existing `inventories` rows only, ordered by
  `product_id` ascending, including archived Products. Query parameters:
  optional `page` (integer `>= 1`, default `1`) and `per_page` (integer `1`–`100`,
  default `20`). Unknown query parameters return `422 VALIDATION_ERROR`.
- `GET /api/inventory/{productId}` resolves the Product strictly without unsafe
  PHP integer coercion (`Product::whereStrictId`). Missing Products, invalid
  Product IDs, and Products without an `inventories` row return `404 NOT_FOUND`.
  Read operations never create or mutate Inventory rows.
- `InventoryResource` returns strictly:
  - `id` (decimal string), `product_id` (decimal string), `current_stock` (integer),
  - `product`: `id` (decimal string), `name`, `sku`, `is_active` (boolean).
- Pricing (`selling_price`, `cost_price`), transaction history, and Customer
  catalogue fields (`available_stock`, `availability_status`) are never exposed.
- Customer stock availability (`IN_STOCK` / `OUT_OF_STOCK`) is exposed solely
  through Customer reads on `GET /api/products` and `GET /api/products/{productId}`
  via `InventoryAvailabilityReader` without exposing numeric stock counts.

### Inventory transaction history

- `GET /api/inventory/transactions` is read-only and returns immutable
  `inventory_transactions` ordered by `created_at DESC, id DESC`, including
  records associated with archived Products or Categories.
- Supported optional query parameters (combined with `AND`; unknown parameters
  return `422 VALIDATION_ERROR`):
  - `product_id`: canonical positive unsigned BIGINT decimal string (no leading
    zeros, `1`–`18446744073709551615`). A valid nonexistent `product_id` returns
    `200` with an empty `data` array.
  - `transaction_type`: exact canonical value (`Stock In`, `Stock Out`,
    `Stock Adjustment`, `Sales Deduction`, or `Cancellation Restoration`).
  - `movement_direction`: `IN` or `OUT`.
  - `reference_number`: exact match `INV-YYYYMMDD-NNNNNN` with valid calendar date.
  - `date_from`, `date_to`: strict UTC dates `YYYY-MM-DD` (`date_from <= date_to`);
    `date_to` applies an exclusive upper bound at the start of the next UTC day.
  - `page` (`>= 1`, default `1`) and `per_page` (`1`–`100`, default `20`).
- `InventoryTransactionResource` returns: `id`, `inventory_id`, `product_id`,
  `product` (`id`, `name`, `sku`, `is_active`), `reference_number`,
  `transaction_type`, `movement_direction`, `quantity` (positive integer),
  `reason` (string or `null`), `performed_by` (`{id, name}` or `null` for
  system-generated transactions), `order_id` (decimal string or `null`),
  `reversal_of_transaction_id` (decimal string or `null`),
  `restores_transaction_id` (decimal string or `null`), and `created_at`
  (UTC microsecond ISO-8601 `Y-m-d\TH:i:s.u\Z`). `idempotency_key` is never
  exposed.

### Manual inventory transaction reversal

- `POST /api/inventory/transactions/{transactionId}/reverse` reverses an
  eligible manual transaction atomically while leaving the original transaction
  immutable.
- Path parameter `transactionId`: canonical positive unsigned BIGINT decimal
  string (`422 VALIDATION_ERROR` if malformed; `404 NOT_FOUND` if absent).
- JSON request body (must be JSON; query parameters cannot satisfy or override
  JSON fields; unknown body fields return `422 VALIDATION_ERROR`):
  - `reason`: required string, trimmed via `Str::trim()`, non-empty, max 500 chars.
  - `idempotency_key`: required ASCII string, 1–128 chars, preserved verbatim (no
    leading/trailing whitespace, no NUL bytes, non-blank).
- Eligibility and calculation rules:
  - Eligible original types: `Stock In`, `Stock Out`, `Stock Adjustment`.
  - System-generated `Sales Deduction` and `Cancellation Restoration` transactions
    and existing reversal transactions (`reversal_of_transaction_id !== null`)
    return `409 REVERSAL_NOT_ALLOWED`.
  - Each eligible transaction may be reversed at most once (`409 ALREADY_REVERSED`).
  - Reversal retains the original `transaction_type` and positive `quantity`,
    uses the opposite `movement_direction` (`IN` ↔ `OUT`), links via
    `reversal_of_transaction_id`, and receives a new unique `INV-YYYYMMDD-NNNNNN`
    reference number.
  - Negative resulting stock returns `409 INSUFFICIENT_STOCK`; exceeding
    `INT UNSIGNED` max (`4294967295`) returns `409 STOCK_CAPACITY_EXCEEDED`.
  - Replaying the same `idempotency_key` with matching actor, original
    transaction, and normalized reason returns HTTP `200` with the committed
    reversal transaction without mutating stock; reusing the key with different
    parameters returns `409 IDEMPOTENCY_CONFLICT`.

### Manual stock write endpoints and internal restoration service

- **Stock In (`POST /api/inventory/{productId}/stock-in`)** and **Stock Out
  (`POST /api/inventory/{productId}/stock-out`):** Require `Admin`, `Manager`,
  `Admin + Manager`, or `Staff`; accept strict JSON with positive integer
  `quantity`, required non-empty `reason` (max 500), and ASCII `idempotency_key`
  (1–128). Stock In creates the `inventories` row on first receipt; Stock Out
  rejects insufficient stock (`409 INSUFFICIENT_STOCK`).
- **Stock Adjustment (`POST /api/inventory/{productId}/adjustments`):** Requires
  `Admin`, `Manager`, or `Admin + Manager`; accepts strict JSON with non-zero
  signed integer `quantity`, required `reason`, and ASCII `idempotency_key`.
  Returns `201` on creation, `200` on identical idempotent replay, and
  `409 IDEMPOTENCY_CONFLICT` / `INSUFFICIENT_STOCK` / `STOCK_CAPACITY_EXCEEDED`
  on conflict or boundary violation.
- **Cancellation Restoration (`InventoryCancellationRestorationService`):**
  Internal transactional domain service invoked exclusively by
  `OrderCancellationService` and `OrderPaymentExpiryService`; has no HTTP route
  and refuses execution outside an active database transaction.

## Saved Shipping Addresses, Cart, Checkout & Payment Simulation

All Customer commerce endpoints require Sanctum authentication (`auth:sanctum`)
and enforce ownership and policy checks before validation.

### Saved Shipping Addresses (`Customer` only)

| Method and path | Policy / Ability | Success |
|---|---|---|
| `GET /api/saved-addresses` | `SavedAddressPolicy::viewAny` | 200: `data` array of Customer's own saved addresses |
| `POST /api/saved-addresses` | `SavedAddressPolicy::create` | 201: `data` SavedAddress (`country` in `MY`, `SG`, `US`) |
| `PUT /api/saved-addresses/{addressId}` | `SavedAddressPolicy::create` + ownership | 200: updated `data` SavedAddress |
| `PATCH /api/saved-addresses/{addressId}/default` | `SavedAddressPolicy::create` + ownership | 200: atomically designates Default Saved Address matching `account_country` |
| `DELETE /api/saved-addresses/{addressId}` | `SavedAddressPolicy::create` + ownership | 200/204; returns `409 DEFAULT_ADDRESS_REQUIRED` if attempting to delete the active Default Address |

### Shopping Cart (`Customer` only)

| Method and path | Policy / Ability | Success |
|---|---|---|
| `GET /api/cart` | `CartPolicy::view` | 200: `data` Active Cart with per-item `is_checkout_eligible` and `reason` (`PRODUCT_ARCHIVED`, `CATEGORY_ARCHIVED`, `PRICE_UNAVAILABLE`, `OUT_OF_STOCK`, or `null`) |
| `POST /api/cart/items` | `CartPolicy::addItem` | 200/201: adds or increments Cart Item (`1`–`999` quantity limit) |
| `PATCH /api/cart/items/{cartItemId}` | `CartPolicy::updateItem` | 200: updates Cart Item quantity (`1`–`999`) |
| `DELETE /api/cart/items/{cartItemId}` | `CartPolicy::removeItem` | 200: removes single Cart Item |
| `DELETE /api/cart/items` | `CartPolicy::clearItems` | 200: clears Active Cart Items |

### Order Management, Checkout, Staff Fulfilment & Payment Simulation

| Method and path | Access | Policy / Ability | Success |
|---|---|---|---|
| `GET /api/orders` | Admin, Manager, Admin + Manager, Staff, Viewer, Customer | `OrderPolicy::viewAny` (`orders.view`) | 200: paginated `data` array and `meta` |
| `POST /api/orders/checkout` | Customer | `OrderPolicy::create` (`orders.create`) | 201 on new Order, 200 on idempotent replay; `409 PRICE_CHANGED` (persisted & replayed on same key), `409 INSUFFICIENT_STOCK`, `409 CART_ITEM_INELIGIBLE`, `409 EMPTY_CART`, `409 DEFAULT_ADDRESS_REQUIRED`, `409 ADDRESS_COUNTRY_MISMATCH` |
| `GET /api/orders/{orderId}` | Admin, Manager, Admin + Manager, Staff, Viewer, Customer (own only) | `OrderPolicy::viewAny` + `OrderPolicy::view` (`orders.view`) | 200: `data` Order object |
| `GET /api/staff/orders/{orderId}/fulfilment` | Admin, Manager, Admin + Manager, Staff | `OrderPolicy::viewStaffFulfillment` (`orders.view_staff_fulfilment`) | 200: packing-slip `data` (shipping address snapshot & SKU quantities; omits financial/payment totals) |
| `PATCH /api/orders/{orderId}/status` | Admin, Manager, Admin + Manager | `OrderPolicy::advanceStatus` (`orders.advance_status`) | 200: updated `data` Order object |
| `POST /api/orders/{orderId}/cancel` | Admin, Manager, Admin + Manager, Staff, Customer (own Pending only) | `OrderPolicy::cancel` (`orders.cancel`) | 200: cancelled `data` Order object (fails unconfirmed Pending Payment Attempts with `order_cancelled`; rejects with `409 PAYMENT_CONFIRMATION_IN_PROGRESS` while a qualifying `success_confirmed_at` awaits finalization) |
| `GET /api/orders/{orderId}/payments` | Admin, Manager, Admin + Manager, Staff, Customer (own only) | `PaymentAttemptPolicy::viewForOrder` | 200: `data` array of simulated Payment Attempts (`Viewer` denied `403`) |
| `POST /api/orders/{orderId}/payments` | Customer (own only) | `PaymentAttemptPolicy::processForOrder` | 201 on new Pending attempt (`card`, `bank_transfer`, `e_wallet`), 200 on idempotent replay |
| `POST /api/orders/{orderId}/payments/{attemptId}/simulate-success` | Customer (own only) | `PaymentAttemptPolicy::processForOrder` | 200 finalized `Paid`, or 202 pending finalization (two-phase confirmation; `success_confirmed_at < payment_deadline`) |
| `POST /api/orders/{orderId}/payments/{attemptId}/simulate-failure` | Customer (own only) | `PaymentAttemptPolicy::processForOrder` | 200: marks Pending attempt `Failed` with optional reason |

### Order list and detail

- `GET /api/orders` orders results by `created_at DESC, id DESC`. Supported
  optional query parameters: `page` (`>= 1`, default `1`) and `per_page`
  (`1`–`100`, default `20`); unknown query parameters return `422 VALIDATION_ERROR`.
  For `Customer`, results are scoped in SQL to `orders.customer_id = authenticated_user.id`.
- `GET /api/orders/{orderId}` validates `orderId` as a canonical positive
  unsigned BIGINT decimal string (`422 VALIDATION_ERROR` if malformed) and
  rejects any query parameters. Nonexistent orders and another Customer's order
  both return identical `404 NOT_FOUND` (`The requested order was not found.`).
- Role-aware `OrderResource` visibility:
  - **All authorized roles (list & detail base fields):** `id`, `order_status`,
    `payment_status`, `order_currency`, `subtotal`, `shipping_fee_snapshot`,
    `total`, `cancellation_reason`, `created_at`, `updated_at` (all IDs as
    decimal strings; decimals as exact strings; timestamps as UTC ISO-8601
    microseconds).
  - **Viewer:** Restricted strictly to the base fields above on both list and
    detail; omits `customer_id`, `cancelled_by`, `items`, `sku_snapshot`, and
    `shipping_address`.
  - **Staff:** Includes `customer_id` and `cancelled_by`; on detail and
    cancellation responses includes `items` (with `sku_snapshot`), while strictly
    omitting `shipping_address`.
  - **Customer:** Includes own `customer_id` and `cancelled_by`; on detail and
    cancellation responses includes `items` (without `sku_snapshot`) and own
    `shipping_address`.
  - **Admin, Manager, Admin + Manager:** Full detail including `customer_id`,
    `cancelled_by`, `items` (with `sku_snapshot`), and `shipping_address`.

### Order status transitions

- `PATCH /api/orders/{orderId}/status` accepts a strict JSON object body
  (`{"status": "Processing"}` or `{"status": "Completed"}`). Non-JSON bodies,
  JSON arrays/scalars, malformed `orderId`, unknown fields, or query-string
  injection return `422 VALIDATION_ERROR`.
- Permitted transitions:
  - `Pending` → `Processing` (requires `payment_status === 'Paid'`; otherwise
    returns `409 ORDER_PAYMENT_NOT_PAID`).
  - `Processing` → `Completed`.
- Skipped (`Pending → Completed`), self, reverse, `Completed`, `Cancelled`, or
  cancellation transitions via this endpoint return
  `409 INVALID_ORDER_STATUS_TRANSITION`. Missing orders return `404 NOT_FOUND`.
- Status transitions update only the target `orders` row (`orders FOR UPDATE`)
  and do not mutate Inventory.

### Order cancellation and atomic inventory restoration

- `POST /api/orders/{orderId}/cancel` accepts a strict JSON object body:
  `{"cancellation_reason": "..."}` (required string, trimmed via `Str::trim()`,
  non-empty, max 500 characters; unknown fields, non-JSON, arrays/scalars, or
  query-string injection return `422 VALIDATION_ERROR`).
- Authorization and lifecycle rules (re-evaluated under `orders FOR UPDATE`):
  - `Admin`, `Manager`, `Admin + Manager`, and `Staff` may cancel `Pending` or
    `Processing` orders.
  - `Customer` may cancel only their own `Pending` order. Targeting another
    Customer's order in *any* state (`Pending`, `Processing`, `Completed`, or
    `Cancelled`) returns `404 NOT_FOUND` (zero status disclosure). Targeting
    their own `Processing` order returns `409 ORDER_CANCELLATION_NOT_ALLOWED`.
  - `Completed` orders return `409 ORDER_CANCELLATION_NOT_ALLOWED`; already
    `Cancelled` orders return `409 ORDER_ALREADY_CANCELLED`.
- Atomic outcome:
  - Inside one database transaction, every `Sales Deduction` linked to the order
    is restored once via a system-generated `Cancellation Restoration`
    (`movement_direction = 'IN'`, `user_id = NULL`, `restores_transaction_id`
    referencing the original `Sales Deduction`, `reason` copied from the
    trimmed `cancellation_reason`, unique `INV-YYYYMMDD-NNNNNN` reference),
    affected `inventories.current_stock` values are incremented, and the order
    is marked `Cancelled` with `cancelled_by` and `cancellation_reason`.
  - Cancellation does **not** alter `payment_status` or trigger a refund.
  - Capacity overflow returns `409 STOCK_CAPACITY_EXCEEDED`; anomalous existing
    restorations return `409 INVENTORY_RESTORATION_CONFLICT`; invalid source
    deductions return `409 INVENTORY_RESTORATION_INVALID`. Any failure rolls back
    both Order and Inventory mutations completely.

### Scheduled maintenance commands

Background maintenance runs via `php artisan schedule:work` (every minute with
`withoutOverlapping()`):
- `stockflow:recover-payment-finalizations --limit=50` — recovers Phase 2
  finalization for Pending Payment Attempts with a persisted
  `success_confirmed_at`.
- `stockflow:expire-unpaid-orders --limit=50` — expires unpaid Pending Orders
  at or past the 24-hour payment deadline (`success_confirmed_at >= payment_deadline`
  loses to expiry), fails remaining unconfirmed Pending attempts with
  `order_expired`, and atomically restores `Sales Deduction` stock.
- `stockflow:create-first-admin` — interactive / `--password-stdin` bootstrap
  command using the Admin Role Row Mutex (succeeds only when zero valid Admins
  exist).

## Inventory, Commerce and Order authorization matrix

| Endpoint | Admin | Manager | Admin + Manager | Staff | Viewer | Customer | Visitor / Unauth | Empty / Invalid Role Set |
|---|:-:|:-:|:-:|:-:|:-:|:-:|:-:|:-:|
| `GET /api/inventory` | Allow | Allow | Allow | Allow | Allow | `403` | `401` | `403` |
| `GET /api/inventory/{productId}` | Allow | Allow | Allow | Allow | Allow | `403` | `401` | `403` |
| `POST /api/inventory/{productId}/stock-in` | Allow | Allow | Allow | Allow | `403` | `403` | `401` | `403` |
| `POST /api/inventory/{productId}/stock-out` | Allow | Allow | Allow | Allow | `403` | `403` | `401` | `403` |
| `POST /api/inventory/{productId}/adjustments` | Allow | Allow | Allow | `403` | `403` | `403` | `401` | `403` |
| `GET /api/inventory/transactions` | Allow | Allow | Allow | Allow | Allow | `403` | `401` | `403` |
| `POST /api/inventory/transactions/{transactionId}/reverse` | Allow | Allow | Allow | `403` | `403` | `403` | `401` | `403` |
| `PATCH /api/me/account-country` | `403` | `403` | `403` | `403` | `403` | Own | `401` | `403` |
| `/api/saved-addresses*` & `/api/cart*` | `403` | `403` | `403` | `403` | `403` | Own | `401` | `403` |
| `POST /api/orders/checkout` | `403` | `403` | `403` | `403` | `403` | Own | `401` | `403` |
| `GET /api/orders` | All | All | All | All | All (restricted) | Own only | `401` | `403` |
| `GET /api/orders/{orderId}` | Any | Any | Any | Any (no address) | Any (restricted) | Own (`404` other) | `401` | `403` |
| `GET /api/staff/orders/{orderId}/fulfilment` | Any | Any | Any | Any (packing slip) | `403` | `403` | `401` | `403` |
| `PATCH /api/orders/{orderId}/status` | Allow | Allow | Allow | `403` | `403` | `403` | `401` | `403` |
| `POST /api/orders/{orderId}/cancel` | Pending / Processing | Pending / Processing | Pending / Processing | Pending / Processing | `403` | Own Pending (`404` other, `409` own Processing) | `401` | `403` |
| `GET /api/orders/{orderId}/payments` | Any | Any | Any | Any | `403` | Own (`404` other) | `401` | `403` |
| `POST /api/orders/{orderId}/payments*` | `403` | `403` | `403` | `403` | `403` | Own (`404` other) | `401` | `403` |

Valid role sets are single canonical roles (`Admin`, `Manager`, `Staff`,
`Viewer`, `Customer`) and `Admin + Manager`. Any other multi-role combination
(e.g., `Customer + Admin`, `Staff + Viewer`, `Manager + Staff`) or empty role
set receives no protected abilities (`403 FORBIDDEN`).
