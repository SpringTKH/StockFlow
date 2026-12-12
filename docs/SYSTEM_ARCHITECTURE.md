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

**Implementation status (Week 5 Day 5):** Laravel 13.42, PHP 8.4, and MySQL 8.4
are present in the reviewed environment. The backend implements session
authentication, registration, role assignment, Category, Product, Product Price,
Customer catalogue, read-only Inventory availability, Inventory read APIs,
Inventory Transaction History, Manual Reversal, the Stock Adjustment domain
service (no production HTTP route yet), Order Query APIs, Order Status
Transitions, and atomic Order Cancellation with Inventory Cancellation
Restoration. Cart, Checkout (Order creation), Stock In/Out HTTP endpoints,
Payment Simulation, Saved Shipping Addresses, and the 24-hour Payment Expiry
scheduler remain future work despite their database structures. Laravel web/Vite
scaffolding also remains; removing it is not part of this closeout.

The React, TypeScript and Vite frontend is implemented for authentication,
Category management, Product list/detail and management, Product Pricing, and
the Customer catalogue. Its shared API client integrates these screens with
the Week 4 Laravel API. Product, Inventory, and Order resource IDs are serialized
as decimal strings to preserve the approved unsigned BIGINT identifiers.
Inventory Management and Order Management frontend screens are not yet
implemented.

Week 5 Day 5 focused Backend integration, concurrency, failure-path, and
authorization regression tests passed against the guarded MySQL `stockflow_test`
database (see [IMPLEMENTATION_STATUS.md](./IMPLEMENTATION_STATUS.md) and
[WEEK_5_REVIEW.md](./WEEK_5_REVIEW.md));
`ProductApiTest.php` retains a pre-existing MySQL error `1044` environment
limitation for `CREATE TEMPORARY TABLE`. Live browser evidence remains partial
from Week 4: Visitor and Admin browser flows and session restoration after
refresh were Manually Verified (Developer-confirmed), while Customer, Manager,
Staff, and Viewer browser flows remain unverified. See
[IMPLEMENTATION_STATUS.md](./IMPLEMENTATION_STATUS.md) and
[WEEK_4_REVIEW.md](./WEEK_4_REVIEW.md).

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
- **Preserve business consistency:** Checkout and cancellation/restoration must not produce partial business outcomes. Approved transaction boundaries are documented in [SYSTEM_DESIGN.md](./SYSTEM_DESIGN.md). The lock ordering for the Inventory and Order services implemented in Week 5 has been documented and tested against targeted concurrency scenarios. Lock-ordering decisions for workflows that have not yet been implemented, including Checkout, Payment, and Expiry, remain open.
- **Avoid unnecessary abstraction:** Do not create generic coordinators, abstractions, or distributed services without a demonstrated need. Microservices are not required for this MVP.

## 5. Technology Stack

The planned and approved conceptual stack is:

- **Backend:** PHP 8.4 and Laravel
- **Frontend:** React, TypeScript, and Vite
- **Database:** MySQL 8.4 LTS target
- **Version control:** Git and GitHub

No additional framework, queue, message broker, cloud service, or deployment infrastructure is selected by this architecture. MySQL configuration is not confirmed. Conceptual stack choices do not establish that the tools have been installed or configured.

## 6. Architecture Constraints and Pending Decisions

The architecture baseline and approved schema decisions remain in force unless
superseded by the Task 2.7 Human Review Decision Register. Implementation
status and planned work are distinct from those design decisions. An open
implementation detail does not reverse module ownership.

### Approved consistency contract

Successful Checkout and cancellation/restoration use the approved all-or-
nothing MySQL transaction boundaries. Payment Success uses the approved
two-phase persistence and recovery process; expiry arbitrates success safely,
updates remaining attempts, and restores each Sales Deduction at most once.
The detailed lock ordering for Role Assignment uses the approved Admin Role Row
Mutex protocol described below. Implemented Week 5 Inventory and Order services
follow the consistent lock hierarchy `orders → inventory_transactions (ASC) → products (ASC) → inventories (ASC)`
(with `StockAdjustmentService` and `ManualReversalService` preserving compatible
`Product → Inventory` ordering). Lock ordering for unimplemented Checkout,
Payment Simulation, and Payment Expiry workflows remains open.
Scheduler commands are planned work; their clock source, precision, batch
size, and lock-contention behavior remain open.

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

### Medium priority

