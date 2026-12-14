# StockFlow — Week 5 Review

## Inventory Management & Order Processing Backend

**Review date:** 2026-12-12  
**Scope:** Consolidated record of Week 5 backend development (Days 1–5), cross-module integration, defect remediation, concurrency and failure-path verification, authorization regression testing, and documentation synchronization.  
**Supersedes:** Previous Week 5 day-level and stage-level review documents (`WEEK_5_Day_3_Task_1_Review.md`, `WEEK_5_Day_3_Task_3_Review.md`, `WEEK_5_DAY_4_STEP_1_ORDER_DOMAIN_AUDIT.md`, `WEEK_5_DAY_5_STAGE_1_INTEGRATION_AUDIT.md`, `WEEK_5_DAY_5_STAGE_2A_REVIEW.md`, `WEEK_5_DAY_5_STAGE_4_AUTHORIZATION_REGRESSION_REVIEW.md`, and `WEEK_5_DAY_5_STAGE_5_DOCUMENTATION_REVIEW.md`).

---

## 1. Week 5 Overview

### Objectives and Scope

Week 5 delivered the backend foundation and core workflows for **Inventory Management** and **Order Processing & Fulfilment** on top of StockFlow's existing Laravel 13 / PHP 8.4 / MySQL 8.4 modular monolith, using the already-migrated database schema without altering migrations or breaking Week 3–4 functionality.

### Main Development Outcomes

- **Inventory Management Backend (Days 1–3):** Read-only Inventory list/detail APIs, immutable `InventoryTransaction` audit ledger, `INV-YYYYMMDD-NNNNNN` reference generator, transactional `StockAdjustmentService`, read-only Transaction History API with filtering and UTC date bounds, and atomic Manual Transaction Reversal API with idempotency.
- **Order Processing & Cancellation Backend (Day 4):** `Order`, `OrderItem`, and `OrderAddressSnapshot` Eloquent models, `OrderPolicy`, role-aware Order list/detail APIs with SQL-level Customer ownership isolation and Viewer/Staff field restrictions, transactional Order Status Transitions (`Pending → Processing → Completed`), and atomic Order Cancellation with Inventory Cancellation Restoration.
- **Integration, Hardening & Verification (Day 5):** Full cross-module integration audit, remediation of 4 confirmed defects (`D-1`–`D-4`), HTTP-level cross-module integration tests (`INT-01`–`INT-05`), independent-process MySQL concurrency tests (`CON-01`–`CON-04`), deterministic rollback and fail-closed failure-path tests (`FAIL-01`–`FAIL-03`), comprehensive authorization regression testing, and project documentation synchronization.

### Backend-First Scope & Explicitly Excluded Features

Week 5 was strictly backend-focused and intentionally excluded:

- Production HTTP route registration for Stock Adjustment (`POST /api/inventory/{productId}/adjustments` remains service + test-harness only).
- Stock In and Stock Out HTTP endpoints.
- Cart and Checkout (Order creation).
- Payment Simulation and Payment Attempts.
- Saved Shipping Address management.
- 24-hour Order Payment Expiry scheduler.
- Inventory Management and Order Management React frontend screens.
- Database schema changes, migrations, or seeders.

---

## 2. Day-by-Day Development Summary

### Day 1 — Inventory Foundation

- Implemented `App\Models\Inventory` (mapped to `inventories`, `$timestamps = false`, integer `current_stock`, BIGINT-safe keys) and `Product::inventory(): HasOne`.
- Implemented `App\Policies\InventoryPolicy` (`viewAny`, `view`) backed by existing `RoleAbilityMap` ability `inventory.view`.
- Implemented `App\Http\Resources\InventoryResource` and `App\Http\Controllers\InventoryController` (`index`, `show`) with strict BIGINT Product ID resolution, archived-product visibility, unknown query-parameter rejection, and read-only guarantees (never creating missing Inventory rows).
- Registered `GET /api/inventory` and `GET /api/inventory/{productId}` under `auth:sanctum` and `can:viewAny,Inventory`.

### Day 2 — Stock Adjustment

