# StockFlow Entity Relationship Diagram (ERD)

**Status:** Step 2 — Initial Draft for Review  
**Phase:** Database Architecture & ERD  
**Scope:** Conceptual relationships, cardinalities, keys, nullability, and logical constraints. This is not a physical SQL schema and does not prescribe Laravel migrations or Eloquent implementation.

## 1. Design Basis

This draft is based on:

- `REQUIREMENTS.md` as the authority for confirmed business behaviour.
- `ENTITY_CATALOG.md` as the approved Step 1 entity catalogue.
- `MODULE_BREAKDOWN.md` as the approved conceptual module ownership baseline.
- `DATABASE_DESIGN.md` as an existing conceptual baseline, rechecked against the sources above rather than copied without review.

The diagram includes the confirmed `Currency` entity from Step 1. `Country` remains a code/value and mapping concern for now; a dedicated Country table is not assumed. Shipping fee configuration remains outside the MVP entity model.

**Status labels:**
- **Confirmed** — directly supported by confirmed requirements or the approved Step 1 decision.
- **Proposed** — a reasonable conceptual structure in the existing database draft, but not independently confirmed as a business rule.
- **Open** — a decision requiring further clarification.

## 2. Initial Conceptual ERD

```mermaid
erDiagram
    USER {
        identifier user_id PK
        string account_country
    }

    ROLE {
        identifier role_id PK
        string role_name UK
    }

    USER_ROLE {
        identifier user_id PK, FK
        identifier role_id PK, FK
    }

    CATEGORY {
        identifier category_id PK
        string name
        boolean is_active
    }

    PRODUCT {
        identifier product_id PK
        identifier category_id FK
        string sku UK
        string name
        string description
        string image_reference
        boolean is_active
    }

    CURRENCY {
        identifier currency_id PK
        string currency_code UK
    }

    PRODUCT_PRICE {
        identifier product_price_id PK
        identifier product_id FK
        identifier currency_id FK
        decimal selling_price
        decimal cost_price
        integer price_version
    }

    INVENTORY {
        identifier inventory_id PK
        identifier product_id FK, UK
        quantity current_stock
    }

    INVENTORY_TRANSACTION {
        identifier inventory_transaction_id PK
        identifier inventory_id FK
        identifier performed_by FK "nullable"
        identifier order_id FK "nullable"
        identifier reversal_of_transaction_id FK "nullable, unique"
        identifier restores_transaction_id FK "nullable, unique"
        string idempotency_key "nullable, unique"
        string reference_number UK
        string transaction_type
        string movement_direction
        quantity quantity
        string reason
    }

    ORDER {
        identifier order_id PK
        identifier customer_id FK
        identifier cancelled_by FK "nullable"
        identifier currency_id FK
        string order_status
        string payment_status
        string checkout_idempotency_key "nullable, unique"
        decimal subtotal
        decimal shipping_fee_snapshot
        decimal total
        string cancellation_reason "nullable"
        datetime created_at
    }

    ORDER_ITEM {
        identifier order_item_id PK
        identifier order_id FK
        identifier product_id FK
        identifier currency_id FK
        quantity quantity
        string product_name_snapshot
        string sku_snapshot
        decimal unit_price_snapshot
    }

    PAYMENT_ATTEMPT {
        identifier payment_attempt_id PK
        identifier order_id FK
        string idempotency_key
        string attempt_status
        datetime attempted_at
        string failure_reason "nullable"
        datetime success_confirmed_at "nullable"
    }

    SAVED_ADDRESS {
        identifier saved_address_id PK
        identifier user_id FK
        string recipient_full_name
        string contact_phone_number
        string address_line_1
        string address_line_2 "nullable"
        string city_or_town
        string state_or_province
        string postal_code
        string country
        boolean is_default
    }

    ORDER_ADDRESS_SNAPSHOT {
        identifier order_address_snapshot_id PK
        identifier order_id FK, UK
        string recipient_full_name
        string contact_phone_number
        string address_line_1
        string address_line_2 "nullable"
        string city_or_town
        string state_or_province
        string postal_code
        string country
    }

    CART {
        identifier cart_id PK
        identifier user_id FK
        boolean is_active
    }

    CART_ITEM {
        identifier cart_item_id PK
        identifier cart_id FK
        identifier product_id FK
        quantity quantity
    }

    USER ||--o{ USER_ROLE : assigned
    ROLE ||--o{ USER_ROLE : includes

    CATEGORY ||--o{ PRODUCT : categorizes
    PRODUCT ||--o{ PRODUCT_PRICE : has_prices
    CURRENCY ||--o{ PRODUCT_PRICE : denominates

    PRODUCT ||--o| INVENTORY : stock_record
    INVENTORY ||--o{ INVENTORY_TRANSACTION : records
    USER o|--o{ INVENTORY_TRANSACTION : performs
    ORDER o|--o{ INVENTORY_TRANSACTION : relates_to
    INVENTORY_TRANSACTION o|--o| INVENTORY_TRANSACTION : reversed_by
    INVENTORY_TRANSACTION o|--o| INVENTORY_TRANSACTION : restored_by

    USER ||--o{ ORDER : places
    USER o|--o{ ORDER : cancels
    CURRENCY ||--o{ ORDER : denominates
    ORDER ||--|{ ORDER_ITEM : contains
    PRODUCT ||--o{ ORDER_ITEM : referenced_by
    CURRENCY ||--o{ ORDER_ITEM : denominates_snapshot
    ORDER ||--o{ PAYMENT_ATTEMPT : has_attempts

    USER ||--o{ SAVED_ADDRESS : owns
    ORDER ||--o| ORDER_ADDRESS_SNAPSHOT : has_snapshot

    USER ||--o{ CART : owns_history
    CART ||--o{ CART_ITEM : contains
    PRODUCT ||--o{ CART_ITEM : referenced_by
```

