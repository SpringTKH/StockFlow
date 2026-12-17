# StockFlow — Week 6 Review

## Code Review, Security Hardening, Remediation & Final Regression

**Review date:** 2026-12-17  
**Branch / Baseline HEAD:** `main` @ `1be2cede442d87432ce0a64933b1ccf9e9876626` (`fix(products): harden image reference URI validation`)  
**Scope:** Consolidated record of Week 6 stabilization and verification (Days 1–5), covering baseline confirmation, backend and frontend code review, security review, approved remediation, final regression verification, and known limitations.

---

## 1. Week 6 Objectives and Scope

Week 6 was a **stabilization, code review, security hardening, and verification phase** designed to audit and strengthen the existing Week 1–5 StockFlow backend (Laravel 13 / PHP 8.4 / MySQL 8.4) and Week 4 React frontend (React 19 / TypeScript / Vite) before Week 7 feature development or deployment work.

### Included Scope
- Establish a verified Week 6 starting baseline on `main` and confirm Week 5 closeout alignment.
- Perform a read-only backend and frontend code review (Day 2) and security review (Day 3).
- Implement only Human-approved functional defects and security remediations (Day 4).
- Execute final backend and frontend regression suites, verify security behaviours, assess browser verification coverage, and consolidate Week 6 documentation (Day 5).

### Explicitly Excluded Scope
- No new business features (Cart, Checkout, Payment Simulation, Saved Shipping Addresses, 24-hour Expiry Scheduler, Stock In/Out APIs, Stock Adjustment HTTP route, First Admin command, Image Upload lifecycle, or Inventory/Order React screens).
- No database schema changes, migrations, seeders, or MySQL user/grant modifications.
- No production session/deployment infrastructure changes (`SEC-03` deferred to deployment phase).
- No `README.md` edits and no Git staging, committing, or pushing without Human approval.

---

## 2. Day 1 Baseline

Day 1 (read-only) established the repository, documentation, backend, and frontend baseline at `main` / `1be2ced` (with pre-existing uncommitted `M README.md` preserved):

| Baseline Area | Day 1 Observed Result | Notes |
|---|---|---|
| **Git & Week 5 Closeout** | Branch `main`, HEAD `1be2ced`; `M README.md` untouched | All 7 superseded Week 5 day/stage files removed; zero broken doc links. Minor wording lag noted in `WEEK_5_REVIEW.md` and `IMPLEMENTATION_STATUS.md` still labelling Stage 5 as pending human acceptance after commit `64c4819`. |
| **PHP Syntax (`php -l`)** | `157/157` PHP files passed (`0` errors) | Clean across `app/`, `routes/`, `bootstrap/`, `config/`, `tests/`. |
| **Laravel Pint (`pint --test`)** | `12` style findings across `backend/` | `0` issues in `app/`, `routes/`, `bootstrap/`, `config/`. Flagged `tests/Feature/InventoryTransactionModelTest.php` (`2` fixers) plus `11` legacy Week 2 files (8 migrations, 3 seeders). |
| **Backend Pest (45 files)** | `743` passed, `10` errors (`5,390` assertions) | `44/45` files passed 100%. All `10` errors occurred in `CustomerRegistrationTest.php:13` (`Role::query()->create(['role_name' => 'Customer'])` → MySQL `1062 Duplicate entry` when canonical roles already exist in `stockflow_test`). |
| **Backend `ProductApiTest.php`** | `136` passed (`783` assertions) functional; `9` errors on `5` temporary-table probes | Pre-existing MySQL error `1044` (`CREATE TEMPORARY TABLE` privilege denied for `stockflow_test_user`). |
| **Frontend Regression** | `npm test`: `162/162` passed; `lint`: `0` warnings/`0` errors; `typecheck`: `0` errors; `build`: passed | Clean Week 4 frontend baseline (`dist/assets/index-*.js` `320.41 kB`). |

---

## 3. Day 2 Code Review Findings

Day 2 (read-only) reviewed all backend controllers, services, models, policies, requests, resources, and all frontend core modules, API services, and pages.

