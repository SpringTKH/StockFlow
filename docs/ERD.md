# StockFlow Entity Relationship Diagram (ERD)

**Status:** Approved logical ERD with partial implementation snapshot | **Phase:** Database Architecture & ERD

**Scope:** Conceptual relationships, cardinalities, keys, nullability, and logical constraints. It distinguishes confirmed business rules, partial implementation, proposed physical strategies, and open decisions; it is not a complete physical SQL schema and does not prescribe Laravel migrations or Eloquent implementation.

## 1. Design Basis

This document is based on:

- `REQUIREMENTS.md` as the authority for confirmed business behaviour.
- `ENTITY_CATALOG.md` as the approved Step 1 entity catalogue and logical-constraint baseline.
- `MODULE_BREAKDOWN.md` as the approved conceptual module ownership baseline.
- `SYSTEM_WORKFLOW.md` and `SYSTEM_DESIGN.md` for approved workflow and API context.
- `DATABASE_DESIGN.md` as the current database-design baseline, reconciled with the approved sources above.

The diagram includes the confirmed `CURRENCY` entity keyed by `currency_code`, the `CHECKOUT_IDEMPOTENCY` entity, and the approved entity and relationship changes. `Country` remains a code/value and mapping concern; a dedicated Country table is not assumed. Shipping fee configuration remains outside the MVP entity model.

The reviewed MySQL schema is partially implemented; the diagram is not evidence
that every shown field or constraint exists. Physical entity primary keys use
`id`, foreign keys use `{entity}_id`, `CURRENCY.currency_code` is its natural
primary key, and `USER_ROLE` uses `(user_id, role_id)`. The optional
`PRODUCT.image_reference` attribute is implemented by an additive migration.
Product-to-Inventory cardinality below follows the later approved Day 6
availability contract; the former mandatory-row description is historical.

**Status labels:**

- **Confirmed** — supported by confirmed requirements or an approved design decision.
- **Proposed** — a physical implementation option that is not approved.
- **Open** — a decision requiring project-owner confirmation.

## 2. Updated Conceptual ERD

