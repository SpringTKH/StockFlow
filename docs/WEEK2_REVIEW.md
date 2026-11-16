# Task 2.7 — Week 2 Architecture and Implementation Review

**Status:** Review record; not an implementation approval
**Scope:** Read-only review of the documented architecture and the repository implementation snapshot
**Decision authority:** The Human Review Decision Register supersedes
recommendations in earlier reviews. This report does not turn a recommendation
or an unresolved question into a requirement.

## Review Basis and Status Labels

The review inspected the project structure, requirements and design documents,
Laravel routes, models, migrations, seeders, test configuration, dependencies,
and security/privacy boundaries. The database status recorded below is a
point-in-time observation from the inspected environment: MySQL 8.4.13 had all
23 repository migrations applied and no pending migrations. It is not a claim
about other environments.

Finding IDs in this report are local references grouped by topic. The known
Human Review identifiers `DB-01` and `MG-05` are retained. Classifications:

- **Accepted Design / No Action:** an approved decision; do not reopen without
  new evidence or approval.
- **Planned Work:** confirmed scope that is not implemented yet.
- **Open Decision:** a human choice remains necessary; do not infer an answer.
- **Implementation Gap:** a specific mismatch between an accepted decision or
  current model and the inspected implementation.
- **Recommendation:** a suggested future action, not an approved requirement.

## 1. Executive Summary

StockFlow has an API-only Laravel backend scaffold and a partially implemented
MySQL schema. The folder structure separates `backend/`, `frontend/`, and
`docs/`, but the business modules, API workflows, authentication, and
authorization are not implemented. The current API routes are a health route
and a validation-test route; this is not evidence that the planned business
API is available or protected.

Two known implementation gaps remain: the confirmed optional
`products.image_reference` attribute is absent from the schema (**DB-01**),
and the User model/factory still refer to `email_verified_at` even though
migration `2026_11_15_000019` removes that column (**MG-05**). The PHP
dependency floor also says `^8.3` while the confirmed official minimum is
PHP 8.4; adjusting it is planned future work, not an action approved by this
review.

The reviewed MySQL migrations include constraints and generated-column
strategies, but database constraints do not implement customer isolation,
role authorization, checkout, payment, or inventory-restoration workflows.
The test configuration selects SQLite while migrations include MySQL-specific
SQL. No test suite or migration command was run for this documentation update.

## 2. Project Structure Review

### SP-01 — Scaffold and target boundaries

- **Severity:** Informational
- **Evidence:** Repository folders include `backend/`, `frontend/`, and
  `docs/`. Laravel application code is under `backend/app/`; database
  migrations, factories, seeders, routes, and tests are in their standard
  Laravel locations. `frontend/` contains no application files in the reviewed
  tree. `README.md` still says the project is in its initial setup/planning
  stage.
- **Observation:** The broad separation matches the intended backend/frontend/
  documentation split, but the conceptual modules are not yet represented by
  implemented business services or endpoints. This is consistent with the
  documented API-only, partial implementation snapshot; it is not evidence of
  a completed modular-monolith implementation.
- **Suggested action:** Keep business implementation within approved module
  boundaries when it is authorized. Reconcile the README status in a separate
  documentation task.

### SP-02 — Test surface is still scaffold-level

- **Severity:** Informational
- **Evidence:** `backend/tests/Feature/HealthEndpointTest.php` tests the health
  route; example tests are framework scaffolding. The existing suite does not
  exercise checkout, authorization, orders, stock, payments, or snapshots.
- **Observation:** There is not yet a business-logic test suite capable of
  establishing the confirmed workflows.
- **Suggested action:** Add focused tests as corresponding business behavior
  is implemented; no tests are prescribed by this documentation review.

## 3. Dependency Review

### DP-01 — PHP support floor differs from the confirmed minimum

- **Severity:** Medium
- **Evidence:** `backend/composer.json:12` declares `"php": "^8.3"`; the
  confirmed project minimum is PHP 8.4. `backend/composer.lock:1077` records
  Laravel Framework `v13.42.0`, consistent with the declared
  `^13.17` constraint.
- **Observation:** Composer permits PHP 8.3 even though the project decision
  sets PHP 8.4 as the official minimum. This is a manifest/support-policy
  mismatch, not evidence that the currently inspected PHP 8.4 environment
  fails.
- **Classification:** Planned Work. The Composer constraint change was
  explicitly left for a future implementation task.
