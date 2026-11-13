# StockFlow Entity Catalogue

**Status:** Step 1 — Approved  
**Phase:** Database Architecture & ERD  
**Scope:** Conceptual entity identification and responsibility boundaries  
**Next step:** Step 2 — ERD Design

## 1. Purpose

This document records the conceptual entities identified for StockFlow and the responsibilities of each entity. It establishes the starting point for the ERD; it does not define the complete physical database schema, Laravel models, migrations, column types, or final foreign-key implementation.

The catalogue is based on the confirmed business requirements and the approved conceptual module boundaries. Existing database-design material is used as a design baseline, but unresolved implementation details remain open until reviewed in the relevant task step.

An item listed here is not automatically a separate database table. In particular, configuration values may be represented by a dedicated entity, a code/value field, or application configuration depending on the decision recorded below.

## 2. Status Definitions

| Status | Meaning |
|---|---|
| **Confirmed** | The entity or design direction is accepted for the current conceptual design. This does not mean every attribute or physical constraint is finalized. |
| **Proposed** | A candidate design direction that still requires review or approval. |
| **Open** | A decision has deliberately been left unresolved. Do not assume an implementation. |
| **Deferred** | Not included as an independent entity in the MVP design; may be reconsidered if requirements expand. |

## 3. Entity Catalogue

### 3.1 Identity & Access

| Entity | Status | Responsibility | Notes |
|---|---|---|---|
| **User** | Confirmed | Represents both external Customers and internal system users. Owns account identity and customer-owned records. | Account Country determines a Customer's default currency. The exact persistence/derivation approach for default currency remains a later design detail. |
| **Role** | Confirmed | Represents the supported authorization roles: Customer, Admin, Manager, Staff, and Viewer. | Role assignment is controlled by backend authorization rules. |
| **User Role** | Confirmed | Associates Users with Roles and supports the approved many-to-many User–Role relationship. | This is a junction entity, not a standalone business module. Confirmed role-combination restrictions remain enforced by application rules. |

**Permission is not included as an independent entity.** The current requirements and module design establish role-based authorization but do not require a separate Permission table or Role Permission junction table. Authorization details remain a backend responsibility; this catalogue does not rule out revisiting a permission data model if requirements change.

### 3.2 Product & Category

| Entity | Status | Responsibility | Notes |
|---|---|---|---|
| **Product** | Confirmed | Represents a product in the catalogue, including its identity, SKU, description, image reference, category association, and active/archive lifecycle. | Product owns catalogue information, not stock quantities. Product archival must preserve historical order and inventory records. |
| **Category** | Confirmed | Groups Products and has its own active/archive lifecycle. | Archived categories remain associated with historical products; archived category names may be reused subject to the established rules. |
| **Product Price** | Confirmed | Stores the current Selling Price and Cost Price for one Product in one supported currency. | A Product may have multiple currency-specific price records, or none. The `(product, currency)` pair is unique. Selling Price versioning is part of this entity's responsibility. |

### 3.3 Inventory

| Entity | Status | Responsibility | Notes |
|---|---|---|---|
| **Inventory** | Confirmed | Represents the current stock balance for a Product. | The conceptual baseline specifies one Inventory record per Product and an initial stock quantity of zero. Stock changes must be represented through Inventory Transactions. |
| **Inventory Transaction** | Confirmed | Records an immutable stock movement and its audit context. | Covers Stock In, Stock Out, Stock Adjustment, Sales Deduction, and Cancellation Restoration. Reversal is represented by a linked transaction, not a separate entity or transaction type. |

### 3.4 Cart

| Entity | Status | Responsibility | Notes |
|---|---|---|---|
| **Cart** | Confirmed | Represents a Customer's shopping session/purchase intent. | Cart does not reserve stock or lock product prices. The current draft design allows historical carts and proposes at most one active cart per user; the latter constraint requires confirmation against the business requirements before physical implementation. |
| **Cart Item** | Confirmed | Represents a Product and requested quantity within a Cart. | The conceptual baseline identifies a unique Cart–Product pair. Checkout revalidates product status, price, currency, and stock. |

