# StockFlow Entity Catalogue

**Status:** Step 1 — Approved  
**Phase:** Database Architecture & ERD  
**Scope:** Conceptual entity identification and approved logical constraints

**Next step:** Step 2 — ERD Design

## 1. Purpose

This document records the conceptual entities identified for StockFlow, their responsibilities, and approved logical business constraints. A confirmed entity or business rule does not by itself approve a physical database implementation strategy; such strategies are identified separately below. This document does not define the complete physical database schema, Laravel models, migrations, or final SQL expressions.

The catalogue is based on the confirmed business requirements and the approved conceptual module boundaries. Existing database-design material is used as a design baseline, but unresolved implementation details remain open until reviewed in the relevant task step.

An item listed here is not automatically a separate database table. In particular, configuration values may be represented by a dedicated entity, a code/value field, or application configuration depending on the decision recorded below.

The approved conceptual model contains 16 main entities and the `USER_ROLE` junction table. MySQL 8.4 LTS is the target database; no MariaDB-specific behavior is assumed, and this document does not claim that physical DDL or generated-column expressions have been implemented.

## 2. Status Definitions

| Status | Meaning |
|---|---|
| **Confirmed** | The entity or logical business rule is accepted for the current conceptual design. This does not mean every physical implementation strategy is approved. |
| **Proposed** | A candidate design or physical implementation strategy that still requires review or approval. |
| **Open** | A decision has deliberately been left unresolved. Do not assume an implementation. |
| **Deferred** | Not included as an independent entity in the MVP design; may be reconsidered if requirements expand. |

## 3. Entity Catalogue

### 3.1 Identity & Access

| Entity | Status | Responsibility | Notes |
|---|---|---|---|
| **User** | Confirmed | Represents both external Customers and internal system users. Owns account identity and customer-owned records. | Customer `account_country` is nullable `CHAR(2)` ISO alpha-2. Default Currency is derived using backend-controlled Country-to-Currency configuration; do not store `default_currency`. |
| **Role** | Confirmed | Represents the supported authorization roles: Customer, Admin, Manager, Staff, and Viewer. | Role assignment is controlled by backend authorization rules. Role reference data is seeded idempotently. |
| **User Role** | Confirmed | Associates Users with Roles and supports the approved many-to-many User–Role relationship. | This is a junction entity, not a standalone business module. Confirmed role-combination restrictions remain enforced by application rules. |

**Permission is not included as an independent entity.** The current requirements and module design establish role-based authorization but do not require a separate Permission table or Role Permission junction table. Authorization details remain a backend responsibility; this catalogue does not rule out revisiting a permission data model if requirements change.

### 3.2 Product & Category

| Entity | Status | Responsibility | Notes |
|---|---|---|---|
| **Product** | Confirmed | Represents a product in the catalogue, including its identity, SKU, description, image reference, category association, and active/archive lifecycle. | SKU is required `VARCHAR(64)`, manually supplied by Admin or Manager at creation, globally unique with case-insensitive comparison, and immutable after creation. Archived Products retain their SKU, which cannot be reassigned. SKU format and validation remain open. Product owns catalogue information, not stock quantities. Optional `image_reference` is a Storage Key/relative path; `VARCHAR(512)` is proposed, not approved. |
| **Category** | Confirmed | Groups Products and has its own active/archive lifecycle. | Active Category names are unique case-insensitively and accent-sensitively after trimming leading/trailing whitespace; archived names may be reused. Reactivation must reject a conflict. The generated-column plus UNIQUE-index strategy is approved. |
| **Product Price** | Confirmed | Stores the current Selling Price and Cost Price for one Product in one supported currency. | Uses `currency_code CHAR(3)` as a foreign key to Currency. Each Product/Currency combination with a price has exactly one current record, enforced by `UNIQUE(product_id, currency_code)`; the record is updated in place, with no separate Price History entity or table in the MVP. `selling_price` and `cost_price` use nonnegative `DECIMAL(12,2)` values; zero is allowed. `price_version` starts at 1 and increments by exactly one only when Selling Price actually changes, including when restored to a previously used value; Cost Price and other field changes do not increment it. |