- **Suggested action:** Update the declared floor only in that future task;
  no dependency files were changed here.

### DP-02 — Other dependencies

- **Severity:** Informational
- **Evidence:** Runtime dependencies are Laravel Framework and Laravel Tinker;
  development dependencies include Pest, Laravel's Pest plugin, Faker,
  Mockery, Collision, Pint, Boost, Pail, and PAO (`backend/composer.json`).
  The lockfile resolves Laravel Framework to `v13.42.0`.
- **Observation:** This static review found no basis to label a package
  unnecessary, conflicting, or vulnerable. Optional developer tooling is
  confined to `require-dev`. No vulnerability advisory scan was performed.
- **Suggested action:** No dependency change is recommended by this review.

## 4. Database Design vs Confirmed Requirements

### DB-01 — Confirmed Product image reference is missing

- **Severity:** Medium
- **Evidence:** `docs/REQUIREMENTS.md` confirms an optional
  `image_reference` on Product. The `products` definition in
  `backend/database/migrations/2026_11_15_000007_create_products_table.php`
  contains `id`, `category_id`, name, SKU, description, active state, and
  timestamps, but no image-reference column. The inspected live schema also
  lacks it.
- **Observation:** This is the confirmed **Implementation Gap** identified by
  the Human Review Decision Register. The exact column length remains open.
- **Suggested action:** Add the agreed optional field through a new migration
  in a future implementation task. Do not edit the already-executed migration
  or assume `VARCHAR(512)` is approved.

### DB-02 — Design constraints and workflow invariants

- **Severity:** Medium
- **Evidence:** Migrations implement a subset of the documented relational
  design, including entity `id` keys, foreign keys, unique indexes, generated
  values, and database checks. `checkout_idempotency` stores a customer/key
  uniqueness constraint and fingerprint, but has no response-storage schema.
  Requirements also describe checkout consistency, historical snapshots,
  payment expiry, role access, and inventory restoration.
- **Observation:** The reviewed schema is partial. A foreign key or uniqueness
  constraint cannot by itself enforce Customer ownership, role permissions,
  checkout transaction orchestration, payment replay, or idempotent stock
  restoration. The absent response-storage details are an **Open Decision**,
  not a schema defect to resolve by inference.
- **Suggested action:** Implement the confirmed invariants in their owning
  application workflows after open decisions are resolved. Preserve current
  schema choices unless separately approved.

### DB-03 — SQLite test connection vs MySQL-specific schema

- **Severity:** Medium
- **Evidence:** `backend/phpunit.xml:26` sets `DB_CONNECTION` to `sqlite`.
  Migrations such as
  `backend/database/migrations/2026_11_15_000007_create_products_table.php:28-31`
  and `2026_11_15_000016_create_checkout_idempotency_table.php:37-40`
  issue MySQL-specific `ALTER TABLE ... ADD CONSTRAINT ... CHECK` statements
  and use MySQL collation behavior.
- **Observation:** The test database configuration is not demonstrably
  compatible with the intended MySQL schema. Test execution was not performed
  here, so the exact failure mode is **not verified**.
- **Suggested action:** Decide whether tests should run against MySQL or the
  schema should support SQLite; do not silently treat an SQLite test run as
  proof of MySQL behavior.

### DB-04 — Existing SKU ASCII check vs open SKU format

- **Severity:** Low
- **Evidence:** The Product migration adds
  `products_sku_ascii_check`; the confirmed requirements leave SKU format and
  validation rules open.
- **Observation:** The current physical schema imposes an ASCII-only
  constraint while the broader SKU format remains undecided. The Human Review
  decision is to preserve the existing check for now and leave its future
  scope open; it is not authorization to remove or broaden it.
- **Suggested action:** Revisit only when the SKU-format decision is made.

## 5. Security and Privacy Review

### PS-01 — Authentication and authorization are not implemented

- **Severity:** High
- **Evidence:** `backend/routes/api.php:6-15` defines only `/health` and
  `/validation-test`; no authentication or role middleware is attached to
  business routes. The inspected application contains no implemented
  customer-order API, customer-scoped data query, or role-policy layer.
- **Observation:** The requirements confirm Customer-owned data restrictions,
  internal role rules, and backend-enforced authorization, but those are
  **Planned Work**. There is no current order endpoint from which to conclude
  that another Customer's order is exposed; equally, the intended access
  boundaries are not yet enforced in application code.
- **Suggested action:** Treat server-side authentication, authorization,
  customer scoping, and field-level response controls as release blockers for
  the corresponding business endpoints.

