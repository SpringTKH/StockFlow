# Week 3 Review

**Review date:** 2026-11-23
**Final status:** Backend scope substantially implemented; verification
incomplete and human closeout review pending. Frontend and future modules are
not complete.

## Objectives and actual scope

Week 3 established guarded MySQL testing, then implemented and reviewed
authentication, registration, role authorization, Category, Product, Product
Pricing, Customer catalogue and read-only Inventory availability. Development
focused on the Laravel backend rather than the original parallel frontend plan.
Database migrations for future modules are not proof of their implementation.

## Day-by-day progress

| Day | Progress and source |
|---|---|
| 1 | Dedicated MySQL test environment and guard verification; [review](./WEEK_3_Day_1_Review.md). |
| 2 | Sanctum session authentication and Customer registration; [review](./WEEK_3_Day_2_Review.md). |
| 3 | Role rules, role replacement, authorization and ownership decisions; [review](./WEEK_3_Day_3_Review.md). |
| 4 | Category API, lifecycle, authorization and tests; [review](./WEEK_3_Day_4_Review.md). |
| 5 | Product API, SKU and lifecycle; [review](./WEEK_3_Day_5_Review.md). Day 5 task numbers overlap Day 6; they are not interchangeable evidence. |
| 6 | Product Price, currency-filtered catalogue and read-only availability; [contract](./WEEK_3_Day_6_Contract_Review.md) and [review](./WEEK_3_Day_6_Review.md). |
| 7 | Code review, separately approved remediation, selected functional/integration testing and this documentation closeout. |

## Approved decisions and backend

- Sanctum cookie-based SPA sessions; backend authorization is authoritative.
  Valid roles use approved union grants; invalid/empty assignments get no
  protected grants but can use Visitor-equivalent public reads.
- Admin role replacement uses complete sets and Last Admin protection;
  Admin/Manager manage Categories, Products and prices.
- Supported account countries `MY`, `SG`, `US` map to `MYR`, `SGD`, `USD`.
  Prices use decimal strings and independent per-currency versions; Cost
  Price is restricted to Admin/Manager.
- Customer catalogue eligibility requires active Product and Category and
  matching currency. Missing Inventory means `OUT_OF_STOCK`; neither Product
  creation nor availability reads automatically create Inventory.
- The [implementation status](./IMPLEMENTATION_STATUS.md) and
  [API reference](./API_DOCUMENTATION.md) distinguish implemented endpoints
  from planned business workflows.

## Day 7 review and remediation

The [D7-T1 review](./WEEK_3_Day_7_Code_Review.md) and
[remediation record](./WEEK_3_Day_7_Remediation_Review.md) preserve the
original findings:

- D7-CR-001 CORS methods and D7-CR-002 invalid-role public reads: resolved.
- D7-CR-003 Product ID existence distinction: accepted unchanged.
- D7-CR-004 diagnostic endpoint: removed; global `TrimStrings` coverage moved
  to a real Product update. The original review remains historical.
- D7-CR-005 login rate limiting: deferred, required before production.

## Verification

- [D7-T2 functional testing](./WEEK_3_Day_7_Functional_Testing_Review.md):
  **223 tests, 1,304 assertions, 0 failures, 0 errors** across four selected
  groups; not a full suite.
- [D7-T3 integration testing](./WEEK_3_Day_7_Integration_Testing_Review.md):
  scenarios A–H passed, I (simultaneous Price creation) blocked; selected
  regression **227 passed, 1,371 assertions**. No full suite ran.
- Earlier Day 6 historical evidence reports passing independent Price
  concurrency and a full suite; it does not turn the Day 7 blocked rerun into
  a pass.

## Remaining risks and decisions

Independent-process Price and Role Assignment concurrency were not rerun in
Day 7 because the harness performs prohibited fixture cleanup. SKU migration
and rollback-preflight probes were not verified in Day 7; earlier attempts
reported MySQL error 1044 for missing `CREATE TEMPORARY TABLE` privilege. No
permission was changed in this closeout.

Browser CORS, CSRF, sessions and frontend integration, production load and a
formal security audit remain unverified. The Inventory documentation has been
corrected to the Day 6 missing-row contract; full Inventory Management remains
unimplemented. Login throttling, image storage details, internal account
provisioning and future-workflow decisions remain open or deferred.

## Proposed Week 4 direction

Subject to planning review, focus on React/TypeScript/Vite foundation, routing
and API client; login/register/logout and protected routes; Category, Product,
Price and Customer catalogue UI; and browser-level Laravel API integration and
regression testing. No frontend was implemented by this closeout. UI visibility
must never replace backend authorization.

See the [D7-T4 execution review](./WEEK_3_Day_7_Documentation_Closeout_Review.md)
for documentation checks and safety boundaries.