```mermaid
erDiagram
    USER {
        identifier id PK
        string account_country "nullable CHAR(2), ISO alpha-2"
    }

    ROLE {
        identifier id PK
        string role_name UK
    }

    USER_ROLE {
        identifier user_id PK, FK
        identifier role_id PK, FK
    }

    CATEGORY {
        identifier id PK
        string name
        boolean is_active
        string active_category_name "approved generated value and UNIQUE index; trim, case-insensitive, accent-sensitive"
    }

    PRODUCT {
        identifier id PK
        identifier category_id FK
        string sku UK "VARCHAR(64); case-insensitive; provided at creation; immutable"
        string name
        string description
        string image_reference "nullable VARCHAR(512); private UUID v4 Storage Key"
        boolean is_active
    }

    CURRENCY {
        string currency_code PK "CHAR(3)"
        string currency_name
    }

    PRODUCT_PRICE {
        identifier id PK
        identifier product_id FK
        string currency_code FK "UNIQUE with product_id"
        decimal selling_price "DECIMAL(12,2); nonnegative, zero allowed"
        decimal cost_price "DECIMAL(12,2); nonnegative, zero allowed"
        integer price_version "initially 1; +1 per actual Selling Price change"
    }

    INVENTORY {
        identifier id PK
        identifier product_id FK, UK
        int current_stock "INT UNSIGNED"
    }

    INVENTORY_TRANSACTION {
        identifier id PK
        identifier inventory_id FK
        identifier user_id FK "nullable"
        identifier order_id FK "nullable"
        identifier reversal_of_transaction_id FK "nullable, unique"
        identifier restores_transaction_id FK "nullable, unique"
        string idempotency_key "nullable VARCHAR(128), globally unique when present"
        string reference_number UK "INV-YYYYMMDD-NNNNNN"
        string transaction_type
        string movement_direction
        int quantity "INT UNSIGNED; positive"
        string reason "VARCHAR(500), nullable"
        datetime created_at "DATETIME(6), UTC; no updated_at"
    }

    ORDER {
        identifier id PK
        identifier customer_id FK
        identifier cancelled_by FK "nullable"
        string order_status
        string payment_status
        string order_currency FK "CHAR(3)"
        decimal subtotal "DECIMAL(12,2)"
        decimal shipping_fee_snapshot "DECIMAL(12,2)"
        decimal total "DECIMAL(12,2)"
        string cancellation_reason "required when cancelled"
        datetime created_at
    }

    CHECKOUT_IDEMPOTENCY {
        identifier id PK
        identifier customer_id FK
        string idempotency_key "VARCHAR(128); NOT NULL; UNIQUE with customer_id"
        string intent_fingerprint "SHA-256 BINARY(32); permanently retained"
        identifier order_id FK "nullable until successful Checkout"
        string outcome_status "VARCHAR(32); IN_PROGRESS, SUCCEEDED, PRICE_CHANGED"
        integer http_status "nullable SMALLINT UNSIGNED"
        json response_payload "nullable JSON replay payload"
        datetime created_at
        datetime updated_at
    }

    ORDER_ITEM {
        identifier id PK
        identifier order_id FK
        identifier product_id FK
        int quantity "INT UNSIGNED"
        string product_name_snapshot
        string sku_snapshot "required VARCHAR(64)"
        decimal unit_price_snapshot "DECIMAL(12,2)"
        string currency_code "snapshot; no FK"
    }

    PAYMENT_ATTEMPT {
        identifier id PK
        identifier order_id FK
        string method "VARCHAR(32); NOT NULL"
        string idempotency_key "VARCHAR(128); NOT NULL; case-sensitive"
        string attempt_status
        datetime attempted_at
        string failure_reason "nullable"
        datetime success_confirmed_at "nullable"
        identifier pending_order_id UK "approved M-09; generated, nullable unless Pending"
    }

    SAVED_ADDRESS {
        identifier id PK
        identifier user_id FK
        string recipient_full_name
        string contact_phone_number
        string address_line_1
        string address_line_2 "nullable"
        string city_or_town
        string state_or_province
        string postal_code
        string country "CHAR(2), ISO alpha-2"
        boolean is_default
        identifier default_user_id "approved generated value and UNIQUE index"
    }

    ORDER_ADDRESS_SNAPSHOT {
        identifier id PK
        identifier order_id FK, UK
        string recipient_full_name
        string contact_phone_number
        string address_line_1
        string address_line_2 "nullable"
        string city_or_town
        string state_or_province
        string postal_code
        string country "CHAR(2), ISO alpha-2"
    }

    CART {
        identifier id PK
        identifier user_id FK
        boolean is_active
        identifier active_user_id "approved generated value and UNIQUE index"
    }

    CART_ITEM {
        identifier id PK
        identifier cart_id FK
        identifier product_id FK "UNIQUE(cart_id, product_id)"
        int quantity "INT UNSIGNED; CHECK > 0"
    }

    USER ||--o{ USER_ROLE : has
    ROLE ||--o{ USER_ROLE : assigns
    CATEGORY ||--o{ PRODUCT : contains
    PRODUCT ||--o{ PRODUCT_PRICE : has
    CURRENCY ||--o{ PRODUCT_PRICE : denominates
    PRODUCT ||--o| INVENTORY : has
    INVENTORY ||--o{ INVENTORY_TRANSACTION : records
    USER o|--o{ INVENTORY_TRANSACTION : performs
    ORDER o|--o{ INVENTORY_TRANSACTION : relates_to
    INVENTORY_TRANSACTION ||--o| INVENTORY_TRANSACTION : has_manual_reversal
    INVENTORY_TRANSACTION ||--o| INVENTORY_TRANSACTION : has_cancellation_restoration
    USER ||--o{ ORDER : places
    USER o|--o{ ORDER : cancels
    CURRENCY ||--o{ ORDER : denominates
    ORDER ||--|{ ORDER_ITEM : contains
    PRODUCT ||--o{ ORDER_ITEM : purchased
    ORDER ||--o{ PAYMENT_ATTEMPT : has
    USER ||--o{ CHECKOUT_IDEMPOTENCY : owns
    ORDER o|--o{ CHECKOUT_IDEMPOTENCY : result_for
    USER ||--o{ SAVED_ADDRESS : owns
    ORDER ||--o| ORDER_ADDRESS_SNAPSHOT : has_snapshot
    USER ||--o{ CART : owns
    CART ||--o{ CART_ITEM : contains
    PRODUCT ||--o{ CART_ITEM : added
```

### Diagram Interpretation Notes