| ID | Severity | Classification | Target File(s) | Summary | Decision |
|---|---|---|---|---|---|
| `CR-B01` | Medium | Design / Maintainability | `ProductController.php` | Transactional Product/Price logic resides in controller rather than dedicated Services. | **Deferred** (out of Week 6 scope) |
| `CR-B02` | Low | Design / Consistency | `CategoryNameRequest`, `ProductPriceRequest`, `ProductUpdateRequest` | Default `validationData()` allowed query parameters to satisfy missing JSON body fields. | **Escalated to `SEC-05` & Fixed in Day 4** |
| `CR-B03` | Medium | **Confirmed Defect** | `ProductController.php`, `Controller.php` | `GET /api/products` called `rejectUnknownRequestFields()` (reads POST body) instead of checking `$request->query->all()`, silently ignoring unknown query parameters. | **Approved & Fixed in Day 4** |
| `CR-B04` | Medium | **Confirmed Defect** (N+1) | `CategoryResource.php`, `ProductResource.php` | Executed a per-item role lookup query inside `toArray()` on authenticated `GET /api/categories` and `GET /api/products` collections. | **Approved & Fixed in Day 4** |
| `CR-B05` | Low–Medium | **Confirmed Defect** (Test) | `CustomerRegistrationTest.php` | Unconditional `Role::query()->create(['role_name' => 'Customer'])` failed with MySQL `1062` when canonical roles already existed. | **Approved & Fixed in Day 4** |
| `CR-B06` | Low–Medium | **Confirmed Inconsistency** | `ReverseInventoryTransactionRequest.php` | Did not enforce strict `stdClass` JSON object decoding (`errors.body`), unlike other Week 5 mutation FormRequests. | **Approved & Fixed in Day 4** |
| `CR-B07` | Low | Style / Lint | `InventoryTransactionModelTest.php` (+ 11 legacy Week 2 files) | `2` Pint fixers in `InventoryTransactionModelTest.php`; `11` formatting items in Week 2 migrations/seeders. | **Test file fixed in Day 4; Week 2 files deferred** |
| `CR-F01` | Low | Design / Maintainability | `AuthContext.tsx` vs `authorization.ts` | Unused `hasRole`/`hasAnyRole` check raw roles instead of `getEffectiveRoles()`. | **Deferred** (zero production callers) |
| `CR-F02` | Low | Maintainability | `CategoriesPage.tsx`, `Product*Page.tsx` | Large page components and minor duplicated helpers (`useMountedRef`, status mappers). | **Deferred** (out of Week 6 scope) |
| `CR-F03` | Medium | **Confirmed Defect** | `csrf.ts`, `apiClient.ts` | `initializeCsrf()` short-circuited on any existing `XSRF-TOKEN` cookie with no forced refresh or `419` recovery. | **Approved & Fixed in Day 4** (with `SEC-07`) |
| `CR-F04` | Low–Medium | **Confirmed Defect** | `AuthContext.tsx` | `refreshUser()` omitted `setAuthenticationError(null)` on successful recovery after a prior network/server error. | **Approved & Fixed in Day 4** |
| `CR-F05` | Low | Informational | `ProductFormPage.tsx` | Client checks `image_reference` length only; backend authoritatively rejects invalid URI schemes and traversal. | **No action required** |

---

## 4. Day 3 Security Review Findings & Approved Decisions

Day 3 (read-only) audited authentication, session lifecycle, RBAC/IDOR, input validation, mass assignment, SQL safety, CSRF, CORS, and error sanitization. Zero Critical vulnerabilities, zero SQL injection vectors, zero mass-assignment vulnerabilities, and zero cross-customer Order IDOR vulnerabilities were found.

