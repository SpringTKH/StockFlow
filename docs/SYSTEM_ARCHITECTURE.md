# StockFlow System Architecture

**Status:** Approved conceptual architecture baseline
**Scope:** MVP architecture; approved physical-schema and consistency decisions are recorded in [SYSTEM_DESIGN.md](./SYSTEM_DESIGN.md) and [DATABASE_DESIGN.md](./DATABASE_DESIGN.md). Remaining open decisions are listed below.

## 1. Project Overview

StockFlow is an Inventory and Order Management System for a small business. Internal employees manage the product catalogue, inventory, and order fulfilment. Customers register, browse eligible products, manage a cart, place orders, simulate payment, and view their own order history.

The MVP uses internal fulfilment. It does not include a real payment gateway, actual money transfer, third-party courier integration, customer self-pickup, or automatic currency conversion. Reporting is not part of the MVP unless separately approved.

### 1.1 System Users and Capabilities

- **Customer:** Browse active products, manage their own cart and saved addresses, place orders, simulate payment, view their own orders, and cancel their own eligible Pending orders.
- **Admin and Manager:** Manage products and categories, perform permitted inventory operations, view and manage orders, and advance eligible order statuses.
- **Staff:** Perform permitted inventory operations, view orders, access relevant fulfilment details, and cancel eligible orders with a reason. Staff cannot manage products, adjust stock, or advance order statuses.
- **Viewer:** Read permitted product, inventory, transaction-history, and basic order information. Viewer is read-only and cannot see Cost Price or fulfilment addresses.

These are confirmed capabilities, not a complete permission model for unspecified operations. See [MODULE_BREAKDOWN.md](./MODULE_BREAKDOWN.md) for ownership and security boundaries.

## 2. Architecture Style

StockFlow uses a **Modular Monolith**: one application with internal business-module boundaries, rather than independently deployed services.

The approved conceptual architecture consists of:

- One React presentation application.
- One API-only Laravel backend application.
- One shared MySQL database with logical module data ownership boundaries.

The architecture is appropriate to the MVP's small-business scale and a relatively small development team. It provides clear responsibility boundaries without requiring distributed deployment, service-to-service infrastructure, or duplicated operational complexity. A single database makes the approved transaction and locking approach possible; it does not, by itself, enforce module ownership.

The shared database is an architectural baseline, not permission for modules to modify one another's owned data. Exact persistence conventions and enforcement remain to be designed.

**Implementation status (Week 7 Final Closeout, 2026-12-26):** PHP 8.4,
Laravel 13, MySQL 8.4, React 19, TypeScript, Vite 8, and a 4-service Docker
Compose stack (`web`, `app`, `scheduler`, `db`) are implemented and verified
locally. The backend implements session authentication, rate-limited
registration/login, role assignment, First Admin CLI
(`stockflow:create-first-admin`), atomic Account Country switching and Saved
Shipping Addresses, Category, Product, Product Image private storage/validation,
Product Price, Customer catalogue, Inventory read/write APIs (`stock-in`,
`stock-out`, `adjustments`), Inventory Transaction History, Manual Reversal,
Cart and atomic Checkout with idempotency, Order Query APIs, Staff Fulfilment,
Order Status Transitions, atomic Order Cancellation with Inventory Cancellation
Restoration, simulated Payment Attempts with two-phase crash recovery, 24-hour
unpaid order expiry (`stockflow:recover-payment-finalizations`,
`stockflow:expire-unpaid-orders`), `GET /api/ready`, and narrow
`TRUSTED_PROXIES`.

The React, TypeScript, and Vite frontend implements authentication, Customer
registration, Account Country & Saved Addresses, Category management, Product
management & Product Images, Product Pricing, Customer catalogue, Inventory
management & Transaction History / Manual Reversal, Cart & Checkout, Order
management, Payment Simulation, and Staff Fulfilment.

Automated backend Pest tests (guarded MySQL `stockflow_test`), frontend
`node:test` suites, multi-process MySQL concurrency tests, multi-role Chrome
browser verification (Week 6 Stage 2), WP-6.5 Docker runtime validation
(including coordinated backup & disposable restore drill), and WP-6.9 Local
Docker Demo acceptance testing (`40/40` reconciled checks at
`http://localhost:8080`) passed. `ProductApiTest.php` retains the pre-existing
MySQL error `1044` environment limitation for `CREATE TEMPORARY TABLE`.
Production VPS hosting remains deferred, and optional Cloudflare Quick Tunnel
(`scripts/demo-tunnel-up.ps1`) is prepared but not launched live. See
[IMPLEMENTATION_STATUS.md](./IMPLEMENTATION_STATUS.md) and
[WEEK_7_REVIEW.md](./WEEK_7_REVIEW.md).