### PS-02 — Personal information and payment-response controls

- **Severity:** Medium
- **Evidence:** The requirements restrict Saved Address access, limit Viewer
  order data, and prohibit exposing payment credentials or internal diagnostic
  information. Those data-serving workflows and response resources are not
  implemented in the inspected routes/controllers.
- **Observation:** Intended privacy rules are documented, but their API
  enforcement and response shapes cannot be verified. No real payment gateway
  or payment credentials are part of the current implementation.
- **Suggested action:** Preserve the confirmed least-privilege response
  boundaries when endpoints are implemented. Logging redaction, encryption,
  and retention policy remain **Open Decisions**; do not infer their values.

## 6. Migration Review

### MG-05 — Removed email verification column remains in model and factory

- **Severity:** Medium
- **Evidence:** Migration
  `backend/database/migrations/2026_11_15_000019_remove_email_verified_at_from_users_table.php:14-16`
  removes `users.email_verified_at`. `backend/app/Models/User.php:28` still
  casts it, and `backend/database/factories/UserFactory.php:30,42` still
  writes it.
- **Observation:** The stale factory attribute can make tests or factory
  inserts fail against the migrated schema. The migration's rollback comment
  also states that values removed by `up()` cannot be recovered; `down()`
  recreates an empty nullable column.
- **Classification:** **Implementation Gap** `MG-05`. The accepted decision
  is not to restore the removed column.
- **Suggested action:** Remove stale model/factory references in future code
  work; assess rollback/data expectations before running a rollback.

### MG-06 — Migration sequence and rollback limits

- **Severity:** Informational
- **Evidence:** Migrations are ordered by timestamp and the inspected MySQL
  environment had all 23 applied with none pending. The product and
  idempotency migrations explicitly drop their named checks before dropping
  tables. The email-verification migration documents irreversible value loss
  on rollback.
- **Observation:** No migration-order defect was observed in the applied
  environment. Rollback of the email-verification migration is structurally
  possible but cannot recover the dropped values.
- **Suggested action:** Preserve the migration history; no executed migration
  should be rewritten to close the image-reference gap.

## 7. Naming Convention Review

### NC-01 — Physical primary-key convention

- **Severity:** Informational
- **Evidence:** Laravel migrations use `$table->id()` for entity keys and
  `{entity}_id` for foreign keys. `currencies.currency_code` is its natural
  key; `user_role` uses the composite `(user_id, role_id)` primary key.
- **Observation:** The implementation follows the Human Review convention.
  Conceptual ERD entities remain singular labels while physical tables use
  Laravel table naming (for example `users`, `products`, `order_items`).
- **Suggested action:** Keep future database documentation and migrations
  consistent with `id` primary keys and `{entity}_id` foreign keys, retaining
  the documented Currency and pivot exceptions.

### NC-02 — Model and table implementation remains partial

- **Severity:** Informational
- **Evidence:** The inspected application has User and Category models, while
  the schema contains additional business tables. Routes and controllers do
  not yet implement those entities' business APIs.
- **Observation:** There is not enough implementation to assess naming
  consistency across the full planned controller/API surface.
- **Suggested action:** Reassess names as the related modules are built; do
  not introduce models or rename tables as part of this documentation task.

## 8. Unresolved Design Risks

### RK-01 — Checkout and inventory atomicity

- **Severity:** High
- **Evidence:** The requirements require order creation, order-item snapshots,
  address snapshot, stock deduction, inventory transaction records, consumed
  cart-item handling, and idempotency association to behave consistently.
  There is no checkout application workflow or corresponding route.
- **Observation:** The transaction boundary is approved at design level, but
  its behavior, concurrency handling, and rollback outcomes are not
  implemented or tested.
- **Suggested action:** Implement and test the approved transaction boundary
  only after the open lock-order details are decided.

### RK-02 — Idempotency replay representation

- **Severity:** Medium
- **Evidence:** The migration persists key, fingerprint, and optional order
  association; it does not define response or result storage. Requirements
  confirm same-request replay, completed business-rejection replay, and
  permanent retention.
- **Observation:** The lifecycle is confirmed, but the schema and application
  representation needed to replay a completed rejection remain open. Exact
  fingerprint fields also remain open.
- **Suggested action:** Obtain the pending design decisions before adding
  columns or response-storage mechanisms.

### RK-03 — Payment expiry and inventory restoration