| ID | Severity | Classification | Summary | Human-Approved Decision |
|---|---|---|---|---|
| `SEC-01` | **High** | Confirmed Security Weakness | `POST /api/login` and `POST /api/register` lacked rate limiting; `bootstrap/app.php` misclassified HTTP `429` as `INTERNAL_ERROR` and dropped `Retry-After` headers. | **Approved for Day 4:** `5/min` failed attempts per normalized `email + IP` (cleared on success) + `20/min` IP guard on login; `5/min` IP on registration; `429 TOO_MANY_REQUESTS` preserving `Retry-After` / `X-RateLimit-*`; expose `Retry-After` via CORS; add `429` UX in `LoginPage.tsx`. |
| `SEC-02` | **Medium** | Confirmed Security Weakness | `RegistrationController` validated `password` as `['required', 'string']` with no minimum or maximum length. | **Approved for Day 4:** Enforce `min:12` characters and max `72` UTF-8 bytes (`strlen`) on registration only; no forced character classes; no `password_confirmation`; preserve existing login compatibility for legacy passwords. |
| `SEC-03` | Low–Medium | Config-Dependent Risk | Local defaults leave `SESSION_SECURE_COOKIE` unset, `SESSION_ENCRYPT=false`, and `APP_DEBUG=true`. | **Deferred** to production deployment hardening. |
| `SEC-04` | **Medium** | Confirmed Security Weakness | `PUT /api/users/{userId}/roles` resolved route-model binding before authorization, allowing non-Admin users to enumerate user IDs (`403` vs `404`). | **Approved for Day 4 (Users only):** Enforce class-level `can:replaceRoles,User` before user lookup; preserve existing model-bound authorization on public-ID Category/Product routes. |
| `SEC-05` | Low–Medium | Confirmed Validation Weakness | Week 3–4 mutation FormRequests (`CategoryNameRequest`, `ProductRequest`, `ProductUpdateRequest`, `ProductPriceRequest`) did not override `validationData()`, allowing URL query params to satisfy missing body fields. | **Approved for Day 4:** Override `validationData()` to read strictly from request body (JSON/POST), excluding query parameters. |
| `SEC-06` | Low–Medium | Validation Inconsistency (`CR-B06`) | `ReverseInventoryTransactionRequest` lacked strict `stdClass` JSON object parsing. | **Approved for Day 4:** Require valid JSON object (`stdClass`) returning `errors.body`. |
| `SEC-07` | **Medium** | Session Resilience Defect (`CR-F03`) | Stale `XSRF-TOKEN` prevented CSRF recovery on HTTP `419`. | **Approved for Day 4:** Add `refreshCsrf()` and retry state-changing requests at most once on HTTP `419`. |
| `SEC-08` | Low | Verification Gap | Missing automated regression tests for disallowed CORS origins and `APP_DEBUG=false` `500 INTERNAL_ERROR` sanitization. | **Approved for Day 4:** Add focused regression tests (`CorsConfigurationTest.php` and `ApiErrorSanitizationTest.php`). |

---

## 5. Day 4 Remediation Summary

All approved Day 4 items were implemented sequentially with focused regression tests and zero schema or scope expansion:

- **Backend Functional Fixes (`CR-B03`–`CR-B07`):**
  - Idempotent `Role::query()->firstOrCreate(['role_name' => 'Customer'])` in `CustomerRegistrationTest.php` (`CR-B05`).
  - Pint-formatted `InventoryTransactionModelTest.php` only (`CR-B07`).
  - Promoted `rejectUnknownQueryParameters()` to base `Controller`, removed duplication in `InventoryController`, and enforced `['page', 'per_page']` allow-listing in `ProductController::index()` (`CR-B03`).
  - Passed per-request resolved `$effectiveRoles` from `CategoryController` and `ProductController` into `CategoryResource` and `ProductResource`, eliminating collection N+1 role queries (`CR-B04`).
  - Enforced strict `stdClass` JSON object validation (`errors.body`) in `ReverseInventoryTransactionRequest` (`CR-B06` / `SEC-06`).
- **Backend Security Fixes (`SEC-01`, `SEC-02`, `SEC-04`, `SEC-05`, `SEC-08`):**
  - Registered `login` (`20/min` IP) and `register` (`5/min` IP) limiters in `AppServiceProvider`, applied `throttle:login` and `throttle:register` in `routes/api.php`, added `5/min` failed-attempt `email + IP` limiter (cleared on success) in `AuthenticationController`, added `ThrottleRequestsException` → `429 TOO_MANY_REQUESTS` handler preserving `Retry-After` / `X-RateLimit-*` headers in `bootstrap/app.php`, and added `'exposed_headers' => ['Retry-After']` in `config/cors.php` (`SEC-01`).
  - Enforced `min:12` characters and max `72` UTF-8 bytes (`strlen`) in `RegistrationController` while preserving legacy login compatibility (`SEC-02`).
  - Switched `PUT /api/users/{userId}/roles` to class-level `can:replaceRoles,User` in `routes/api.php`, updated `UserPolicy::replaceRoles(?User $target = null)`, and moved `User::query()->findOrFail($userId)` into `RoleAssignmentController` after authorization (`SEC-04`).
  - Implemented body-only `validationData()` in `CategoryNameRequest`, `ProductRequest`, `ProductUpdateRequest`, and `ProductPriceRequest` (`SEC-05`).
  - Added disallowed-origin CORS tests (both single-origin default and multi-origin config) to `CorsConfigurationTest.php` and created `ApiErrorSanitizationTest.php` verifying `500 INTERNAL_ERROR` non-disclosure under `APP_DEBUG=false` (`SEC-08`).