1. `USER`–`ROLE` is many-to-many through `USER_ROLE`; the junction uses `(user_id, role_id)` as a composite primary key.
2. `USER` has two distinct relationships to `ORDER`: required Customer ownership through `customer_id`, and optional cancellation attribution through `cancelled_by`. Automatic expiry has no cancelling User.
3. `PRODUCT`–`INVENTORY` is zero-or-one from Product to Inventory. Creation and availability reads do not create a row; missing Inventory yields `OUT_OF_STOCK`.
4. The two `INVENTORY_TRANSACTION` self-relationships are different. `reversal_of_transaction_id` points from a Manual Reversal to its original eligible manual transaction. `restores_transaction_id` points from a Cancellation Restoration to its specific Sales Deduction. Each original may have at most one corresponding record of its respective kind; these relationships must not be conflated.
5. The `ORDER`–`ORDER_ADDRESS_SNAPSHOT` line allows zero or one snapshot during the Order lifecycle. Every successfully submitted Order must have exactly one snapshot. The unique `order_id` prevents multiple snapshots, while the successful-Checkout transaction and workflow ensure the required snapshot exists.
6. `CURRENCY` is shared reference data keyed by `currency_code`. `PRODUCT_PRICE.currency_code` and `ORDER.order_currency` reference it. `ORDER_ITEM.currency_code` is a historical snapshot, has no Currency foreign key, and must match its parent Order currency.
7. `CATEGORY.active_category_name`, `CART.active_user_id`, and `SAVED_ADDRESS.default_user_id` represent approved generated-column plus UNIQUE-index strategies for their confirmed conditional-uniqueness rules. Category comparison is case-insensitive and accent-sensitive after trimming.
8. `PAYMENT_ATTEMPT.pending_order_id` and its generated-column plus UNIQUE-index strategy are approved under M-09, alongside the approved Active Cart, Active Category, and Default Saved Address strategies.
9. `ORDER_ITEM.sku_snapshot` is a required `VARCHAR(64)` snapshot. Product SKU itself is required `VARCHAR(64)`, manually supplied at creation, globally unique with case-insensitive comparison, immutable, and retained after archival.
10. `ORDER.payment_status` is the aggregate status owned by Order Management. Payment Simulation owns individual Payment Attempts and their statuses; their outcome and aggregate-status updates occur in the same MySQL transaction.
11. The diagram does not show `Country` as an entity. `USER.account_country`, `SAVED_ADDRESS.country`, and `ORDER_ADDRESS_SNAPSHOT.country` store ISO alpha-2 values as `CHAR(2)`; the approved Country-to-Currency mapping is backend-controlled configuration. Registration accepts `MY`, `SG` and `US`; future address API input remains undecided.
12. Diagram attributes are logical references, not a complete physical schema. Comments identify approved target constraints; the reviewed implementation is partial, so the diagram does not imply that every field or constraint is migrated. All foreign keys use `ON DELETE RESTRICT ON UPDATE RESTRICT` in the approved design.

## 3. Relationship Catalogue and Cardinality

Cardinality is stated from the first entity's perspective. The Order–Snapshot lifecycle distinction is explicit: an Order may temporarily have no snapshot while being assembled, but a successfully submitted Order must have exactly one.