- **Severity:** High
- **Evidence:** No payment handlers, expiry commands, or cancellation
  restoration workflow are present in the inspected application structure.
- **Observation:** The success-marker, expiry, and per-Sales-Deduction
  restoration invariants are not implemented. Scheduler cadence, execution
  mechanism, and exact lock ordering remain open.
- **Suggested action:** Treat these workflows as planned work and validate
  retries, concurrency, and idempotency against the approved rules before
  release.

### RK-04 — Design-document conflict outside requested edit scope

- **Severity:** Medium
- **Evidence:** `SYSTEM_DESIGN.md` retains old Checkout Idempotency behavior
  (including its prior field-set assumptions and retry of a `409 PRICE_CHANGED`
  with the same key at lines 426-427, 533-540, and 607-609) and prescriptive
  lock-order/every-minute scheduler statements (for example lines 472, 932,
  1016, 1065, and 1173-1174). The Human Review Decision Register and updated
  architecture/workflow documents instead establish a permanently bound
  completed `PRICE_CHANGED` rejection, new-key resubmission, and open lock and
  scheduler-operational decisions.
- **Observation:** This report does not silently reconcile the disagreement.
  `SYSTEM_DESIGN.md` was outside the requested eight-document update scope and
  remains a source of stale detail.
- **Suggested action:** Reconcile that document in a separately authorized
  documentation change, preserving the Human Review decisions as authority.

## 9. Confirmed Requirement Compliance

The following are verified implementation facts, not claims that the whole
business requirement set is complete:

- **Schema key convention:** entity migrations use `id`; foreign keys use
  `{entity}_id`, with the Currency natural-key and User Role composite-key
  exceptions.
- **Role reference data:** `RoleSeeder` uses an upsert for the five confirmed
  roles (`backend/database/seeders/RoleSeeder.php:12-20`).
- **Checkout key storage:** the migration provides a customer-scoped unique
  key, a 32-byte fingerprint, and nullable Order association. This is schema
  support only; request comparison, waiting, and replay are not implemented.
- **Historical schema features:** orders, order items, saved addresses,
  order-address snapshots, payment attempts, and inventory transactions have
  migrations. Their presence does not verify end-to-end snapshot or workflow
  invariants.
- **Current database state:** all 23 migrations were applied in the inspected
  MySQL 8.4.13 environment. This is an environment snapshot, not a guarantee
  for other installations.

No end-to-end business requirement for Checkout, Customer isolation, RBAC,
payment completion/expiry, or inventory restoration can be marked implemented
from the inspected code.

## 10. Recommendations (Not Approved Requirements)

These are suggestions only and do not amend the confirmed requirements:

1. In a future approved code task, align the Composer PHP constraint with the
   confirmed PHP 8.4 floor.
2. Resolve the SQLite-vs-MySQL test strategy before treating tests as proof of
   production-schema behavior.
3. Use a new migration for the confirmed `image_reference` gap, after its
   physical length is decided.
4. Remove stale `email_verified_at` model/factory references; do not restore
   the deleted database column.
5. Add application-level authorization and data-scoping tests as the relevant
   routes and workflows are implemented.
6. Consider updating the README's project-status text in a separate
   documentation change.
7. Reconcile `SYSTEM_DESIGN.md` with the latest Human Review decisions before
   using its prescriptive lock-order or scheduler details.

## 11. Open Questions Requiring Human Decisions

- What exact fields participate in the canonical Checkout fingerprint?
- How should the response/result for a completed success or business rejection
  be stored and replayed? No response/status column is approved.
- What are the exact lock ordering and concurrency controls for Checkout,
  payment, inventory, and related workflows?
- What execution mechanism, cadence, batching, and operational handling should
  payment recovery and expiry use?
- Should a separate Customer Account Phone Number exist, distinct from each
  Shipping Address Contact Phone Number?
- What first-Admin provisioning and broader internal account lifecycle are
  required, if any?
- What logging redaction, encryption, diagnostic-data, and retention policies
  are required?
- Should tests target MySQL or should the schema be adapted to a supported
  SQLite test environment?
- What future ASCII/SKU-format policy and additional validation rules should
  apply? Preserve the current ASCII-only check until this open decision is
  resolved.
- What remaining field lengths and address/image validation rules are
  required? `image_reference` length remains undecided.

These open questions do not suspend already confirmed rules such as customer
ownership, role restrictions, Checkout idempotency lifecycle, historical
snapshots, or permanent idempotency-record retention.