- **Frontend Fixes (`CR-F03` / `SEC-07`, `CR-F04`, `SEC-01`):**
  - Added deduplicated `refreshCsrf()` in `frontend/src/services/api/csrf.ts` and bounded single `419` retry for state-changing requests (`POST`, `PUT`, `PATCH`, `DELETE`) in `frontend/src/services/api/apiClient.ts` (`CR-F03` / `SEC-07`).
  - Added `setAuthenticationError(null)` on `AuthContext::refreshUser()` success in `frontend/src/app/AuthContext.tsx` (`CR-F04`).
  - Parsed numeric `Retry-After` seconds onto `ApiError.retryAfterSeconds` (`apiError.ts`, `apiClient.ts`) and added clear user-facing HTTP `429` messaging in `frontend/src/pages/LoginPage.tsx` (`SEC-01`).
- **Week 5 Acceptance Status Sync:** Updated Stage 5 and Overall Week 5 acceptance wording in `docs/WEEK_5_REVIEW.md` and `docs/IMPLEMENTATION_STATUS.md` to reflect Human Review acceptance (`64c4819`).

---

## 6. Day 5 Final Regression Results

All Day 5 final regression commands matched the Day 4 baseline with **zero unexpected failures or regressions**:

| Suite | Day 4 Baseline | Day 5 Final Result | Delta |
|---|---|---|---|
| **Backend `php -l` (full `app`, `routes`, `bootstrap`, `config`, `tests`)** | `28/28` modified files (`0` errors) | **`158/158` files passed (`0` errors)** | Full scan clean |
| **Backend `pint --test` (28 Day 4 PHP files)** | Passed (`0` issues) | **Passed (`0` issues)** | Exact match |
| **Backend `pint --test` (entire `backend/`)** | `11` untouched Week 2 files | **`0` issues in `app/`, `routes/`, `bootstrap/`, `config/`, `tests/`**; `11` untouched Week 2 migrations/seeders | Expected |
| **Backend Pest (46 files: 7 Unit + 39 Feature)** | `790` passed, `0` failed (`5,730` assertions) | **`790` passed, `0` failed (`5,730` assertions, `147.7s`)** | Exact match |
| **Backend `ProductApiTest.php` (functional)** | `139` passed, `0` failed (`826` assertions) | **`139` passed, `0` failed (`826` assertions, `13.0s`)** | Exact match |
| **Combined Executable Backend Regression** | `929` passed, `0` failed (`6,556` assertions) | **`929` passed, `0` failed (`6,556` assertions)** | Exact match |
| **Backend Focused Day 4 Security Suite (7 files)** | — | **`160` passed, `0` failed (`1,018` assertions, `22.4s`)** | Verified |
| **Frontend `npm test`** | `170` passed, `0` failed | **`170` passed, `0` failed, `0` skipped (`43.4s`)** | Exact match |
| **Frontend `npm run lint` (`oxlint`)** | `0` warnings, `0` errors (`43` files) | **`0` warnings, `0` errors (`43` files, `108ms`)** | Exact match |
| **Frontend `npm run typecheck`** | `0` errors | **`0` errors** | Exact match |
| **Frontend `npm run build`** | Succeeded (`50` modules, `321.18 kB` JS) | **Succeeded (`50` modules, `321.18 kB` JS, `1.77s`)** | Exact match |

> [!NOTE]
> The 7 `*ProcessWorkerTest.php` files are child-process harnesses invoked indirectly by their parent concurrency test suites. The 5 pre-existing `CREATE TEMPORARY TABLE` probe declarations (9 dataset cases) in `ProductApiTest.php` remain excluded due to MySQL error `1044` under `stockflow_test_user`; therefore, the **complete unfiltered backend suite is not claimed to be green** while this environment privilege limitation remains.

---

## 7. Backend & Frontend Verification Evidence