### Diagram interpretation notes

1. `USER`–`ROLE` is many-to-many through `USER_ROLE`; the junction uses `(user_id, role_id)` as a composite primary key.
2. `USER` has two separate relationships to `ORDER`: mandatory customer ownership (`customer_id`) and optional cancellation attribution (`cancelled_by`).
3. `INVENTORY_TRANSACTION` has two distinct optional self-references: manual reversal and cancellation restoration. They must not be conflated.
4. The `ORDER`–`ORDER_ADDRESS_SNAPSHOT` line represents zero-or-one snapshot from the Order perspective during the conceptual lifecycle; a successfully submitted Order must end with exactly one snapshot. The database relationship alone cannot enforce child existence at all times.
5. The diagram does not show `Country` as an entity. `USER.account_country` and `SAVED_ADDRESS.country` remain country-code/value fields pending the Step 1 Open decision. The Country-to-Currency mapping is supplied by controlled application/reference configuration in this draft, not by an invented mapping table.
6. `CURRENCY` is a shared reference entity. Product Price, Order, and Order Item identify the currency used by their monetary values. The Order Item currency is retained as a historical snapshot and must match its parent Order currency; this equality is an application-level invariant.
7. `ORDER.payment_status` is shown as an Order attribute because the current conceptual baseline stores the aggregate payment status there. The final ownership/update contract between Order Management and Payment Simulation remains Open.

## 3. Relationship Catalogue and Cardinality

