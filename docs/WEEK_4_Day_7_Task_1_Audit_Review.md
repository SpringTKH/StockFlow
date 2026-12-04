# Week 4 Day 7 — Task 1: Integration Readiness Audit

**Review date:** 2026-12-03
**Execution context:** Copilot PowerShell
**Scope:** Read-only inspection and non-mutating runtime checks. No application files, configuration, accounts, or database records were changed.

## 1. Executive Summary

The Laravel server, Vite server, health routes, CSRF-cookie route, CORS preflight, and public Product list were reachable during this audit. The configured local MySQL port also accepted TCP connections. These are direct runtime observations, not inferences from prior attempts.

There is a confirmed integration blocker: unauthenticated `GET /api/me` returned HTTP 500 with the Backend's sanitized `INTERNAL_ERROR` response (twice), although the endpoint is expected to return 401. The root cause was not investigated through logs because they may contain sensitive information. The frontend auth provider leaves auth status as `loading` after a non-401 session-check failure; the router stays on its session-check error/retry view rather than proceeding to login or another route.

A separate confirmed contract discrepancy exists for Product IDs: the live Product list emitted its first Product ID as a JSON number, while the Frontend `ProductId` type is `string`. The Frontend service does not normalize response values. This does not prevent the observed small-ID read, but large-ID precision is not guaranteed.

**Final assessment: Not Ready — Confirmed Blockers Identified.** The current `/api/me` 500 blocks authentication/session integration testing. Browser-level authentication, CSRF, and session integration remain **Not Verified**; their absence alone is not treated as a blocker.

## 2. Backend Static Readiness

| Finding | Status | Evidence | Impact and next action |
|---|---|---|---|
| Health and API routes are defined | Verified | `backend/bootstrap/app.php` registers Laravel `/up`; `backend/routes/api.php` defines `/api/health`, `/api/me`, public Product reads, and protected mutation routes. | No static routing blocker. Runtime health and public-read routes were also probed below. |
| Sanctum stateful API middleware is enabled | Verified (static) | `backend/bootstrap/app.php` calls `$middleware->statefulApi()`. Sanctum uses the `web` guard in `backend/config/sanctum.php`. | Required for cookie/session SPA auth. Actual browser session authentication remains Not Verified. |
| Mutations require Sanctum authentication | Verified (static) | `backend/routes/api.php` groups `/api/me`, logout, Category writes, Product writes, and price writes under `auth:sanctum`. Product routes additionally use policies. | Do not use mutating routes for readiness probes. |
| Backend role authorization is centralized | Verified (static) | `backend/app/Policies/ProductPolicy.php` delegates abilities to `RoleAbilityMap`; the map grants Product mutations only to Admin/Manager, and `RoleSetRules` rejects unsupported combinations. | Static role boundaries are present. Runtime authorization with browser sessions remains Not Verified. |
| Session configuration is database-backed by default | Verified (static) | `backend/config/session.php` defaults `SESSION_DRIVER` to `database`, domain to unset, and SameSite to `lax`. Current `.env` sets `SESSION_DRIVER=database` and `SESSION_DOMAIN=null`; `SESSION_SAME_SITE` is not set there. | Active runtime cookie attributes and the session table's operational state were not inspected. |
| CORS supports credentialed SPA requests | Verified (static and partial runtime) | `backend/config/cors.php` permits API and Sanctum CSRF paths, credentials, and explicit origins; it rejects wildcard origins. Runtime preflight and CSRF requests from `http://localhost:5173` succeeded. | Browser enforcement, cookie persistence, and authenticated cross-origin requests remain Not Verified. |
| API errors are sanitized and use a shared envelope | Verified (static and runtime sample) | `backend/bootstrap/app.php` maps validation/auth/authorization/not-found/internal errors. `backend/app/Http/Responses/ApiErrorResponse.php` builds the envelope. Runtime `/api/me` returned only `INTERNAL_ERROR` and a generic message. | The sanitized 500 still needs investigation before auth integration. |
| Test database is guarded | Verified | `backend/tests/TestCase.php` checks the configured connection and database, rejects a connection URL, then verifies `SELECT DATABASE()` is `stockflow_test`. `backend/.env.testing` contains MySQL/127.0.0.1:3307/stockflow_test. | Use the guarded test configuration; do not bypass it. No Backend tests were run for this audit. |