### Backend Commands Executed (Day 5, Guarded MySQL `stockflow_test`)
1. `Get-ChildItem app, routes, bootstrap, config, tests -Recurse -Filter *.php` → `php -l` on each file: **158 passed, 0 failed**.
2. `php vendor\bin\pint --test <28 Day 4 PHP files>`: **passed**.
3. `php vendor\bin\pint --test` (full `backend/`): **0 issues in `app/`, `routes/`, `bootstrap/`, `config/`, `tests/`**; flagged only the 11 untouched Week 2 migrations/seeders.
4. `php vendor\bin\pest <46 Unit + Feature test files>`: **790 passed, 0 failed, 5,730 assertions**.
5. `php vendor\bin\pest tests\Feature\ProductApiTest.php --filter='^(?!.*sku (migration|rollback preflight)).*$'`: **139 passed, 0 failed, 826 assertions**.
6. `php vendor\bin\pest tests\Feature\AuthenticationEndpointsTest.php tests\Feature\CustomerRegistrationTest.php tests\Feature\RoleAssignmentApiTest.php tests\Feature\CategoryApiTest.php tests\Feature\ManualReversalContractTest.php tests\Feature\CorsConfigurationTest.php tests\Feature\ApiErrorSanitizationTest.php`: **160 passed, 0 failed, 1,018 assertions**.

### Frontend Commands Executed (Day 5)
1. `npm test` (`node --test --test-concurrency=1 tests/*.test.mjs`): **170 passed, 0 failed, 0 skipped**.
2. `npm run lint` (`oxlint`): **0 warnings, 0 errors** across 43 files.
3. `npm run typecheck` (`tsc -b --pretty false`): **0 errors**.
4. `npm run build` (`tsc -b && vite build`): **succeeded** (`dist/index.html` `0.56 kB`, CSS `18.67 kB`, JS `321.18 kB`).

---

## 8. Security Verification Results (Automated Evidence)

All Day 4 security controls were verified through automated Backend Pest and Frontend Node/JSDOM tests (distinct from live browser verification; see §9):

| Security Area | Verified Behaviour | Primary Automated Test Evidence |
|---|---|---|
| **Authentication Rate Limiting (`SEC-01`)** | Login `5/min` failed attempts per normalized `email + IP` (cleared on success, does not block other emails); login `20/min` IP limit; registration `5/min` IP limit; HTTP `429` returns `TOO_MANY_REQUESTS` with `Retry-After` and `X-RateLimit-*`; CORS exposes `Retry-After`; `LoginPage` renders user-friendly `429` messages with and without `Retry-After`. | `AuthenticationEndpointsTest.php`, `CustomerRegistrationTest.php`, `CorsConfigurationTest.php`, `frontend/tests/authApi.test.mjs`, `frontend/tests/authUi.test.mjs` |
| **Registration Password Policy (`SEC-02`)** | Enforces `min:12` characters and max `72` UTF-8 bytes (`strlen`); rejects 11-char ASCII and `>72`-byte multi-byte UTF-8; accepts 12-char multi-byte UTF-8 and 72-byte exact boundary without character-class or `password_confirmation` rules; existing accounts with `<12`-char or `>72`-byte passwords still log in cleanly. | `CustomerRegistrationTest.php`, `AuthenticationEndpointsTest.php` |
| **Request Input Isolation (`SEC-05`)** | Query parameters (`?name=...`, `?selling_price=...`, `?sku=...`) cannot satisfy required mutation fields on `CategoryNameRequest`, `ProductRequest`, `ProductUpdateRequest`, or `ProductPriceRequest`. | `CategoryApiTest.php`, `ProductApiTest.php` |
| **Role Assignment Anti-Enumeration (`SEC-04`)** | Non-Admin roles (`Customer`, `Manager`, `Staff`, `Viewer`, empty/invalid roles) receive identical `403 FORBIDDEN` responses when targeting existing vs nonexistent `{userId}` on `PUT /api/users/{userId}/roles`. Category and Product model-bound authorization remains intentionally preserved. | `RoleAssignmentApiTest.php` |
| **Reverse Transaction Strict JSON (`SEC-06` / `CR-B06`)** | `ReverseInventoryTransactionRequest` rejects non-JSON, empty, malformed JSON, JSON arrays, and JSON scalars with HTTP `422 VALIDATION_ERROR` under `errors.body`. | `ManualReversalContractTest.php`, `ManualReversalApiTest.php` |
| **CSRF Recovery (`SEC-07` / `CR-F03`)** | Stale `XSRF-TOKEN` triggers forced `refreshCsrf()` (`GET /sanctum/csrf-cookie`); state-changing requests retry **at most once** after HTTP `419` with the exact serialized body and caller headers; repeated `419` terminates without looping; refresh failure aborts retry; `GET` requests and non-`419` errors are never retried. | `frontend/tests/authApi.test.mjs` |
| **CORS & Error Sanitization (`SEC-08`)** | Disallowed origins (`https://evil.example`, `http://localhost:5173.evil.example`, `null`) are never reflected or wildcarded under default single-origin config and receive neither `Access-Control-Allow-Origin` nor `Access-Control-Allow-Credentials` under multi-origin config; `Retry-After` is exposed on allowed-origin responses; unhandled `RuntimeException` and `QueryException` under `APP_DEBUG=false` return sanitized `500 INTERNAL_ERROR` with no SQL, paths, stack traces, or exception messages. | `CorsConfigurationTest.php`, `ApiErrorSanitizationTest.php` |

