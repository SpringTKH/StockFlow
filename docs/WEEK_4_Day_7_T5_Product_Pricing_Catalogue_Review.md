# Week 4 Day 7 — T5 Product, Pricing & Customer Catalogue Review

## Overall assessment: PARTIAL

Focused Backend and Frontend regression tests passed. Source and test inspection supports the documented Product, Pricing, and Customer Catalogue behavior. The T5 browser observations below were limited to the unauthenticated Visitor experience. A later developer-confirmed manual verification covered authentication/session handling and Visitor/Admin browser flows, without automated logs or a separate execution report. Customer, Manager, Staff, and Viewer browser flows remain unverified.

## Scope and safety

This review covers existing Product, Product Pricing, and Customer Catalogue behavior only. No application source, tests, API contracts, configuration, schema, account data, or dependencies were changed. No test cases were added. The only task change is this report.

Reviewed project guidance and requirements in [AGENTS.md](../AGENTS.md), [API_DOCUMENTATION.md](API_DOCUMENTATION.md), [REQUIREMENTS.md](REQUIREMENTS.md), [IMPLEMENTATION_STATUS.md](IMPLEMENTATION_STATUS.md), and [SYSTEM_ARCHITECTURE.md](SYSTEM_ARCHITECTURE.md). Inspected the Product routes, controller, model, policy, requests, resources, and inventory availability reader; the existing Product API tests; and the Frontend Product service/types, list/detail/pricing pages, and focused Product tests.

Backend tests ran through `tests/TestCase.php`, which rejects any connection other than MySQL `stockflow_test` and verifies the actual selected database. No migrations or seeders were run directly. No destructive Git operation was performed.

## Product findings

**Verified by source and Backend tests**

- `GET /api/products` and `GET /api/products/{productId}` are public read routes. Product creation, update, archive, and reactivation require Sanctum authentication and the corresponding Product policy ability.
- Visitor-visible catalogue results are restricted to active Products in active Categories. Customer catalogue eligibility additionally requires an active Product and Category and a price in the Customer's Account Country currency. A Customer without a matching price is excluded from the catalogue.
- The Product API tests cover list/detail eligibility, lifecycle behavior, read/write role boundaries, validation, immutable SKU behavior, category state, inventory preservation, and pagination.
- Admin and Manager have the Product management controls in the Frontend. Staff, Viewer, and Customer do not get those controls. Frontend tests cover loading, success, empty, retryable error, authorization, and lifecycle states.

**Role and response-field visibility**

- Visitor responses omit SKU, prices, cost, and availability.
- Customer responses expose only the matching Account Country currency's Selling Price and availability; they omit SKU and Cost Price.
- Staff and Viewer can see SKU and Selling Price but not Cost Price, and remain read-only.
- Admin and Manager can see lifecycle state, SKU, supported currency prices, and Cost Price, and can manage Products and Prices.
- Backend `ProductResource`/`ProductPriceResource` and role-specific API tests are the authorization and field-visibility evidence; Frontend control visibility is not treated as authorization proof.

## Product Pricing findings

**Verified by source and tests**

- `GET /api/products/{productId}/prices` is a public read route with role-dependent field visibility. `PUT /api/products/{product}/prices/{currency}` requires Sanctum authentication and the Product `managePrices` policy ability.
- Admin and Manager can write prices; Staff, Viewer, Customer, and Visitor cannot. The API tests cover role authorization, supported currencies, decimal validation/normalization, zero values, unchanged records after invalid input, rollback behavior, and per-currency `price_version` changes.
- Frontend tests cover string-valued price requests, Admin/Manager editing, read-only roles, the Customer Pricing-route denial, independent Product/Price loading and retry states, empty prices, validation errors, and safe handling of 401/403/404/409/500 responses.
- The existing concurrency test was not rerun for this focused review.

## Customer Catalogue findings

**Verified by source and tests**

