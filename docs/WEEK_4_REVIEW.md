# StockFlow — Week 4 Review

**Review date:** 2026-12-03

**Overall assessment:** **PARTIAL**

Week 4 established and tested the recovered React/TypeScript frontend against
the existing Laravel Category, Product, Product Pricing, and Customer
Catalogue APIs. The reviewed implementation and selected regressions are in
place. Developer-confirmed manual verification covers authentication/session
handling and Visitor/Admin browser flows, while automated test evidence is
reported separately. Full acceptance remains partial because Customer,
Manager, Staff, and Viewer browser flows remain unverified and future business
modules remain unimplemented.

## Implementation progress

- The Frontend application uses React, TypeScript, and Vite. Its application
  TypeScript configuration enables `strict: true`.
- Existing screens and shared API integration cover login/session UI,
  Category management, public Product list/detail, Admin/Manager Product
  management, Product Pricing, and Customer catalogue presentation.
- Backend Sanctum guest handling was corrected so unauthenticated API requests
  with browser-oriented headers return the established JSON 401 response
  rather than trying to redirect to a missing `login` route.
- T3's direct API regression gaps were closed in T4: empty-role protected
  access is denied while public reads retain Visitor behavior, and each
  non-Admin role in the requested matrix is denied Role Assignment without
  changing target assignments.
- The T5 Product ID finding was confirmed and resolved. Product IDs are stored
  as unsigned BIGINTs; emitting them as JSON numbers risks JavaScript precision
  loss, while the Frontend `ProductId` is already `string`. Backend
  `ProductResource` now emits Product IDs as decimal strings, and the Product
  API documentation records the representation. The Frontend required no
  change.
- [IMPLEMENTATION_STATUS.md](./IMPLEMENTATION_STATUS.md) and
  [SYSTEM_ARCHITECTURE.md](./SYSTEM_ARCHITECTURE.md) now reflect the existing
  Frontend implementation and distinguish it from incomplete browser
  verification.

## Completed integration and regression verification

**Backend authorization and integration**

- T3's selected RBAC run passed **130 tests / 784 assertions**. The report
  records coverage and limitations at that point; T4 then added and tested
  the two missing direct API regressions.
- T4's Category/RBAC run passed **50 tests / 281 assertions**. Its focused
  F-01 and F-02 runs passed **1 / 9 assertions** and **4 / 12 assertions**,
  respectively; these are included in, not added to, the 50-test total.
- T4's authentication run passed **10 tests / 86 assertions**.

**Frontend Category and authentication**

- T4's Category API/list tests passed **32 tests**.
- T4's authentication API/context tests passed **21 tests**.

**Product ID closeout regressions**

- The focused Product API run passed **136 tests / 783 assertions**. It covered
  the Product, pricing, catalogue, validation, and authorization cases in
  `ProductApiTest.php`, including a new exact-string JSON serialization
  regression for Product ID `9007199254740993`. The filter excluded the
  temporary-schema SKU migration and rollback-preflight probes.
- The focused Frontend Product API, list, management, and Pricing tests passed
  **81 tests**, with **0 failures** and **0 skips**.
- `vendor\bin\pint --dirty --format agent` completed successfully for the
  modified Backend PHP files. `git diff --check` passed after the closeout
  edits.

Exact closeout commands (run from the repository root):

```powershell
Set-Location 'backend'; $filter = '^(?!.*(?:sku migration|sku rollback preflight)).*$'; php vendor\bin\pest tests\Feature\ProductApiTest.php --filter="$filter" --no-coverage --do-not-cache-result
Set-Location 'frontend'; node --test --test-concurrency=1 tests\productApi.test.mjs tests\productList.test.mjs tests\productManagement.test.mjs tests\productPricing.test.mjs
Set-Location 'backend'; vendor\bin\pint --dirty --format agent
git diff --check
```

These are focused and overlapping test runs, not an aggregate suite count.
The full Backend/Frontend test suites, a new full typecheck/lint/build run,
and production readiness were not established by this closeout.