---

## 9. Browser Manual Verification Coverage, Post-Week 6 Stage 2 & `S2-F01` Closure

### Historical Week 6 Day 5 Status (Preserved)
- During Week 6 Day 5, live browser verification had not yet been executed (no local servers or provisioned multi-role QA accounts), and automated tests were reported separately from browser verification.

### Post-Week 6 Stage 2 — Multi-Role Browser & Workflow Verification (2026-12-17)
- **Human Review Status:** **Accepted with documented limitations** (executed live in `Chrome/159.0.8154.59` against local Laravel `http://localhost:8000`, Vite `http://localhost:5173`, and the local `stockflow` MySQL database using 6 dedicated QA accounts with zero business-data mutations).
- **Verified Live Identities (All 7):**
  - **Visitor** (unauthenticated protected-route redirects to `/login`, public catalogue without SKU/cost/actions, `401 UNAUTHENTICATED` on `/api/me`, `/api/inventory`, `/api/orders`, `404 NOT_FOUND` on `/api/products/999999`).
  - **Admin** (`qa.admin@verify.stockflow.local`: login, `/api/me`, reload persistence, Category/Product/Pricing management UI + cost prices, read-only `200` on Inventory/Transactions/Orders, logout session invalidation).
  - **Manager** (`qa.manager@verify.stockflow.local`: Category/Product/Pricing management UI + cost prices, read-only `200` on Inventory/Orders, consistent `403 FORBIDDEN` on `PUT /api/users/6/roles` and `PUT /api/users/999999/roles`, logout).
  - **Staff** (`qa.staff@verify.stockflow.local`: read-only Categories/Products with SKU and selling prices only, read-only Pricing without cost price/save controls, `/unauthorized` on `/products/create` and `/products/1/edit`, `403 FORBIDDEN` on Category/Price/Role mutations, read-only `200` on Inventory/Orders, logout).
  - **Viewer** (`qa.viewer@verify.stockflow.local`: strictly read-only Categories/Products/Pricing with zero cost price or management controls, `/unauthorized` on create/edit routes, `403 FORBIDDEN` on Category/Product/Price/Role mutations, read-only `200` on Inventory/Orders, logout).
  - **Customer** (`qa.customer@verify.stockflow.local`, `MY` → `MYR`: Customer Catalogue showing `MYR 120.00` selling price and `Out of stock` without SKU/cost/actions, `/unauthorized` on create/edit/prices routes, `403 FORBIDDEN` on Inventory/Transactions/Categories/Role mutations including nonexistent user ID, `200` own orders, logout).
  - **Empty-role** (`qa.norole@verify.stockflow.local`: `roles: []` without inheriting Customer, zero effective abilities, `/unauthorized` on create/edit/prices routes, `403 FORBIDDEN` on Inventory/Orders/Categories/Roles, `200 {"data":[]}` on product prices, logout).
- **Verified Live Week 6 Security Controls:**
  - **`SEC-01`:** Dedicated non-existent probe triggered `401` on attempts `1–5` (no retries) and **`429 TOO_MANY_REQUESTS`** on attempt `6` with `Retry-After`, `X-RateLimit-Limit: 5`, `X-RateLimit-Remaining: 0`, `Access-Control-Expose-Headers: Retry-After`, and live `LoginPage` alert `"Too many sign-in attempts. Please wait 52 seconds and try again."`.
  - **`SEC-07`:** Stale `XSRF-TOKEN` triggered live `POST` (`419`) → `GET /sanctum/csrf-cookie` (`204`) → single retry `POST` (`200`) on both `/api/login` and `/api/logout` with zero infinite loops and zero business mutations.
  - **`CR-F04`:** Simulated `/api/me` failure on reload showed `"Session check unavailable"` + `"Try again"`; restoring network and clicking `"Try again"` recovered to authenticated state with zero stale error banners.
  - **`SEC-04` & CORS:** Live cross-origin credentialed requests (`http://localhost:5173` → `http://localhost:8000`) and `204` preflights succeeded; non-Admin `PUT /api/users/{id}/roles` returned identical `403 FORBIDDEN` for existing and nonexistent IDs.