## 3. Frontend Static Readiness

| Finding | Status | Evidence | Impact and next action |
|---|---|---|---|
| Vite defaults to the expected development port | Verified (static) | `frontend/vite.config.ts` configures the React plugin without overriding Vite's host or port. | `http://localhost:5173/` was reachable in the runtime probe. |
| API base URL is configured | Verified | `frontend/src/services/api/apiConfig.ts` validates `VITE_API_BASE_URL`; the filtered `frontend/.env.local` value is `http://localhost:8000/api`. The file was not otherwise read. | Frontend and Backend use the expected local URL pairing. |
| Credentials and CSRF are centralized | Verified (static) | `frontend/src/services/api/apiClient.ts` sends `credentials: 'include'` and initializes CSRF for state-changing requests. `frontend/src/services/api/csrf.ts` requests `/sanctum/csrf-cookie`, reads only `XSRF-TOKEN`, and sets the XSRF header. | No second client or CSRF bypass is needed. Browser behavior remains Not Verified. |
| Session restoration, login, and logout use shared API services | Verified (static) | `frontend/src/services/api/authService.ts` uses `/login`, `/logout`, `/me`; `frontend/src/app/AuthContext.tsx` restores the session with `getCurrentUser()`. | Runtime `/api/me` failure leaves the auth status in loading and the router on its session-check error/retry view; resolve before authentication integration tests. |
| Protected routing remains explicit | Verified (static) | `frontend/src/app/router.tsx` gates application routes; `frontend/src/app/ProtectedRoute.tsx` renders loading, redirects unauthenticated users, and checks effective roles. | Existing protected routes have frontend tests. No Product List or Product Detail route/page currently exists (`frontend/src/pages/` contains no Product page). |
| API errors preserve Backend details | Verified (static and unit-test inventory) | `frontend/src/services/api/apiError.ts` stores status/code/details; `apiClient.ts` maps `error.code`, `error.message`, and `error.errors`. | Frontend unit tests cover error propagation; real authenticated API errors were not tested. |
| Product service/type layer exists, but no Product UI integration | Verified | `frontend/src/services/api/productService.ts` uses the shared client; `productTypes.ts` declares `ProductId = string`; `frontend/tests/productApi.test.mjs` mocks the service transport. | Product List navigation and Product Detail route are not implemented or runtime-tested. No UI work was performed in this audit. |

## 4. Environment and Configuration

Values below are either filtered from environment files or observed from requests. No passwords, tokens, keys, cookie values, or user identifiers were printed.

| Setting | Evidence and value | Status |
|---|---|---|
| Backend URL | `backend/.env`: `APP_URL=http://localhost:8000`; HTTP probe to `127.0.0.1:8000` succeeded. | Verified |
| Frontend URL | HTTP probe to `http://localhost:5173/` returned 200. Vite responded on `[::1]:5173`; the IPv4 port probe to `127.0.0.1:5173` did not connect. | Verified at configured hostname; IPv4 binding not used |
| API base URL | Filtered `frontend/.env.local`: `VITE_API_BASE_URL=http://localhost:8000/api`. | Verified |
| MySQL host/port/database | Filtered `backend/.env`: `127.0.0.1:3307`, database `stockflow`; TCP 3307 reachable. A public Product query returned data. | Verified from file and partial runtime evidence; no direct credentialed DB connection was attempted |
| Test database | Filtered `backend/.env.testing`: MySQL, `127.0.0.1:3307`, `stockflow_test`; TCP 3307 reachable. TestCase enforces the actual DB name. | Verified static; test suite not run |
| Session driver/domain | `.env` sets `database` and `null`, respectively. Config default SameSite is `lax`; `.env` does not set SameSite. | Verified configured file/default; active cookie attributes not inspected |
| CORS allowed origin | Config default is `http://localhost:5173`; runtime response allowed that exact origin and credentials. `.env` does not override `CORS_ALLOWED_ORIGINS`. | Verified runtime for tested origin |
| Sanctum stateful domains | Config default and `.env.example` include `localhost:5173,localhost:8000`; `.env` does not set `SANCTUM_STATEFUL_DOMAINS`. | Static default verified; effective runtime stateful-domain behavior Not Verified |
| Effective cached configuration | No config-dump command was run; active process cache state was not inspected. | Unknown |
| Environment-file safety | `backend/.env`, `backend/.env.testing`, and `frontend/.env.local` exist. Only allowlisted non-secret keys were filtered; no secret values were read or printed. | Verified |