| # | Relationship | Cardinality | Participation / meaning | Status |
|---:|---|---|---|---|
| 1 | User — Role via User Role | M:N | A User may have zero or many role assignments; a Role may be assigned to zero or many Users. | Confirmed |
| 2 | Category — Product | 1:M | A Product belongs to exactly one Category; a Category may contain zero or many Products. | Confirmed |
| 3 | Product — Product Price | 1:M | A Product may have zero or many currency-specific prices; each Product Price belongs to one Product. | Confirmed |
| 4 | Currency — Product Price | 1:M | Each Product Price uses exactly one Currency; a Currency may be used by many Product Price records. | Confirmed |
| 5 | Product — Inventory | 1:0..1 in this draft | The prior DB draft specifies exactly one Inventory record per Product, created at zero stock. The business requirement confirms stock behaviour, but mandatory one-to-one record creation is retained as a proposal for owner confirmation. | Proposed |
| 6 | Inventory — Inventory Transaction | 1:M | Each transaction belongs to one Inventory record; an Inventory record may have many transactions. | Confirmed |
| 7 | User — Inventory Transaction (`performed_by`) | 1:M optional on transaction | A User may perform many transactions; system-generated transactions have no performer. | Confirmed |
| 8 | Order — Inventory Transaction (`order_id`) | 1:M optional on transaction | An Order may be associated with multiple stock movements; manual stock operations may have no Order. | Confirmed |
| 9 | Inventory Transaction — Inventory Transaction (`reversal_of_transaction_id`) | 1:0..1 | An eligible original manual transaction may have at most one linked reversal; the reversal points to one original. | Confirmed |
| 10 | Inventory Transaction — Inventory Transaction (`restores_transaction_id`) | 1:0..1 | A Sales Deduction may have at most one linked Cancellation Restoration; each restoration points to one specific deduction. | Confirmed |
| 11 | User — Order (`customer_id`) | 1:M | Every Order has exactly one owning Customer/User; a User may place many Orders. | Confirmed |
| 12 | User — Order (`cancelled_by`) | 1:M optional on Order | A User may cancel many Orders; automatic expiry has no cancelling User. | Confirmed |
| 13 | Currency — Order | 1:M | Every Order uses exactly one currency; a Currency may be used by many Orders. | Confirmed |
| 14 | Order — Order Item | 1:M | Every submitted Order has one or more Order Items; each Order Item belongs to one Order. | Confirmed |
| 15 | Product — Order Item | 1:M | An Order Item references one Product; a Product may appear in many Order Items. | Confirmed |
| 16 | Currency — Order Item | 1:M | Each Order Item snapshot identifies one currency; it must equal its parent Order currency. | Confirmed |
| 16 | Order — Payment Attempt | 1:M | An Order may have zero or many attempts; every attempt belongs to one Order. At most one attempt may be Pending at a time. | Confirmed |
| 17 | User — Saved Address | 1:M | A Saved Address belongs to exactly one User; a User may own zero or many addresses. | Confirmed |
| 18 | Order — Order Address Snapshot | 1:0..1 during lifecycle; exactly 1 on submitted Order | Each snapshot belongs to one Order; every successfully submitted Order must have one snapshot. | Confirmed |
| 19 | User — Cart | 1:M | A User may have historical Carts; every Cart belongs to one User. At most one Active Cart is a draft constraint, not yet confirmed by Requirements. | Confirmed relationship / Proposed active-cart constraint |
| 20 | Cart — Cart Item | 1:M | A Cart may have zero or many Cart Items; each Cart Item belongs to one Cart. | Confirmed |
| 21 | Product — Cart Item | 1:M | Each Cart Item references one Product; a Product may appear in many Cart Items. | Confirmed |

## 4. Primary Keys and Foreign Keys

### Primary keys

- Each main entity uses its own conceptual identifier as its primary key.
- `USER_ROLE` uses the composite primary key `(user_id, role_id)`.
- `CURRENCY` is shown with `currency_id` as its primary key and `currency_code` as a unique business key. Whether to use the currency code itself as the PK is a physical/schema choice still open.

### Required foreign keys

| Child entity / column | References | Reason |
|---|---|---|
| `USER_ROLE.user_id` | `USER.user_id` | Role assignment owner |
| `USER_ROLE.role_id` | `ROLE.role_id` | Assigned role |
| `PRODUCT.category_id` | `CATEGORY.category_id` | Product's required category |
| `PRODUCT_PRICE.product_id` | `PRODUCT.product_id` | Price belongs to Product |
| `PRODUCT_PRICE.currency_id` | `CURRENCY.currency_id` | Price denomination |
| `INVENTORY.product_id` | `PRODUCT.product_id` | Product stock record; unique if the one-to-one proposal is accepted |
| `INVENTORY_TRANSACTION.inventory_id` | `INVENTORY.inventory_id` | Stock movement target |
| `ORDER.customer_id` | `USER.user_id` | Order owner |
| `ORDER.currency_id` | `CURRENCY.currency_id` | Order denomination |
| `ORDER_ITEM.order_id` | `ORDER.order_id` | Parent Order |
| `ORDER_ITEM.product_id` | `PRODUCT.product_id` | Purchased Product reference |
| `ORDER_ITEM.currency_id` | `CURRENCY.currency_id` | Historical line currency |
| `PAYMENT_ATTEMPT.order_id` | `ORDER.order_id` | Parent Order |
| `SAVED_ADDRESS.user_id` | `USER.user_id` | Address owner |
| `ORDER_ADDRESS_SNAPSHOT.order_id` | `ORDER.order_id` | Parent Order; unique |
| `CART.user_id` | `USER.user_id` | Cart owner |
| `CART_ITEM.cart_id` | `CART.cart_id` | Parent Cart |
| `CART_ITEM.product_id` | `PRODUCT.product_id` | Cart Product |

### Nullable foreign keys