### Stage 2 Finding `S2-F01` — Remediation & Closure (**Closed**)
- **Finding (`S2-F01`, Low):** Post-logout route carry-over across sequential users in the same browser tab.
- **Root Cause:** `ProtectedRoute` carried the previous authenticated user's route into `/login` via router navigation state (`<Navigate to="/login" replace state={{ from: location }} />`) when `AuthContext::logout()` cleared the session.
- **Final Implementation:**
  - [ProtectedRoute.tsx](../frontend/src/app/ProtectedRoute.tsx): Tracks authenticated-to-unauthenticated transition (`wasAuthenticated` state) and clears router navigation state (`state={null}`) on logout redirect, while preserving `state={{ from: location }}` for fresh unauthenticated visitor redirects.
  - [LoginPage.tsx](../frontend/src/pages/LoginPage.tsx): Defensively rejects `/login` and `/unauthorized` as return destinations in `getReturnPath()`.
  - [AppLayout.tsx](../frontend/src/components/layouts/AppLayout.tsx): Remained unchanged to preserve intentional public-catalogue sign-out behaviour on `/products` and `/products/:productId`.
- **Automated Verification (`S2-F01`):**
  - Focused tests (`tests/protectedRoutes.test.mjs tests/authUi.test.mjs`): **33/33 passed** (`30` existing + `3` newly added `S2-F01` tests).
  - Full frontend test suite (`npm test`): **173/173 passed** (`0` failed, `0` skipped).
  - Lint (`oxlint`): **0 warnings, 0 errors** across `43` files.
  - TypeScript (`tsc -b --pretty false`): **0 errors**.
  - Production build (`npm run build`): **passed** (`dist/assets/index-Bc9xzOT0.js`, `321.32 kB`).
- **Live Chrome Spot-Check Verification (`2026-12-17`, `Chrome/159.0.8154.59`):**
  - **Scenario A (Protected route logout):** **PASSED** — `qa.manager@verify.stockflow.local` on `/products/1/prices` → Sign out → `/login` with cleared navigation state (`routerUsrState: null`) → `qa.staff@verify.stockflow.local` signed in → landed on `/` (`Dashboard`, `Welcome, QA Staff`), not `/products/1/prices`.
  - **Scenario B (Unauthorized route logout):** **PASSED** — `qa.manager@verify.stockflow.local` on `/unauthorized` → Sign out → `/login` with cleared navigation state (`routerUsrState: null`) → `qa.customer@verify.stockflow.local` signed in → landed on `/` (`Dashboard`, `Welcome, QA Customer`), not `/unauthorized`.
- **Disposition:** **`S2-F01` is closed** (verified by both automated regression tests and both live Chrome spot-check scenarios).

### Preserved Stage 2 Limitations & Open Observations
- **Empty Inventory & Order tables:** `inventories`, `inventory_transactions`, and `orders` contained `0` rows in the local `stockflow` database during Stage 2. Consequently, live browser verification of field-level privacy filtering against populated Inventory/Order records was not performed; related authorization and resource-filtering behaviour is covered by automated backend Feature tests.
- **Staff/Viewer SKU visibility:** Remains an open requirements decision (currently Staff and Viewer see `sku` per `RoleAbilityMap` `'products.view_sku'`).
- **`S2-F02` (Informational, unfixed):** On public `/products`, an authenticated Empty-role user intentionally renders the public shell without `Sign in`/`Sign out` header actions (sign-out remains available on `/`, `/categories`, and `/unauthorized`).
- **Other Stage 2 scope limitations (unchanged):** Live business-data mutations were intentionally excluded by Stage 2's no-mutation restriction; Customer Registration, Inventory, Order, Cart, Checkout, and Payment React UIs are not yet implemented; 60-second `SEC-01` window expiry, `APP_DEBUG=false` live `500` sanitization, and dual-role `Admin + Manager` remain verified by automated tests rather than live browser execution.

---

## 10. Known Environmental Limitations

