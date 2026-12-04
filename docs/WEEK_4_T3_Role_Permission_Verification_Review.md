# Week 4 — T3 Role & Permission Verification Review

**Review date:** 2026-12-03

**Scope:** Current Backend role and permission enforcement. This is a verification report, not a remediation.

## 1. Executive Summary

**Overall assessment: PARTIAL.**

The implemented role, role-assignment, Category, Product, and Product Price authorization surfaces were inspected against the approved requirements and exercised through focused Feature and Unit tests. The selected runs passed **130 tests and 784 assertions**, including independent-process Role Assignment and Product Price concurrency tests. No authorization bypass was observed in the tested implemented operations.

The assessment remains partial because there is no direct protected-operation test for a user with an empty role set, Role Assignment’s endpoint-level denial test covers Manager but not each of Staff, Viewer, and Customer, and future modules and First Admin provisioning remain unimplemented. These are coverage or deferred-scope gaps, not observed authorization bypasses.

## 2. Verification Scope

Reviewed current role rules, ability grants, Policies, API routes, controllers, resources, collection scopes, registration, and existing relevant tests. Compared them with:

- [REQUIREMENTS.md](./REQUIREMENTS.md)
- [SYSTEM_DESIGN.md](./SYSTEM_DESIGN.md)
- [SYSTEM_ARCHITECTURE.md](./SYSTEM_ARCHITECTURE.md)
- [DATABASE_DESIGN.md](./DATABASE_DESIGN.md)
- [API_DOCUMENTATION.md](./API_DOCUMENTATION.md)
- [IMPLEMENTATION_STATUS.md](./IMPLEMENTATION_STATUS.md)
- [WEEK3_REVIEW.md](./WEEK3_REVIEW.md)

The requested `WEEK_3_Day_3_Review.md` was not present in `docs/`; current requirements and design documents were used instead.