## 3. High-Level Architecture

### 3.1 Conceptual Layers

1. **React Presentation Layer** — Presents customer and internal workflows. It requests operations and displays results; it is not authoritative for permissions, prices, stock, payment deadlines, or business state.
2. **Laravel API Boundary** — Handles request-level concerns: establishes actor context, performs authentication and authorization, validates requests, and handles responses. It does not own business rules assigned to Business Modules. For example, Order Management owns cancellation eligibility, Inventory owns stock restoration rules, and the Application Workflow Layer coordinates cross-module cancellation or Checkout. Sanctum cookie-based SPA authentication, Policies, Gates and `can` middleware are implemented for the current API; authorization for future modules is not implied.
3. **Application Workflow Layer** — Coordinates use cases that cross module boundaries, including Checkout. It orchestrates owner-controlled operations without becoming a data-owning module or relocating domain rules.
4. **Business Modules** — Own distinct business data and rules. Each module controls changes to its own state and exposes only the information or operations needed by other parts of the application.
5. **Persistence Layer** — The shared MySQL database stores application data. Migrations exist for current and future modules; table existence alone does not establish a working module. Logical ownership boundaries remain in force.

```mermaid
flowchart TD
    U[Customers and Internal Users]
    UI[React Presentation Layer<br/>TypeScript and Vite]
    API[Laravel API Boundary]
    WF[Application Workflow Layer<br/>Checkout and other focused workflows]
    MOD[Business Modules<br/>Identity, Product, Inventory, Cart,<br/>Order, Payment, Shipping Address]
    DB[(Shared MySQL Database<br/>logical data ownership)]

    U --> UI
    UI -->|API requests and responses| API
    API -->|authorized use cases| WF
    API -->|module-owned operations| MOD
    WF -->|owner-controlled operations| MOD
    MOD -->|owned data changes and reads| DB
```

The diagram shows conceptual responsibility flow, not specific class calls, API routes, direct table access, or transaction implementation.

## 4. Architecture Principles

- **Single application, modular internal structure:** Deploy and operate one Laravel application for the MVP; keep business responsibilities distinct inside it.
- **Clear business responsibilities:** Each module owns its named domain rules and data. Checkout is an application-level workflow, not an eighth data-owning business module.
- **Explicit data ownership:** A module is the authority for changes to its owned data. Cross-module workflows use owner-controlled operations rather than directly modifying another module's state.
- **Owner-controlled state changes:** Inventory changes belong to Inventory; Order lifecycle changes belong to Order Management; Payment Attempts belong to Payment Simulation.
- **Backend-enforced authorization:** Resource ownership, roles, data visibility, and state-transition rules are checked on the backend. Hiding UI controls is not authorization.
- **Cross-module coordination:** Workflows may span multiple modules, but the coordinator does not absorb the participating modules' business rules or persistence ownership.
- **Information is not ownership:** A module may need information from another owner, such as stock availability for catalogue presentation, without owning that data or requiring mutual implementation dependencies.
- **Preserve business consistency:** Checkout and cancellation/restoration must not produce partial business outcomes. Approved transaction boundaries are documented in [SYSTEM_DESIGN.md](./SYSTEM_DESIGN.md). Deterministic lock ordering for Inventory, Order, Checkout, Payment Simulation/Recovery, and Payment Expiry services has been documented and verified against multi-process MySQL concurrency tests (Weeks 5 and 7).
- **Avoid unnecessary abstraction:** Do not create generic coordinators, abstractions, or distributed services without a demonstrated need. Microservices are not required for this MVP.

## 5. Technology Stack

The implemented MVP and local Docker Demo stack is:

- **Backend:** PHP 8.4 and Laravel 13 (Sanctum 4)
- **Frontend:** React 19, TypeScript, Vite 8, and React Router 7
- **Database:** MySQL 8.4 (InnoDB transactions, database-backed sessions and cache)
- **Containerization & Local Operations:** Docker Compose (4-service same-origin `web` Nginx 1.27 + `app` PHP 8.4-FPM + `scheduler` + `db` MySQL 8.4), PowerShell demo scripts, Bash coordinated backup & disposable restore drill
- **Version control:** Git and GitHub

