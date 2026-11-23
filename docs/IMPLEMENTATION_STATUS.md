# StockFlow Implementation Status

**Review date:** 2026-11-23

The following four labels describe implementation, not test completeness.
Evidence is from current repository code and the recorded Week 3 reviews, not
a new D7-T4 test run. A migration or role ability alone does not implement a
module.

| Module | Status | Current implementation, evidence and gaps |
|---|---|---|
| Authentication / Customer Registration | **Implemented** | Sanctum session routes, Customer assignment and country/currency mapping; selected authentication and registration tests passed. Browser session/CSRF integration and login throttling remain unverified/deferred. |
| Role Assignment / current authorization | **Implemented** | Role-set replacement, ability map, Policies and field filtering for current APIs; selected API/service/unit tests passed. First Admin provisioning and future-module ownership controls remain deferred; Day 7 process concurrency was not rerun. |
| Category Management | **Implemented** | List/detail, create/update and archive/reactivate; selected Category and integration tests passed. Browser UI is deferred. |
| Product Management | **Implemented** | List/detail, create/full update and archive/reactivate, SKU and image-reference validation; selected Product tests passed. Image upload/storage lifecycle is not implemented. |
| Product Pricing | **Implemented** | GET/PUT, exact decimal strings, per-currency versions, transactional updates and unique constraint; selected Price tests passed. Implementation existence does not establish a Day 7 race result. |
| Customer Catalogue | **Implemented** | Active Product/Category and account-currency filtering, role-specific response fields; selected Product and cross-module cases passed. No React catalogue exists. |
| Inventory Availability | **Implemented** | Customer Product list/detail exposes read-only `IN_STOCK`/`OUT_OF_STOCK`; missing rows remain absent and do not hide eligible Products. Selected integration tests passed. This is not Inventory Management. |
| Full Inventory Management | **Not Implemented** | Inventory and transaction migrations exist; no stock-mutation or inventory-management API/model workflow. Design and permissions are future work. |
| React Frontend / browser integration | **Not Implemented** | Approved React/TypeScript/Vite architecture; authentication, Category, Product, Pricing and catalogue UI and browser integration are deferred to proposed Week 4. |
| Cart and Checkout | **Not Implemented** | Related schema/design exists, but no Cart or Checkout API/workflow. |
| Orders, Payments, Fulfilment and Shipping Addresses | **Not Implemented** | Related schema/design exists, but no corresponding business APIs/workflows or frontend. |
| Image storage and upload details | **Blocked by Open Decision** | The relative image reference is implemented; file formats, sizes and storage lifecycle remain open before upload functionality can be designed. |
| Production login rate limiting | **Not Implemented** | Login exists but application-level throttling is absent; the pre-production control and limits remain to be decided and verified. |

## Verification and limitations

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
- Browser-level CORS, CSRF, session and frontend API integration remain
  unverified. Login rate limiting remains a pre-production requirement.