| Column | References | Why nullable |
|---|---|---|
| `INVENTORY_TRANSACTION.performed_by` | `USER.user_id` | System-generated transaction has no human performer |
| `INVENTORY_TRANSACTION.order_id` | `ORDER.order_id` | Manual stock operation is not associated with an Order |
| `INVENTORY_TRANSACTION.reversal_of_transaction_id` | `INVENTORY_TRANSACTION.inventory_transaction_id` | Only reversal records populate it |
| `INVENTORY_TRANSACTION.restores_transaction_id` | `INVENTORY_TRANSACTION.inventory_transaction_id` | Only cancellation restorations populate it |
| `ORDER.cancelled_by` | `USER.user_id` | Automatic expiry cancellation has no human actor |

## 5. Logical Unique Constraints and Indexes

### Confirmed or required by confirmed business rules

| Entity | Constraint / index | Purpose |
|---|---|---|
| `ROLE` | `UNIQUE(role_name)` | Prevent duplicate role names |
| `USER_ROLE` | `PRIMARY KEY(user_id, role_id)` | Prevent duplicate assignment of the same role to a User |
| `PRODUCT` | `UNIQUE(sku)` | SKU is unique across Products |
| `PRODUCT_PRICE` | `UNIQUE(product_id, currency_id)` | One current price record per Product per Currency |
| `CURRENCY` | `UNIQUE(currency_code)` | Prevent duplicate currency codes |
| `INVENTORY` | `UNIQUE(product_id)` | Enforces one Inventory row per Product if the one-to-one proposal is approved |
| `INVENTORY_TRANSACTION` | `UNIQUE(reference_number)` | Unique transaction reference |
| `INVENTORY_TRANSACTION` | `UNIQUE(reversal_of_transaction_id)` when non-null | At most one manual reversal per original transaction |
| `INVENTORY_TRANSACTION` | `UNIQUE(restores_transaction_id)` when non-null | At most one restoration per Sales Deduction |
| `INVENTORY_TRANSACTION` | Unique `idempotency_key` when present | Prevent duplicate manual inventory operation keys; scope/representation needs physical design review |
| `ORDER` | Unique `checkout_idempotency_key` when present | Prevent duplicate Checkout submission key reuse |
| `PAYMENT_ATTEMPT` | `UNIQUE(order_id, idempotency_key)` | Key uniqueness within an Order |
| `ORDER_ADDRESS_SNAPSHOT` | `UNIQUE(order_id)` | At most one address snapshot per Order |
| `ORDER_ITEM` | No confirmed unique pair | Multiple lines for a Product are not explicitly forbidden by the requirements; existing DB draft does not impose a pair uniqueness rule. |
| `CART_ITEM` | `UNIQUE(cart_id, product_id)` | One line per Product in a Cart |
| `SAVED_ADDRESS` | At most one Default per User | Enforce with a filtered/generated nullable key plus unique index or compatible alternative; at least one Default is a workflow/Checkout rule, not a simple unique index. |

### Proposed / conditional constraints requiring review

| Entity | Constraint | Status / note |
|---|---|---|
| `CART` | At most one Active Cart per User | Proposed in existing database draft; `MODULE_BREAKDOWN.md` explicitly says this is not a confirmed business requirement. Do not treat as accepted until owner confirms. |
| `CATEGORY` | Unique name among Active Categories only | Existing database draft specifies conditional uniqueness. Confirm the exact case/collation/normalization semantics before physical implementation. |
| `INVENTORY` | Exactly one row per Product | Proposed lifecycle rule; if accepted, `UNIQUE(product_id)` enforces at most one, while automatic creation workflow enforces existence. |

### Important non-unique indexes to consider

These are query-support candidates, not confirmed business requirements or final physical indexes:

- `ORDER(customer_id, created_at)` for a customer's order history.
- `ORDER(order_status, created_at)` for operational order queues.
- `PAYMENT_ATTEMPT(order_id, attempt_status)` for attempt history and pending-attempt checks.
- `INVENTORY_TRANSACTION(inventory_id, created_at)` for stock history per inventory item.
- `SAVED_ADDRESS(user_id)` for customer address lookup (the FK index may already cover this depending on the database/index design).
- `CART(user_id, is_active)` for locating a customer's active cart.
- `PRODUCT(category_id, is_active)` for catalogue filtering.

Final indexes depend on query patterns, database engine/version, and query-plan review; avoid adding every candidate blindly.

## 6. Important Integrity Rules Not Enforced by Foreign Keys Alone