No Redis, external queue broker, paid cloud service, or production VPS hosting
is deployed for the MVP. Optional Cloudflare Quick Tunnel script
(`scripts/demo-tunnel-up.ps1`) is prepared for temporary remote demos but not
launched live.

## 6. Architecture Constraints and Pending Decisions

The architecture baseline and approved schema decisions remain in force unless
superseded by the Task 2.7 Human Review Decision Register. Implementation
status and planned work are distinct from those design decisions. An open
implementation detail does not reverse module ownership.

### Approved consistency contract

Successful Checkout and cancellation/restoration use the approved all-or-nothing
MySQL transaction boundaries. Payment Success uses the approved two-phase
persistence and recovery process; expiry arbitrates success safely
(`success_confirmed_at < payment_deadline`), updates remaining attempts, and
restores each Sales Deduction at most once. The detailed lock ordering for Role
Assignment uses the approved Admin Role Row Mutex protocol described below.
Implemented Inventory, Checkout, Payment, and Order services follow the
reviewed deterministic lock hierarchy (`orders → inventory_transactions (ASC) → products (ASC) → inventories (ASC)`,
with Checkout locking `products`/`inventories` in ascending ID order and
`StockAdjustmentService`/`ManualReversalService` preserving `Product → Inventory`
ordering), verified with multi-process MySQL concurrency tests. Scheduled
commands (`stockflow:recover-payment-finalizations --limit=50` and
`stockflow:expire-unpaid-orders --limit=50`) run every minute via
`php artisan schedule:work` with database overlap locking (`withoutOverlapping()`).

### Approved Role Assignment Concurrency Design

The canonical Admin Role row is the approved mutex for Role Assignment and
Last Admin Protection. Acquire it inside the role-replacement transaction
before authoritative role-state reads, then lock affected User rows in
ascending ID order and pivot rows. Re-read actor authorization and effective
Admin state after locking. Only Users with valid, approved role combinations
that grant Admin count toward Last Admin Protection. A missing canonical
Admin Role row fails closed.

All production paths that can change effective Admin membership, including
the separate TD-11 First Admin provisioning command, must follow this mutex
protocol. Same-User replacements serialize, with Last Successful Write Wins.
Any Laravel transaction retry repeats the entire transaction callback. This
application-level protocol does not protect against writes that bypass it.

### Approved authorization architecture

The Laravel authorization architecture is recorded in
[SYSTEM_DESIGN.md](./SYSTEM_DESIGN.md) Section 5.1. It uses explicit grants
from a code-defined Role-to-Ability Map with Union semantics, while resource
ownership, query scoping, and field visibility remain independent constraints.
This decision does not approve unspecified abilities or complete the
Role-to-Ability Map.

### Medium priority (Architecture rules & remaining governance items)

1. **Resolved in Week 7 (`BR-02`):** Checkout Idempotency response storage (`outcome_status`, `http_status`, `response_payload`, persisting and replaying only `SUCCEEDED` and `409 PRICE_CHANGED`) was approved and implemented via migration `2026_12_22_000001_add_outcome_columns_to_checkout_idempotency_table.php`.
2. Staff and Viewer may view SKU under approved TD-10; they must not view Cost
   Price. Customers must not view SKU or Cost Price.
3. Upholding logical module ownership within the shared database relies on
   code conventions and narrow owner-controlled service boundaries rather than
   separate schemas; formal automated boundary enforcement remains deferred.
4. **Open question / deferred scope:** What internal account provisioning and lifecycle administration, if any, is needed beyond the currently confirmed MVP requirements?
5. Other multi-role combinations remain unapproved and are rejected until
   explicitly approved. Admin + Manager is allowed; Staff + Viewer and Customer
   with any internal role are prohibited.

### Resolved MVP items vs. remaining open / deferred questions