### 3.5 Order Management

| Entity | Status | Responsibility | Notes |
|---|---|---|---|
| **Order** | Confirmed | Represents a submitted customer purchase and owns its lifecycle and order-level financial snapshots. | Retains order currency, subtotal, shipping-fee snapshot, total, order status, and aggregate payment status. Order status and payment status are distinct concepts. |
| **Order Item** | Confirmed | Represents a purchased product line within an Order. | Preserves product name, SKU, quantity, unit price, and currency snapshots so later catalogue or price changes do not rewrite history. |
| **Order Address Snapshot** | Confirmed | Preserves the delivery address selected when an Order is created. | Separate from the reusable Saved Address. Later Saved Address edits or deletion must not change this historical snapshot. |

### 3.6 Payment

| Entity | Status | Responsibility | Notes |
|---|---|---|---|
| **Payment Attempt** | Confirmed | Records an individual simulated payment attempt for an Order. | One Order may have multiple attempts. Attempt-level status and history are separate from the aggregate payment status stored on Order. Payment Simulation owns attempt records and attempt statuses. |

### 3.7 Shipping Address

| Entity | Status | Responsibility | Notes |
|---|---|---|---|
| **Saved Address** | Confirmed | Stores a reusable delivery address owned by a Customer. | Customers manage only their own saved addresses. A selected address is copied into an Order Address Snapshot at order creation. |

### 3.8 Configuration & Reference Data

| Candidate | Status | Responsibility / intended use | Decision |
|---|---|---|---|
| **Currency** | Confirmed | Central reference for currencies supported by StockFlow. | Treat as an independent conceptual entity. The initial supported currencies are MYR, SGD, and USD. Product Price and order-related monetary values must identify their currency. This does not imply exchange-rate conversion or a currency-conversion feature. |
| **Country** | Open | Candidate reference data for supported countries and country-based account behaviour. | Keep as a candidate, but do not yet require a dedicated `countries` table. The requirements confirm that Account Country determines default currency through a Country-to-Currency mapping and that account country and shipping-address country are distinct. Whether Country is an independent entity or a validated country-code value/configuration remains open. The currently supported country/currency combinations are Malaysia/MYR, Singapore/SGD, and United States/USD; the mapping must remain explicit rather than assuming every country can have only one currency in general. |
| **Shipping Fee Configuration** | Deferred | Candidate for storing configurable shipping-fee rules. | Do not create an independent entity for the MVP. The current requirement uses one fixed shipping fee per Order, independent of item count or order value. Provide the fee through backend configuration and preserve the actual charged amount and currency in the Order snapshot. The confirmed MVP values are Malaysia: MYR 0.00; Singapore: SGD 5.00; United States: USD 10.00. These are StockFlow pricing values, not courier quotations. Reconsider a table if country-, region-, weight-, method-, or time-based rules are introduced. |

## 4. Entity and Module Ownership

The catalogue follows the approved conceptual ownership boundaries:

| Module | Owned entities |
|---|---|
| Identity & Access | User, Role, User Role |
| Product & Category | Product, Category, Product Price |
| Inventory | Inventory, Inventory Transaction |
| Cart | Cart, Cart Item |
| Order Management | Order, Order Item, Order Address Snapshot |
| Payment Simulation | Payment Attempt |
| Shipping Address | Saved Address |
| Shared reference/configuration | Currency; Country remains open; Shipping Fee Configuration is deferred |

The application workflow layer coordinates cross-module operations such as Checkout, cancellation, and expiry. It is not an entity owner and does not introduce a generic workflow data entity by itself.

## 5. Important Conceptual Boundaries