## 5. Runtime Verification Evidence

HTTP and port probes were executed by Copilot from `C:\Users\kenho\Documents\VSCFile\StockFlow`; the role-count query ran from `C:\Users\kenho\Documents\VSCFile\StockFlow\backend`. HTTP probes were read-only and did not submit login, registration, logout, or mutation requests. For Product JSON, only response shape and the first Product ID token type were printed. CSRF cookie values were not printed.

| Runtime check and command | Result | Status |
|---|---|---|
| `Invoke-WebRequest -Uri 'http://127.0.0.1:8000/up' -Method Get -UseBasicParsing -TimeoutSec 6` | HTTP 200 (`text/html`). | Verified |
| `Invoke-WebRequest -Uri 'http://127.0.0.1:8000/api/health' -Method Get -UseBasicParsing -TimeoutSec 6` | HTTP 200 (`application/json`). | Verified |
| `Invoke-WebRequest -Uri 'http://localhost:5173/' -Method Get -UseBasicParsing -TimeoutSec 6` | HTTP 200; HTML response length 725 bytes. This confirms an HTTP page response, not React rendering in a browser. | Verified |
| `Test-NetConnection -ComputerName 127.0.0.1 -Port 5173 -WarningAction SilentlyContinue`; `Test-NetConnection -ComputerName '::1' -Port 5173 -WarningAction SilentlyContinue` | IPv4 false; IPv6 true. `localhost` resolved to `::1` and `127.0.0.1`; its HTTP URL succeeded. | Verified |
| `Test-NetConnection -ComputerName 127.0.0.1 -Port 8000 -WarningAction SilentlyContinue` | TCP reachable. | Verified |
| `Test-NetConnection -ComputerName 127.0.0.1 -Port 3306 -WarningAction SilentlyContinue`; same command with `-Port 3307` | 3306 false; 3307 true. | Verified TCP only |
| `Invoke-WebRequest -Uri 'http://127.0.0.1:8000/sanctum/csrf-cookie' -Method Get -UseBasicParsing -TimeoutSec 6` | HTTP 204. | Verified |
| `Invoke-WebRequest -Uri 'http://127.0.0.1:8000/sanctum/csrf-cookie' -Method Get -Headers @{Origin='http://localhost:5173'} -UseBasicParsing -TimeoutSec 6` | HTTP 204; `Access-Control-Allow-Origin` matched; credentials allowed; only cookie name `XSRF-TOKEN` was reported. | Verified for this request |
| `Invoke-WebRequest -Uri 'http://127.0.0.1:8000/api/login' -Method Options -Headers @{Origin='http://localhost:5173'; 'Access-Control-Request-Method'='POST'; 'Access-Control-Request-Headers'='content-type,x-xsrf-token'} -UseBasicParsing -TimeoutSec 6` | HTTP 204; exact allowed origin, credentials true, POST among allowed methods, and requested headers allowed. | Verified preflight only |
| `Invoke-WebRequest -Uri 'http://127.0.0.1:8000/api/products?page=1&per_page=1' -Method Get -UseBasicParsing -TimeoutSec 6` | HTTP 200; response had `current_page`, `per_page`, `total`, `last_page`; one Product; first Product `id` token was an unquoted JSON number. | Verified runtime sample |
| `Invoke-WebRequest -Uri 'http://127.0.0.1:8000/api/me' -Method Get -UseBasicParsing -TimeoutSec 6` | Executed twice without credentials. Both responses were HTTP 500, `error.code=INTERNAL_ERROR`, message `The request could not be completed.` Expected unauthenticated behavior is 401. | Attempt Failed for expected guest response; confirmed current integration blocker |
| Read-only `php artisan tinker --execute=...` role-count query (exact command shown below) | Output counts: Admin 1; Manager 0; Staff 0; Viewer 0; Customer 0. No identifiers were selected or printed. | Verified local database counts |

The account-count command was executed as:

```powershell
Set-Location 'C:\Users\kenho\Documents\VSCFile\StockFlow\backend'; php artisan tinker --execute='foreach ([''Admin'', ''Manager'', ''Staff'', ''Viewer'', ''Customer''] as $name) { $role = App\Models\Role::query()->where(''role_name'', $name)->first(); echo $name . ''='' . ($role ? $role->users()->count() : ''role_missing'') . PHP_EOL; }'
```

No Laravel or Vite startup command was run; both services were already responding. MySQL was not started. No browser automation, login, or session mutation was performed.

## 6. Test Account Readiness

| Context | Test fixture availability | Configured local DB account | Browser-verified account |
|---|---|---|---|
| Admin | Supported by Product/role tests. Product test setup creates role records and its helper can attach a user to a role. | 1 user currently assigned. Credentials and login validity not checked. | Not Verified |
| Manager | Supported by Product/role tests. | 0 users currently assigned. | Not Verified |
| Staff | Supported by Product/role tests. | 0 users currently assigned. | Not Verified |
| Viewer | Supported by Product/role tests. | 0 users currently assigned. | Not Verified |
| Customer | Supported by Product/auth tests. | 0 users currently assigned. | Not Verified |
| Visitor | No account required; public endpoints are available. | Not applicable. | Browser catalogue access Not Verified |

Evidence: `backend/tests/Feature/ProductApiTest.php` creates role rows in `beforeEach` and defines a helper that creates test users; `AuthenticationEndpointsTest.php` creates temporary users inside a database transaction. These are fixtures, not proof of usable browser credentials. The read-only count query used the configured local `stockflow` database and did not reveal account identifiers.

## 7. BIGINT Product ID Assessment

| Layer | Finding | Status |
|---|---|---|
| Backend schema | Product migration uses `$table->id()`, a MySQL unsigned BIGINT key. | Verified static |
| Backend resource | `ProductResource` places `$this->getKey()` directly into the response `id` field without string conversion. | Verified static |
| Live JSON | The current public Product list response contained an unquoted numeric `id`. | Verified runtime for the returned record |
| Frontend type | `productTypes.ts` declares `ProductId = string`; Product service path parameters accept that alias and URL-encode the path component. | Verified static |
| Frontend runtime normalization | Service methods return the shared client's parsed JSON without converting Product IDs. | Verified static |
| List/detail navigation | No Product List or Product Detail UI route currently exists. | Verified static |
| Large-ID output | Existing Product tests cover malformed/out-of-range ID requests, but no inspected test verifies serialization of an ID above JavaScript's safe integer limit. The current live row is not evidence for large IDs. | Not Verified |

**Assessment:** Current wire behavior and Frontend declaration disagree for ordinary observed IDs (`number` versus `string`). JavaScript JSON parsing can also lose precision for large numeric identifiers. Do not claim arbitrary unsigned BIGINT IDs are safe end-to-end. Resolve and test the representation before implementing Product navigation; no type or serialization changes were made in this audit.

## 8. Regression Test Inventory

No test suite was run for this audit. Existing suites and relevant coverage include:

| Area | Existing coverage |
|---|---|
| Backend authentication/session | `AuthenticationEndpointsTest.php`: valid/invalid login, validation, current-user access and unauthenticated 401, logout and session invalidation. `CustomerRegistrationTest.php` covers registration and country/currency behavior. |
| Backend CORS/health | `CorsConfigurationTest.php` checks configured-origin preflight; `HealthEndpointTest.php` checks the health response. |
| Frontend auth/CSRF | `authApi.test.mjs` covers CSRF initialization/token handling, credentials, API methods, and error mapping. `authContext.test.mjs` covers initial session restoration, 401, network/server failures, login/logout. `protectedRoutes.test.mjs` covers role and redirect behavior. |
| Category | Backend `CategoryApiTest.php` and `CategoryAuthorizationTest.php`; Frontend `categoryApi.test.mjs` and `categoryList.test.mjs` cover service calls, list, management, errors, lifecycle, and unmount behavior. |
| Product/catalogue/detail | Backend `ProductApiTest.php` covers public/customer visibility, role-based fields, API detail, pagination, mutations, inventory availability, and Price visibility. Frontend `productApi.test.mjs` covers mocked Product service requests only; no Product UI or route tests exist. |
| Product Pricing | Backend Product Price cases are included in `ProductApiTest.php`; `ProductPriceConcurrencyTest.php` and process worker tests cover concurrency. No Frontend price-management service/UI tests exist, and price management is out of this audit's implementation scope. |
| Role rules | Backend `RoleAbilityMapTest.php` and `RoleSetRulesTest.php`; Frontend role helpers and protected routes have unit tests. |