| # | Relationship | Cardinality | Participation / meaning | Status |
|---:|---|---|---|---|
| 1 | User — Role via User Role | M:N | A User and a Role may each have zero or many junction records; each junction record identifies one User and one Role. | Confirmed |
| 2 | Category — Product | 1:M | A Category may contain zero or many Products; every Product belongs to exactly one Category. | Confirmed |
| 3 | Product — Product Price | 1:M | A Product may have zero or many currency-specific current price records; each record belongs to one Product. | Confirmed |
| 4 | Product — Inventory | 1:0..1 | A Product may have no Inventory row; each Inventory record belongs to exactly one Product. | Day 6 contract |
| 5 | Inventory — Inventory Transaction | 1:M | An Inventory may have zero or many transactions; each transaction belongs to exactly one Inventory. | Confirmed |
| 6 | User — Inventory Transaction (`user_id`) | 1:M; optional on transaction | A User may perform zero or many transactions; system-generated transactions have no performer. | Confirmed |
| 7 | Order — Inventory Transaction (`order_id`) | 1:M; optional on transaction | An Order may relate to zero or many transactions; manual stock operations have no Order. | Confirmed |
| 8 | Inventory Transaction — Inventory Transaction (`reversal_of_transaction_id`) | 1:0..1 | A Manual Reversal references exactly one eligible original manual transaction; an eligible original has at most one Manual Reversal. | Confirmed |
| 9 | Inventory Transaction — Inventory Transaction (`restores_transaction_id`) | 1:0..1 per Sales Deduction | A Cancellation Restoration references its specific Sales Deduction; each Sales Deduction has at most one Restoration. One Order may have multiple Sales Deduction/Restoration pairs. | Confirmed |
| 10 | User — Order (`customer_id`) | 1:M | A User acting as Customer may place zero or many Orders; every Order has exactly one owning Customer. | Confirmed |
| 11 | User — Order (`cancelled_by`) | 1:M; optional on Order | A User may be attributed with cancelling zero or many Orders; automatic expiry leaves this reference null. | Confirmed |
| 12 | Order — Order Item | 1:M | Every submitted Order has one or more Order Items; each Order Item belongs to exactly one Order. | Confirmed |
| 13 | Product — Order Item | 1:M | A Product may appear in zero or many Order Items; each Order Item references exactly one Product. | Confirmed |
| 14 | Order — Payment Attempt | 1:M | An Order may have zero or many attempts; every attempt belongs to exactly one Order. At most one may be Pending at a time. | Confirmed |
| 15 | User — Saved Address | 1:M | A User may own zero or many Saved Addresses; every Saved Address belongs to exactly one User. | Confirmed |
| 16 | Order — Order Address Snapshot | 1:0..1 during lifecycle; exactly 1 when submitted | A snapshot belongs to exactly one Order. The successful-Order workflow requires exactly one snapshot, while this relationship allows the pre-submission lifecycle state. | Confirmed |
| 17 | User — Cart | 1:M | A User may have zero or many historical Carts; each Cart belongs to exactly one User. At most one Active Cart per User is a confirmed logical rule. | Confirmed |
| 18 | Cart — Cart Item | 1:M | A Cart may have zero or many Cart Items; each Cart Item belongs to exactly one Cart. | Confirmed |
| 19 | Product — Cart Item | 1:M | A Product may occur in zero or many Cart Items; each Cart Item references exactly one Product. | Confirmed |
| 20 | Currency — Product Price | 1:M | A Currency may be used by zero or many Product Price records; each Product Price references exactly one Currency. | Confirmed |
| 21 | Currency — Order | 1:M | A Currency may be used by zero or many Orders; each Order references exactly one Currency. | Confirmed |
| 22 | User — Checkout Idempotency | 1:M | A User may have zero or many Checkout Idempotency records; each record belongs to exactly one Customer. | Confirmed |
| 23 | Order — Checkout Idempotency | 1:M; optional on idempotency record | `DATABASE_DESIGN.md` specifies one-to-many: an Order may be associated with multiple Checkout Idempotency records. Each record's nullable `order_id` remains unset until successful Checkout, then references its resulting Order. M-11 leaves the definition of “same Checkout intent” open but does not specify a different cardinality. | Confirmed |

`ORDER.cancelled_by` is a second User reference on Order, distinct from the Customer ownership relationship. It does not change Order ownership or introduce another entity.

## 4. Primary Keys and Foreign Keys

### Primary Keys

- Each main entity uses its documented conceptual identifier as its primary key, except `CURRENCY`, which uses `currency_code`.
- `USER_ROLE` uses the composite primary key `(user_id, role_id)`.

### Required Foreign Keys