### 3.3 Inventory

| Entity | Status | Responsibility | Notes |
|---|---|---|---|
| **Inventory** | Confirmed | Represents the current stock balance for a Product. | Each Product has exactly one Inventory record, created with stock zero. `current_stock` uses `INT UNSIGNED`; stock changes must be represented through Inventory Transactions. |
| **Inventory Transaction** | Confirmed | Records an immutable stock movement and its audit context. | Covers Stock In, Stock Out, Stock Adjustment, Sales Deduction, and Cancellation Restoration. Quantity uses `INT UNSIGNED`, is stored positive, and `movement_direction` records `IN` or `OUT`; zero adjustment is rejected. A non-NULL `idempotency_key VARCHAR(128)` is globally unique; `reason VARCHAR(500)` is nullable; `created_at DATETIME(6)` is UTC, with no `updated_at`. Reference numbers use `INV-YYYYMMDD-NNNNNN`, are system-generated, globally unique, immutable, and concurrency-safe; generation must not use `COUNT(*) + 1`. |

### 3.4 Cart

| Entity | Status | Responsibility | Notes |
|---|---|---|---|
| **Cart** | Confirmed | Represents a Customer's shopping session/purchase intent. | Users may have multiple historical Carts and at most one Active Cart. The approved generated `active_user_id` plus UNIQUE-index strategy enforces this. Successful Checkout removes only consumed Cart Items and keeps the Cart Active; failed Checkout preserves the Cart, and replay does not clear items added later. Cart does not reserve stock or lock prices. |
| **Cart Item** | Confirmed | Represents a Product and requested quantity within a Cart. | The `(cart_id, product_id)` pair is unique. Quantity uses `INT UNSIGNED` with `CHECK(quantity > 0)`. It represents purchase intent, not a permanent price snapshot; Checkout revalidates product status, current price/version, currency, and stock. |

### 3.5 Order Management

| Entity | Status | Responsibility | Notes |
|---|---|---|---|
| **Order** | Confirmed | Represents a submitted customer purchase and owns its lifecycle and order-level financial snapshots. | `order_currency` references `CURRENCY.currency_code`. `subtotal`, `shipping_fee_snapshot`, and `total` use `DECIMAL(12,2)`. Subtotal is the sum of item unit price × quantity; total is subtotal + shipping-fee snapshot. Order Management owns Order Status and aggregate Payment Status; Payment Attempt Status is separate. A cancellation reason is required when cancelled. |
| **Order Item** | Confirmed | Represents a purchased product line within an Order. | Preserves product name, required `sku_snapshot VARCHAR(64)`, quantity, unit price, and currency snapshots. Quantity uses `INT UNSIGNED`; `unit_price_snapshot` uses `DECIMAL(12,2)`. The currency snapshot must equal its parent Order currency and has no separate Currency foreign key. |
| **Order Address Snapshot** | Confirmed | Preserves the delivery address selected when an Order is created. | Separate from the reusable Saved Address. Later Saved Address edits or deletion must not change this historical snapshot. |
| **Checkout Idempotency** | Confirmed | Stores a Customer-scoped binding between an Idempotency Key and the original Checkout Intent Fingerprint. | `idempotency_key VARCHAR(128) NOT NULL`; SHA-256 fingerprint is `BINARY(32)`; `UNIQUE(customer_id, idempotency_key)`. Records are permanently retained for MVP. The fingerprint excludes observed `price_versions` and client-submitted amounts. `order_id` remains null until successful Checkout associates the record with its resulting Order; a `409 PRICE_CHANGED` preserves the binding for retry. Exact canonical serialization remains deferred. |

### 3.6 Payment

