# StockFlow Implementation Status

**Review date:** 2026-12-26 (Week 7 Final Closeout)

The following status labels describe implementation state, not full-suite or
production-readiness certification. Evidence is drawn from current repository
source code, migrations (`27` files), routes, tests, and accepted Week 3,
Week 4, Week 5, Week 6, and Week 7 review/acceptance records.

| Module | Status | Current implementation, evidence and gaps |
| --- | --- | --- |
| Authentication, Customer Registration & Account Country | **Implemented & Accepted** | Sanctum cookie/CSRF session routes (`POST /api/register`, `POST /api/login`, `GET /api/me`, `POST /api/logout`), Customer assignment, country/currency mapping (`MY` → `MYR`, `SG` → `SGD`, `US` → `USD`), atomic `PATCH /api/me/account-country` with required target-country `default_address_id` and automatic cart clearing on currency change, application-level rate limiting (`5/min` failed `email + IP` + `20/min` IP on login; `5/min` IP on register; `429 TOO_MANY_REQUESTS` with `Retry-After`), and registration password policy (`min:12` chars, max `72` UTF-8 bytes). React `/login`, `/register`, and `/account` UI implemented. |
| Role Assignment, Authorization & First Admin CLI | **Implemented & Accepted** | Role-set replacement (`PUT /api/users/{userId}/roles`) with Admin Role Row Mutex, class-level `can:replaceRoles,User` anti-enumeration, `RoleAbilityMap`, `RoleSetRules`, Policies (`UserPolicy`, `CategoryPolicy`, `ProductPolicy`, `InventoryPolicy`, `OrderPolicy`, `SavedAddressPolicy`, `CartPolicy`, `PaymentAttemptPolicy`), ownership checks, role-aware resource filtering, and official First Admin provisioning CLI (`php artisan stockflow:create-first-admin --password-stdin`). |
| Category Management | **Implemented & Accepted** | Backend list/detail, create/update (body-only `validationData()`), archive/reactivate, N+1-free `CategoryResource`, plus React management UI (`/categories`). |
| Product Management & Product Images | **Implemented & Accepted** | Backend list/detail (strict query allow-list, N+1-free `ProductResource`), create/update (body-only `validationData()`, immutable SKU, decimal-string BIGINT IDs), archive/reactivate, and **Product Image Management** (`POST /api/products/{product}/image`, `DELETE /api/products/{product}/image`, `GET /api/products/{productId}/image`): `finfo` + `getimagesize()` dual validation (JPEG/PNG/WebP only, SVG rejected, 2 MB app limit / 3 MB Nginx `413` JSON, 1×1–4096×4096), private `product_images` disk with UUID v4 keys, partial-write & rollback cleanup, `DB::afterCommit()` old-file deletion, and `Cache-Control: private, no-store` + `X-Content-Type-Options: nosniff`. Full React CRUD & image upload/display UI implemented (including binary-header MIME match validation). |
| Product Pricing | **Implemented & Accepted** | `GET/PUT` currency prices (`MYR`, `SGD`, `USD`), exact decimal strings, atomic `price_version` increments on Selling Price changes, and React pricing UI (`/products/:productId/prices`). |
| Customer Catalogue | **Implemented & Accepted** | Active Product/Category and account-currency filtering, role-specific fields, read-only `IN_STOCK`/`OUT_OF_STOCK` availability, private Product Image display with fallback, and React catalogue UI (`/products`, `/products/:productId`). |
| Inventory Read/Write, History & Manual Reversal | **Implemented & Accepted** | `GET /api/inventory`, `GET /api/inventory/{productId}`, `POST /api/inventory/{productId}/stock-in`, `POST /api/inventory/{productId}/stock-out`, `POST /api/inventory/{productId}/adjustments`, `GET /api/inventory/transactions`, and `POST /api/inventory/transactions/{transactionId}/reverse` (`Admin`/`Manager` for adjustments & manual reversals; `Staff` added for `stock-in`/`stock-out`). Row locking, `INV-YYYYMMDD-NNNNNN` references, idempotency replay/conflict, and immutable audit ledger. Full React Inventory UI (`/inventory`, `/inventory/:productId`, `/inventory/transactions`). |
| Saved Shipping Addresses | **Implemented & Accepted** | Customer-owned CRUD + default designation (`GET/POST /api/saved-addresses`, `PUT/DELETE /api/saved-addresses/{addressId}`, `PATCH /api/saved-addresses/{addressId}/default`), `default_user_id` unique constraint, default-deletion guard, and React UI on `/account`. |
| Shopping Cart & Atomic Checkout | **Implemented & Accepted** | Customer-owned Active Cart (`GET /api/cart`, `POST/PATCH/DELETE /api/cart/items*`) with `1`–`999` limits and eligibility `reason` (`PRODUCT_ARCHIVED`, `CATEGORY_ARCHIVED`, `PRICE_UNAVAILABLE`, `OUT_OF_STOCK`, `null`), plus atomic `POST /api/orders/checkout` with deterministic `products`/`inventories` ascending locks, `Sales Deduction`, immutable item/address snapshots, `409 PRICE_CHANGED` replay, permanent `checkout_idempotency` persistence (`outcome_status`, `http_status`, `response_payload`), and multi-process MySQL concurrency tests. Full React `/cart` and `/checkout` UI. |
| Order Management, Cancellation & Staff Fulfilment | **Implemented & Accepted** | Role-aware `GET /api/orders`, `GET /api/orders/{orderId}`, `PATCH /api/orders/{orderId}/status` (`Pending → Processing → Completed`), `POST /api/orders/{orderId}/cancel` (atomic `Cancellation Restoration`, unconfirmed Pending Payment Attempt failure with `order_cancelled`, rejection while qualifying `success_confirmed_at` awaits finalization), and `GET /api/staff/orders/{orderId}/fulfilment` (packing slip without financial totals). Full React `/orders`, `/orders/:orderId`, and `/staff/orders/:orderId/fulfilment` UI. |
| Payment Simulation, Two-Phase Recovery & 24-Hour Expiry | **Implemented & Accepted** | Simulated payment endpoints (`GET/POST /api/orders/{orderId}/payments`, `simulate-success`, `simulate-failure`) with `card`/`bank_transfer`/`e_wallet` methods, two-phase confirmation (`200` finalized / `202` pending finalization), strict `success_confirmed_at < payment_deadline` boundary, and scheduled Artisan commands (`stockflow:recover-payment-finalizations --limit=50`, `stockflow:expire-unpaid-orders --limit=50`) running every minute with overlap locks. React `OrderPaymentsPanel` integrated on `/orders/:orderId`. **Simulated only — no real payment gateway.** |
| Health, Readiness & Trusted Proxies | **Implemented & Accepted** | Liveness (`GET /up`), minimal public readiness (`GET /api/ready` checking MySQL `SELECT 1` + writable private `product_images` disk, returning only `200 {"status":"ready"}` or `503 {"status":"unavailable"}`), HTTP `413 PAYLOAD_TOO_LARGE` JSON handling, and environment-driven `TRUSTED_PROXIES` rejecting wildcards (`*`, `0.0.0.0/0`, `::/0`). |
| Docker Packaging, Backup/Restore & Local Demo (`stockflow-demo`) | **Implemented & Accepted (WP-6.4–WP-6.11)** | 4-service same-origin Docker Compose architecture (`web` Nginx + pinned `node:24.11.0-alpine` build, `app` PHP 8.4-FPM non-root `www-data`, `scheduler`, `db` MySQL 8.4) with loopback-only `web` (`127.0.0.1:8080`), zero host ports on `app`/`scheduler`/`db`, coordinated backup (`scripts/backup.sh`), isolated disposable restore drill (`scripts/restore-drill.md`), one-command zero-cost Local Docker Demo (`scripts/demo-{up,down,init}.ps1` at `http://localhost:8080`, SID-locked credentials outside repo, Compose preflight + live inspect checks, 40/40 reconciled WP-6.9 acceptance checks), and portfolio/interview guides (`docs/DEMO_GUIDE.md`, `docs/INTERVIEW_DEMO_GUIDE.md`, `docs/WP_6_9_DEMO_ACCEPTANCE.md`). |
| Optional Cloudflare Quick Tunnel (`WP-6.8`) | **Prepared (Not Launched)** | `scripts/demo-tunnel-up.ps1` implemented and verified (PowerShell 5.1 AST + mock-binary guard tests confirming strict `127.0.0.1` validation, zero internal host ports, readiness check, security warning, and explicit `YES` confirmation). **Intentionally NOT launched live** (no public URL created). |
| Production VPS / Public Cloud Hosting | **Deferred (Out of Scope)** | Deployment target was formally revised to Zero-Cost Local Docker Demo (RM0). Production VPS provisioning, public TLS termination, real payment gateways, external monitoring, and formal load/penetration testing remain deferred. |