- Implemented immutable `App\Models\InventoryTransaction` (`created_at` UTC microseconds, no `updated_at`) and relationships across `Inventory`, `InventoryTransaction`, and `User`.
- Defined and implemented `App\Http\Requests\StockAdjustmentRequest` (canonical positive unsigned BIGINT `productId`, strict JSON integer `quantity`, trimmed `reason`, verbatim ASCII `idempotency_key` with `TrimStrings` middleware exclusion in `bootstrap/app.php`) and `InventoryPolicy::adjust` (`inventory.adjust`).
- Implemented pure calculator `App\Support\StockAdjustmentCalculator` (`StockAdjustmentCalculation`, `InsufficientStockException`) and transactional `App\Services\StockAdjustmentService` with `App\Support\InventoryTransactionReferenceGenerator` (`INV-YYYYMMDD-NNNNNN`), `Product → Inventory` row locking, first-time Inventory creation on positive adjustments, idempotent replay/conflict handling, and independent-process MySQL concurrency tests.
- Intentionally left `POST /api/inventory/{productId}/adjustments` unregistered in `backend/routes/api.php` (validated via test-only route harness in `StockAdjustmentContractTest.php`).

### Day 3 — Transaction History & Reversal

- Designed and implemented read-only Transaction History API (`GET /api/inventory/transactions`, registered before `GET /api/inventory/{productId}` to prevent route shadowing) with `InventoryTransactionHistoryRequest`, `InventoryTransactionResource`, 8 optional AND-combined query filters, UTC calendar day bounds, `created_at DESC, id DESC` ordering, and N+1-free eager loading.
- Designed and implemented Manual Transaction Reversal (`POST /api/inventory/transactions/{transactionId}/reverse`) with `ReverseInventoryTransactionRequest` (JSON-bag isolated `reason` and verbatim `idempotency_key`), `InventoryPolicy::reverseManual` (`inventory.reverse_manual`), `ManualReversalCalculator`, `ManualReversalService`, domain exception-to-HTTP error mappings in `bootstrap/app.php`, and independent-process MySQL concurrency tests.

### Day 4 — Order Processing & Cancellation

- Completed read-only Order Domain Audit against migrations `000013`–`000015` and `000017` (confirming no migration changes were needed; recording that `orders.updated_at` exists in migration and `orders.order_status` / `orders.payment_status` are validated in application code; resolving Order Cancellation HTTP method as `POST /api/orders/{orderId}/cancel`).
- Implemented `Order`, `OrderItem`, and `OrderAddressSnapshot` Eloquent models, cross-model relationships (`User`, `Product`, `InventoryTransaction`), and `OrderPolicy`.
- Implemented read-only Order Query API (`GET /api/orders`, `GET /api/orders/{orderId}`) with `OrderIndexRequest`, `OrderShowRequest`, SQL-level Customer scoping, role-aware eager loading, and `OrderResource` / `OrderItemResource` / `OrderAddressSnapshotResource`.
- Implemented Order Status Transition workflow (`PATCH /api/orders/{orderId}/status`) via `OrderStatusTransitionCalculator`, `OrderStatusTransitionService`, and `OrderStatusTransitionRequest`, plus multi-process concurrency tests.
- Implemented atomic Order Cancellation & Inventory Restoration (`POST /api/orders/{orderId}/cancel`) via `CancellationRestorationCalculator`, `InventoryCancellationRestorationService`, `OrderCancellationService`, and `OrderCancellationRequest`, with HTTP error mappings and multi-process concurrency tests.

### Day 5 — Integration, Hardening & Regression