Tests were run using the existing test bootstrap. [Tests\TestCase](../backend/tests/TestCase.php#L10) checks the configured MySQL connection and database, then checks the actual database name is `stockflow_test`. No guard was bypassed. The Product API run was filtered to authorization cases so its SKU migration-probe tests were not run. No migrations, seeders, production/development account changes, or application-code edits were performed.

## 3. Current Authorization Architecture

**PASS — Code-defined grants and valid-set union.** [RoleAbilityMap](../backend/app/Support/RoleAbilityMap.php#L7) lists explicit role grants; [RoleSetRules](../backend/app/Support/RoleSetRules.php#L39) rejects noncanonical or unapproved combinations, and `effectiveRoleNames()` returns no grants for an invalid set. The map contains no catch-all ability grant. No `Gate::before` global Admin bypass was found under `backend/app/`.

**PASS — Backend enforcement.** Protected routes use `auth:sanctum`; role-sensitive mutation routes use `can` middleware in [api.php](../backend/routes/api.php#L28). Policies invoke the ability map, while collection scopes and response resources separately restrict rows and fields. API tests exercise those routes and responses rather than relying on frontend visibility.

## 4. Role Combination Verification

**PASS — Verified by source and Unit tests.** The five canonical roles are Admin, Manager, Staff, Viewer, and Customer. Single-role sets and an empty set are structurally valid; the only supported multi-role set is Admin + Manager. Duplicate, unknown, prohibited, and unapproved combinations are rejected. Invalid stored combinations have no effective grants.

Evidence: [RoleSetRulesTest](../backend/tests/Unit/RoleSetRulesTest.php#L5) and [RoleAbilityMapTest](../backend/tests/Unit/RoleAbilityMapTest.php#L6) passed in the current run. The ability test checks every canonical role against the declared grant lists, verifies union behavior for Admin + Manager, and verifies invalid combinations and unknown abilities do not grant access.

**NOT TESTED — Empty-role protected request.** Tests verify an empty target role set can be assigned when another effective Admin remains, but no existing test sends a protected API request as a user whose stored role set is empty. Source-level mapping denies grants for an empty set, but the specified HTTP behavior should be covered directly.

## 5. Role Assignment Authorization Results

**PASS — Implemented API and service controls.**

- `PUT /api/users/{userId}/roles` is behind `auth:sanctum` and the `replaceRoles` Policy in [api.php](../backend/routes/api.php#L31). [UserPolicy](../backend/app/Policies/UserPolicy.php#L14) requires the valid Admin grant.
- [ReplaceUserRolesRequest](../backend/app/Http/Requests/ReplaceUserRolesRequest.php#L14) validates canonical role names, duplicates, list shape, combinations, and unknown top-level fields.
- [RoleAssignmentService](../backend/app/Services/RoleAssignmentService.php#L26) applies a complete replacement; it rereads the actor’s roles and rejects an invalid or demoted actor. Existing tests cover self-edit while retaining Admin, rejecting removal of self Admin, explicit correction of another user’s invalid legacy set, unchanged assignments on failure, and fail-closed behavior if the canonical Admin role is missing.
- [CustomerRegistrationTest](../backend/tests/Feature/CustomerRegistrationTest.php#L113) verifies internal role fields are rejected and registration creates only the Customer assignment.

**PARTIAL — Endpoint-level denials for non-Admin roles.** The Role Assignment API suite directly verifies unauthenticated and Manager requests are rejected and unchanged target assignments are preserved. Unit tests verify the ability map denies `user.roles.replace` to every non-Admin role, but the endpoint is not directly exercised for Staff, Viewer, and Customer individually. This is a regression-coverage gap, not an observed policy bypass.

## 6. Last Admin Protection and Concurrency

**PASS — Mutex protocol is present and concurrent behavior passed.** The service starts a transaction, locks the canonical Admin Role row before role-state reads, locks affected User rows in ascending ID order, then locks pivot rows. It rechecks current actor roles, performs replacement and recalculates effective Admin count inside the transaction. Missing canonical Admin data fails closed; transaction retries are configured for three attempts. See [RoleAssignmentService](../backend/app/Services/RoleAssignmentService.php#L26).

**PASS — Current independent-process evidence.** [RoleAssignmentConcurrencyTest](../backend/tests/Feature/RoleAssignmentConcurrencyTest.php#L220) passed all three tests: same-target writes serialize, concurrent demotions cannot leave zero effective Admins, and an actor demoted while waiting is reauthorized from fresh database state. Its worker processes were run by the concurrency tests. The service tests also cover rollback and missing-Admin-role behavior.

**DEFERRED — First Admin provisioning.** No `backend/app/Console` command directory or First Admin provisioning implementation was found. The architecture documents specify this as future work and require any future path that changes effective Admin membership to use the same mutex. This does not block the test-fixture-based T4 checks, but bootstrap readiness remains a deployment prerequisite.

## 7. Product and Pricing Permission Matrix

**PASS — Tested implemented Product and Price operations.** Relevant routes are protected at the backend, including mutation routes in [api.php](../backend/routes/api.php#L44); Product Policies and controller checks enforce operation grants.

| Operation | Admin | Manager | Staff | Viewer | Customer | Visitor / invalid or empty role set |
|---|---|---|---|---|---|---|
| Product list/detail | All lifecycle states | All lifecycle states | All lifecycle states | All lifecycle states | Active Product + Active Category + matching currency Price only | Active Product + Active Category only |
| Create/update/archive/reactivate Product | Allowed | Allowed | Denied | Denied | Denied | Denied / unauthenticated |
| Read Product Prices | Supported currencies, including Cost Price | Supported currencies, including Cost Price | Selling Price only | Selling Price only | Matching Account Country currency only, no Cost Price | Empty price collection |
| Create/update Product Price | Allowed | Allowed | Denied | Denied | Denied | Denied / unauthenticated |

Evidence includes the filtered Product API feature run, which exercised per-role Product access, mutation denials, invalid role behavior, price visibility, and price mutation authorization. It also checked that unauthorized mutations left data unchanged. The Product Price independent-process concurrency suite passed separately.

## 8. Category Authorization Results

**PASS — Tested.** Category list/detail responses apply lifecycle and field filtering; Admin and Manager can manage Categories, while Staff, Viewer, and Customer are denied. Invalid role combinations receive public-visible reads and cannot manage Categories. Unauthenticated management requests return 401. Evidence: [CategoryApiTest](../backend/tests/Feature/CategoryApiTest.php#L63) and [CategoryAuthorizationTest](../backend/tests/Feature/CategoryAuthorizationTest.php#L54).

## 9. Field-Level Visibility and Collection Scope

**PASS — Tested response allowlists and eligibility.**

- Visitor and invalid/empty-effective-role public Product reads do not expose SKU, prices, Cost Price, lifecycle state, or availability.
- Customers see eligible active Products and only the account-currency Selling Price plus availability. Product and price endpoints exclude SKU, Cost Price, and other currencies.
- Staff and Viewer receive SKU, Selling Price, and lifecycle state, but no Cost Price.
- Admin and Manager receive SKU, Selling Price, Cost Price, and lifecycle state.
- Category public responses contain `id` and `name`; internal responses additionally contain `is_active`. Customer/public views are active-only.

`ProductResource`, `ProductPriceResource`, and `CategoryResource` construct role-specific fields explicitly; Product and Category model scopes restrict collections. The corresponding API tests assert exact or missing response keys and excluded records.

## 10. Test Commands and Actual Results

Commands ran from `backend/`, in this order:

| Command | Result |
|---|---|
| `php vendor\pestphp\pest\bin\pest tests\Unit\RoleAbilityMapTest.php tests\Unit\RoleSetRulesTest.php --no-coverage --do-not-cache-result` | PASS — 24 tests, 197 assertions |
| `php vendor\pestphp\pest\bin\pest tests\Feature\RoleAssignmentServiceTest.php tests\Feature\RoleAssignmentApiTest.php --no-coverage --do-not-cache-result` | PASS — 29 tests, 93 assertions |
| `php vendor\pestphp\pest\bin\pest tests\Feature\RoleAssignmentConcurrencyTest.php --no-coverage --do-not-cache-result` | PASS — 3 tests, 11 assertions |
| `php vendor\pestphp\pest\bin\pest tests\Feature\CategoryAuthorizationTest.php tests\Feature\CategoryApiTest.php --no-coverage --do-not-cache-result` | PASS — 29 tests, 198 assertions |
| `php vendor\pestphp\pest\bin\pest tests\Feature\ProductApiTest.php --filter="<RBAC filter>" --no-coverage --do-not-cache-result` | PASS — 32 tests, 193 assertions |
| `php vendor\pestphp\pest\bin\pest tests\Feature\ProductPriceConcurrencyTest.php --no-coverage --do-not-cache-result` | PASS — 3 tests, 20 assertions |
| `php vendor\pestphp\pest\bin\pest tests\Feature\CustomerRegistrationTest.php --no-coverage --do-not-cache-result` | PASS — 10 tests, 72 assertions |

**Aggregate:** 130 tests passed; 784 assertions; zero failures. Each command exited successfully. No full Backend suite was run. The Product command used this exact filter to avoid executing the unrelated SKU migration probes:

```text
visitors and customers only see eligible active catalogue products|customer without a matching country price does not see the product|internal roles see lifecycle states and approved field allowlists|admin and manager can manage products while read-only roles cannot|public details apply category and currency visibility and exact field allowlists|customer catalogue and price endpoints use only the Account Country currency|invalid role sets receive only visitor-visible product and price reads|visitor and read only roles cannot mutate products|admin and manager can update and reactivate products|product price get applies role and customer currency visibility|visitor price get returns no price data and customer null country gets an empty collection|product price put role authorization is enforced
```

The process-concurrency test harnesses create isolated test fixtures and clean their named fixtures/temp files. Any database changes were confined to the guarded `stockflow_test` database.

## 11. Security Findings and Severity

### F-01 — Missing direct coverage for empty-role protected requests

- **Status:** PARTIAL
- **Severity:** Low (test coverage; no observed bypass)
- **Evidence:** Empty assignment validity is tested, but no test performs a protected API request as that user. The ability map resolves role grants through `RoleSetRules`.
- **Impact:** A future regression that treats empty roles differently at a route boundary may not be caught directly.
- **Blocks T4:** No; address as an explicit T4 regression case.
- **Next action:** Add a test fixture with no role assignments and assert protected writes return 403 while public reads retain the documented visitor behavior.

### F-02 — Role Assignment API denial coverage is incomplete by role

- **Status:** PARTIAL
- **Severity:** Low (test coverage; no observed bypass)
- **Evidence:** The API test directly denies Manager; the unit ability matrix checks the other canonical role grants.
- **Impact:** The endpoint-level response and no-mutation guarantee are not independently exercised for Staff, Viewer, and Customer.
- **Blocks T4:** No; include a parameterized API regression test.
- **Next action:** Exercise all four non-Admin roles against `PUT /api/users/{userId}/roles` and assert 403 plus unchanged role assignments.

### F-03 — Product mutation authorization is checked at route and controller

- **Status:** PARTIAL
- **Severity:** Informational (design consistency; not a bypass)
- **Evidence:** Product mutation routes use `can` middleware while corresponding controller methods also call `Gate::authorize`; examples include Product create/update/archive/reactivate and Price update. The approved design says role checks should not be duplicated across middleware and controllers.
- **Impact:** Duplicated policy calls add maintenance points but did not change results in the tested requests.
- **Blocks T4:** No.
- **Next action:** Keep policy semantics centralized and consider removing one duplicate check in a separately approved cleanup; no change was made during this audit.

## 12. Deferred / Not Testable Areas

**DEFERRED — No API enforcement surface exists to test** for full Inventory Management, Cart/Checkout, Orders, Payments, Fulfilment, Shipping Addresses, and customer-owned resource access. [IMPLEMENTATION_STATUS.md](./IMPLEMENTATION_STATUS.md) marks these modules unimplemented. Their entries in `RoleAbilityMap` are grant definitions only and do not establish end-to-end authorization.

**DEFERRED — First Admin provisioning** has no implementation in the current Backend. The separate controlled bootstrap path and its concurrency behavior remain future work.

**NOT TESTED — Browser or live-server RBAC.** This review used automated HTTP feature tests and source inspection; it did not test a live browser, production configuration, or frontend visibility. Browser presentation is not evidence of Backend authorization.

## 13. Known Limitations and Residual Risks

- The full Backend test suite was not run; Product API cases were filtered, and schema/migration-probe tests were intentionally excluded.
- The historical Day 3 review document was unavailable; current approved requirements and architecture documents were used.
- First Admin provisioning must be completed and reviewed before an environment can be considered bootstrapped.
- Login rate limiting remains documented as not implemented and is a pre-production concern, separate from the RBAC checks executed here.
- The Product route/controller duplicate authorization checks are a small architecture-consistency deviation.

## 14. Overall Assessment

**PARTIAL — Implemented RBAC surfaces are ready to proceed to T4 regression testing with limitations.** Current focused tests verified the main authorization matrix, field allowlists, invalid-role public behavior, Customer-only registration, and independent-process concurrency. No in-scope authorization bypass was confirmed.

T4 should add direct tests for empty-role protected access and Staff/Viewer/Customer Role Assignment denials. Keep deferred features classified as **DEFERRED**, not passed. First Admin provisioning and future-module ownership policies remain outside this verification result.