Safe commands for a subsequent integration test pass (not run here):

```powershell
# Frontend, from frontend\
npm test

# Backend, from backend\; TestCase enforces MySQL stockflow_test.
php artisan test tests/Feature/HealthEndpointTest.php
php artisan test tests/Feature/CorsConfigurationTest.php
php artisan test tests/Feature/AuthenticationEndpointsTest.php
php artisan test tests/Feature/CategoryApiTest.php
php artisan test tests/Feature/CategoryAuthorizationTest.php
php artisan test tests/Feature/ProductApiTest.php --filter="visitors and customers only see eligible active catalogue products"
php artisan test tests/Feature/ProductApiTest.php --filter="public details apply category and currency visibility and exact field allowlists"
php artisan test tests/Feature/ProductApiTest.php --filter="pagination enforces default and maximum sizes with ascending ids"
```

Run Backend tests only with the guarded test configuration and database. Do not bypass `Tests\TestCase`; avoid migration/schema probes unless their required MySQL privileges are confirmed. The full Backend suite was intentionally not run.

## 9. Confirmed Blockers and Unknowns

### Confirmed blocker

- **Authentication bootstrap currently fails at the API boundary.** Status: Attempt Failed (expected guest 401, observed 500 twice). Evidence: live `GET /api/me` response was sanitized `INTERNAL_ERROR`; `AuthContext.refreshUser()` treats non-401 errors as errors without changing its initial `loading` status, while `AppRouter` keeps rendering `AuthStatusView` during loading. That view displays a session-check error and retry button, but does not proceed to login or another route. This blocks reliable unauthenticated session restoration and subsequent login/browser integration in the current runtime. The cause of the 500 is unknown; inspect server-side diagnostics without exposing secrets before retesting.

### Confirmed limitation

- **Product ID representation mismatch.** Status: Verified. Live JSON emitted a numeric ID, while the Frontend alias is `string` and the service does no conversion. This blocks a claim of large-BIGINT-safe Product navigation, but not the observed small-ID public list request. Resolve with an explicit Backend/Frontend contract decision before Product detail routing.

### Unknown / not verified

- Browser-level React rendering, login, session persistence, CSRF submission, credentialed CORS behavior, cookie attributes, and role-specific browser access.
- Whether a configured Admin account has a valid password; no Manager, Staff, Viewer, or Customer account is currently assigned in the local database. No credentials were attempted.
- Effective Laravel cached configuration and runtime Sanctum stateful-domain matching.
- Product IDs above JavaScript's safe integer range and their actual wire representation.
- Direct MySQL authentication was not attempted; only TCP reachability and a successful API Product query were observed.

## 10. Recommended T2–T5 Testing Order

1. **T2 — Resolve auth bootstrap readiness:** investigate the current sanitized `/api/me` 500 using safe server diagnostics, restore expected guest 401 behavior, then verify the unauthenticated state and app routing in a browser.
2. **T3 — Verify browser session/CSRF/CORS:** with an approved test account, exercise CSRF initialization, login, refresh, protected navigation, and logout in a browser. Do not infer this from successful preflight alone.
3. **T4 — Verify Category integration:** test list and lifecycle behavior for read-only and management roles, including browser-visible error states and session handling.
4. **T5 — Verify Product/catalogue integration:** decide and test the Product ID wire type before list-to-detail navigation; then test Visitor, Customer, internal-role visibility, pagination, Price and availability integration, and authorized mutations. No Product UI is present yet, so these checks require implementation before browser testing.

## 11. Final Readiness Assessment

**Not Ready — Confirmed Blockers Identified.**

This assessment is based on direct runtime evidence: the services responded, but unauthenticated `/api/me` returned HTTP 500 rather than 401. The 500 is a current blocker for authentication/session integration. Product ID serialization is also inconsistent with the Frontend type and leaves large-ID safety unverified. Browser integration remains Not Verified and is not independently classified as a blocker.

No remediation was attempted. No services were started, no login or mutation request was sent, no migrations or tests were run, and no database records were created or modified.
