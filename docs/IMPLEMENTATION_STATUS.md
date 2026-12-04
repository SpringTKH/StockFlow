# StockFlow Implementation Status

**Review date:** 2026-12-03

The following four labels describe implementation, not test completeness.
Evidence is from current repository code and the recorded Week 3 and Week 4
reviews. A migration or role ability alone does not implement a module.

| Module | Status | Current implementation, evidence and gaps |
|---|---|---|
| Authentication / Customer Registration | **Implemented** | Sanctum session routes, Customer assignment and country/currency mapping; selected authentication and registration tests passed. The unauthenticated API guest redirect defect was corrected. Developer-confirmed manual checks covered CSRF-cookie/XSRF/session-cookie handling, successful login, authenticated and unauthenticated `/api/me`, refresh persistence, and logout invalidation; no automated logs or separate report are available. Login throttling remains unverified/deferred. |
| Role Assignment / current authorization | **Implemented** | Role-set replacement, ability map, Policies and field filtering for current APIs; selected API/service/unit tests passed. T4 added the empty-role protected-access and non-Admin Role Assignment denial regressions. First Admin provisioning and future-module ownership controls remain deferred. |
| Category Management | **Implemented** | Backend list/detail, create/update and archive/reactivate plus a React management page; selected Backend and Frontend tests passed. Authenticated browser lifecycle verification remains incomplete. |
| Product Management | **Implemented** | Backend list/detail, create/full update and archive/reactivate, SKU and image-reference validation, with React list/detail/management UI. Product API IDs are decimal strings to preserve BIGINT precision. Image upload/storage lifecycle is not implemented. |
| Product Pricing | **Implemented** | GET/PUT, exact decimal strings, per-currency versions, transactional updates and unique constraint, with React pricing UI; selected Price tests passed. Independent-process concurrency passed in the T3 review but was not rerun in T5. |
| Customer Catalogue | **Implemented** | Backend active Product/Category and account-currency filtering, role-specific response fields, and React catalogue/list/detail UI; selected Product and Frontend cases passed. Live authenticated Customer browser behavior remains unverified. |
| Inventory Availability | **Implemented** | Customer Product list/detail exposes read-only `IN_STOCK`/`OUT_OF_STOCK`; missing rows remain absent and do not hide eligible Products. Selected integration tests passed. This is not Inventory Management. |
| Full Inventory Management | **Not Implemented** | Inventory and transaction migrations exist; no stock-mutation or inventory-management API/model workflow. Design and permissions are future work. |
| React Frontend UI | **Implemented** | React/TypeScript/Vite includes authentication, Category, Product, Product Pricing and Customer catalogue UI. Focused automated Frontend tests pass. Developer-confirmed manual verification covers Visitor and Admin browser flows; Customer, Manager, Staff, and Viewer browser flows remain unverified because those accounts are unavailable. The exact Admin actions and Product/Category/Pricing mutations are not established by that confirmation. |
| Cart and Checkout | **Not Implemented** | Related schema/design exists, but no Cart or Checkout API/workflow. |
| Orders, Payments, Fulfilment and Shipping Addresses | **Not Implemented** | Related schema/design exists, but no corresponding business APIs/workflows or frontend. |
| Image storage and upload details | **Blocked by Open Decision** | The relative image reference is implemented; file formats, sizes and storage lifecycle remain open before upload functionality can be designed. |
| Production login rate limiting | **Not Implemented** | Login exists but application-level throttling is absent; the pre-production control and limits remain to be decided and verified. |

## Week 4 verification and limitations

- [Week 4 closeout review](./WEEK_4_REVIEW.md) summarizes current implementation,
  Product ID correction, selected test results and remaining limitations.
- [T3 Role & Permission Review](./WEEK_4_T3_Role_Permission_Verification_Review.md):
  130 selected tests and 784 assertions passed. T4 subsequently closed the
  identified F-01/F-02 direct API coverage gaps.
- [T4 Category Integration Review](./WEEK_4_Day_7_T4_Category_Integration_Review.md):
  50 Backend Category/RBAC tests (281 assertions), 10 Backend authentication
  tests (86 assertions), 32 Frontend Category tests and 21 Frontend auth tests
  passed. Browser role and mutation verification remains partial.
- [T5 Product, Pricing & Catalogue Review](./WEEK_4_Day_7_T5_Product_Pricing_Catalogue_Review.md):
  the initial focused run passed 100 Backend cases (590 assertions) and 81
  Frontend tests. The closeout regression run passed 136 Product API cases
  (783 assertions), excluding schema/migration probes, and reran the 81 focused
  Frontend Product tests successfully.
- These are selected and overlapping runs, not a full-suite result. Authenticated
  Customer/Manager/Staff/Viewer browser flows, full Backend/Frontend suites,
  and production readiness remain unverified. Authentication/session, Visitor,
  and Admin manual browser checks are developer-confirmed, not automated.

## Historical Week 3 verification and limitations

- [D7 functional review](./WEEK_3_Day_7_Functional_Testing_Review.md):
  223 selected tests, 1,304 assertions, zero failures/errors; not a full suite.
- [D7 integration review](./WEEK_3_Day_7_Integration_Testing_Review.md):
  scenarios A–H passed; I, concurrent Price creation, blocked. The selected
  regression had 227 passed, 1,371 assertions; no full suite ran.
- Independent-process Price and Role Assignment concurrency were not rerun in
  D7-T2/T3 because their harnesses perform prohibited cleanup. The earlier
  [Day 6 review](./WEEK_3_Day_6_Review.md) reports passing concurrency and
  full-suite tests for its historical run; this does not change the Day 7
  blocked result or certify the later worktree.
- SKU migration/rollback-preflight probes were not verified in Day 7 testing;
  earlier attempts encountered MySQL error 1044 due to missing
  `CREATE TEMPORARY TABLE` privilege. No permission was changed in this
  closeout. No production load test or formal security audit was performed.
- At the Week 3 review point, browser-level CORS, CSRF, session and Frontend API
  integration were recorded as unverified. Week 4 developer-confirmed manual
  checks now cover the stated authentication/session flows and Visitor/Admin
  browser flows; they do not establish broader CORS or the other roles.
  Login rate limiting remains a pre-production requirement.