## Browser and runtime evidence

### Automated and recorded runtime evidence

- Existing T4 evidence confirms unauthenticated `/api/me` returns 401 for
  JSON- and HTML-oriented requests and the browser reaches Sign in. Public
  Category cross-origin reads succeeded.
- T5's live browser check loaded the public Product list and detail as a
  Visitor. The Product API returned HTTP 200; the visible response contained
  a Product, and the Visitor UI did not expose internal fields.
- The previous reports record only the specific public cross-origin reads and
  preflight requests they performed; this is not evidence of broader CORS
  coverage.

### Manually Verified (Developer-confirmed)

The developer reports personally checking the following in a browser. These
checks have no automated test logs or separate execution report and are not
counted as automated test results:

- Sanctum CSRF-cookie initialization and XSRF/Laravel session-cookie handling.
- Successful login (HTTP 200), authenticated `/api/me` (HTTP 200), and
  unauthenticated `/api/me` (HTTP 401).
- Session persistence after refresh, followed by logout and session
  invalidation.
- Visitor and Admin browser flows.

### Remaining unverified

- Customer, Manager, Staff, and Viewer browser flows have not been manually
  verified because those accounts are unavailable.
- Do not infer that every role's UI or role-specific behavior has been
  browser-verified from the Visitor and Admin checks.
- The exact scope of the Admin browser flow does not establish Product or
  Category lifecycle mutations or Product Price writes. Those browser
  mutations remain unverified unless separately evidenced.
- Authentication, CSRF, session persistence, logout, Visitor, and Admin flows
  are not classified as unverified; their evidence is developer-confirmed
  manual verification rather than automated logs.

## Resolved issues and accepted limitations

### Resolved: Product ID representation

The Backend now serializes Product IDs as decimal strings, matching the
Frontend type and preserving values beyond JavaScript's safe integer range.
This changes Product `id` from its previous numeric JSON representation to a
string; external clients that assumed a numeric JSON value may need to adapt.
No general API redesign or schema change was made.

The regression verifies exact serialization from `ProductResource` using an
unsafe-for-JavaScript ID. It does not insert a high ID into the MySQL test
database or verify the extreme unsigned range above PHP's integer range.
Nested `category.id` remains a number to match the existing Category type;
large Category ID precision was not part of this Product-specific correction.

### Remaining limitations

- Developer-confirmed manual checks cover authentication/session behavior and
  Visitor/Admin browser flows, but not every role-specific business flow.
  Customer, Manager, Staff, and Viewer browser flows, along with
  Product/Category lifecycle and Product Price mutations in a browser, remain
  unverified. Automated Frontend tests use mocked responses.
- Full Inventory Management, Cart/Checkout, Orders, Payments, Fulfilment,
  Shipping Addresses, First Admin provisioning, and Product image
  upload/storage workflows remain deferred or unimplemented.
- Login rate limiting remains a pre-production requirement.
- Independent-process Product Price concurrency passed in the earlier T3
  review but was not rerun in T5 or this closeout.
- The Product schema/migration probe tests were excluded from the closeout
  Product API run; no full Backend test suite was run.

## Safety and worktree

Backend tests used the existing `tests/TestCase.php` guard, which requires
MySQL `stockflow_test` and verifies the actual selected database. Test fixtures
were confined to that guarded test database; no development account data,
schema, or environment configuration was changed. No dependencies were added.

Pre-existing modified and untracked files were preserved. No files were staged,
committed, reset, stashed, cleaned, or discarded.

## Review references

- [Week 4 Day 7 Task 1 audit](./WEEK_4_Day_7_Task_1_Audit_Review.md)
- [T3 Role & Permission Review](./WEEK_4_T3_Role_Permission_Verification_Review.md)
- [T4 Category Integration Review](./WEEK_4_Day_7_T4_Category_Integration_Review.md)
- [T5 Product, Pricing & Catalogue Review](./WEEK_4_Day_7_T5_Product_Pricing_Catalogue_Review.md)
