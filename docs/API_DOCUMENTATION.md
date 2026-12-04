# StockFlow Backend API

**Status:** Implemented Laravel API, reviewed 2026-12-03. This describes the
current Backend routes and resources and their React Frontend client contract.
See [IMPLEMENTATION_STATUS.md](./IMPLEMENTATION_STATUS.md) and
[WEEK_4_REVIEW.md](./WEEK_4_REVIEW.md) for implementation and verification
limits. The removed validation diagnostic route is not an active API.

## Conventions and authentication

Business routes use `/api`. Requests expecting JSON should send
`Accept: application/json`. The backend uses Sanctum stateful cookie/session
authentication for protected routes; the SPA CSRF-cookie endpoint is
`GET /sanctum/csrf-cookie`. The intended browser must obtain and use its CSRF
cookie and credentials correctly. CSRF-cookie initialization and XSRF/Laravel
session-cookie handling, successful login, authenticated and unauthenticated
`/api/me`, refresh persistence, and logout invalidation were Manually Verified
(Developer-confirmed); no automated logs or separate report are available.
Public cross-origin reads and preflight have been observed, but broad
authenticated browser CORS and role-specific session integration have not
been fully verified.

Protected operations require an authenticated session and backend authorization.
An invalid or empty role set receives Visitor-equivalent public reads, not
protected grants. Registration, login, role, Category, Product and Price
mutation requests reject unknown fields; logout does not apply that check.
Errors use:

```json
{"error":{"code":"VALIDATION_ERROR","message":"The request is invalid.","errors":{"name":["The name field is required."]}}}
```

`errors` is included when validation details exist. Common outcomes are
401 `UNAUTHENTICATED`, 403 `FORBIDDEN`, 404 `NOT_FOUND`, 409 `CONFLICT`,
422 `VALIDATION_ERROR`, and 500 `INTERNAL_ERROR`; registration also returns
503 if the canonical Customer role is missing. Not every status applies to
every endpoint. Authentication/authorization and route binding may determine
which error appears first.

## Health, registration and session

| Method and path | Access | Request / success |
|---|---|---|
| `GET /api/health` | Public | 200: `{"status":"ok","application":"StockFlow"}` |
| `POST /api/register` | Public | 201: `data` profile and `message`; registers, assigns Customer and signs in. |
| `POST /api/login` | Public | 200: `data` profile and `message`; regenerates session. Invalid credentials: 401. |
| `GET /api/me` | Authenticated | 200: `data` profile using current roles. |
| `POST /api/logout` | Authenticated | 200: `{"message":"Logout successful."}`; invalidates session. |

Registration requires string `name` (maximum 255), valid string `email`
(maximum 255), string `password`, and `country` (`MY`, `SG` or `US`); no role
field is accepted. Duplicate email returns 409. Login requires valid string
`email` (maximum 255) and string `password`. The profile `data` contains `id`,
`name`, `email`, `account_country`, `default_currency`, and `roles`;
`default_currency` comes from `MY` → `MYR`, `SG` → `SGD`, `US` → `USD`.
Login has no application-level throttling; production protection remains a
pre-production requirement.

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
| `POST /api/products` | Admin or Manager | 201: `data` object |
| `PUT /api/products/{product}` | Admin or Manager | 200: `data` object |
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
