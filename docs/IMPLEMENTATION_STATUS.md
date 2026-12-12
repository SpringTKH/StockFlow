# StockFlow Implementation Status

**Review date:** 2026-12-12 (Week 5 Day 5)

The following status labels describe implementation state, not full-suite or
production-readiness certification. Evidence is drawn from current repository
source code, migrations, routes, and accepted Week 3, Week 4, and Week 5 review
reports. A database migration, domain service, or role ability alone does not
imply a registered production HTTP endpoint or frontend screen.

| Module | Status | Current implementation, evidence and gaps |
|---|---|---|
| Authentication / Customer Registration | **Implemented** | Sanctum session routes, Customer assignment and country/currency mapping; selected authentication and registration tests passed. Developer-confirmed Week 4 manual checks covered CSRF-cookie/XSRF/session-cookie handling, login, `/api/me`, refresh persistence, and logout invalidation. Login throttling remains unimplemented/deferred. |
| Role Assignment / Authorization | **Implemented** | Role-set replacement with Admin Role Row Mutex, `RoleAbilityMap`, `RoleSetRules`, Policies (`CategoryPolicy`, `ProductPolicy`, `InventoryPolicy`, `OrderPolicy`), route `can` middleware, ownership checks, and role-aware field filtering across all implemented Category, Product, Inventory, and Order APIs. Stage 4 focused authorization regression passed (`327` passed, `2,546` assertions). First Admin provisioning remains deferred. |
| Category Management | **Implemented** | Backend list/detail, create/update, and archive/reactivate plus React management UI; backend and frontend tests passed. |
| Product Management | **Implemented** | Backend list/detail, create/full update, and archive/reactivate with SKU/image-reference validation and decimal-string BIGINT IDs, plus React list/detail/management UI. Image upload/storage lifecycle is not implemented. |
| Product Pricing | **Implemented** | GET/PUT, exact decimal strings, per-currency versions, transactional updates, and unique constraint, plus React pricing UI. |
| Customer Catalogue | **Implemented** | Backend active Product/Category and account-currency filtering, role-specific response fields, read-only `IN_STOCK`/`OUT_OF_STOCK` availability, and React catalogue UI. Cross-module Stage 2B integration verified catalogue transition (`OUT_OF_STOCK` → `IN_STOCK`) after Order cancellation restoration. |
| Inventory Read APIs & Foundation | **Implemented (Backend Only)** | `Inventory` and immutable `InventoryTransaction` models/relationships, `InventoryPolicy`, `InventoryResource`, `InventoryTransactionResource`, `GET /api/inventory`, `GET /api/inventory/{productId}`, and `InventoryAvailabilityReader`. No React Inventory UI yet. |
| Stock Adjustment | **Partially Implemented (Domain Service Only)** | `StockAdjustmentCalculator`, `StockAdjustmentService` (transactional locking, first-time Inventory creation on positive adjustments, `INV-YYYYMMDD-NNNNNN` reference generation, idempotency replay/conflict), `StockAdjustmentRequest`, and `InventoryPolicy::adjust` are implemented and tested (including Stage 2A D-1–D-4 fixes and Stage 3 concurrency tests). **`POST /api/inventory/{productId}/adjustments` is NOT registered as a production HTTP route**; request contract is verified only via a test-scoped harness. |
| Inventory Transaction History & Manual Reversal | **Implemented (Backend Only)** | `GET /api/inventory/transactions` (filters, UTC date bounds, deterministic ordering, pagination) and `POST /api/inventory/transactions/{transactionId}/reverse` (`ManualReversalCalculator`, `ManualReversalService`, idempotency, immutability, rejection of `Sales Deduction` / `Cancellation Restoration` / already-reversed transactions). Stock In and Stock Out HTTP endpoints and React UI remain unimplemented. |
| Order Management & Fulfilment | **Implemented (Backend Only)** | `Order`, `OrderItem`, `OrderAddressSnapshot` models, `OrderPolicy`, role-aware `OrderResource` / `OrderItemResource` / `OrderAddressSnapshotResource`, `GET /api/orders`, `GET /api/orders/{orderId}`, `PATCH /api/orders/{orderId}/status` (`Pending → Processing → Completed`), `POST /api/orders/{orderId}/cancel`, `OrderCancellationService`, and atomic `InventoryCancellationRestorationService` (Sales Deduction → Cancellation Restoration). No React Order UI yet. |
| Cart and Checkout (Order Creation) | **Not Implemented** | Schema/design exists; no Cart or Checkout API/workflow implemented yet. |
| Payment Simulation, Expiry Scheduler & Saved Shipping Addresses | **Not Implemented** | Schema/design exists; no Payment Attempt API, 24-hour Payment Expiry scheduler, or Saved Shipping Address management implemented yet. |
| React Frontend UI | **Partially Implemented (Week 4 Scope)** | React/TypeScript/Vite covers Authentication, Category Management, Product Management, Product Pricing, and Customer Catalogue. Inventory Management and Order Management frontend screens are not yet implemented. |
| Image storage and upload details | **Blocked by Open Decision** | Relative `image_reference` storage key is implemented; file formats, sizes, and storage lifecycle remain open. |
| Production login rate limiting | **Not Implemented** | Application-level login throttling remains a pre-production requirement. |