| Child entity / column | References | Notes |
|---|---|---|
| `USER_ROLE.user_id` | `USER.id` | User in the role assignment |
| `USER_ROLE.role_id` | `ROLE.id` | Assigned Role |
| `PRODUCT.category_id` | `CATEGORY.id` | Product's required Category |
| `PRODUCT_PRICE.product_id` | `PRODUCT.id` | Price belongs to Product |
| `PRODUCT_PRICE.currency_code` | `CURRENCY.currency_code` | Price denomination |
| `INVENTORY.product_id` | `PRODUCT.id` | Required on each Inventory row and unique; a Product may have no row |
| `INVENTORY_TRANSACTION.inventory_id` | `INVENTORY.id` | Stock movement target |
| `ORDER.customer_id` | `USER.id` | Order owner |
| `ORDER.order_currency` | `CURRENCY.currency_code` | Order denomination |
| `ORDER_ITEM.order_id` | `ORDER.id` | Parent Order |
| `ORDER_ITEM.product_id` | `PRODUCT.id` | Purchased Product |
| `PAYMENT_ATTEMPT.order_id` | `ORDER.id` | Parent Order |
| `SAVED_ADDRESS.user_id` | `USER.id` | Address owner |
| `ORDER_ADDRESS_SNAPSHOT.order_id` | `ORDER.id` | Parent Order; unique |
| `CART.user_id` | `USER.id` | Cart owner |
| `CART_ITEM.cart_id` | `CART.id` | Parent Cart |
| `CART_ITEM.product_id` | `PRODUCT.id` | Cart Product |
| `CHECKOUT_IDEMPOTENCY.customer_id` | `USER.id` | Binding owner |

`ORDER_ITEM.currency_code` is a historical snapshot, not a foreign key. Its equality with the parent Order currency is an integrity rule.

### Nullable Foreign Keys

| Column | References | Why nullable |
|---|---|---|
| `INVENTORY_TRANSACTION.user_id` | `USER.id` | System-generated transaction has no human performer |
| `INVENTORY_TRANSACTION.order_id` | `ORDER.id` | Manual stock operation is not associated with an Order |
| `INVENTORY_TRANSACTION.reversal_of_transaction_id` | `INVENTORY_TRANSACTION.id` | Populated only by a Manual Reversal |
| `INVENTORY_TRANSACTION.restores_transaction_id` | `INVENTORY_TRANSACTION.id` | Populated only by a Cancellation Restoration |
| `ORDER.cancelled_by` | `USER.id` | Automatic expiry has no cancelling User |
| `CHECKOUT_IDEMPOTENCY.order_id` | `ORDER.id` | No resulting Order exists until Checkout succeeds |

## 5. Logical Unique Constraints and Indexes

### Confirmed Constraints and Approved Physical Strategies

| Entity | Constraint / index | Purpose / status |
|---|---|---|
| `ROLE` | `UNIQUE(role_name)` | Prevent duplicate role names. |
| `USER_ROLE` | `PRIMARY KEY(user_id, role_id)` | Prevent duplicate assignment of the same Role to a User. |
| `PRODUCT` | `UNIQUE(sku)` | SKU is globally unique; it is supplied at creation, immutable, and not reusable after archival. |
| `PRODUCT_PRICE` | `UNIQUE(product_id, currency_code)` | One current Product Price record per Product/Currency combination. |
| `INVENTORY` | `UNIQUE(product_id)` | Enforces at most one Inventory row; no automatic creation is implemented. |
| `INVENTORY_TRANSACTION` | `UNIQUE(reference_number)` | Reference numbers are globally unique. |
| `INVENTORY_TRANSACTION` | `UNIQUE(reversal_of_transaction_id)` when non-null | At most one Manual Reversal per eligible original transaction. |
| `INVENTORY_TRANSACTION` | `UNIQUE(restores_transaction_id)` when non-null | At most one Cancellation Restoration per Sales Deduction. |
| `INVENTORY_TRANSACTION` | Unique `idempotency_key VARCHAR(128)` when non-NULL | Globally unique Manual Inventory Operation keys; system-generated transactions may have no key. |
| `CHECKOUT_IDEMPOTENCY` | `UNIQUE(customer_id, idempotency_key)` | One binding per Customer-scoped Checkout key. |
| `PAYMENT_ATTEMPT` | `UNIQUE(order_id, idempotency_key)` | Idempotency key uniqueness within an Order. |
| `PAYMENT_ATTEMPT` | Generated `pending_order_id` plus `UNIQUE(pending_order_id)` | **Approved in M-09.** Allows at most one Pending attempt per Order while terminal attempts have a null generated value. |
| `ORDER_ADDRESS_SNAPSHOT` | `UNIQUE(order_id)` | At most one snapshot per Order; the successful-Order workflow ensures one exists. |
| `CART_ITEM` | `UNIQUE(cart_id, product_id)` | One line per Product in a Cart. |

### Confirmed Logical Rules with Approved Physical Strategies

The following business uniqueness rules and generated nullable column plus
UNIQUE-index strategies are approved.