1. Define Checkout Idempotency response storage and other schema details. The confirmed lifecycle principles are in [REQUIREMENTS.md](./REQUIREMENTS.md); they do not approve response or status columns.
2. Staff and Viewer may view SKU under approved TD-10; they must not view Cost
   Price. Customers must not view SKU or Cost Price.
3. Define how shared-database code conventions will uphold logical module ownership without unnecessary abstraction.
4. **Open question / deferred scope:** What internal account provisioning and lifecycle administration, if any, is needed beyond the currently confirmed MVP requirements?
5. Other multi-role combinations remain unapproved and are rejected until
   explicitly approved. Admin + Manager is allowed; Staff + Viewer and Customer
   with any internal role are prohibited.

### Other relevant open questions

- Account recovery, email verification, and additional privacy/session behavior are not finalized. Sanctum cookie-based SPA authentication is approved; password recovery and account lifecycle administration are outside the currently specified MVP scope unless separately approved.
- First Admin provisioning uses a separate controlled Artisan Command; the
  command remains planned work. This does not approve public registration or
  the Role Assignment API as a bootstrap path. It must use the approved Admin
  Role Row Mutex; detailed repeat/concurrency behavior remains deferred to
  the First Admin provisioning task.
- Lock ordering for other workflows, payment-attempt/success-marker handling
  on cancelled orders, time source and precision, expiry batch size, and
  lock contention remain open.
- Payment failure reason sanitization, production log redaction/encryption policy, and rate-limit values remain open. The temporary validation endpoint was removed.
- Backend authorization and field-level controls exist for implemented APIs; future-module controls remain unimplemented.
- MySQL configuration, remaining unapproved field lengths, money presentation/serialization, and other unspecified schema details remain undecided. Approved identifiers use `BIGINT UNSIGNED AUTO_INCREMENT`; approved money uses `DECIMAL(12,2)` with exact decimal arithmetic, and stock/quantity use `INT UNSIGNED`.
- SKU format/validation; address format limits; Product image format, size, and storage; and additional inventory transaction detail remain open. Inventory Reference Number format and uniqueness are confirmed.
- Performance, availability, audit-retention, accessibility, and supported-environment targets are not specified.
- Internal delivery workflow details beyond the confirmed status rules are open. Reporting remains outside the MVP unless separately approved.

### Classification of decisions

- **Confirmed business requirements:** Defined in [REQUIREMENTS.md](./REQUIREMENTS.md), including role-based operations, ownership, price confirmation, inventory safeguards, Order lifecycle, payment window, and restoration invariants.
- **Approved conceptual architecture:** Modular Monolith, module ownership boundaries, shared planned database, and Checkout as an application-level workflow.
- **Approved technical design decisions:** Approved schema strategies, transaction boundaries, API error envelope and request-field rules, deterministic role-list ordering, and the Role Assignment mutex protocol recorded in [SYSTEM_DESIGN.md](./SYSTEM_DESIGN.md) and [DATABASE_DESIGN.md](./DATABASE_DESIGN.md). These are design decisions, not claims that all application rules are implemented.
- **Implementation status:** The Week 2 review is a historical snapshot. Authentication, implemented-resource RBAC (`CategoryPolicy`, `ProductPolicy`, `InventoryPolicy`, `OrderPolicy`), catalogue workflows, Inventory read/history/reversal APIs, Stock Adjustment domain service, and Order query/transition/cancellation workflows now exist in the backend; Stock Adjustment/Stock In/Stock Out production routes, Cart, Checkout, Payment Simulation, Saved Addresses, scheduler commands, and Inventory/Order frontend screens remain planned. See [IMPLEMENTATION_STATUS.md](./IMPLEMENTATION_STATUS.md).
- **Remaining draft details:** Checkout response-storage schema, exact request field set for canonical fingerprints, lock ordering outside Role Assignment, unspecified input validation, and other expressly open items remain questions; they are not approved by implication.
- **Recommendations:** Detailed tests for concurrent and duplicate operations, narrow owner-controlled module interfaces, and explicit consistency contracts are recommendations supporting confirmed invariants.
- **Deferred scope:** Reporting, distributed services, real payment processing, courier integration, exchange-rate conversion, and unconfirmed account lifecycle workflows.

For module-specific responsibilities see [MODULE_BREAKDOWN.md](./MODULE_BREAKDOWN.md); for business workflows and state transitions see [SYSTEM_WORKFLOW.md](./SYSTEM_WORKFLOW.md).