| Entity | Status | Responsibility | Notes |
|---|---|---|---|
| **Payment Attempt** | Confirmed | Records an individual simulated payment attempt for an Order. | `method VARCHAR(32) NOT NULL`; `idempotency_key VARCHAR(128) NOT NULL`, compared case-sensitively. Payment Simulation owns attempts and their statuses. Customers may view attempts for their own Orders; Admin, Manager, and Staff may view attempts across Orders; Viewer cannot view attempts. Each Order may have at most one Pending attempt; the nullable generated `pending_order_id` and UNIQUE-index strategy is explicitly approved in M-09. Attempt outcomes and corresponding aggregate Order Payment Status updates occur in the same MySQL transaction, as approved; only detailed application-level coordination mechanics remain open. Attempt creation locks Order before checking for an existing Pending attempt and rejects ineligible Orders. `payment_deadline` is 24 hours after successful Order creation; a payment qualifies only when `success_confirmed_at < payment_deadline`, so equality does not qualify. |

### 3.7 Shipping Address

| Entity | Status | Responsibility | Notes |
|---|---|---|---|
| **Saved Address** | Confirmed | Stores a reusable delivery address owned by a Customer. | Customers manage only their own saved addresses. Country uses `CHAR(2)` ISO alpha-2. A selected address is copied into an Order Address Snapshot, also using `CHAR(2)` country, at order creation. At most one address per User is Default; the approved generated `default_user_id` plus UNIQUE-index strategy enforces this. |

### 3.8 Configuration & Reference Data

| Entity | Status | Responsibility / intended use | Decision |
|---|---|---|---|
| **Currency** | Confirmed | Independent reference entity for currencies supported by StockFlow. | `currency_code CHAR(3)` is the primary key; `currency_name` stores the human-readable name. Supported codes are MYR, SGD, and USD. Product Price and Order reference this key; Order Item stores a matching currency snapshot without a separate Currency foreign key. Currency seed data is idempotent. |

Country is not a separate entity in the MVP. `USER.account_country` is stored separately from `SAVED_ADDRESS.country`, both as ISO alpha-2 codes in `CHAR(2)`, while backend-controlled configuration maps Malaysia → MYR, Singapore → SGD, and United States → USD. Whether API inputs use country names or alpha-2 codes remains undecided. Do not create a Country table or Country-to-Currency mapping table. Shipping Fee Configuration is also not a separate MVP entity; fixed fees remain backend configuration and are snapshotted into Orders.

## 4. Entity and Module Ownership

The catalogue follows the approved conceptual ownership boundaries:

| Module | Owned entities |
|---|---|
| Identity & Access | User, Role, User Role |
| Product & Category | Product, Category, Product Price |
| Inventory | Inventory, Inventory Transaction |
| Cart | Cart, Cart Item |
| Order Management | Order, Order Item, Order Address Snapshot, Checkout Idempotency |
| Payment Simulation | Payment Attempt |
| Shipping Address | Saved Address |
| Shared reference/configuration | Currency; Country-to-Currency mapping and fixed shipping fees are backend-controlled configuration |

The application workflow layer coordinates cross-module operations such as Checkout, cancellation, and expiry. It is not an entity owner and does not introduce a generic workflow data entity by itself.

## 5. Important Conceptual Boundaries

1. **Product and Inventory are separate responsibilities.** Product describes what is sold; Inventory records how much stock is available and how it changes.
2. **Product Price is separate from Product.** A Product can have currency-specific Selling Price and Cost Price records. Customer-facing price visibility and internal Cost Price access remain subject to backend authorization.
3. **Cart is purchase intent, not a reservation.** Adding a Cart Item does not reserve stock or freeze a price. Successful Checkout consumes only its Cart Items and retains the Active Cart; failed Checkout preserves the Cart.
4. **Order records preserve history.** Order Item, order currency, shipping fee, and delivery address information must remain historically stable after the source Product, price, account country, or Saved Address changes. All monetary values use `DECIMAL(12,2)` and exact decimal arithmetic; no `FLOAT` or `DOUBLE`.
5. **Payment Attempt is not Order.** Multiple attempts may exist for one Order; attempt history must not be collapsed into a single mutable payment-attempt record. Payment Simulation owns individual attempts and statuses, while Order Management owns aggregate Order Payment Status.
6. **Saved Address and Order Address Snapshot are different entities.** One is reusable customer data; the other is immutable historical order data.
7. **Authorization is not represented by an assumed Permission table.** The backend enforces role-based access using the confirmed role rules and module boundaries.
8. **Reference data does not automatically imply a management interface.** Currency may be populated through controlled seed/reference data. A dedicated administration screen is not part of this entity decision.
9. **Quantities are whole numbers.** Inventory, Cart Item, Order Item, and Inventory Transaction quantities use `INT UNSIGNED`; fractional quantities are unsupported. Stock must not become negative. Stock Adjustment input may be positive or negative, while the stored transaction quantity is positive and direction is `IN` or `OUT`; zero adjustment is rejected.
10. **Approved uniqueness strategies are distinguished from logical rules.** Active Category names use a generated nullable value and UNIQUE index with case-insensitive, accent-sensitive comparison after trimming; Active Cart per User and Default Saved Address per User use their respective generated nullable values and UNIQUE indexes; Pending Payment Attempt uniqueness uses the approved generated `pending_order_id` and UNIQUE index (M-09).