| Stage                                                      | Summary                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                        | Status                                         |
| ---------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------- |
| **Stage 1 — Integration Audit**                            | Read-only cross-module audit of Inventory & Order code, routes, lock ordering, and tests. Identified 4 confirmed defects (`D-1`–`D-4`) and cross-module integration/concurrency/failure-path test gaps.                                                                                                                                                                                                                                                                                                                                        | **Accepted**                                   |
| **Stage 2A — Confirmed Defect Remediation**                | Fixed all 4 confirmed defects: **D-1** (`StockAdjustmentService::matchesLogicalRequest()` now rejects `reversal_of_transaction_id !== null` or `restores_transaction_id !== null`), **D-2** (`StockAdjustmentCalculator` throws `StockCapacityExceededException` instead of generic `DomainException`), **D-3** (`StockAdjustmentRequest` enforces strict `stdClass` JSON object parsing and blocks query-string leakage), **D-4** (`StockAdjustmentService` Pint compliance + `$existingTransaction->setRelation('user', $actor)` on replay). | **Accepted**                                   |
| **Stage 2B — Cross-Module Integration Testing**            | Implemented HTTP-level cross-module tests `INT-01` through `INT-05` in `InventoryOrderCrossModuleIntegrationTest.php` covering Order Processing/Cancellation → Inventory Restoration → Transaction History → Customer Catalogue Availability (`OUT_OF_STOCK` → `IN_STOCK`) → Manual Reversal restrictions (`409 REVERSAL_NOT_ALLOWED`) → Multi-item cancellation isolation.                                                                                                                                                                    | **Accepted**                                   |
| **Stage 3 — Concurrency & Failure-Path Testing**           | Implemented independent-process MySQL concurrency tests `CON-01`–`CON-04` (`InventoryOrderCrossModuleConcurrencyTest.php` + `CrossModuleConcurrencyProcessWorkerTest.php`) with `INFORMATION_SCHEMA.PROCESSLIST` lock-wait verification and deterministic failure-path tests `FAIL-01`–`FAIL-03` (`InventoryOrderFailurePathTest.php`). Zero deadlocks and zero production defects discovered.                                                                                                                                                 | **Accepted**                                   |
| **Stage 4 — Authorization & Regression**                   | Audited full Inventory & Order authorization matrix, Customer ownership anti-enumeration, Viewer/Staff field restrictions, error sanitization, and service-level invocation boundaries. Added `InventoryOrderAuthorizationRegressionTest.php` (12 tests, 186 assertions) covering unexposed Stock Adjustment route, post-cancellation cross-module visibility, all-status cross-customer `404` non-disclosure, live DB role demotion, and 8-endpoint unauthenticated/invalid-role sweep.                                                       | **Accepted**                                   |
| **Stage 5 — Documentation Synchronization & Final Review** | Synchronized `API_DOCUMENTATION.md`, `IMPLEMENTATION_STATUS.md`, `SYSTEM_WORKFLOW.md`, `SYSTEM_ARCHITECTURE.md` (including Section 4 lock-ordering correction), and `MODULE_BREAKDOWN.md`; consolidated Week 5 review history into `docs/WEEK_5_REVIEW.md` and removed superseded day/stage review files.                                                                                                                                                                                                                                      | **Completed (pending final human acceptance)** |

---

## 3. Implemented Features

### Registered Production HTTP API Endpoints (Week 5)

| Module    | Endpoint                                                   | Controller / Service                                                                               | Status                      |
| --------- | ---------------------------------------------------------- | -------------------------------------------------------------------------------------------------- | --------------------------- |
| Inventory | `GET /api/inventory`                                       | `InventoryController::index`                                                                       | **Production Route Active** |
| Inventory | `GET /api/inventory/{productId}`                           | `InventoryController::show`                                                                        | **Production Route Active** |
| Inventory | `GET /api/inventory/transactions`                          | `InventoryController::transactions`                                                                | **Production Route Active** |
| Inventory | `POST /api/inventory/transactions/{transactionId}/reverse` | `InventoryController::reverse` → `ManualReversalService`                                           | **Production Route Active** |
| Order     | `GET /api/orders`                                          | `OrderController::index`                                                                           | **Production Route Active** |
| Order     | `GET /api/orders/{orderId}`                                | `OrderController::show`                                                                            | **Production Route Active** |
| Order     | `PATCH /api/orders/{orderId}/status`                       | `OrderController::updateStatus` → `OrderStatusTransitionService`                                   | **Production Route Active** |
| Order     | `POST /api/orders/{orderId}/cancel`                        | `OrderController::cancel` → `OrderCancellationService` + `InventoryCancellationRestorationService` | **Production Route Active** |

### Implemented Internal Domain Services (No Production HTTP Route)

- **`StockAdjustmentService`** (`App\Services\StockAdjustmentService`, `StockAdjustmentCalculator`, `StockAdjustmentRequest`, `InventoryPolicy::adjust`): Fully implemented and tested for signed adjustments, first-time Inventory creation on positive adjustments, reference generation, stock bounds, and idempotency. **`POST /api/inventory/{productId}/adjustments` is NOT registered in `backend/routes/api.php`**; direct HTTP requests fail (`404`/`405`) with zero DB mutation, and the request contract is verified via a test-only harness in `StockAdjustmentContractTest.php`.
- **`InventoryCancellationRestorationService`** (`App\Services\InventoryCancellationRestorationService`, `CancellationRestorationCalculator`): Internal Inventory-owned transactional service called exclusively by `OrderCancellationService::cancel()`. Has no HTTP route and throws `LogicException` if invoked outside an active database transaction.

