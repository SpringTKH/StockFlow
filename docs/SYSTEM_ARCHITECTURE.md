# StockFlow System Architecture

**Status:** Approved conceptual architecture baseline
**Scope:** MVP architecture; implementation mechanisms remain subject to the pending decisions in this document and [SYSTEM_WORKFLOW.md](./SYSTEM_WORKFLOW.md).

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
- One Laravel API application.
- One shared MySQL database with logical module data ownership boundaries.

The architecture is appropriate to the MVP's small-business scale and a relatively small development team. It provides clear responsibility boundaries without requiring distributed deployment, service-to-service infrastructure, or duplicated operational complexity. A single database also makes the required business consistency easier to reason about; it does not, by itself, enforce module ownership or settle the consistency mechanism.

The shared database is an architectural baseline, not permission for modules to modify one another's owned data. Exact persistence conventions and enforcement remain to be designed.

## 3. High-Level Architecture

### 3.1 Conceptual Layers

1. **React Presentation Layer** — Presents customer and internal workflows. It requests operations and displays results; it is not authoritative for permissions, prices, stock, payment deadlines, or business state.
2. **Laravel API Boundary** — Handles request-level concerns: establishes actor context, performs authentication and authorization, validates requests, and handles responses. It does not own business rules assigned to Business Modules. For example, Order Management owns cancellation eligibility, Inventory owns stock restoration rules, and the Application Workflow Layer coordinates cross-module cancellation or Checkout. Specific Laravel middleware, Policy, Gate, authentication, and API implementation choices are not finalized here.
3. **Application Workflow Layer** — Coordinates use cases that cross module boundaries, including Checkout. It orchestrates owner-controlled operations without becoming a data-owning module or relocating domain rules.
4. **Business Modules** — Own distinct business data and rules. Each module controls changes to its own state and exposes only the information or operations needed by other parts of the application.
5. **Persistence Layer** — The shared planned MySQL database stores application data. Logical ownership boundaries remain in force even though the conceptual architecture uses one database.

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
- **Preserve business consistency:** Checkout and cancellation/restoration must not produce partial business outcomes. The mechanism enforcing this invariant is still pending.
- **Avoid unnecessary abstraction:** Do not create generic coordinators, abstractions, or distributed services without a demonstrated need. Microservices are not required for this MVP.

## 5. Technology Stack

The planned and approved conceptual stack is:

- **Backend:** PHP 8.4 and Laravel
- **Frontend:** React, TypeScript, and Vite
- **Database:** MySQL
- **Version control:** Git and GitHub

No additional framework, queue, message broker, cloud service, or deployment infrastructure is selected by this architecture. The MySQL version and configuration are not confirmed. Conceptual stack choices do not establish that the tools have been installed or configured.

## 6. Architecture Constraints and Pending Decisions

The architecture baseline is approved; the decisions below remain open. “Pending” does not reverse module ownership or authorize silently selecting a technical mechanism.

### High priority: settle before implementing affected workflows

1. **Cross-module all-or-nothing consistency:** Decide how Checkout prevents an Order without its required Sales Deductions, or stock deduction without a successfully created Order; and how cancellation prevents a Cancelled Order without all required restorations or restorations without cancellation. The business invariant is required, but a transaction, locking, event, or persistence mechanism is not selected here.
2. **Aggregate Order Payment Status contract:** The approved architecture proposal's direction is for Order Management to own aggregate Order Payment Status, while Payment Simulation owns Payment Attempts. The exact interaction contract remains pending reconciliation with the draft System Design, which assigns “payment status” to Payment Management.
3. **Payment deadline equality:** Payment success before the 24-hour deadline qualifies; success exactly at the deadline and its arbitration against expiry remain unresolved. Preserve concurrency safety without deciding this boundary here.

### Medium priority

1. Define Checkout Idempotency Key and “same Checkout intent” semantics, particularly after `409 PRICE_CHANGED` when the Customer submits newly observed versions with the same intent and key.
2. Define consistency for saved-address validation and Order address-snapshot creation if the address changes concurrently.
3. Decide how role changes affect already-authenticated sessions.
4. Confirm which internal roles may see Payment Attempt details.
5. Confirm Staff and Viewer SKU visibility; Cost Price restrictions are confirmed.
6. Define how shared-database code conventions will uphold logical module ownership without unnecessary abstraction.
7. **Open question:** May unauthenticated users browse the product catalogue?
8. **Open question / deferred scope:** What internal account provisioning and lifecycle administration, if any, is needed beyond the currently confirmed MVP requirements?
9. **Open question:** Beyond the confirmed rules that Admin + Manager is permitted, Staff + Viewer is prohibited, and Customer cannot be combined with internal roles, which other role combinations, if any, are permitted?
10. **Open question:** Which roles may access Payment Simulation endpoints and operations?

### Other relevant open questions

- Authentication/session mechanism, token lifecycle, account recovery, email verification, and privacy/session behavior are not finalized. Password recovery and account lifecycle administration are outside the currently specified MVP scope unless separately approved.
- MySQL version/configuration; identifiers; money and quantity precision/rounding; physical data types; and the persisted-versus-derived representation of default currency remain undecided.
- SKU and inventory reference-number generation conventions; address format limits; Product image format, size, and storage; and inventory transaction detail remain open.
- Performance, availability, audit-retention, accessibility, and supported-environment targets are not specified.
- Internal delivery workflow details beyond the confirmed status rules are open. Reporting remains outside the MVP unless separately approved.

### Classification of decisions

- **Confirmed business requirements:** Defined in [REQUIREMENTS.md](./REQUIREMENTS.md), including role-based operations, ownership, price confirmation, inventory safeguards, Order lifecycle, payment window, and restoration invariants.
- **Approved conceptual architecture:** Modular Monolith, module ownership boundaries, shared planned database, and Checkout as an application-level workflow.
- **Draft technical design only:** Specific API examples, row locks, database transaction recipes, schedulers, persistence markers, and retry details in [SYSTEM_DESIGN.md](./SYSTEM_DESIGN.md) and [DATABASE_DESIGN.md](./DATABASE_DESIGN.md). They are not promoted to implementation decisions by this document.
- **Recommendations:** Detailed tests for concurrent and duplicate operations, narrow owner-controlled module interfaces, and explicit consistency contracts are recommendations supporting confirmed invariants.
- **Deferred scope:** Reporting, distributed services, real payment processing, courier integration, exchange-rate conversion, and unconfirmed account lifecycle workflows.

For module-specific responsibilities see [MODULE_BREAKDOWN.md](./MODULE_BREAKDOWN.md); for business workflows and state transitions see [SYSTEM_WORKFLOW.md](./SYSTEM_WORKFLOW.md).