## 6. Explicitly Excluded or Deferred Candidates

| Candidate | Status | Reason |
|---|---|---|
| Permission | Deferred / not currently required | No explicit requirement for a Permission entity or Role Permission mapping. Current role-based authorization is enforced by backend rules. |
| Role Permission | Deferred / not currently required | Depends on a separately approved permission data model, which is not currently required. |
| Shipping Fee Configuration | Deferred | MVP uses a fixed fee supplied by backend configuration; the actual fee is snapshotted on Order. |
| Exchange Rate | Deferred | Automatic currency conversion is not supported in the MVP. |
| Product Image as a separate entity | Deferred | Current conceptual design uses an image reference on Product; multiple images and image metadata have not been established as requirements. |
| Supplier / Purchase Order | Deferred | Not part of the current confirmed MVP business scope. |
| Refund | Deferred | No confirmed refund workflow or refund-record requirements in the current scope. |
| Reporting entity/module | Deferred | No separate reporting data ownership has been established. |

## 7. Step 1 Decisions

The following decisions were reviewed and accepted for this step:

- The conceptual entity catalogue is organized around the existing business modules and their data ownership boundaries.
- **Currency** is included as an independent entity keyed by `currency_code`, initially supporting MYR, SGD, and USD.
- **Country** is not a separate MVP entity; the explicit Country-to-Currency mapping is backend-controlled configuration.
- **Shipping Fee Configuration** is deferred as an independent entity for the MVP. Backend configuration supplies the fixed fee, while Order preserves the charged amount and currency.
- The fixed shipping fees are Malaysia: MYR 0.00; Singapore: SGD 5.00; United States: USD 10.00. The fee is charged once per Order and is snapshotted at Order creation.
- No standalone Permission or Role Permission entity is added at this stage.
- Product and Inventory have a mandatory one-to-one relationship. Approved physical decisions include `BIGINT UNSIGNED AUTO_INCREMENT` identifiers, country/currency key representations, selected generated-column uniqueness strategies, the Order Item SKU snapshot, idempotency storage, and payment attempt fields. These decisions are documented here and in the ERD; no physical SQL or migrations are claimed as implemented.

## 8. Open Items Carried Forward

These matters remain for later design work:

- Remaining unapproved field lengths and validation details; identifiers use the approved `BIGINT UNSIGNED AUTO_INCREMENT` convention and approved key lengths are documented in the relevant entity notes.
- Cart quantity upper bounds and inventory-cost historical representation.
- SKU format/validation rules and Product Image storage, format, size, and validation rules.
- Checkout Idempotency canonical serialization, detailed concurrency behavior, and handling of pre-order failures other than `409 PRICE_CHANGED`; retention is permanent for the MVP.

## 9. Source Documents

- `REQUIREMENTS.md` — confirmed business behaviour and MVP scope.
- `SYSTEM_ARCHITECTURE.md` — system-level architectural principles and boundaries.
- `MODULE_BREAKDOWN.md` — approved conceptual module responsibilities and data ownership.
- `SYSTEM_WORKFLOW.md` — actor workflows and business transitions.
- `SYSTEM_DESIGN.md` — supporting design material; draft technical mechanisms are not automatically treated as approved.
- `DATABASE_DESIGN.md` — existing conceptual database baseline and unresolved database decisions.