### Cross-Module Consistency & Transaction Boundaries

- Order Cancellation (`OrderCancellationService`) and Inventory Restoration (`InventoryCancellationRestorationService`) execute inside one `DB::transaction(..., 3)` boundary. Any failure—including capacity overflow, mid-batch `INSERT` failure, anomalous pre-existing restoration, malformed source deduction, or `$order->save()` failure—rolls back all inventory balance increments, restoration inserts, and order status/metadata updates atomically.
- Restoring stock from `0` through `POST /api/orders/{orderId}/cancel` immediately updates `GET /api/inventory/{productId}`, surfaces the `Cancellation Restoration` in `GET /api/inventory/transactions`, and transitions Customer Catalogue `availability_status` from `OUT_OF_STOCK` to `IN_STOCK` on `GET /api/products` and `GET /api/products/{productId}` without read-time Inventory creation or mutation.

---

## 4. Business Rules & Technical Decisions

- **Role-Based Authorization (`RoleAbilityMap` & `RoleSetRules`):** Explicit code-defined grants with union semantics. Valid role sets are single canonical roles (`Admin`, `Manager`, `Staff`, `Viewer`, `Customer`) and `Admin + Manager`. Empty sets, duplicates, non-canonical roles, `Customer` paired with any internal role, and unapproved internal combinations (`Staff + Viewer`, `Manager + Staff`, etc.) yield `[]` (`403 FORBIDDEN`). Both policies read live DB roles on every check, and `OrderCancellationService` re-reads roles inside the transaction under lock.
- **Order Status Lifecycle:** Strict progression `Pending → Processing → Completed`, with `Cancelled` as a separate terminal state. `Pending → Processing` requires `payment_status === 'Paid'` (`409 ORDER_PAYMENT_NOT_PAID` otherwise). Skipped (`Pending → Completed`), backward, self, `Completed`, `Cancelled`, or cancel attempts on `PATCH /api/orders/{orderId}/status` return `409 INVALID_ORDER_STATUS_TRANSITION`.
- **Cancellation & Restoration Rules:**
  - `Admin`, `Manager`, `Admin + Manager`, and `Staff` may cancel `Pending` or `Processing` orders; `Customer` may cancel only their own `Pending` order (`409 ORDER_CANCELLATION_NOT_ALLOWED` on own `Processing`; `404 NOT_FOUND` on another customer's order in any state).
  - Mandatory trimmed non-empty `cancellation_reason` (max 500 chars); `cancelled_by` records the cancelling actor; `payment_status` is never modified and cancellation is not a refund.
  - Each `Sales Deduction` receives at most one `Cancellation Restoration` (`movement_direction = 'IN'`, `user_id = NULL`, `idempotency_key = NULL`, `reversal_of_transaction_id = NULL`, `restores_transaction_id` referencing the source deduction, `reason` copied from `cancellation_reason`), enforced by both application logic and MySQL `UNIQUE(restores_transaction_id)`.
- **Manual Reversal Rules:** Only `Stock In`, `Stock Out`, and `Stock Adjustment` are eligible; `Sales Deduction`, `Cancellation Restoration`, and existing reversals return `409 REVERSAL_NOT_ALLOWED`. At-most-once reversal (`409 ALREADY_REVERSED`), enforced by both application checks and MySQL `UNIQUE(reversal_of_transaction_id)`. Original transactions remain immutable.
- **Idempotency Behavior:** Manual Stock Adjustment and Manual Reversal require an ASCII `idempotency_key` (1–128 chars, preserved verbatim via `TrimStrings` exclusion, no leading/trailing whitespace or NUL bytes). Same key + matching logical request replays the committed transaction without mutating stock (HTTP `200` on reversal replay); same key + different payload or cross-operation key reuse (e.g., reusing a reversal key in `StockAdjustmentService`, fixed in D-1) throws `IdempotencyConflictException` (`409 IDEMPOTENCY_CONFLICT`). Rolled-back operations do not reserve keys.
- **Inventory Quantity Limits & Identifiers:**
  - Stock and transaction quantities are bounded to MySQL `INT UNSIGNED` (`0` to `4,294,967,295`; positive transactions `1` to `4,294,967,295`). Negative resulting stock throws `InsufficientStockException` (`409 INSUFFICIENT_STOCK`); overflow throws `StockCapacityExceededException` (`409 STOCK_CAPACITY_EXCEEDED`, aligned in D-2).
  - All unsigned `BIGINT` identifiers are validated as canonical positive decimal strings (`1`–`18446744073709551615`, no leading zeros, no PHP `int` coercion) and serialized as decimal strings. Monetary decimals use exact `DECIMAL(12,2)` strings; timestamps use UTC `Y-m-d\TH:i:s.u\Z`.
- **Transaction Reference Generation:** `InventoryTransactionReferenceGenerator` generates globally unique `INV-YYYYMMDD-NNNNNN` references without `COUNT(*) + 1`, with up to 10 retry attempts on `inventory_transactions_reference_number_unique` collisions.
- **Lock Ordering:**
  - **Implemented & tested for Week 5 Inventory and Order services:**
    `orders → inventory_transactions (ASC) → products (ASC) → inventories (ASC)`
    - `OrderCancellationService` + `InventoryCancellationRestorationService`: full hierarchy (`orders` → `Sales Deduction` rows `ASC` → unlocked `inventories` discovery read → `products ASC` → `inventories ASC`).
    - `ManualReversalService`: compatible subsequence (`inventory_transactions` → `products` → `inventories`).
    - `StockAdjustmentService`: compatible subsequence (`products` → `inventories`).
    - `OrderStatusTransitionService`: `orders` row only.
  - Targeted multi-process concurrency tests (Day 2, Day 3, Day 4, and Day 5 Stage 3) verified tested cross-module and opposite-order scenarios without deadlocks; these tests validate tested interleavings and are not a mathematical guarantee that every possible interleaving is deadlock-free.
  - **Still open for future workflows:** Lock-ordering decisions for unimplemented **Checkout**, **Payment Simulation**, and **Payment Expiry** workflows remain open and are not implied to have already adopted this lock order.
- **Recorded Audit Observations (Low Risk / Non-Blocking):**
  - `orders.updated_at` exists in migration `000013` (enabled on `Order` model) though omitted in earlier logical ERD diagrams; `orders.order_status` and `orders.payment_status` rely on application validation (no DB `CHECK` constraint).
  - Internal `whereIn`/`whereKey` string-ID lookups on `products`/`inventories` in `InventoryCancellationRestorationService`, `ManualReversalService`, and `StockAdjustmentService` are safe for IDs $\le 2^{53}$, with optional `CAST(? AS UNSIGNED)` hardening noted for theoretical IDs between $2^{53}+1$ and `18446744073709551615`.

---

## 5. Testing & Verification Summary

All figures below are **reported execution evidence** run against the guarded MySQL 8.4 `stockflow_test` database (`127.0.0.1:3307`, `APP_ENV=testing`, `TestCase.php` safeguards preserved, zero SQLite fallback). Each run's scope and counts are preserved by stage and are **not** combined cumulatively.

| Stage              | Suite / Command Scope                                                                                             | Passed | Failed | Skipped | Assertions | Duration | Static Checks                                      |
| ------------------ | ----------------------------------------------------------------------------------------------------------------- | -----: | -----: | ------: | ---------: | -------: | -------------------------------------------------- |
| **Day 5 Stage 2A** | Focused Stage 2A suite (6 files: `StockAdjustment*`, `ManualReversalService/Concurrency`)                         |    125 |      0 |       0 |        894 |    32.7s | `php -l` & `pint --test` passed (6 modified files) |
| **Day 5 Stage 2A** | Combined Inventory / Order / Category / Role regression (31 files)                                                |    670 |      0 |       0 |      4,547 |    87.2s | —                                                  |
| **Day 5 Stage 2B** | Focused cross-module integration (`InventoryOrderCrossModuleIntegrationTest.php`, `INT-01`–`INT-05`)              |      6 |      0 |       0 |        176 |     2.2s | `php -l` & `pint --test` passed                    |
| **Day 5 Stage 2B** | Combined Inventory / Order / Category / Role regression (32 files)                                                |    676 |      0 |       0 |      4,723 |    91.7s | —                                                  |
| **Day 5 Stage 3**  | Focused failure-path suite (`InventoryOrderFailurePathTest.php`, `FAIL-01`–`FAIL-03`)                             |      5 |      0 |       0 |         48 |     1.4s | `php -l` & `pint --test` passed (3 new files)      |
| **Day 5 Stage 3**  | Focused independent-process concurrency suite (`InventoryOrderCrossModuleConcurrencyTest.php`, `CON-01`–`CON-04`) |      6 |      0 |       0 |        102 |    23.9s | —                                                  |
| **Day 5 Stage 3**  | Combined Inventory / Order / Category / Role regression (34 files)                                                |    687 |      0 |       0 |      4,872 |   105.3s | —                                                  |
| **Day 5 Stage 4**  | New authorization regression suite (`InventoryOrderAuthorizationRegressionTest.php`)                              |     12 |      0 |       0 |        186 |     1.6s | `php -l` & `pint --test` passed                    |
| **Day 5 Stage 4**  | Focused authorization suite (11 files: Inventory, Order, Category, Role policies & APIs)                          |    327 |      0 |       0 |      2,546 |    22.4s | —                                                  |
| **Day 5 Stage 4**  | Combined Inventory / Order / Category / Role regression (35 files)                                                |    699 |      0 |       0 |      5,058 |    80.0s | —                                                  |

### Known Test Environment Limitation (`ProductApiTest.php`)

- `backend/tests/Feature/ProductApiTest.php` contains **5 test declarations (9 dataset cases)** that run `CREATE TEMPORARY TABLE` migration/SKU probes against `stockflow_test`.
- Under `stockflow_test_user`, MySQL rejects these probes with **error `1044`** (missing `CREATE TEMPORARY TABLE` privilege).
- No database privilege grants were altered, no `TestCase.php` database guard was weakened, and SQLite was not used as a fallback. Consequently, **the full backend test suite including `ProductApiTest.php` is not claimed to be green**.
- Standalone worker files (`StockAdjustmentProcessWorkerTest.php`, `ManualReversalProcessWorkerTest.php`, `OrderStatusTransitionProcessWorkerTest.php`, `OrderCancellationProcessWorkerTest.php`, `CrossModuleConcurrencyProcessWorkerTest.php`) are child-process harnesses invoked by the concurrency tests and intentionally skip only if executed directly without their worker payload environment variables.

---

## 6. Authorization Coverage

Verified in code and confirmed by Stage 4 focused authorization tests (`327` passed, `2,546` assertions):

- **Admin, Manager, and Admin + Manager:** Full access to Inventory reads, Transaction History, Manual Reversal, Order list/detail (including `items`, `sku_snapshot`, and `shipping_address`), Order status transitions (`Pending → Processing` when `Paid`, `Processing → Completed`), and Order cancellation (`Pending` or `Processing`).
- **Staff:** Allowed Inventory reads, Transaction History, Order list/detail (includes `items` with `sku_snapshot`; **strictly omits `shipping_address`** and executes zero `order_address_snapshots` queries), and Order cancellation (`Pending` or `Processing`). Denied (`403 FORBIDDEN`) Manual Reversal and Order status transitions.
- **Viewer:** Read-only access to Inventory reads, Transaction History, and basic Order summaries/details (**strictly omits `customer_id`, `cancelled_by`, `items`, `sku_snapshot`, and `shipping_address`**; executes zero item/address queries). Denied (`403 FORBIDDEN`) Manual Reversal, Order status transitions, and Order cancellation.
- **Customer:**
  - Denied (`403 FORBIDDEN`) all `/api/inventory*` endpoints and `PATCH /api/orders/{orderId}/status`.
  - Allowed `GET /api/orders` (SQL-scoped strictly to own `customer_id`), `GET /api/orders/{orderId}` (own order with `shipping_address`, **strictly omitting `sku_snapshot`**), and `POST /api/orders/{orderId}/cancel` (own `Pending` order only; own `Processing` returns `409 ORDER_CANCELLATION_NOT_ALLOWED`).
  - Targeting another Customer's order on `GET /api/orders/{orderId}` or `POST /api/orders/{orderId}/cancel` in _any_ lifecycle state (`Pending`, `Processing`, `Completed`, `Cancelled`) returns a byte-for-byte identical `404 NOT_FOUND` (`The requested order was not found.`), preventing resource or status enumeration.
- **Visitor / Unauthenticated & Invalid Role Sets:** All 8 protected Inventory and Order endpoints enforce `auth:sanctum` (`401 UNAUTHENTICATED`) and `can:...` (`403 FORBIDDEN` for unauthorized, empty, or unapproved role combinations) before FormRequest validation or database lookups. Live DB role demotion immediately revokes access on subsequent requests.
- **Service-Level Boundary:** Confirmed `POST /api/inventory/{productId}/adjustments` is not exposed to any role via production HTTP routing (`404`/`405`).

---

## 7. Known Limitations & Deferred Features

1. **Stock Adjustment production HTTP API route:** `StockAdjustmentService` is implemented and tested, but `POST /api/inventory/{productId}/adjustments` is not yet registered in `backend/routes/api.php`.
2. **Stock In / Stock Out APIs:** Not yet implemented.
3. **Cart and Checkout (Order Creation):** Migrations exist; Cart and Checkout workflows/APIs are not implemented.
4. **Payment Simulation & Payment Attempts:** Migrations exist; no Payment Attempt API or simulated payment flow implemented.
5. **Saved Shipping Addresses:** Migration exists; no Saved Address CRUD or default-address workflow implemented.
6. **24-hour Order Payment Expiry Scheduler:** Not implemented (clock source, batch size, and lock ordering remain open).
7. **First Admin Artisan Command:** Deferred.
8. **Image Upload & Storage Lifecycle:** Relative `image_reference` key exists; upload formats, sizes, and storage lifecycle remain open.
9. **Production Login Rate Limiting:** Not implemented; remains a pre-production requirement.
10. **Inventory & Order React Frontend Pages:** Week 4 React UI covers Auth, Categories, Products, Product Pricing, and Customer Catalogue only; Inventory Management and Order Management frontend screens are not implemented.
11. **Pre-existing `ProductApiTest.php` MySQL `1044` environment limitation:** 5 test declarations / 9 dataset cases fail under `stockflow_test_user` due to missing `CREATE TEMPORARY TABLE` privilege.
12. **Low-risk BIGINT `whereIn` precision note:** Optional future hardening to use `CAST(? AS UNSIGNED)` in internal `whereIn` queries for theoretical IDs $> 2^{53}$.

---

## 8. Documentation Changes

### Synchronized Project Documentation (Stage 5 & Consolidation)

- **`docs/API_DOCUMENTATION.md`:** Added verified Week 5 Inventory and Order endpoints, all 11 Week 5 `409` error codes, `TrimStrings` exception note, explicit non-exposure of `StockAdjustmentService`, role-aware `OrderResource` visibility, and the Inventory & Order authorization matrix; updated review link to `./WEEK_5_REVIEW.md`.
- **`docs/IMPLEMENTATION_STATUS.md`:** Updated module statuses for Week 5, added Week 5 Days 1–5 summary and Day 5 Stage 1–5 table, preserved per-stage verification figures and the `ProductApiTest.php` MySQL `1044` limitation, and updated review links to `./WEEK_5_REVIEW.md`.
- **`docs/SYSTEM_WORKFLOW.md`:** Updated current implemented backend workflows to Week 5, documented cross-module entity linkage and Week 5 lock ordering (explicitly noting concurrency tests do not mathematically guarantee deadlock freedom across all interleavings), and aligned Sections 8, 9, 10, and 12.
- **`docs/SYSTEM_ARCHITECTURE.md`:** Updated Section 2 implementation status, Section 4 Architecture Principles (`Preserve business consistency`) to accurately distinguish documented/tested Week 5 Inventory & Order lock ordering from open Checkout/Payment/Expiry lock-ordering decisions, and Section 6 consistency contract; updated review link to `./WEEK_5_REVIEW.md`.
- **`docs/MODULE_BREAKDOWN.md`:** Synchronized the top implementation-status callout with Week 4 + Week 5.
- **`docs/WEEK_5_REVIEW.md`:** Created as the single consolidated Week 5 review record, superseding the 7 prior day-level and stage-level Week 5 review files (which were individually verified and removed).

### Remaining Historical Documentation Issues (Preserved Transparently)

- **`docs/DATABASE_DESIGN.md` (pre-existing broken link):** Line 23 references `./WEEK_3_Day_5_Review.md`, which is absent from `docs/`. Left untouched as part of the historical Task 2.7 snapshot.
- **`docs/SYSTEM_DESIGN.md` (draft baseline):** Remains a Day 4 draft specification with historical Week 3 overview text and draft API examples; `docs/API_DOCUMENTATION.md` and `docs/IMPLEMENTATION_STATUS.md` are the authoritative current references.
- **Root `README.md`:** Outside Stage 5's `docs/` scope; left untouched.

---

## 9. Final Acceptance & Week 5 Status

| Work Package                                             | Status                                                                                  | Evidence Basis                                                                                                                                          |
| -------------------------------------------------------- | --------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Week 5 Day 1 — Inventory Foundation**                  | **Accepted**                                                                            | Implemented, audited in Stage 1, verified in Stage 4 regression (`699` passed / `5,058` assertions).                                                    |
| **Week 5 Day 2 — Stock Adjustment (Domain Service)**     | **Accepted**                                                                            | Implemented, hardened via Stage 2A (`D-1`–`D-4`), verified in Stage 3 concurrency and Stage 4 regression. Production HTTP route intentionally deferred. |
| **Week 5 Day 3 — Transaction History & Manual Reversal** | **Accepted**                                                                            | Implemented, audited in Stage 1, verified in Stage 2B, Stage 3 concurrency, and Stage 4 regression.                                                     |
| **Week 5 Day 4 — Order Processing & Cancellation**       | **Accepted**                                                                            | Implemented, audited in Stage 1, verified in Stage 2B, Stage 3 concurrency/failure-path, and Stage 4 regression.                                        |
| **Week 5 Day 5 Stage 1 — Integration Audit**             | **Accepted**                                                                            | Audit completed; all 4 confirmed defects remediated in Stage 2A.                                                                                        |
| **Week 5 Day 5 Stage 2A — Defect Remediation**           | **Accepted**                                                                            | `D-1`–`D-4` remediated and verified (`125` focused / `670` regression passed).                                                                          |
| **Week 5 Day 5 Stage 2B — Cross-Module Integration**     | **Accepted**                                                                            | `INT-01`–`INT-05` verified (`6` focused / `676` regression passed).                                                                                     |
| **Week 5 Day 5 Stage 3 — Concurrency & Failure Paths**   | **Accepted**                                                                            | `CON-01`–`CON-04` (`6` passed) & `FAIL-01`–`FAIL-03` (`5` passed) verified (`687` regression passed).                                                   |
| **Week 5 Day 5 Stage 4 — Authorization & Regression**    | **Accepted**                                                                            | Authorization audit completed; `327` focused auth & `699` combined regression passed; zero production defects.                                          |
| **Week 5 Day 5 Stage 5 — Documentation & Consolidation** | **Completed (pending final human acceptance)**                                          | Core docs synchronized, `SYSTEM_ARCHITECTURE.md` Section 4 corrected, `docs/WEEK_5_REVIEW.md` consolidated, and superseded review files cleaned up.     |
| **Overall Week 5**                                       | **Implementation & Testing Accepted; Final Documentation Consolidation Pending Review** | All Week 5 backend code and Stages 1–4 testing are accepted.                                                                                            |

---

## 10. Conclusion

Week 5 established a concurrency-safe, role-enforced, and thoroughly regression-tested **Inventory Management and Order Processing backend** (`699` passing tests / `5,058` assertions across 35 Inventory, Order, Category, and Role suites on guarded MySQL `stockflow_test`), cleanly preserving modular boundaries and zero schema churn.

**Ready for subsequent development:**

- Wiring production HTTP endpoints for Stock Adjustment (`POST /api/inventory/{productId}/adjustments`) and implementing Stock In / Stock Out using the established `InventoryTransaction` and reference-generation infrastructure.
- Building Cart, Checkout (Order creation with Sales Deductions), Payment Simulation, Saved Shipping Addresses, and the 24-hour Expiry Scheduler on top of the verified Order and Inventory foundations.
- Implementing Inventory Management and Order Management React frontend screens against the documented API contracts in `docs/API_DOCUMENTATION.md`.

**Remaining deferred / open:** Stock Adjustment HTTP route exposure, Stock In/Out APIs, Cart/Checkout, Payment Simulation, Saved Shipping Addresses, Expiry Scheduler, First Admin command, Image Upload lifecycle, login rate limiting, Inventory/Order frontend UI, lock-ordering design for unimplemented Checkout/Payment/Expiry workflows, and resolution of the `stockflow_test_user` `CREATE TEMPORARY TABLE` environment privilege for `ProductApiTest.php`.