1. **Product and Inventory are separate responsibilities.** Product describes what is sold; Inventory records how much stock is available and how it changes.
2. **Product Price is separate from Product.** A Product can have currency-specific Selling Price and Cost Price records. Customer-facing price visibility and internal Cost Price access remain subject to backend authorization.
3. **Cart is purchase intent, not a reservation.** Adding a Cart Item does not reserve stock or freeze a price.
4. **Order records preserve history.** Order Item, order currency, shipping fee, and delivery address information must remain historically stable after the source Product, price, account country, or Saved Address changes.
5. **Payment Attempt is not Order.** Multiple attempts may exist for one Order; attempt history must not be collapsed into a single mutable payment-attempt record.
6. **Saved Address and Order Address Snapshot are different entities.** One is reusable customer data; the other is immutable historical order data.
7. **Authorization is not represented by an assumed Permission table.** The backend enforces role-based access using the confirmed role rules and module boundaries.
8. **Reference data does not automatically imply a management interface.** Currency may be populated through controlled seed/reference data. A dedicated administration screen is not part of this entity decision.

## 6. Explicitly Excluded or Deferred Candidates

| Candidate | Status | Reason |
|---|---|---|
| Permission | Deferred / not currently required | No explicit requirement for a Permission entity or Role Permission mapping. Current role-based authorization is enforced by backend rules. |
| Role Permission | Deferred / not currently required | Depends on a separately approved permission data model, which is not currently required. |
| Shipping Fee Configuration | Deferred | MVP uses a fixed fee supplied by backend configuration; the actual fee is snapshotted on Order. |
| Country as a dedicated table | Open | Country-based currency behaviour is confirmed, but the need for a standalone reference table is not yet decided. |
| Exchange Rate | Deferred | Automatic currency conversion is not supported in the MVP. |
| Product Image as a separate entity | Deferred | Current conceptual design uses an image reference on Product; multiple images and image metadata have not been established as requirements. |
| Supplier / Purchase Order | Deferred | Not part of the current confirmed MVP business scope. |
| Refund | Deferred | No confirmed refund workflow or refund-record requirements in the current scope. |
| Reporting entity/module | Deferred | No separate reporting data ownership has been established. |

## 7. Step 1 Decisions

The following decisions were reviewed and accepted for this step:

- The conceptual entity catalogue is organized around the existing business modules and their data ownership boundaries.
- **Currency** is included as an independent conceptual entity, initially supporting MYR, SGD, and USD.
- **Country** remains an open candidate; a dedicated Country table is not yet mandated.
- **Shipping Fee Configuration** is deferred as an independent entity for the MVP. Backend configuration supplies the fixed fee, while Order preserves the charged amount and currency.
- No standalone Permission or Role Permission entity is added at this stage.
- The catalogue identifies entities and their responsibilities only. Detailed cardinalities, primary/foreign keys, nullability, indexes, unique constraints, and physical schema choices belong to Step 2 and subsequent database-design review.

## 8. Open Items Carried Forward

These matters are intentionally not resolved by Step 1 and must be addressed in the relevant later design work:

- Whether Country is a dedicated reference table or a validated country-code/configuration value.
- How the Country-to-Currency mapping is represented and maintained.
- Whether a User's default currency is stored or derived from Account Country.
- Exact entity attributes, primary keys, foreign keys, relationship cardinalities, nullability, unique constraints, and indexes.
- Physical data types, identifier formats, money precision, quantity precision, and rounding rules.
- Inventory transaction detail and historical inventory-cost representation.
- SKU, reference-number, and idempotency-key formats.
- Product image storage, format, size, and validation rules.
- Physical enforcement strategy for conditional constraints, including any rule that remains a proposal rather than a confirmed business requirement.
- Final contract for aggregate Order Payment Status ownership and Payment Attempt outcomes.

## 9. Source Documents

- `REQUIREMENTS.md` — confirmed business behaviour and MVP scope.
- `SYSTEM_ARCHITECTURE.md` — system-level architectural principles and boundaries.
- `MODULE_BREAKDOWN.md` — approved conceptual module responsibilities and data ownership.
- `SYSTEM_WORKFLOW.md` — actor workflows and business transitions.
- `SYSTEM_DESIGN.md` — supporting design material; draft technical mechanisms are not automatically treated as approved.
- `DATABASE_DESIGN.md` — existing conceptual database baseline and unresolved database decisions.