- Backend catalogue filtering uses the Account Country currency and does not expose a different currency's price as a substitute. Tests cover missing/unsupported country currency and consistency between catalogue list and direct detail eligibility.
- Availability is derived from current inventory: positive stock is `IN_STOCK`; zero or missing inventory is `OUT_OF_STOCK`. The Product API tests cover those cases.
- Frontend mocked tests verify that Customers see only the supplied matching-currency price and availability, that other currencies and internal fields stay hidden, and that currency changes reload the catalogue without retaining an old price.
- These Customer checks are automated test/source evidence, not live authenticated browser evidence.

## T5 recorded Frontend integration observations

**T5 browser probes — Visitor**

- Opening `http://localhost:5173/products` rendered the Product list, and opening `/products/1` rendered Product detail while unauthenticated.
- Browser-origin `GET /api/products?page=1&per_page=1` returned HTTP 200 with one Product and pagination metadata. The response's Product `id` was a JSON number.
- Browser-origin `GET /api/products/1/prices` returned HTTP 200 with an empty `data` collection. Therefore, a live Customer price display could not be checked against the current data.
- The Visitor UI did not expose SKU or price fields for the observed Product.

**Not tested during the T5 browser probes**

- No authenticated role session was used in the T5 probes. The separate developer-confirmed manual checks recorded in the closeout follow-up below supersede the T5-era statement about authentication, session handling, Visitor, and Admin browser flows.
- Customer currency filtering, Manager/Staff/Viewer role pages, and Product/Pricing lifecycle mutations were not established by the T5 browser probes.
- No browser claim is made from the mocked Frontend tests or direct read-only API observations.

## Contract and documentation risks at T5 completion

- **Product ID representation:** Backend Product resources return the database key as a JSON number, while Frontend `ProductId` is declared as `string`. Frontend tests exercise string IDs and verify that unsafe numeric IDs cannot trigger management actions; the live small ID `1` also worked. BIGINT values beyond JavaScript's safe integer range may lose precision during JSON parsing. The large-ID runtime behavior was not verified or changed in this task.
- **Stale project documentation:** [IMPLEMENTATION_STATUS.md](IMPLEMENTATION_STATUS.md) and [SYSTEM_ARCHITECTURE.md](SYSTEM_ARCHITECTURE.md) still describe the React catalogue/UI as deferred or absent, although the recovered Product list, detail, and pricing pages and tests exist. Those documents were not updated because this task is verification-only.

## Test commands and results

1. **Backend Product, Pricing, and Catalogue tests — PASS**

   From the repository root, the executed PowerShell command was:

   ```powershell
   Set-Location 'backend'; $filter = 'visitors and customers only see eligible active catalogue products|customer without a matching country price does not see the product|internal roles see lifecycle states and approved field allowlists|admin and manager can manage products while read-only roles cannot|product creation validates and trims approved fields|creating a product does not create or alter inventory records|update is full replacement, immutable SKU is rejected, and prices remain unchanged|archive and reactivate preserve records and enforce category state|malformed and nonexistent ids share product not-found and lifecycle bodies are strict|public details apply category and currency visibility and exact field allowlists|customer catalogue and price endpoints use only the Account Country currency|category archive and reactivation change the customer catalogue without changing products|product archive hides the customer catalogue item but preserves sku inventory and history|manager price update is visible to customer without internal price fields|customer catalogue list and direct details enforce the same active and priced eligibility|customer catalogue availability uses current stock and treats zero or missing inventory as out of stock|customers with null or unsupported Account Country have no catalogue or price visibility|internal details include only approved fields in each lifecycle state|invalid role sets receive only visitor-visible product and price reads|visitor and read only roles cannot mutate products|admin and manager can update and reactivate products|sku validation accepts trimmed ascii without a printable restriction|sku case-only duplicates conflict in either direction|archived product sku remains reserved case insensitively|image storage keys reject absolute and traversal paths on create and update|valid image keys and null are accepted on create and update|pagination enforces default and maximum sizes with ascending ids|product price get applies role and customer currency visibility|visitor price get returns no price data and customer null country gets an empty collection|product price get rejects malformed and nonexistent product ids|admin and manager can create and replace product prices|product price put role authorization is enforced|product price put validates currencies and decimal payloads|product price put accepts zero and normalizes decimal strings|invalid product price updates leave the existing record unchanged|failed product price update rolls back selling price cost price and version together|product price version follows actual selling price changes independently per currency'; php vendor\bin\pest tests\Feature\ProductApiTest.php --filter="$filter" --no-coverage --do-not-cache-result
   ```

   **Result:** 100 tests passed, 590 assertions; exit code 0. The selection excluded Product schema/migration probe tests.

