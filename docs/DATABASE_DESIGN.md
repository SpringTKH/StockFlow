# StockFlow Database Design

**Status:** Conceptual design **Phase:** Day 4 — System Architecture & Database Planning

## 1. Overview

This document records StockFlow's approved conceptual database design. It is based on the confirmed requirements, the system-design boundaries, and the approved Entity Relationship Diagram (ERD) from the Day 4 design review.

It describes entities, relationships, conceptual keys, constraints, historical data ownership, and explicitly unresolved technical decisions. It is not a physical SQL schema and does not prescribe Laravel migrations, Eloquent models, or application code.

The design contains 14 main entities and the `USER_ROLE` junction table. The database supports a single application for internal employees and external customers. Authorization remains a backend responsibility; database relationships do not by themselves grant access to data or operations.

## 2. Entity Definitions

The attributes below are conceptual fields required to explain the approved relationships and confirmed business rules. Identifier types, field lengths, precision, and physical storage choices remain outside this document unless explicitly confirmed.

### 2.1 User

Represents both customers and internal users.

- `user_id`: primary key.
- `account_country`: the Customer account country used for the confirmed country-based currency behaviour.
- `default_currency`: unresolved whether this is persisted or derived from `account_country`; see [Unresolved Technical Decisions](#8-unresolved-technical-decisions).

`USER` owns customer Orders, Saved Addresses, and historical Carts. It may also be referenced as the optional performer of an Inventory Transaction and the optional cancelling user of an Order.

### 2.2 Role

Represents all authorization roles: Customer, Admin, Manager, Staff, and Viewer. Customer self-registration automatically assigns the Customer role. Admin assigns internal employee roles.

- `role_id`: primary key.
- `role_name`: unique role name.

The database relationship supports the approved many-to-many structure through `USER_ROLE`, subject to these confirmed assignment rules:

- Admin and Manager may be assigned together.
- Staff and Viewer may not be assigned together.
- Customer cannot be combined with any internal role.
- Other role combinations remain unspecified and must not be inferred.
- A User may temporarily have no Role, but cannot perform protected operations.

Authorization checks the union of permissions granted by a User's assigned Roles.

### 2.3 User Role

Junction table implementing the User–Role many-to-many relationship.

- `user_id`: primary-key component and foreign key to `USER.user_id`.
- `role_id`: primary-key component and foreign key to `ROLE.role_id`.

The composite primary key prevents the same role from being assigned more than once to the same User.

### 2.4 Category

Represents a product category and its independent archive lifecycle.

- `category_id`: primary key.
- `name`: category name.
- `is_active`: active or archived state.

A Category can contain many Products. An archived Category remains associated with its Products but cannot be assigned to new Products. Active Category names must be unique; archived names may be reused.

### 2.5 Product

Represents a catalogue product.

- `product_id`: primary key.
- `category_id`: required foreign key to `CATEGORY.category_id`.
- `sku`: unique business identifier.
- `name`, `description`, `image_reference`, and `is_active`: confirmed product information and lifecycle fields.
- A Product may have zero or more independent `PRODUCT_PRICE` records. Product has no direct current Selling Price or Cost Price fields.

Each Product has exactly one Inventory record. A Product can appear in many Order Items and Cart Items. Product archival preserves historical Orders and Inventory Transactions.

### 2.6 Product Price

Represents the current Selling Price and Cost Price for one Product in one
supported currency.

- `product_price_id`: primary key.
- `product_id`: required foreign key to `PRODUCT.product_id`.
- `currency`: required supported currency (`MYR`, `SGD`, or `USD`).
- `selling_price` and `cost_price`: required amounts using the same currency.
- `price_version`: required, initially `1`.

The pair `(product_id, currency)` is unique. A Product may have zero or more
Product Price records and need not have a record for every supported currency.
Each Selling Price modification increments only that record's version,
including restoring an earlier price. Cost Price changes do not increment the
version. Selling Price and its version are changed atomically. Cost Price is the
current reference cost, not necessarily the cost paid on an individual supplier
invoice. Money precision and rounding remain unresolved.

### 2.7 Inventory

Represents the current stock record for one Product.

- `inventory_id`: primary key.
- `product_id`: required, unique foreign key to `PRODUCT.product_id`.
- `current_stock`: current available stock quantity; a Product's record is created automatically with `current_stock = 0`.

Inventory quantities are changed through Inventory Transactions, not through uncontrolled direct edits.

### 2.8 Inventory Transaction

Represents an immutable stock movement and its audit information.

- `inventory_transaction_id`: primary key.
- `inventory_id`: required foreign key to `INVENTORY.inventory_id`.
- `performed_by`: nullable foreign key to `USER.user_id` for user-performed operations; system-generated operations have no User performer.
- `order_id`: nullable foreign key to `ORDER.order_id` for order-related movements.
- `reversal_of_transaction_id`: nullable, unique foreign key to another `INVENTORY_TRANSACTION` record for manual Reversal Transactions.
- `restores_transaction_id`: nullable, unique foreign key to another `INVENTORY_TRANSACTION` record. A Cancellation Restoration uses it to identify the original Sales Deduction.
- `idempotency_key`: nullable, unique identifier for Manual Inventory Operations. System-generated transactions may have no Idempotency Key.
- `reference_number`: system-generated unique reference number.
- `transaction_type`, `movement_direction`, `quantity`, and `reason`: movement and audit information. `quantity` is positive; direction is `IN` or `OUT`.

Supported transaction types are Stock In, Stock Out, Stock Adjustment, Sales Deduction, and Cancellation Restoration. A Reversal retains the original transaction type; it is not a sixth stock-operation type. Its quantity equals the original quantity, its direction is opposite, and `reversal_of_transaction_id` links to the original. Manual Reversal and Cancellation Restoration are separate mechanisms and do not share the same self-referencing relationship.

Direction mapping: Stock In = IN; Stock Out = OUT; Sales Deduction = OUT;
Cancellation Restoration = IN; Stock Adjustment = IN or OUT. Positive or
negative adjustment input is converted by the backend to a positive stored
quantity and its direction; zero is rejected. Database constraints enforce
positive quantity and valid direction. Backend validation enforces allowed
transaction-type/direction combinations. Final physical quantity type and
precision remain unresolved.

Each Cancellation Restoration must reference its specific Sales Deduction, and each Sales Deduction can have at most one corresponding Cancellation Restoration. An Order may have multiple Sales Deduction/Restoration pairs. The source must be a Sales Deduction for the same Order and Inventory; ordinary foreign keys cannot enforce that source type or same-Order/same-Inventory condition, so application-level validation is required.

Reversal is permitted only for eligible manual Stock In, Stock Out, and Stock
Adjustment transactions. The original is immutable and may be reversed only
once; a reversal cannot itself be reversed. Correction reason is mandatory. A
reversal that would make stock negative is rejected. Database uniqueness
protects against multiple reversals; backend validation enforces eligibility.

Sales Deduction is created only through successful Checkout and Cancellation
Restoration only through successful Order Cancellation. Employees cannot
manually create, modify, delete, or reverse these system-generated transactions.
Each Restoration references its specific Sales Deduction through
`restores_transaction_id`; a Sales Deduction can have at most one Restoration,
while an Order can have multiple deduction/restoration pairs. Checkout and
cancellation atomically update stock, create transaction records, and update
the Order. Manual Inventory Operations must provide an Idempotency Key. The same
Key with a different request payload is rejected by application-level
validation; a committed Key with the same payload returns the original
Inventory Transaction result.

Inventory Transaction deliberately does not contain `product_id`. Its Product is reached through its required Inventory relationship.

### 2.9 Order

Represents a submitted customer order and its order/payment state.

- `order_id`: primary key.
- `customer_id`: required foreign key to `USER.user_id`; this is the ownership relationship for the Customer who placed the Order.
- `cancelled_by`: nullable foreign key to `USER.user_id`; this records the approved cancellation attribution and is distinct from `customer_id`.
- `order_status` and `payment_status`: separate confirmed statuses.
- `checkout_idempotency_key`: nullable, unique conceptual identifier used to prevent duplicate Checkout Order creation.
- `order_currency`, `subtotal`, `shipping_fee_snapshot`, and `total`: order pricing values retained at order creation.
- `cancellation_reason`: required for cancellation cases where the confirmed rules require a reason.
- `created_at`: the reference point for the original 24-hour payment validity period.

An automatically expired Order can have no `cancelled_by` User. A cancellation does not automatically change payment status. A committed Checkout Key with the same request returns the originally created Order; the same Key with a different request payload is rejected by application-level validation.

### 2.10 Order Item

Represents one Product line within an Order.

- `order_item_id`: primary key.
- `order_id`: required foreign key to `ORDER.order_id`.
- `product_id`: required foreign key to `PRODUCT.product_id`.
- `quantity`: ordered quantity.
- `product_name_snapshot`, `sku_snapshot`, `unit_price_snapshot`, and `currency`: historical Product and price information retained for the Order.

Every Order contains at least one Order Item. Current Product changes must not overwrite the Order Item's retained historical information.

### 2.11 Payment Attempt

Represents one simulated payment attempt for an Order.

- `payment_attempt_id`: primary key.
- `order_id`: required foreign key to `ORDER.order_id`.
- `idempotency_key`: required identifier that is unique within its Order through `(order_id, idempotency_key)`.
- `attempt_status` and `attempted_at`: conceptual attempt outcome and timing information.
- `failure_reason`: nullable reason for a Failed attempt.
- `success_confirmed_at`: nullable server-generated timestamp recording the persisted successful confirmation event.

Payment attempts are stored separately from the Order's overall payment status.
An Order may have no attempts or many attempts during its original validity
period, but at most one Pending attempt at a time. Attempt creation locks Order
before checking/creating; an attempt with `success_confirmed_at` still blocks
another. Paid, expired, or cancelled Orders cannot accept attempts. A Pending
attempt can transition to Paid or Failed; Paid and Failed are terminal. Payment
Failure cannot mark an attempt Failed after its success marker is persisted.
Payment Expiry changes remaining Pending attempts to Failed with
`failure_reason = order_expired`.

Payment Success uses two database transactions. Phase 1 locks Order before
Payment Attempt, validates eligibility/deadline, persists server-generated
`success_confirmed_at`, and commits. Phase 2 separately locks Order before
Attempt, finalizes it as Paid, and updates aggregate Order Payment Status. If
Phase 2 fails, the marker is preserved and the attempt remains Pending; a
separate every-minute Laravel Scheduler Artisan Command retries the same
idempotent Phase 2 process. No finite retry cap discards a valid success event;
persistent invariant failures are retained and logged/alerted. Payment Expiry is
a separate every-minute Artisan Command and honors a successful payment only
when `success_confirmed_at < payment_deadline`. Queue infrastructure is not
required. Aggregation follows Paid
> Pending > Failed > Unpaid.

### 2.12 Saved Address

Represents a Customer-owned reusable shipping address.

- `saved_address_id`: primary key.
- `user_id`: required foreign key to `USER.user_id`.
- `recipient_full_name`, `contact_phone_number`, `address_line_1`, `address_line_2`, `city_or_town`, `state_or_province`, `postal_code`, and `country`: address information. Address Line 2 is optional.
- `is_default`: identifies the Customer's designated Default Shipping Address.

Saved Addresses belong exclusively to their Customer and are not shared between accounts. They are separate from historical Order Address Snapshots.

A Customer must designate another Saved Address as Default before deleting the current Default Address. Checkout requires a valid designated Default Shipping Address.

### 2.13 Order Address Snapshot

Represents the independent shipping-address copy selected during checkout.

- `order_address_snapshot_id`: primary key.
- `order_id`: required, unique foreign key to `ORDER.order_id`.
- Address fields: an independent copy of the selected recipient, phone, and full delivery address.

Each submitted Order has exactly one snapshot. Later updates or deletion of a Saved Address must not alter it.

### 2.14 Cart

Represents a Customer's Cart, including historical Carts.

- `cart_id`: primary key.
- `user_id`: required foreign key to `USER.user_id`; it is intentionally not globally unique.
- `is_active`: identifies the active Cart.

A User can have historical Carts but at most one Active Cart at a time.

### 2.15 Cart Item

Represents one Product and quantity in a Cart.

- `cart_item_id`: primary key.
- `cart_id`: required foreign key to `CART.cart_id`.
- `product_id`: required foreign key to `PRODUCT.product_id`.
- `quantity`: requested quantity.

The pair `(cart_id, product_id)` is unique, preventing duplicate lines for the same Product in one Cart. Cart Items do not reserve stock or lock product prices.

## 3. Entity Relationships

The following are the 18 confirmed relationship categories. Cardinality is written from the parent/source perspective; “zero or many” means the related collection may be empty.

1. **User to Role:** many-to-many through `USER_ROLE`. A User may have zero or many role assignments, and a Role may be assigned to zero or many Users.
2. **Category to Product:** one-to-many. A Category may have zero or many Products; every Product belongs to exactly one Category.
3. **Product to Product Price:** one-to-many. A Product may have zero or many Product Price records; every Product Price belongs to exactly one Product and one currency.
4. **Product to Inventory:** mandatory one-to-one. Every Product has exactly one Inventory record, and every Inventory record belongs to exactly one Product.
5. **Inventory to Inventory Transaction:** one-to-many. An Inventory record may have zero or many Transactions; every Transaction belongs to exactly one Inventory record.
6. **User to Inventory Transaction (`performed_by`):** one-to-many with an optional Transaction-side User. A User may perform zero or many Transactions; a system-generated Transaction has no User performer.
7. **Order to Inventory Transaction (`order_id`):** one-to-many with an optional Transaction-side Order. An Order may have zero or many related Transactions; a manual Transaction has no Order.
8. **Inventory Transaction to Inventory Transaction (`reversal_of_transaction_id`):** self-referencing manual-reversal relationship. A Reversal references exactly one original eligible manual Transaction; an original eligible manual Transaction has zero or one Reversal.
9. **Inventory Transaction to Inventory Transaction (`restores_transaction_id`):** self-referencing cancellation-restoration relationship. A Cancellation Restoration references exactly one Sales Deduction; a Sales Deduction has zero or one Cancellation Restoration. An Order may have multiple such pairs.
10. **User to Order (`customer_id`):** one-to-many ownership. A User acting as Customer may place zero or many Orders; every Order has exactly one owner.
11. **Order to Order Item:** one-to-many. Every Order has one or more Order Items; every Order Item belongs to exactly one Order.
12. **Product to Order Item:** one-to-many. A Product may appear in zero or many Order Items; every Order Item references exactly one Product.
13. **Order to Payment Attempt:** one-to-many. An Order may have zero or many Payment Attempts; every Payment Attempt belongs to exactly one Order.
14. **User to Saved Address:** one-to-many. A User may own zero or many Saved Addresses; every Saved Address belongs to exactly one User.
15. **Order to Order Address Snapshot:** mandatory one-to-one. Every submitted Order has exactly one Snapshot and every Snapshot belongs to exactly one Order.
16. **User to Cart:** one-to-many historical relationship. A User may have zero or many historical Carts, but no more than one Active Cart at a time; every Cart belongs to exactly one User.
17. **Cart to Cart Item:** one-to-many. A Cart may have zero or many Cart Items; every Cart Item belongs to exactly one Cart.
18. **Product to Cart Item:** one-to-many. A Product may occur in zero or many Cart Items; every Cart Item references exactly one Product.

### Approved Cancellation Attribution

`ORDER.cancelled_by` is an approved nullable FK to `USER.user_id`. It is a second User reference on Order, distinct from the confirmed Customer ownership relationship in item 10. It attributes a cancellation when a User performs it; it remains null for automatic expiry cancellation. This does not change Order ownership or introduce a new entity.

## 4. Complete ERD

```mermaid
erDiagram
    USER {
        identifier user_id PK
        string account_country
        string default_currency "UNRESOLVED: store or derive from account_country"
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
        string active_category_name "generated; nullable when archived"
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

    PRODUCT_PRICE {
        identifier product_price_id PK
        identifier product_id FK
        string currency "UNIQUE with product_id"
        decimal selling_price
        decimal cost_price
        integer price_version "initially 1"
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
        identifier reversal_of_transaction_id FK, UK "nullable; manual reversal source"
        identifier restores_transaction_id FK, UK "nullable; Sales Deduction source"
        string idempotency_key UK "nullable; Manual Inventory Operations"
        string reference_number UK
        string transaction_type
        string movement_direction "IN or OUT"
        quantity quantity "positive"
        string reason
    }

    ORDER {
        identifier order_id PK
        identifier customer_id FK
        identifier cancelled_by FK "nullable; references USER.user_id"
        string order_status
        string payment_status
        string checkout_idempotency_key UK "nullable"
        string order_currency
        decimal subtotal
        decimal shipping_fee_snapshot
        decimal total
        string cancellation_reason
        datetime created_at
    }

    ORDER_ITEM {
        identifier order_item_id PK
        identifier order_id FK
        identifier product_id FK
        quantity quantity
        string product_name_snapshot
        string sku_snapshot
        decimal unit_price_snapshot
        string currency
    }

    PAYMENT_ATTEMPT {
        identifier payment_attempt_id PK
        identifier order_id FK
        string idempotency_key "UNIQUE(order_id, idempotency_key)"
        string attempt_status
        datetime attempted_at
        string failure_reason "nullable"
        datetime success_confirmed_at "nullable; server-generated"
    }

    SAVED_ADDRESS {
        identifier saved_address_id PK
        identifier user_id FK
        string recipient_full_name
        string contact_phone_number
        string address_line_1
        string address_line_2
        string city_or_town
        string state_or_province
        string postal_code
        string country
        boolean is_default
        identifier default_user_id "generated; nullable when not default"
    }

    ORDER_ADDRESS_SNAPSHOT {
        identifier order_address_snapshot_id PK
        identifier order_id FK, UK
        string recipient_full_name
        string contact_phone_number
        string address_line_1
        string address_line_2
        string city_or_town
        string state_or_province
        string postal_code
        string country
    }

    CART {
        identifier cart_id PK
        identifier user_id FK "not globally unique"
        boolean is_active
        identifier active_user_id "generated; nullable when inactive"
    }

    CART_ITEM {
        identifier cart_item_id PK
        identifier cart_id FK
        identifier product_id FK "UNIQUE(cart_id, product_id)"
        quantity quantity
    }

    USER ||--o{ USER_ROLE : has
    ROLE ||--o{ USER_ROLE : assigns

    CATEGORY ||--o{ PRODUCT : contains
    PRODUCT ||--o{ PRODUCT_PRICE : priced_in
    PRODUCT ||--|| INVENTORY : has

    INVENTORY ||--o{ INVENTORY_TRANSACTION : records
    USER o|--o{ INVENTORY_TRANSACTION : performs
    ORDER o|--o{ INVENTORY_TRANSACTION : causes
    INVENTORY_TRANSACTION ||--o| INVENTORY_TRANSACTION : manually_reverses
    INVENTORY_TRANSACTION ||--o| INVENTORY_TRANSACTION : restores

    USER ||--o{ ORDER : places
    USER o|--o{ ORDER : cancels
    ORDER ||--|{ ORDER_ITEM : contains
    PRODUCT ||--o{ ORDER_ITEM : referenced_by

    ORDER ||--o{ PAYMENT_ATTEMPT : has

    USER ||--o{ SAVED_ADDRESS : owns
    ORDER ||--|| ORDER_ADDRESS_SNAPSHOT : snapshots

    USER ||--o{ CART : owns_history
    CART ||--o{ CART_ITEM : contains
    PRODUCT ||--o{ CART_ITEM : referenced_by
```

## 5. Primary Keys and Foreign Keys

### Primary keys

Each main entity has its own conceptual identifier primary key. `USER_ROLE` uses the composite primary key `(user_id, role_id)`.

### Required foreign keys

- `PRODUCT.category_id` → `CATEGORY.category_id`
- `PRODUCT_PRICE.product_id` → `PRODUCT.product_id`
- `INVENTORY.product_id` → `PRODUCT.product_id` (unique)
- `INVENTORY_TRANSACTION.inventory_id` → `INVENTORY.inventory_id`
- `ORDER.customer_id` → `USER.user_id`
- `ORDER_ITEM.order_id` → `ORDER.order_id`
- `ORDER_ITEM.product_id` → `PRODUCT.product_id`
- `PAYMENT_ATTEMPT.order_id` → `ORDER.order_id`
- `SAVED_ADDRESS.user_id` → `USER.user_id`
- `ORDER_ADDRESS_SNAPSHOT.order_id` → `ORDER.order_id` (unique)
- `CART.user_id` → `USER.user_id`
- `CART_ITEM.cart_id` → `CART.cart_id`
- `CART_ITEM.product_id` → `PRODUCT.product_id`
- `USER_ROLE.user_id` → `USER.user_id`
- `USER_ROLE.role_id` → `ROLE.role_id`

### Nullable foreign keys

- `INVENTORY_TRANSACTION.performed_by` → `USER.user_id`
- `INVENTORY_TRANSACTION.order_id` → `ORDER.order_id`
- `INVENTORY_TRANSACTION.reversal_of_transaction_id` → `INVENTORY_TRANSACTION.inventory_transaction_id`
- `INVENTORY_TRANSACTION.restores_transaction_id` → `INVENTORY_TRANSACTION.inventory_transaction_id`
- `ORDER.cancelled_by` → `USER.user_id`

`ORDER.customer_id` and `ORDER.cancelled_by` have different meanings. The former is mandatory ownership; the latter is optional cancellation attribution.

## 6. Important Database Constraints

### Confirmed constraints

- SKU is unique across Products.
- `(PRODUCT_PRICE.product_id, PRODUCT_PRICE.currency)` is unique. Selling Price and Cost Price are required in the same currency. Every Selling Price change increments only that record's `price_version`; Cost Price changes do not.
- Product Price `price_version` starts at 1. Selling Price and version changes are atomic; changing one currency record does not affect others.
- Category names are unique among Active Categories. Archived Category names may be reused, and reactivation must reject an active-name conflict.
- A Product has exactly one Inventory record, created with stock zero.
- Inventory quantities are changed through controlled Inventory Transactions. Operations that would make stock negative must be rejected.
- `INVENTORY_TRANSACTION.quantity > 0`; `movement_direction` is `IN` or `OUT`. Type/direction mapping is validated by the backend; positive quantity and valid direction are database constraints.
- Inventory Transaction reference numbers are unique and system-generated.
- A manual reversal links to one eligible original manual transaction through `reversal_of_transaction_id`. Each eligible original can have only one manual reversal, and a manual reversal cannot itself be reversed.
- A Cancellation Restoration links to one Sales Deduction through `restores_transaction_id`. Each Sales Deduction can have only one Cancellation Restoration.
- Each Restoration references a specific Sales Deduction for the same Order and Inventory. Multiple Sales Deduction/Restoration pairs may belong to one Order; restoration uniqueness is per Sales Deduction, not per Order.
- Sales Deduction and Cancellation Restoration transactions cannot be directly reversed.
- Manual Inventory Operation `idempotency_key` values are unique when present. System-generated transactions may have a null Key.
- `ORDER.checkout_idempotency_key` values are unique when present.
- `(PAYMENT_ATTEMPT.order_id, PAYMENT_ATTEMPT.idempotency_key)` is unique.
- Payment Attempt status transitions are Pending to Paid or Failed. Paid and Failed attempts are terminal; payment retries create new attempts.
- An Order has at most one Pending Payment Attempt. Attempt creation and finalization lock Order before Payment Attempt; a success marker remains persisted while an unfinalized attempt is Pending.
- Payment Failure cannot mark a Pending attempt Failed after `success_confirmed_at` is persisted. Recovery retries Phase 2 without re-simulating payment; separate every-minute finalization-recovery and expiry commands preserve the success-marker priority rule.
- Each Order has at least one Order Item.
- `ORDER_ADDRESS_SNAPSHOT.order_id` is unique, supporting one snapshot per Order.
- `(cart_id, product_id)` is unique for Cart Items.
- A User may have historical Carts, but can have at most one Active Cart. The design must not impose global uniqueness on `CART.user_id`.
- Saved Addresses belong only to their owning User. At most one Saved Address per User is Default; a valid designated Default is required for Checkout even when another eligible address is selected. Deleting the current Default requires designating another valid Default first.

### MySQL Conditional Uniqueness

The approved conceptual strategy uses nullable generated columns with UNIQUE
indexes. When the condition is false, the generated value is NULL, allowing
multiple inactive/non-default rows. Do not add unapproved case-sensitivity,
collation, or trimming behavior.

#### One Active Cart per Customer

Generated `active_user_id`:

```sql
CASE WHEN is_active = TRUE THEN user_id ELSE NULL END
```

Add `UNIQUE(active_user_id)`. Multiple inactive historical Carts remain allowed.
Backend locks the Customer User before creating or re-enabling an Active Cart,
reuses an existing Active Cart when present, and relies on the database unique
constraint as final protection.

#### Unique Active Category Name

Generated `active_category_name`:

```sql
CASE WHEN is_active = TRUE THEN name ELSE NULL END
```

Add `UNIQUE(active_category_name)`. Multiple Archived Categories may share a
name and an archived name may be reused by a new Active Category. Reactivation
checks for conflicts and returns a friendly business error; the database unique
constraint is final protection.

#### One Default Address per Customer

Generated `default_user_id`:

```sql
CASE WHEN is_default = TRUE THEN user_id ELSE NULL END
```

Add `UNIQUE(default_user_id)`. This guarantees at most one Default Address per
User, not at least one. Backend transaction and Checkout validation ensure a
valid designated Default exists. Changing Default Address locks the Customer
User, validates ownership and eligibility, unsets the old Default, and sets the
new Default in one transaction. Deleting the current Default requires another
valid Default first.

### Enforcement beyond ordinary foreign keys

Foreign keys establish valid references, but they cannot enforce every confirmed workflow rule. Application-level validation and database transaction boundaries are required for at least the following:

- Create a submitted Order together with one or more Order Items and exactly one Order Address Snapshot. A standalone FK cannot guarantee mandatory child records at all points in the workflow.
- Update Account Country and derive default currency while locking the Customer User in one transaction; clear Active Cart Items if and only if default currency changes. Do not modify Saved Addresses.
- Commit Checkout Order creation, Order Items, Inventory updates, Sales Deduction Inventory Transactions, Cart Item clearing, and the Order Address Snapshot together in one transaction.
- Revalidate Product and Category status, current prices, eligible address, currency consistency, and stock at checkout before deducting inventory.
- Lock relevant Product Price rows and revalidate current Selling Price and `price_version` during Checkout. The Catalogue only includes Active Products in Active Categories with a complete Product Price record matching the Customer's Account Country-derived default currency; no fallback or conversion is allowed.
- Checkout always requires a valid designated Default Saved Address, even when an alternative eligible address is selected. The selected address must match Account Country; if the Default does not, Checkout is blocked until corrected or replaced.
- Prevent negative stock during concurrent stock operations and concurrent order submissions.
- Enforce Idempotency Key payload comparison and replay behaviour. The same committed Manual Inventory Operation or Checkout Key with a different request payload must be rejected; the same Key and payload returns the original result.
- Validate that `restores_transaction_id` references a Sales Deduction for the same Order and Inventory. Ordinary foreign keys cannot enforce the source transaction type, matching Order, or matching Inventory.
- Make payment success, payment-expiry cancellation, cancellation restoration, and their related Inventory Transactions concurrency-safe and idempotent so each Sales Deduction is restored at most once by its linked Cancellation Restoration; an Order may have multiple such pairs. Payment Success uses the approved two-phase persistence design, and expiry changes remaining Pending Payment Attempts to Failed with `failure_reason = order_expired`.
- Recover a persisted `success_confirmed_at` with the separate every-minute Payment Finalization Recovery command. Payment Expiry is a separate every-minute command; a successful payment qualifies only when `success_confirmed_at < payment_deadline` (before deadline). Temporary failures retain the marker for retry.
- Enforce normal Order status transitions and the condition that Processing starts only after payment is Paid.
- Enforce cancellation permissions and the mandatory cancellation reason where applicable.
- Enforce the filtered rules for one Active Cart per User, unique Active Category names, and at most one Default Address per User using the documented generated-column and UNIQUE-index strategy.
- Enforce reversal eligibility by transaction type and prevent duplicate reversals.

## 7. Historical Data and Snapshot Strategy

StockFlow preserves historical business facts rather than relying only on live Product or Saved Address data.

- **Order Item:** retains Product and price information for the completed purchase, including unit-price and currency snapshots. Current Product Price changes must not alter historical Orders. No `price_version` snapshot is required.
- **Order:** retains the Order currency, shipping-fee snapshot, subtotal, and total created for that Order. Future Product Price, Account Country, currency-setting, or shipping-fee changes do not alter existing Orders.
- **Order Address Snapshot:** retains the selected recipient, phone, and full shipping address independently from Saved Address. Later address updates or deletion do not alter the Order record.
- **Inventory Transaction:** preserves the transaction type, movement, applicable reason, unique reference number, optional performer/order association, manual-reversal relationship, and cancellation-restoration relationship. Completed transactions are not directly edited or deleted.
- **Archived Product and Category records:** remain associated with historical Orders and Inventory data. Archival does not delete history or clear stock.

Historical inventory-cost field details are not yet fully specified. The requirements confirm that updating current Cost Price must not recalculate historical inventory costs; the exact transaction-level representation remains unresolved.

## 8. Unresolved Technical Decisions

The following items remain unresolved and must not be treated as approved business decisions by this document:

- **User default currency representation:** whether `USER.default_currency` is stored, derived from `account_country`, or uses another consistency approach.
- **Identifier and physical data-type choices:** identifier strategy, quantity type/precision, money precision, and rounding implementation.
- **Order Item historical detail:** whether additional Product fields beyond the approved conceptual snapshots are required for historical display.
- **Inventory Transaction detail:** additional fields beyond confirmed type, direction, positive quantity, associations, reasons, reference-number uniqueness, idempotency, and restoration associations; including historical inventory-cost representation.
- **Conditional-constraint implementation:** physical implementation details beyond the approved generated-column and UNIQUE-index strategy, including database-version compatibility and workflow validation beyond the specified constraints.
- **Input and storage formats:** SKU/reference-number generation format, address validation limits, Product Image storage/file restrictions, and Payment Attempt idempotency-key format.
## Source Scope

This document is derived from `docs/REQUIREMENTS.md`, `docs/SYSTEM_DESIGN.md`, and the approved Day 4 conceptual ERD review. Where the requirements identify an open question, this document preserves it as unresolved rather than making a new business decision.