---

## Week 7 Summary (Commerce MVP, Product Images, Docker Packaging & Local Demo)

Full consolidated record: [WEEK_7_REVIEW.md](./WEEK_7_REVIEW.md).

- **Days 1–5 — Core Commerce MVP & Frontend Integration (`21509e4`, `1e563cf`):** Completed requirements/lock-ordering audit (`BR-01`–`BR-22`, `API-01`–`API-08`, `CORS-01`, `DOC-01`–`DOC-06`), Inventory write HTTP APIs (`stock-in`, `stock-out`, `adjustments`), atomic Account Country + Saved Addresses, Staff Fulfilment, Cart & Atomic Checkout with idempotency and multi-process concurrency verification, Payment Simulation with two-phase crash recovery and 24-hour expiry scheduler, `stockflow:create-first-admin`, full React MVP UI integration (including `D5-01` and `D5-02` remediations), and README overhaul.
- **WP-6.1 to WP-6.3 — Readiness, Trusted Proxies & Product Images (`f61030f`):** Implemented `GET /api/ready`, strict `TRUSTED_PROXIES`, JSON `413` handling, private Product Image backend (`finfo` + `getimagesize()`, UUID v4 storage, partial-write & `DB::afterCommit()` cleanup), and React Product Image upload/display integration with binary-header MIME validation.
- **WP-6.4 & WP-6.5 — Docker Packaging, Runtime Validation & Backup/Restore (`0707b8553c188317b09269d5f5cd0c0c9e59df64`, Accepted `PASS WITH MINOR FINDINGS`):** Built and runtime-validated the 4-service Docker architecture, pinned `node:24.11.0-alpine` (`WP65-F01`), verified live same-origin SPA/API, readiness, scheduler, coordinated backup (`scripts/backup.sh`), and disposable restore drill (`scripts/restore-drill.md`, with `WP65-F02` `-e XDG_CONFIG_HOME=/tmp` requirement incorporated and addressed). Accepted remaining WP-6.5 minor findings: `WP65-F03` (Windows Git Bash `cygpath -w` required when `/tmp/...` is combined with `MSYS_NO_PATHCONV=1`), `WP65-F04` (harmless duplicate `X-Content-Type-Options: nosniff` header from Laravel and Nginx on Product Image responses), and pre-existing frontend npm lockfile issue (`@emnapi/wasi-threads@2.2.0` marked extraneous, with two pre-existing `npm audit` advisories).
- **WP-6.6 to WP-6.11 — Zero-Cost Local Docker Demo, Acceptance & Portfolio Closeout (`b575620ab4774cca6d5d553141ec5bd16b86c6ce`, Accepted):** Delivered isolated `stockflow-demo` local stack (`http://localhost:8080`), hardened `scripts/demo-up.ps1` (pre-start Compose binding preflight + post-start `docker inspect` + non-destructive `stop web`), `scripts/demo-down.ps1`, `scripts/demo-init.ps1` (SID-only directory & file ACL verification before reading/writing credentials + exact role, Order #3 restoration, and inventory stock completeness checks), optional `scripts/demo-tunnel-up.ps1` (strict `127.0.0.1` guard; **not launched live**), reconciled 40/40 WP-6.9 acceptance matrix ([WP_6_9_DEMO_ACCEPTANCE.md](./WP_6_9_DEMO_ACCEPTANCE.md)), [DEMO_GUIDE.md](./DEMO_GUIDE.md), [INTERVIEW_DEMO_GUIDE.md](./INTERVIEW_DEMO_GUIDE.md), and updated [README.md](../README.md).
- **Known Limitations Preserved:** `ProductApiTest.php` MySQL `1044` `CREATE TEMPORARY TABLE` privilege limitation under `stockflow_test_user` remains unchanged; VPS/public hosting remains deferred; Cloudflare Quick Tunnel was not launched live; payments remain simulated.

---

## Week 6 Summary (Code Review, Security Hardening & Stabilization)

Full consolidated record: [WEEK_6_REVIEW.md](./WEEK_6_REVIEW.md).

- **Day 1 — Baseline & Week 5 Closeout:** Verified repository baseline at `main` / `1be2ced`, confirmed Week 5 closeout alignment, and identified the `CustomerRegistrationTest.php:13` duplicate-role setup defect, `InventoryTransactionModelTest.php` Pint formatting items, and Week 5 Stage 5 acceptance-wording lag.
- **Day 2 — Code Review:** Audited all backend and frontend modules (`CR-B01`–`CR-B07`, `CR-F01`–`CR-F05`), identifying confirmed defects in `ProductController::index()` query validation, `CategoryResource`/`ProductResource` N+1 role queries, `ReverseInventoryTransactionRequest` strict JSON object parsing, frontend stale-CSRF `419` recovery, and `AuthContext::refreshUser()` stale error state.
- **Day 3 — Security Review:** Audited authentication, session security, RBAC/IDOR, validation boundaries, CSRF, CORS, and error sanitization (`SEC-01`–`SEC-08`). Found zero Critical vulnerabilities, zero SQL injection vectors, zero mass-assignment flaws, and zero cross-customer Order IDORs.
- **Day 4 — Approved Remediation:** Implemented all approved backend functional fixes (`CR-B03`–`CR-B07`), backend security hardening (`SEC-01` login/registration rate limiting & `429` contract, `SEC-02` `12`-char / `72`-byte UTF-8 registration password policy, `SEC-04` `PUT /api/users/{userId}/roles` anti-enumeration, `SEC-05` body-only `validationData()` isolation across Week 3–4 mutation requests, `SEC-08` disallowed-origin CORS and `APP_DEBUG=false` `500 INTERNAL_ERROR` sanitization tests), and frontend fixes (`CR-F03`/`SEC-07` forced CSRF refresh & single bounded `419` retry, `CR-F04` `AuthContext::refreshUser()` error clearing, `SEC-01` `LoginPage` `429`/`Retry-After` UI).
- **Day 5 — Final Regression & Closeout:**
  - **Backend (`stockflow_test` MySQL):** `php -l` passed (`158/158` files); `pint --test` passed on all `28` Day 4 PHP files (`0` issues across `app/`, `routes/`, `bootstrap/`, `config/`, `tests/`; `11` legacy Week 2 migration/seeder files intentionally untouched); 46-file Pest Unit+Feature suite passed (`790` passed, `0` failed, `5,730` assertions); `ProductApiTest.php` functional suite passed (`139` passed, `0` failed, `826` assertions) — **`929` executable backend tests passed, `0` failed, `6,556` assertions**; focused 7-file Day 4 security suite passed (`160` passed, `0` failed, `1,018` assertions).
  - **Frontend (Day 5 Baseline):** `npm test` passed (`170` passed, `0` failed, `0` skipped); `oxlint` (`0` warnings, `0` errors); `tsc -b` (`0` errors); `vite build` succeeded.
- **Post-Week 6 Stage 2 — Multi-Role Browser Verification & `S2-F01` Closure (Accepted with Documented Limitations, `2026-12-17`):**
  - **Live Browser Verification (`Chrome/159.0.8154.59`):** Verified all 7 identities (`Visitor`, `Admin`, `Manager`, `Staff`, `Viewer`, `Customer`, `Empty-role`), cross-origin CORS/preflights, and live `SEC-01` (`429` + `Retry-After` UI), `SEC-04` (non-Admin role-assignment `403` anti-enumeration), `SEC-07` (stale-CSRF `419` refresh + single retry on login/logout), and `CR-F04` (`AuthContext` transient error recovery) with zero business-data mutations.
  - **`S2-F01` Remediation (Closed):** Fixed post-logout route-state carry-over in `ProtectedRoute.tsx` and defensive `/login`/`/unauthorized` rejection in `LoginPage.tsx` (leaving `AppLayout.tsx` untouched to preserve public-catalogue sign-out). Verified via focused tests (`33/33`), full frontend suite (`173/173` passed, `0` lint warnings/errors, `0` type errors, clean build), and live Chrome Scenarios A (`Manager /products/1/prices → Logout → Staff → /`) and B (`Manager /unauthorized → Logout → Customer → /`) on `2026-12-17`.
  - **Documented Stage 2 Limitations:** Inventory and Order tables were empty (related authorization and resource-filtering behaviour is covered by automated tests). Staff/Viewer SKU visibility remains an open requirements decision, `S2-F02` remains informational/unfixed, and business-data mutations and unimplemented React screens remain outside Stage 2 scope.

---

## Week 5 Summary (Inventory & Order Backend)

- **Day 1 — Inventory Foundation:** Implemented `Inventory` model and `Product::inventory()` relationship, `InventoryPolicy`, `InventoryResource`, `InventoryController` (`index`, `show`), and Sanctum/policy-guarded `GET /api/inventory` and `GET /api/inventory/{productId}`.
- **Day 2 — Stock Adjustment:** Implemented immutable `InventoryTransaction` model and relationships, `StockAdjustmentRequest` contract (with `TrimStrings` exclusion for `idempotency_key` and canonical BIGINT validation), `StockAdjustmentCalculator`, `StockAdjustmentService` (Product → Inventory locking, first-time Inventory creation on positive adjustments, `INV-YYYYMMDD-NNNNNN` reference generation, idempotent replay/conflict), and multi-process MySQL concurrency tests. Production HTTP route intentionally left unregistered.
- **Day 3 — Transaction History & Manual Reversal:** Implemented `GET /api/inventory/transactions` (`InventoryTransactionHistoryRequest`, `InventoryTransactionResource`) and `POST /api/inventory/transactions/{transactionId}/reverse` (`ReverseInventoryTransactionRequest`, `ManualReversalCalculator`, `ManualReversalService`, `InventoryPolicy::reverseManual`, HTTP error mappings, and multi-process concurrency tests).
- **Day 4 — Order Processing & Cancellation:** Completed Order Domain Audit, implemented `Order` / `OrderItem` / `OrderAddressSnapshot` models and `OrderPolicy`, read-only `GET /api/orders` and `GET /api/orders/{orderId}` (Customer DB scoping, Viewer/Staff field restrictions), `PATCH /api/orders/{orderId}/status` (`OrderStatusTransitionCalculator`, `OrderStatusTransitionService`), and `POST /api/orders/{orderId}/cancel` (`CancellationRestorationCalculator`, `InventoryCancellationRestorationService`, `OrderCancellationService`, atomic restoration, and multi-process concurrency tests).
- **Day 5 — Integration, Defect Remediation, Concurrency, Authorization & Documentation:**

| Stage                                        | Status   | Primary Evidence / Report                                                                                                                                               |
| -------------------------------------------- | -------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Stage 1 — Integration Audit                  | Accepted | [WEEK_5_REVIEW.md](./WEEK_5_REVIEW.md) (Day 5 Stage 1 summary)                                                                                                          |
| Stage 2A — Confirmed Defect Remediation      | Accepted | [WEEK_5_REVIEW.md](./WEEK_5_REVIEW.md) (Day 5 Stage 2A summary)                                                                                                         |
| Stage 2B — Cross-Module Integration Testing  | Accepted | `backend/tests/Feature/InventoryOrderCrossModuleIntegrationTest.php`, [WEEK_5_REVIEW.md](./WEEK_5_REVIEW.md)                                                            |
| Stage 3 — Concurrency & Failure-Path Testing | Accepted | `backend/tests/Feature/InventoryOrderCrossModuleConcurrencyTest.php`, `backend/tests/Feature/InventoryOrderFailurePathTest.php`, [WEEK_5_REVIEW.md](./WEEK_5_REVIEW.md) |
| Stage 4 — Authorization & Regression         | Accepted | `backend/tests/Feature/InventoryOrderAuthorizationRegressionTest.php`, [WEEK_5_REVIEW.md](./WEEK_5_REVIEW.md)                                                           |
| Stage 5 — Documentation                      | Accepted | [WEEK_5_REVIEW.md](./WEEK_5_REVIEW.md)                                                                                                                                  |

### Week 5 Day 5 Verification Evidence (Guarded MySQL `stockflow_test`)

Each reported test result belongs to its specific stage run (counts are **not**
cumulative across stages):

- **Stage 2A (Defect Remediation D-1–D-4, reported by Antigravity):**
  - Focused Stage 2A suite (6 files): `125` passed, `0` failed, `0` skipped (`894` assertions).
  - Combined Inventory / Order / Category / Role regression (31 files): `670` passed, `0` failed, `0` skipped (`4,547` assertions).
- **Stage 2B (Cross-Module HTTP Integration INT-01–INT-05, reported by Antigravity):**
  - Focused Stage 2B integration suite (`InventoryOrderCrossModuleIntegrationTest.php`): `6` passed, `0` failed, `0` skipped (`176` assertions).
  - Combined Inventory / Order / Category / Role regression (32 files): `676` passed, `0` failed, `0` skipped (`4,723` assertions).
- **Stage 3 (Cross-Module Concurrency CON-01–CON-04 & Failure Paths FAIL-01–FAIL-03, reported by Antigravity):**
  - Focused failure-path suite (`InventoryOrderFailurePathTest.php`): `5` passed, `0` failed, `0` skipped (`48` assertions).
  - Focused independent-process concurrency suite (`InventoryOrderCrossModuleConcurrencyTest.php`): `6` passed, `0` failed, `0` skipped (`102` assertions).
  - Combined Inventory / Order / Category / Role regression (34 files): `687` passed, `0` failed, `0` skipped (`4,872` assertions).
- **Stage 4 (Authorization & Regression Audit, reported by Antigravity):**
  - New cross-module authorization test file (`InventoryOrderAuthorizationRegressionTest.php`): `12` passed, `0` failed, `0` skipped (`186` assertions).
  - Focused authorization suite (11 files): `327` passed, `0` failed, `0` skipped (`2,546` assertions).
  - Combined Inventory / Order / Category / Role regression (35 files): `699` passed, `0` failed, `0` skipped (`5,058` assertions).

### Known Backend Test Environment Limitation

- `backend/tests/Feature/ProductApiTest.php` retains pre-existing MySQL error
  `1044` failures on 5 test declarations (9 dataset cases) that execute
  `CREATE TEMPORARY TABLE` probes under `stockflow_test_user`. Database grants
  and `TestCase.php` safeguards have not been altered, and SQLite is never used.
  Accordingly, **the entire backend test suite is not claimed to be green**
  while this environment limitation remains.

---

## Historical Week 4 verification and limitations

- [Week 4 closeout review](./WEEK_4_REVIEW.md) summarizes Week 4
  implementation, Product ID correction, selected test results, and remaining
  limitations.
- Historical Week 4 selected runs (T3: 130 tests / 784 assertions; T4: 50
  Backend Category/RBAC, 10 Backend auth, 32 Frontend Category, 21 Frontend
  auth; T5: 136 Product API cases / 783 assertions excluding schema probes, 81
  Frontend Product tests) were selected and overlapping runs, not a full-suite
  result.
- Browser-level verification remains partial: Visitor and Admin browser flows
  and session restoration after refresh were Developer-confirmed manually;
  Customer, Manager, Staff, and Viewer browser flows remain unverified.

## Historical Week 3 verification and limitations

- Historical Week 3 selected runs (D7 functional: 223 tests / 1,304 assertions;
  D7 integration: 227 tests / 1,371 assertions, with concurrent Price creation
  blocked in D7) were selected runs rather than a full suite.
- SKU migration/rollback-preflight probes encountered the same MySQL error 1044
  (`CREATE TEMPORARY TABLE` privilege) documented above.
- No production load test or formal external security audit has been performed.
  Application-level login and registration rate limiting was implemented in Week 6;
  production session, cache, and deployment hardening remains a pre-production requirement.