2. **Frontend Product API, list, management, and Pricing tests — PASS**

   ```powershell
   Set-Location 'frontend'; node --test --test-concurrency=1 tests\productApi.test.mjs tests\productList.test.mjs tests\productManagement.test.mjs tests\productPricing.test.mjs
   ```

   **Result:** 81 passed, 0 failed, 0 skipped; exit code 0.

## Worktree and remaining limitations

The pre-existing modified and untracked work was preserved. The initial worktree contained modifications to `backend/app/Http/Requests/ProductRequest.php`, `backend/bootstrap/app.php`, and existing Backend tests, plus untracked T1/T3/T4 review documents and `frontend/`. No files were staged, committed, reset, stashed, cleaned, or discarded.

**Remaining limitations at T5 completion:** the T5 browser evidence covered only the unauthenticated Visitor; Customer/internal-role behavior and authenticated mutations were not established by that task's probes. The Product ID wire-type mismatch and stale architecture/status documentation were still unresolved at that point. Later manual verification is recorded separately below. Accordingly, the automated checks passed, but full Product/Pricing/Catalogue integration acceptance was **PARTIAL**.

## Week 4 closeout follow-up — 2026-12-03

The Product ID finding was confirmed and resolved after this T5 verification:

- The Product table uses an unsigned BIGINT key. `ProductResource` previously emitted that key as a JSON number, while the Frontend `ProductId` contract is `string`; JavaScript could lose precision for IDs above its safe integer limit.
- `ProductResource` now serializes only the Product `id` as a decimal string. The existing Frontend type and URL-encoding behavior already support this representation. The Product API contract is documented in [API_DOCUMENTATION.md](./API_DOCUMENTATION.md); nested `category.id` remains numeric.
- A regression test verifies exact JSON serialization for `9007199254740993`. The broader Product API regression run passed 136 tests and 783 assertions; all 81 focused Frontend Product tests also passed.
- The closeout Backend command was `php vendor\bin\pest tests\Feature\ProductApiTest.php --filter="^(?!.*(?:sku migration|sku rollback preflight)).*$" --no-coverage --do-not-cache-result` from `backend\`; it excluded the temporary-schema probes.
- [IMPLEMENTATION_STATUS.md](./IMPLEMENTATION_STATUS.md) and [SYSTEM_ARCHITECTURE.md](./SYSTEM_ARCHITECTURE.md) now reflect the existing React implementation. The closeout summary is [WEEK_4_REVIEW.md](./WEEK_4_REVIEW.md).

### Manual browser verification — Manually Verified (Developer-confirmed)

The developer reports manually checking the following. These results have no
automated test logs or separate execution report:

- Sanctum CSRF-cookie initialization and XSRF/Laravel session-cookie handling.
- Successful login (HTTP 200), authenticated `/api/me` (HTTP 200), and
  unauthenticated `/api/me` (HTTP 401).
- Session persistence after refresh, then logout and session invalidation.
- Visitor and Admin browser flows.

This manual evidence supersedes any interpretation that authentication,
CSRF/session handling, logout, Visitor, or Admin flows remain unverified. It
does not establish Customer, Manager, Staff, or Viewer browser behavior, nor
does the unspecified Admin flow establish Product/Category lifecycle or Price
mutations. Only the previously recorded public cross-origin reads and
preflight are claimed; broader CORS verification is not claimed. The numeric
nested Category ID contract and runtime behavior for an actual MySQL Product
ID above PHP's integer range were not changed or tested here.