- **Implemented MVP items (resolved in Weeks 6–7):**
  - First Admin provisioning is implemented as the controlled Artisan command `php artisan stockflow:create-first-admin` (`--password-stdin`), enforcing the Admin Role Row Mutex and refusing repeat bootstrap when a valid Admin exists. Public registration and the Role Assignment API remain strictly excluded as bootstrap paths.
  - Lock ordering for Checkout, Payment Simulation/Recovery, and Payment Expiry, payment-attempt/success-marker handling on cancelled orders (`BR-07` Option 2a: fail unconfirmed Pending attempts with `order_cancelled`; reject cancellation while a qualifying `success_confirmed_at` awaits finalization), server UTC microsecond timestamps (`DATETIME(6)`), and scheduled batch sizes (`--limit=50`) are implemented and verified with multi-process concurrency tests.
  - Application-level login/registration rate limiting (`SEC-01`: `5/min` failed `email + IP` + `20/min` IP on login; `5/min` IP on register; `429 TOO_MANY_REQUESTS`) is implemented.
  - Backend policies and field-level resource controls exist for all implemented MVP modules (`UserPolicy`, `CategoryPolicy`, `ProductPolicy`, `InventoryPolicy`, `OrderPolicy`, `SavedAddressPolicy`, `CartPolicy`, `PaymentAttemptPolicy`).
  - SKU validation (`1`–`64` ASCII, `sku_key`), Saved Address validation (`MY`/`SG`/`US`), exact two-decimal string money serialization, decimal-string unsigned BIGINT IDs, and Product Image rules (`BR-17`–`BR-20`: JPEG/PNG/WebP only via `finfo` + `getimagesize()`, SVG rejected, 2 MB limit, 1×1–4096×4096, private `product_images` disk with UUID v4 keys, `DB::afterCommit()` cleanup, `Cache-Control: private, no-store`) are approved and implemented.
- **Remaining open / deferred questions (outside current MVP / local Demo scope):**
  - Account recovery, email verification, and additional privacy/session lifecycle administration beyond Sanctum cookie-based SPA authentication.
  - Production-scale lock-contention tuning, production MySQL deployment configuration, production log redaction/encryption policy, and authorization controls for any future non-MVP modules.
  - Historical inventory-cost transaction representation (updating current Cost Price never recalculates historical inventory costs).
  - Performance, availability/SLA, audit-retention, accessibility, and supported-environment targets.
  - Internal delivery workflow details beyond the confirmed status rules (`Pending → Processing → Completed`). Reporting remains outside the MVP unless separately approved.

### Classification of decisions

- **Confirmed business requirements:** Defined in [REQUIREMENTS.md](./REQUIREMENTS.md), including role-based operations, ownership, price confirmation, inventory safeguards, Order lifecycle, payment window, and restoration invariants.
- **Approved conceptual architecture:** Modular Monolith, module ownership boundaries, shared planned database, and Checkout as an application-level workflow.
- **Approved technical design decisions:** Approved schema strategies, transaction boundaries, API error envelope and request-field rules, deterministic role-list ordering, and the Role Assignment mutex protocol recorded in [SYSTEM_DESIGN.md](./SYSTEM_DESIGN.md) and [DATABASE_DESIGN.md](./DATABASE_DESIGN.md). These are design decisions, not claims that all application rules are implemented.
- **Implementation status:** All core MVP backend modules, scheduled commands, Product Image private storage, React frontend screens, 4-service Docker Compose packaging, coordinated backup/restore, and the isolated Local Docker Demo (`stockflow-demo`) are now implemented and verified locally; VPS/public production hosting, real payment gateways, and reporting remain deferred. See [IMPLEMENTATION_STATUS.md](./IMPLEMENTATION_STATUS.md) and [WEEK_7_REVIEW.md](./WEEK_7_REVIEW.md).
- **Remaining open / deferred details:** Account recovery, email verification, historical inventory-cost representation, production deployment/log-redaction policy, production MySQL tuning, performance/SLA targets, internal delivery details beyond status rules, and future non-MVP modules remain deferred and are not approved by implication.
- **Recommendations:** Detailed tests for concurrent and duplicate operations, narrow owner-controlled module interfaces, and explicit consistency contracts are recommendations supporting confirmed invariants.
- **Deferred scope:** Reporting, distributed services, real payment processing, courier integration, exchange-rate conversion, and unconfirmed account lifecycle workflows.

For module-specific responsibilities see [MODULE_BREAKDOWN.md](./MODULE_BREAKDOWN.md); for business workflows and state transitions see [SYSTEM_WORKFLOW.md](./SYSTEM_WORKFLOW.md).