- A submitted Order must be created with at least one Order Item and exactly one Order Address Snapshot.
- Every Order Item currency must equal its parent Order currency; the Order's totals and snapshots must be calculated consistently.
- Product Price currency, Order currency, and Order Item snapshot currency must be valid supported currencies. Product Price currency must match the Customer's account-country-derived default currency during Checkout.
- The Country-to-Currency mapping is explicit for the MVP: Malaysia → MYR, Singapore → SGD, United States → USD. It is not a general assumption that every country can map to only one currency.
- Checkout must ensure all Cart items use one consistent currency, then snapshot the Order currency, unit prices, shipping fee, totals, and selected shipping address.
- A Saved Address selected for Checkout must belong to the Customer and match Account Country. Checkout always requires a valid designated Default Saved Address, even if another eligible saved address is selected.
- `INVENTORY_TRANSACTION.restores_transaction_id` must reference a Sales Deduction for the same Order and Inventory. The ordinary self-FK cannot enforce the source type or matching Order/Inventory.
- `INVENTORY_TRANSACTION.reversal_of_transaction_id` is allowed only for eligible manual Stock In, Stock Out, and Stock Adjustment records. A reversal cannot itself be reversed; Sales Deduction and Cancellation Restoration cannot be manually reversed.
- Prevent negative stock and ensure each Sales Deduction is restored at most once through its linked Cancellation Restoration.
- At most one Payment Attempt per Order may be Pending at a time. Attempt status transitions and success-marker rules are application/workflow invariants.
- Order Status and aggregate Payment Status are distinct. Payment Attempt Status is a third, separate status concept.
- Customer/employee role combinations and all data access restrictions are backend authorization rules, not implied by the ERD.

## 7. Open Decisions to Carry Forward

1. **Country representation:** dedicated Country table vs validated country-code values/configuration; Country remains outside the ERD until decided.
2. **Country-to-Currency mapping storage:** current draft assumes controlled reference configuration, not a new mapping entity. Confirm whether this is sufficient for the MVP.
3. **User default currency:** derive from `account_country` or persist it; Requirements says it is system-assigned from the mapping, while the old DB draft leaves representation open.
4. **Product–Inventory cardinality:** confirm whether every Product must have an Inventory row immediately at creation or whether Inventory may be absent until initialized.
5. **Active Cart constraint:** confirm whether at most one Active Cart per User is a real business rule or merely an implementation preference.
6. **Active Category name uniqueness:** confirm whether names are unique only among active categories and define comparison semantics (case/whitespace/collation) before implementation.
7. **Aggregate Order Payment Status ownership:** Order Management is the proposed owner in `MODULE_BREAKDOWN.md`; confirm the contract for updates from Payment Simulation.
8. **Currency key strategy:** `currency_id` surrogate PK vs `currency_code` natural PK; logical uniqueness is required either way.
9. **Order Item currency redundancy:** retaining a currency FK per line supports explicit historical identification but duplicates the Order-level currency; confirm whether the redundancy is intentional. If retained, enforce equality with Order at application level (or a stronger database mechanism if later selected).
10. **Physical data choices:** identifier type, quantity precision, monetary precision/rounding, timestamps/time zone, field lengths, and MySQL-version compatibility remain open.

## 8. Review Checklist for Step 2

Please review these points before treating the ERD as approved:

- [ ] Are the displayed entity relationships and cardinalities correct?
- [ ] Should every Product have exactly one Inventory record from creation?
- [ ] Should a User be limited to one Active Cart?
- [ ] Should active Category names be unique (and what does equality mean)?
- [ ] Is the Country-to-Currency mapping acceptable as controlled configuration without a Country table?
- [ ] Should Order Item keep its own currency reference, or inherit the Order currency conceptually?
- [ ] Is Order Management confirmed as the owner of aggregate Order Payment Status, with Payment Simulation owning individual attempts?

**Step 2 is not approved until these review points are resolved or explicitly carried forward as Open.** No Laravel migrations, models, or SQL schema are authorized by this document.

## 9. Source Documents

- `REQUIREMENTS.md`
- `ENTITY_CATALOG.md`
- `MODULE_BREAKDOWN.md`
- `SYSTEM_ARCHITECTURE.md`
- `SYSTEM_WORKFLOW.md`
- `SYSTEM_DESIGN.md` (draft technical details only where not separately confirmed)
- `DATABASE_DESIGN.md` (existing conceptual baseline, subject to reconciliation with the approved requirements and module boundaries)