---

## Week 5 Summary (Inventory & Order Backend)

- **Day 1 — Inventory Foundation:** Implemented `Inventory` model and `Product::inventory()` relationship, `InventoryPolicy`, `InventoryResource`, `InventoryController` (`index`, `show`), and Sanctum/policy-guarded `GET /api/inventory` and `GET /api/inventory/{productId}`.
- **Day 2 — Stock Adjustment:** Implemented immutable `InventoryTransaction` model and relationships, `StockAdjustmentRequest` contract (with `TrimStrings` exclusion for `idempotency_key` and canonical BIGINT validation), `StockAdjustmentCalculator`, `StockAdjustmentService` (Product → Inventory locking, first-time Inventory creation on positive adjustments, `INV-YYYYMMDD-NNNNNN` reference generation, idempotent replay/conflict), and multi-process MySQL concurrency tests. Production HTTP route intentionally left unregistered.
- **Day 3 — Transaction History & Manual Reversal:** Implemented `GET /api/inventory/transactions` (`InventoryTransactionHistoryRequest`, `InventoryTransactionResource`) and `POST /api/inventory/transactions/{transactionId}/reverse` (`ReverseInventoryTransactionRequest`, `ManualReversalCalculator`, `ManualReversalService`, `InventoryPolicy::reverseManual`, HTTP error mappings, and multi-process concurrency tests).
- **Day 4 — Order Processing & Cancellation:** Completed Order Domain Audit, implemented `Order` / `OrderItem` / `OrderAddressSnapshot` models and `OrderPolicy`, read-only `GET /api/orders` and `GET /api/orders/{orderId}` (Customer DB scoping, Viewer/Staff field restrictions), `PATCH /api/orders/{orderId}/status` (`OrderStatusTransitionCalculator`, `OrderStatusTransitionService`), and `POST /api/orders/{orderId}/cancel` (`CancellationRestorationCalculator`, `InventoryCancellationRestorationService`, `OrderCancellationService`, atomic restoration, and multi-process concurrency tests).
- **Day 5 — Integration, Defect Remediation, Concurrency, Authorization & Documentation:**

| Stage | Status | Primary Evidence / Report |
|---|---|---|
| Stage 1 — Integration Audit | Accepted | [WEEK_5_REVIEW.md](./WEEK_5_REVIEW.md) (Day 5 Stage 1 summary) |
| Stage 2A — Confirmed Defect Remediation | Accepted | [WEEK_5_REVIEW.md](./WEEK_5_REVIEW.md) (Day 5 Stage 2A summary) |
| Stage 2B — Cross-Module Integration Testing | Accepted | `backend/tests/Feature/InventoryOrderCrossModuleIntegrationTest.php`, [WEEK_5_REVIEW.md](./WEEK_5_REVIEW.md) |
| Stage 3 — Concurrency & Failure-Path Testing | Accepted | `backend/tests/Feature/InventoryOrderCrossModuleConcurrencyTest.php`, `backend/tests/Feature/InventoryOrderFailurePathTest.php`, [WEEK_5_REVIEW.md](./WEEK_5_REVIEW.md) |
| Stage 4 — Authorization & Regression | Accepted | `backend/tests/Feature/InventoryOrderAuthorizationRegressionTest.php`, [WEEK_5_REVIEW.md](./WEEK_5_REVIEW.md) |
| Stage 5 — Documentation | Completed (pending final human acceptance) | [WEEK_5_REVIEW.md](./WEEK_5_REVIEW.md) |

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
- No production load test or formal external security audit has been performed,
  and login rate limiting remains a pre-production requirement.