1. **`ProductApiTest.php` MySQL Error `1044` (Pre-existing):** Five test declarations (9 dataset cases) executing `CREATE TEMPORARY TABLE` SKU migration/rollback-preflight probes fail under `stockflow_test_user` because that user lacks the `CREATE TEMPORARY TABLES` privilege. Database users, grants, and `TestCase.php` MySQL safeguards were not modified, and SQLite was never used.
2. **Legacy Week 2 Pint Style Findings (Pre-existing):** Eight Week 2 migrations (`000007`, `000008`, `000012`, `000013`, `000014`, `000016`, `000017`, `000018`) and three Week 2 seeders (`CurrencySeeder`, `DatabaseSeeder`, `RoleSeeder`) retain pre-existing Pint formatting differences and were intentionally left untouched.
3. **Single-Origin `fruitcake/php-cors` Behaviour:** When `cors.allowed_origins` has a single entry (`http://localhost:5173`), `CorsService` emits that static configured origin rather than omitting the header (never echoing untrusted origins or `*`; browsers enforce origin mismatch per the Fetch spec). Under multi-origin configurations, untrusted origins receive neither `Access-Control-Allow-Origin` nor `Access-Control-Allow-Credentials`.
4. **Pre-existing Uncommitted `README.md`:** Preserved untouched, unstaged, and uncommitted throughout Week 6.

---

## 11. Deferred Issues and Features (Outside Week 6)

The following items remain explicitly deferred beyond Week 6:

- **Production Session & Deployment Hardening (`SEC-03`):** Setting `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, `APP_DEBUG=false`, and production `SANCTUM_STATEFUL_DOMAINS` / `CORS_ALLOWED_ORIGINS` / cache store configuration.
- **Unimplemented Backend Features:** Stock Adjustment production HTTP route (`POST /api/inventory/{productId}/adjustments`), Stock In / Stock Out APIs, Cart & Checkout (Order creation), Payment Simulation & Payment Attempts, Saved Shipping Addresses, 24-hour Payment Expiry Scheduler, First Admin Artisan provisioning command, and Image Upload / Storage Lifecycle.
- **Unimplemented Frontend Features:** Inventory Management and Order Management React screens.
- **Optional Maintainability Refactors:** `ProductController` service extraction (`CR-B01`), frontend component splitting / helper consolidation (`CR-F02`), and unused `AuthContext` `hasRole`/`hasAnyRole` alignment (`CR-F01`).

---

## 12. Final Acceptance Status

| Work Package | Status | Evidence Basis |
|---|---|---|
| **Week 6 Day 1 — Baseline & Week 5 Closeout** | **Accepted** | Read-only baseline confirmed at `main` / `1be2ced`; baseline gaps logged cleanly. |
| **Week 6 Day 2 — Code Review** | **Accepted** | Full backend/frontend static review completed (`CR-B01`–`CR-B07`, `CR-F01`–`CR-F05`). |
| **Week 6 Day 3 — Security Review** | **Accepted** | Full security review completed (`SEC-01`–`SEC-08`); Day 4 remediation scope approved. |
| **Week 6 Day 4 — Approved Remediation** | **Accepted** | All approved functional and security fixes implemented (`19` backend source, `9` backend test, `5` frontend source, `3` frontend test, `2` Week 5 status doc files). |
| **Week 6 Day 5 — Final Regression & Closeout** | **Accepted** | Backend `929/929` executable tests (`6,556` assertions), Frontend `170/170` tests + clean lint/typecheck/build, `docs/WEEK_6_REVIEW.md` created, `docs/IMPLEMENTATION_STATUS.md` synchronized. |
| **Post-Week 6 Stage 2 — Multi-Role Browser Verification & `S2-F01` Closure** | **Accepted with Documented Limitations** | All 7 identities (`Visitor`, `Admin`, `Manager`, `Staff`, `Viewer`, `Customer`, `Empty-role`) and live `SEC-01`/`SEC-04`/`SEC-07`/`CR-F04`/CORS controls verified in `Chrome/159.0.8154.59`; `S2-F01` remediated and **closed** (`33/33` focused, `173/173` full frontend tests, `0` lint/type errors, clean build, and live Chrome Scenarios A & B passed on `2026-12-17`). |
| **Overall Week 6 Status** | **Completed (Human Review Accepted)** | Automated regression (`929/929` executable backend, `173/173` frontend), live Chrome multi-role/security verification, and `S2-F01` closure are complete; known MySQL `1044` probe limitation and Stage 2 limitations are transparently documented. |