| Entity / rule | Logical business constraint | Approved physical strategy |
|---|---|---|
| `CART` | At most one Active Cart per User; historical inactive Carts remain allowed. | `active_user_id` generated from `user_id` while Active and `UNIQUE(active_user_id)`. |
| `CATEGORY` | Active Category names are unique case-insensitively and accent-sensitively after trimming leading and trailing whitespace; archived names may be reused and reactivation must reject a conflict. | `active_category_name` generated as `LOWER(TRIM(name))` while Active and uniquely indexed using case-insensitive, accent-sensitive comparison. |
| `SAVED_ADDRESS` | At most one Default Saved Address per User. | `default_user_id` generated from `user_id` while Default and `UNIQUE(default_user_id)`. |

The nullable generated values allow multiple rows when the condition is false.

### Other Constraints and Candidate Indexes

- `ORDER_ITEM` has no confirmed unique `(order_id, product_id)` constraint; the requirements do not prohibit multiple lines for a Product.
- Non-unique query-support indexes remain candidates, not approved requirements: `ORDER(customer_id, created_at)`, `ORDER(order_status, created_at)`, `PAYMENT_ATTEMPT(order_id, attempt_status)`, `INVENTORY_TRANSACTION(inventory_id, created_at)`, `SAVED_ADDRESS(user_id)`, `CART(user_id, is_active)`, and `PRODUCT(category_id, is_active)`.
- Final non-unique indexes depend on query patterns and query-plan review; do not treat these candidates as confirmed physical indexes.

## 6. Important Integrity Rules

Foreign keys and unique constraints alone do not enforce every confirmed business and workflow rule:

- Product creation requires an Admin- or Manager-supplied SKU. The backend does not generate it. SKU is globally unique and immutable; archived Products retain it and it cannot be reassigned. SKU format and validation rules remain open.
- Product and Inventory are separate entities. A Product may have no Inventory row until first Stock In or positive Stock Adjustment; missing stock is `OUT_OF_STOCK` for Customer availability.
- Active Category name equality is case-insensitive and accent-sensitive after trimming leading and trailing whitespace. An archived name may be reused; reactivation must reject a conflict. The approved generated-column plus UNIQUE-index strategy is specified above.
- Each Product/Currency pair has at most one current Product Price record. Existing records are updated in place; no Price History entity or table is introduced for the MVP. Selling Price and Cost Price are nonnegative `DECIMAL(12,2)` values; zero is allowed. `price_version` starts at 1 and increments exactly once for each actual Selling Price change, including reverting to a previous value. Cost Price and other field changes do not increment it; changes to one Currency record do not affect another.
- Cart Items express purchase intent, not price snapshots or stock reservations. Checkout revalidates current Product status, Selling Price and `price_version`, currency, address, and stock. On `409 PRICE_CHANGED`, the Customer reviews the latest price/version and submits the changed-price request with a new Idempotency Key; the server reads authoritative amounts from the database.
- `CHECKOUT_IDEMPOTENCY` uses `idempotency_key VARCHAR(128) NOT NULL` and a server-generated SHA-256 `intent_fingerprint BINARY(32)`, retained permanently for the MVP. Fingerprints use canonical serialization followed by SHA-256; the exact field set and response-storage schema remain open. Same Customer/Key/Request replays the original result, including a completed business rejection; a different request for the same key is rejected. Concurrent same-key requests wait. A completed `409 PRICE_CHANGED` permanently binds the old key, so a changed-price request uses a new key. Temporary system faults may be retried with the same key and fingerprint.
- A submitted Order has at least one Order Item and exactly one Order Address Snapshot. The Checkout transaction creates the Order, Order Items, Inventory changes, Sales Deduction transactions, consumed Cart Item deletion, snapshot, and Idempotency association together. The Cart remains Active.
- `ORDER_ITEM.unit_price_snapshot`, product-name snapshot, required `sku_snapshot VARCHAR(64)`, quantity, and `currency_code` preserve confirmed historical purchase information. Its currency must match the parent Order; no separate Currency FK is used.
- Order Address Snapshots are independent of Saved Addresses. Later edits or deletion of a Saved Address do not change a snapshot.
- Country is not a separate MVP entity. `USER.account_country` and address country snapshots use `CHAR(2)` ISO alpha-2 storage. It determines default currency through the approved backend-controlled mapping: Malaysia → MYR, Singapore → SGD, and United States → USD. Product Price and Order use `CURRENCY.currency_code CHAR(3)` references.
- A Cancellation Restoration points to its specific Sales Deduction through `restores_transaction_id`. It must reference a Sales Deduction for the same Order and Inventory; each Sales Deduction has at most one Restoration. One Order may contain multiple pairs. Restoration processing is idempotent and must not duplicate restoration of any Sales Deduction.
- Manual Reversal is separate: it points to one eligible original manual Stock In, Stock Out, or Stock Adjustment transaction. The original may have at most one Manual Reversal; a Reversal cannot itself be reversed. Sales Deduction and Cancellation Restoration are not manually reversed. A reversal that would make stock negative is rejected.
- Inventory Transaction quantities are positive `INT UNSIGNED` values with `IN` or `OUT` direction. Type/direction combinations are validated; stock must not become negative. A non-NULL `idempotency_key VARCHAR(128)` is globally unique; `reason VARCHAR(500)` is nullable; `created_at DATETIME(6)` is UTC with no `updated_at`. Inventory Reference Numbers are unique, system-generated, immutable, and concurrency-safe; generation must not use `COUNT(*) + 1`.
- Payment Attempt Status is separate from Order Status and aggregate Order Payment Status. At most one attempt per Order may be Pending; its `pending_order_id` strategy is approved under M-09. Payment Attempt finalization and the corresponding aggregate Order Payment Status update occur in the same MySQL transaction. Payment Success Phase 1 / Phase 2 and the strict `success_confirmed_at < payment_deadline` rule remain unchanged.
- Saved Addresses belong only to their owning Customer. Their country and Order Address Snapshot country use `CHAR(2)` ISO alpha-2. At most one is Default, enforced by the approved generated-column plus UNIQUE-index strategy; deleting the current Default requires designating another valid Default first. Checkout requires a valid designated Default even if another eligible address is selected.
- Customer/employee role combinations and data-access restrictions are backend authorization rules, not implied by the ERD. Enforcement exists for implemented APIs; future-module controls remain unimplemented.

## 7. Open / Deferred Decisions (Updated Week 7 Closeout)

Most Week 2–5 open decisions were explicitly approved and implemented during
Week 7 (`checkout_idempotency` outcome columns `outcome_status`/`http_status`/`response_payload`,
Cart item quantity limit `1`–`999`, Product Image private UUID v4 storage with
JPEG/PNG/WebP and 2 MB / 4096×4096 validation, ISO alpha-2 country codes `MY`/`SG`/`US`,
and simulated Payment Attempt method codes `card`/`bank_transfer`/`e_wallet`).
Remaining deferred items (outside MVP scope) include:

1. Historical inventory-cost transaction representation (updating current Cost Price never recalculates historical inventory costs).
2. Any future non-MVP extensions (real payment gateways, shipping-fee configuration tables, courier integration, reporting).

## 8. Review Checklist

- [ ] Confirm the ERD entities and relationships remain aligned with `DATABASE_DESIGN.md` and `ENTITY_CATALOG.md`.
- [ ] Verify the Order–Order Address Snapshot lifecycle note remains distinct from the requirement for exactly one snapshot on every successfully submitted Order.
- [ ] Verify the Manual Reversal and Cancellation Restoration relationships remain distinct and correctly directed.
- [ ] Verify the approved Active Cart, Active Category, Default Saved Address, and Pending Payment Attempt generated-column strategies remain consistent with the physical schema review decisions.
- [ ] Verify the M-09 `pending_order_id` implementation remains marked approved.
- [ ] Keep the required Order Item `sku_snapshot VARCHAR(64)` aligned with the approved physical schema.
- [ ] Ensure no physical schema, migration, model, or SQL implementation is inferred from this conceptual document.

## 9. Source Documents

- `REQUIREMENTS.md` — confirmed business behaviour and MVP scope.
- `DATABASE_DESIGN.md` — current entity definitions, relationships, constraints, and unresolved physical implementation choices.
- `ENTITY_CATALOG.md` — approved conceptual entities and logical business constraints.
- `MODULE_BREAKDOWN.md` — approved conceptual module responsibilities and data ownership.
- `SYSTEM_WORKFLOW.md` — actor workflows and business transitions.
- `SYSTEM_DESIGN.md` — supporting API and system design decisions.
- `SYSTEM_ARCHITECTURE.md` — system-level architectural principles and boundaries.
