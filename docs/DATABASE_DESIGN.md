# StockFlow Database Design

**Status:** Approved logical design with partial implementation snapshot
**Phase:** Day 4 — System Architecture & Database Planning

## 1. Overview

This document records StockFlow's approved conceptual database design and
separately identifies the current physical implementation. It is based on the
confirmed requirements, approved design decisions, and the Entity Relationship
Diagram (ERD).

It describes entities, relationships, approved schema decisions, historical
data ownership, and remaining technical decisions. The logical design is not
executable SQL and does not prescribe Laravel migrations, Eloquent models, or
application code.

The design contains 16 main entities and the `USER_ROLE` junction table. As of
Week 7 Final Closeout (`2026-12-26`), **27 Laravel migrations** are implemented
and verified on MySQL 8.4 (including additive migrations for
`products.image_reference`, `products.description` `MEDIUMTEXT`,
`products.sku_key`, and `checkout_idempotency` outcome columns
`outcome_status`/`http_status`/`response_payload`). The historical Task 2.7
snapshot below is preserved for traceability.

The Product Image Reference migration is implemented as nullable
`VARCHAR(512)` storing a private UUID v4 Storage Key managed by
`ProductImageService` on the private `product_images` disk (JPEG/PNG/WebP only,
`finfo` + `getimagesize()`, max 2 MB, 1×1–4096×4096, `DB::afterCommit()` old
file cleanup).

### Task 2.7 implementation gaps (historical snapshot)

- The User model and factory still refer to `email_verified_at`, while
  migration `2026_11_15_000019` removes that column. This is an
  **Implementation Gap**; remove the stale model/factory references in future
  code work rather than restoring the column.
- The checkout, authorization, payment, and other application workflows
  described below are design requirements and planned work, not implemented
  backend controls.
- Further schema-level and application-level differences are listed in
  [WEEK_2_REVIEW.md](./WEEK_2_REVIEW.md). A documented design rule is not proof
  that it is implemented or enforced.

Physical table names use Laravel conventions (for example `users`, `products`,
`order_items`, and `inventory_transactions`). Primary keys use `id`; foreign
keys use `{entity}_id`, except `currencies.currency_code` and the
`user_role(user_id, role_id)` composite primary key. The ERD's uppercase names
are logical entity labels, not physical table names.

## 2. Entity Definitions

The attributes below explain approved relationships and confirmed business rules. Physical types and lengths are recorded where approved; other field lengths and implementation details remain open.

### 2.1 User

Represents both customers and internal users.

- `id`: primary key using `BIGINT UNSIGNED AUTO_INCREMENT`.
- `account_country`: nullable `CHAR(2)` containing the Customer's ISO 3166-1 alpha-2 country code (`MY`, `SG`, or `US`).

Default currency is derived from `account_country` using backend-controlled Country-to-Currency configuration. `USER.default_currency` is not stored.
`USER` owns customer Orders, Saved Addresses, and historical Carts. It may also be referenced as the optional performer of an Inventory Transaction and the optional cancelling user of an Order.

### 2.2 Role

Represents all authorization roles: Customer, Admin, Manager, Staff, and Viewer. Customer self-registration automatically assigns the Customer role. Admin assigns internal employee roles.

- `id`: primary key.
- `role_name`: unique role name.

Role seed data contains the five supported roles and must be safe to run repeatedly without creating duplicates.

Only the canonical system-defined role names Admin, Manager, Staff, Viewer,
and Customer may be assigned. The existence of a row in `ROLE` alone does not
make it a valid role. This canonical-name and role-set validation is an
application rule; no database check constraint restricts `role_name` to those
five values.

The database relationship supports the approved many-to-many structure through `USER_ROLE`, subject to these confirmed assignment rules:

- Single-role assignments are valid. Admin and Manager may be assigned
together. Staff and Viewer may not be assigned together. Customer cannot be
combined with any internal role.
- Other multi-role combinations are unspecified and must be rejected until
explicitly approved. A set containing a prohibited combination remains
prohibited even if it also contains Admin and Manager.
- A User may temporarily have no Role, but cannot perform protected
operations. An empty replacement role set is permitted subject to last-Admin
protection.
- Only an actor with valid Admin authorization may assign or replace roles
for another User. An Admin may replace their own non-Admin roles only if the
complete resulting set retains Admin; they cannot remove their own Admin
role. Legacy Role Correction must target another User.
- Role assignment is complete role-set replacement: the submitted set is the
target User's complete final set, and omitted roles are removed.
- Role changes must not leave zero effective Admin Users. Only Users with
valid, approved role combinations that grant Admin count toward this
invariant. Enforce it atomically, including for concurrent role changes; a
non-serialized count-then-update is insufficient.
- **Approved Technical Decision — Admin Role Row Mutex:** Within the same
transaction as a role replacement, acquire a lock on the canonical Admin
Role row before authoritative role-state reads. Then lock affected User rows
in ascending ID order, followed by pivot rows. Re-read actor authorization
and effective Admin state after locking. A missing canonical Admin Role row
fails closed. Every production path that changes effective Admin membership,
including the TD-11 provisioning command, must use this protocol. A Laravel
transaction retry must rerun the entire transaction callback. This is an
application-level concurrency protocol, not a database constraint.
- Concurrent complete replacements for the same User are serialized; the
last successful write in transaction order wins.
- Existing Users whose role sets are prohibited or not explicitly approved
have no effective roles for protected operations until reviewed. Preserve
their User and `USER_ROLE` records until review; do not automatically delete
or rewrite them or grant protected permissions through any role in the
invalid set. Public operations that do not require an assigned role are not
blocked solely because of an invalid assignment.
- An authorized Admin may explicitly correct another User's invalid or
unapproved legacy set by submitting a complete replacement that satisfies
the approved canonical-role and combination rules. Do not silently or
automatically modify legacy assignments. Preserve the existing `USER_ROLE`
records until the explicit replacement succeeds; validation or transaction
failure must leave the original assignments unchanged. Last-Admin protection
applies. A successful correction gives the User the Union grants of the
resulting valid role set, subject to ownership and visibility restrictions.

Authorization checks the union of permissions granted by a User's assigned Roles.

A User's effective permissions are the union of all permissions granted by their assigned Roles.

- A permission granted by any assigned Role is included in the User's effective permission set.
- A Role that does not grant a permission does not override another Role's grant.
- Not Specified permissions must not be inferred as granted.
- Union applies only to valid Role combinations. Invalid combinations provide
no effective Role grants for protected operations.
- Resource Ownership and data visibility restrictions remain independently enforced.
- No separate Explicit Deny Override mechanism is introduced under the current design.

### 2.3 User Role

Junction table implementing the User–Role many-to-many relationship.

- `user_id`: primary-key component and foreign key to `USER.id`.
- `role_id`: primary-key component and foreign key to `ROLE.id`.

Both columns use `BIGINT UNSIGNED`. The composite primary key prevents the same role from being assigned more than once to the same User.

### 2.4 Category

Represents a product category and its independent archive lifecycle.

- `id`: primary key.
- `name`: category name.
- `is_active`: `TINYINT(1) NOT NULL DEFAULT 1`; Categories are Active by default.

A Category can contain many Products. An archived Category remains associated with its Products but cannot be assigned to new Products. Active Category names are unique case-insensitively and accent-sensitively after trimming leading and trailing whitespace, equivalent to `LOWER(TRIM(name))`; archived names may be reused. The approved implementation uses a nullable generated `active_category_name` and a UNIQUE index with a case-insensitive, accent-sensitive comparison.

### 2.5 Product

Represents a catalogue product.

- `id`: primary key.
- `category_id`: required foreign key to `CATEGORY.id`, using `ON DELETE RESTRICT ON UPDATE RESTRICT`.
- `sku`: required `VARCHAR(64)`, manually supplied by Admin or Manager at
  Product creation, trimmed, ASCII-only, 1–64 characters, globally unique with
  case-insensitive comparison, and immutable afterward. No SKU naming pattern
  is approved. Edge whitespace is trimmed, but NUL bytes are preserved,
  including at either edge. Archival retains the SKU, which cannot be reassigned.
- `sku_key`: `VARBINARY(64)`, generated virtually as
  `CAST(LOWER(sku) AS BINARY)`, with a UNIQUE index. It folds ASCII letters to
  lowercase while preserving every other ASCII byte. The original `sku`
  remains unchanged; its collation-based unique index is replaced because
  that collation treats distinct control characters as equal.
- The SKU key migration checks existing values and collisions before changing
  indexes. Coordinate writes during migration; MySQL DDL commits implicitly and
  a failure may require inspection of partially applied schema changes.
  Rollback refuses if existing SKUs collide under the old collation.
- `name` and optional `description`: confirmed Product information. Description
  uses nullable `MEDIUMTEXT` to support the approved 65,535-character API limit
  for multibyte text. Reverting to `TEXT` requires all stored descriptions to
  fit its 65,535-byte limit.
- `image_reference`: nullable `VARCHAR(512)` attribute added by the Product
  Image Reference migration. It stores a Storage Key relative to the image
  storage root, not an absolute path or complete URL.
- `is_active`: `TINYINT(1) NOT NULL DEFAULT 1`; Products are Active by default.
- A Product may have zero or more independent `PRODUCT_PRICE` records. Product has no direct current Selling Price or Cost Price fields.

A Product may have zero or one Inventory record. A Product can appear in many Order Items and Cart Items in the future design. Product archival preserves existing Inventory and Inventory Transactions.

### 2.6 Product Price

Represents the current Selling Price and Cost Price for one Product in one
supported currency.

- `id`: primary key.
- `product_id`: required foreign key to `PRODUCT.id`.
- `currency_code`: required `CHAR(3)` foreign key to `CURRENCY.currency_code`.
- `selling_price` and `cost_price`: required, nonnegative amounts using the same currency; zero is allowed. Both use `DECIMAL(12,2)` with database checks against negative values.
- `price_version`: required, initially `1`.

Each Product/Currency combination with a price has exactly one current Product
Price record, updated in place; a Product need not have a record for every
supported currency. The pair `(product_id, currency_code)` is unique. No
separate Price History entity or table is introduced in the MVP.

Every actual Selling Price change increments only that record's `price_version`
by exactly one, including changing the price back to a previously used value.
Cost Price changes and other Product Price field changes do not increment the
version. Selling Price and its version are changed atomically. Cost Price is
the current reference cost, not necessarily the cost paid on an individual
supplier invoice. Selling Price and Cost Price use `DECIMAL(12,2)`; monetary
calculations use exact decimal arithmetic, not `FLOAT` or `DOUBLE`.

### 2.7 Inventory

Represents the current stock record for one Product.

- `id`: primary key.
- `product_id`: required, unique foreign key to `PRODUCT.id`.
- `current_stock`: current available stock quantity using `INT UNSIGNED`, with
  database default zero if an Inventory row is created.

Product creation and availability reads do not create an Inventory row.
Customer availability maps a missing or zero-stock row to `OUT_OF_STOCK` without
hiding an otherwise eligible Product. Controlled stock changes (`Stock In`,
`Stock Out`, `Stock Adjustment`, `Manual Reversal`, `Sales Deduction`, and
`Cancellation Restoration`) are implemented via transactional Inventory
services and immutable `inventory_transactions` records.

### 2.8 Inventory Transaction

Represents an immutable stock movement and its audit information.

- `id`: primary key.
- `inventory_id`: required foreign key to `INVENTORY.id`.
- `user_id`: nullable foreign key to `USER.id` for user-performed operations; system-generated operations have no User performer.
- `order_id`: nullable foreign key to `ORDER.id` for order-related movements.
- `reversal_of_transaction_id`: nullable, unique foreign key to another `INVENTORY_TRANSACTION` record for manual Reversal Transactions.
- `restores_transaction_id`: nullable, unique foreign key to another `INVENTORY_TRANSACTION` record. A Cancellation Restoration uses it to identify the original Sales Deduction.
- `idempotency_key`: nullable `VARCHAR(128)`, globally unique when non-NULL for Manual Inventory Operations. System-generated transactions may have no Idempotency Key.
- `reference_number`: system-generated, globally unique and immutable
`INV-YYYYMMDD-NNNNNN` reference number. Generation must be concurrency-safe and
must not use `COUNT(*) + 1`.
- `transaction_type` and `movement_direction`: `VARCHAR` fields constrained to supported values with database CHECK constraints. `quantity`: positive `INT UNSIGNED`; direction is `IN` or `OUT`.
- `reason`: nullable `VARCHAR(500)`. The Backend requires a reason for manual operations where the business rules require one.
- `created_at`: `DATETIME(6)` in UTC. Inventory Transactions are immutable and have no `updated_at`.

Supported transaction types are Stock In, Stock Out, Stock Adjustment, Sales Deduction, and Cancellation Restoration. A Reversal retains the original transaction type; it is not a sixth stock-operation type. Its quantity equals the original quantity, its direction is opposite, and `reversal_of_transaction_id` links to the original. Manual Reversal and Cancellation Restoration are separate mechanisms and do not share the same self-referencing relationship.

Direction mapping: Stock In = IN; Stock Out = OUT; Sales Deduction = OUT;
Cancellation Restoration = IN; Stock Adjustment = IN or OUT. Positive or
negative adjustment input is converted by the backend to a positive stored
quantity and its direction; zero is rejected. Database constraints enforce
positive quantity and valid direction. Backend validation enforces allowed
transaction-type/direction combinations. Quantity uses `INT UNSIGNED`; Stock
Adjustment input may be positive or negative, while the stored quantity remains
positive.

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

- `id`: primary key.
- `customer_id`: required foreign key to `USER.id`; this is the ownership relationship for the Customer who placed the Order.
- `cancelled_by`: nullable foreign key to `USER.id`; this records the approved cancellation attribution and is distinct from `customer_id`.
- `order_status` and `payment_status`: separate statuses. Order Management is
the sole owner of aggregate `payment_status`; Payment Simulation owns individual
Payment Attempts.
- `order_currency`: required `CHAR(3)` foreign key to `CURRENCY.currency_code`.
- `subtotal`, `shipping_fee_snapshot`, and `total`: order pricing values
retained at order creation using `DECIMAL(12,2)` and exact decimal arithmetic.
- `cancellation_reason`: required for every Order cancellation.
- `created_at`: the reference point for the original 24-hour payment validity period.

An automatically expired Order can have no `cancelled_by` User. Order
cancellation alone does not change aggregate payment status; Payment Expiry
updates it when remaining Pending attempts are changed to Failed. Checkout
Idempotency Keys and their Customer-scoped intent bindings are represented by
`CHECKOUT_IDEMPOTENCY`; see Section 2.17.

### 2.10 Order Item

Represents one Product line within an Order.

- `id`: primary key.
- `order_id`: required foreign key to `ORDER.id`.
- `product_id`: required foreign key to `PRODUCT.id`.
- `quantity`: ordered quantity.
- `product_name_snapshot`, `unit_price_snapshot`, and `currency_code`: confirmed
historical Product and price information retained for the Order. `currency_code`
is a snapshot matching the parent Order currency; it has no Currency foreign
key.
- `sku_snapshot`: required `VARCHAR(64)` snapshot of the Product SKU at purchase.

Every Order contains at least one Order Item. At successful Order creation,
`unit_price_snapshot` records the actual purchased unit price using
`DECIMAL(12,2)`. Current Product changes must not overwrite the Order Item's
retained historical information. Quantity uses `INT UNSIGNED`.

### 2.11 Payment Attempt

Represents one simulated payment attempt for an Order.

- `id`: primary key.
- `order_id`: required foreign key to `ORDER.id`.
- `method`: required `VARCHAR(32)` non-sensitive Method Code. Allowed values are not specified here.
- `idempotency_key`: required `VARCHAR(128)`, compared case-sensitively and unique within its Order through `(order_id, idempotency_key)`.
- `attempt_status` and `attempted_at`: conceptual attempt outcome and timing information.
- `failure_reason`: nullable reason for a Failed attempt.
- `success_confirmed_at`: nullable server-generated timestamp recording the persisted successful confirmation event.
- `pending_order_id`: nullable generated value equal to `order_id` while the
attempt is Pending; a UNIQUE index enforces at most one Pending attempt per
Order.

Payment Attempts do not store an Attempt Amount, Currency, `finalized_at`,
`failed_at`, or `expired_at` in the MVP. The Order remains authoritative for
amount and currency; `attempted_at` and `success_confirmed_at` retain their
distinct meanings.

Payment attempts are stored separately from the Order's overall payment status.
An Order may have no attempts or many attempts during its original validity
period, but at most one Pending attempt at a time. An attempt with
`success_confirmed_at` still blocks another. Paid, expired, or cancelled Orders
cannot accept attempts. A Pending attempt can transition to Paid or Failed;
Paid and Failed are terminal. Payment Failure cannot mark an attempt Failed
after its success marker is persisted. Payment Expiry changes remaining
Pending attempts to Failed with `failure_reason = order_expired`.

Payment Success uses two database transactions. Phase 1 persists
server-generated `success_confirmed_at`; Phase 2 finalizes the attempt as Paid
and updates aggregate Order Payment Status. If Phase 2 fails, the marker is
preserved and the attempt remains Pending for recovery. Recovery and expiry
automation are planned application work. Exact lock ordering, scheduler
cadence, command/queue mechanism, retry alerting, and operational handling
remain open decisions. Payment Success qualifies only when
`success_confirmed_at < payment_deadline`. Aggregation follows Paid > Pending >
Failed > Unpaid.

### 2.12 Saved Address

Represents a Customer-owned reusable shipping address.

- `id`: primary key.
- `user_id`: required foreign key to `USER.id`; it is not unique, so a User may own multiple Saved Addresses.
- `recipient_full_name`, `contact_phone_number`, `address_line_1`, `address_line_2`, `city_or_town`, `state_or_province`, `postal_code`, and `country`: address information. Address Line 2 is optional.
- `country`: `CHAR(2)` ISO 3166-1 alpha-2 country code (`MY`, `SG`, or `US`).
- `is_default`: identifies the Customer's designated Default Shipping Address.
- `default_user_id`: approved nullable generated value equal to `user_id` while the address is Default, with a UNIQUE index to allow at most one Default per User.

Saved Addresses belong exclusively to their Customer and are not shared between accounts. They are separate from historical Order Address Snapshots.

A Customer must designate another Saved Address as Default before deleting the current Default Address. Checkout requires a valid designated Default Shipping Address.

### 2.13 Order Address Snapshot

Represents the independent shipping-address copy selected during checkout.

- `id`: primary key.
- `order_id`: required, unique foreign key to `ORDER.id`.
- Address fields: an independent copy of the selected recipient, phone, and full delivery address.
- `country`: `CHAR(2)` ISO 3166-1 alpha-2 snapshot.

Each submitted Order has exactly one snapshot. Later updates or deletion of a Saved Address must not alter it.

### 2.14 Cart

Represents a Customer's Cart, including historical Carts.

- `id`: primary key.
- `user_id`: required foreign key to `USER.id`; it is intentionally not globally unique.
- `is_active`: active state.
- `active_user_id`: approved nullable generated value equal to `user_id` while the Cart is Active, with a UNIQUE index to allow at most one Active Cart per User.

A User can have historical Carts but at most one Active Cart at a time.

### 2.15 Cart Item

Represents one Product and quantity in a Cart.

- `id`: primary key.
- `cart_id`: required foreign key to `CART.id`.
- `product_id`: required foreign key to `PRODUCT.id`.
- `quantity`: requested `INT UNSIGNED` quantity, constrained by `CHECK(quantity > 0)`.

The pair `(cart_id, product_id)` is unique, preventing duplicate lines for the same Product in one Cart. Cart Items represent purchase intent, not permanent price snapshots; they do not reserve stock or lock product prices.

### 2.16 Currency

Represents a supported currency used by Product Prices and Orders.

- `currency_code`: `CHAR(3)` primary key.
- `currency_name`: human-readable currency name.

The supported codes are MYR, SGD, and USD. Product Price and Order records
reference this entity. Order Item `currency_code` is a historical snapshot and
does not have a Currency foreign key. Default currency is derived from the
Customer's `account_country`; `USER.default_currency` is not stored.
Currency seed data must be safe to run repeatedly without creating duplicate
currency records.

### 2.17 Checkout Idempotency

Represents the Customer-scoped binding between a Checkout Idempotency Key and
the original Checkout Intent.

- `id`: primary key.
- `customer_id`: required foreign key to `USER.id`.
- `idempotency_key`: required `VARCHAR(128)` key, unique with `customer_id`.
- `intent_fingerprint`: server-computed SHA-256 fingerprint stored as `BINARY(32)`.
- `order_id`: nullable foreign key to `ORDER.id`, associated after
successful Checkout.
- `outcome_status`: `VARCHAR(32)` default `'IN_PROGRESS'` (`IN_PROGRESS`,
  `SUCCEEDED`, or `PRICE_CHANGED`), added via migration
  `2026_12_22_000001_add_outcome_columns_to_checkout_idempotency_table.php`.
- `http_status`: nullable `SMALLINT UNSIGNED` storing the replayed HTTP status
  for persisted `SUCCEEDED` (`201`) and `PRICE_CHANGED` (`409`) outcomes.
- `response_payload`: nullable `JSON` storing the replayed response body for
  persisted `SUCCEEDED` and `PRICE_CHANGED` outcomes.
- `created_at` and `updated_at`: record timestamps (`DATETIME(6)`).

Enforce `UNIQUE(customer_id, idempotency_key)`. The request fingerprint uses
canonical serialization followed by SHA-256; the exact canonical field set and
response-storage schema remain open. The same Customer, Key, and Request
replays the original result, including a completed business rejection. The same
Customer and Key with a different Request is rejected; different Keys are
independent. Concurrent requests using the same Customer and Key wait for the
first request to finish. A completed `409 PRICE_CHANGED` permanently binds the
Key to that original Request and rejection; proceeding with a changed price
requires a new Key. Temporary system faults may be retried with the same Key
and fingerprint. Records are permanently retained for the MVP; there is no
`record_status` field.

## 3. Entity Relationships

The following are the 22 confirmed relationship categories. Cardinality is written from the parent/source perspective; “zero or many” means the related collection may be empty.

1. **User to Role:** many-to-many through `USER_ROLE`. A User may have zero or many role assignments, and a Role may be assigned to zero or many Users.
2. **Category to Product:** one-to-many. A Category may have zero or many Products; every Product belongs to exactly one Category.
3. **Product to Product Price:** one-to-many. A Product may have zero or many Product Price records; every Product Price belongs to exactly one Product and one currency.
4. **Product to Inventory:** zero or one Inventory row per Product; every Inventory row belongs to exactly one Product.
5. **Inventory to Inventory Transaction:** one-to-many. An Inventory record may have zero or many Transactions; every Transaction belongs to exactly one Inventory record.
6. **User to Inventory Transaction (`user_id`):** one-to-many with an optional Transaction-side User. A User may perform zero or many Transactions; a system-generated Transaction has no User performer.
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
19. **Currency to Product Price:** one-to-many. A Currency may be used by zero or many Product Price records; every Product Price references exactly one Currency.
20. **Currency to Order:** one-to-many. A Currency may be used by zero or many Orders; every Order references exactly one Currency.
21. **User to Checkout Idempotency:** one-to-many. A User may have zero or many Checkout Idempotency records; every record belongs to exactly one Customer.
22. **Order to Checkout Idempotency:** one-to-many with an optional record-side Order reference. An idempotency record may have no Order until Checkout succeeds; successful Checkout associates it with the resulting Order.

### Approved Cancellation Attribution

`ORDER.cancelled_by` is an approved nullable FK to `USER.id`. It is a second User reference on Order, distinct from the confirmed Customer ownership relationship in item 10. It attributes a cancellation when a User performs it; it remains null for automatic expiry cancellation. This does not change Order ownership or introduce a new entity.

## 4. Complete ERD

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
        string image_reference "nullable VARCHAR(512); Storage Key/relative path"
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
        identifier reversal_of_transaction_id FK, UK "nullable; manual reversal source"
        identifier restores_transaction_id FK, UK "nullable; Sales Deduction source"
        string idempotency_key UK "nullable VARCHAR(128); globally unique when present"
        string reference_number UK "INV-YYYYMMDD-NNNNNN"
        string transaction_type
        string movement_direction "IN or OUT"
        int quantity "INT UNSIGNED; positive"
        string reason "VARCHAR(500), nullable"
        datetime created_at "DATETIME(6), UTC; no updated_at"
    }

    ORDER {
        identifier id PK
        identifier customer_id FK
        identifier cancelled_by FK "nullable; references USER.id"
        string order_status
        string payment_status
        string order_currency FK "CHAR(3)"
        decimal subtotal "DECIMAL(12,2)"
        decimal shipping_fee_snapshot "DECIMAL(12,2)"
        decimal total "DECIMAL(12,2)"
        string cancellation_reason "nullable unless cancelled"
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
        datetime success_confirmed_at "nullable; server-generated"
        identifier pending_order_id UK "generated; nullable unless Pending"
    }

    SAVED_ADDRESS {
        identifier id PK
        identifier user_id FK
        string recipient_full_name
        string contact_phone_number
        string address_line_1
        string address_line_2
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
        string address_line_2
        string city_or_town
        string state_or_province
        string postal_code
        string country "CHAR(2), ISO alpha-2"
    }

    CART {
        identifier id PK
        identifier user_id FK "not globally unique"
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
    PRODUCT ||--o{ PRODUCT_PRICE : priced_in
    CURRENCY ||--o{ PRODUCT_PRICE : denominates
    PRODUCT ||--o| INVENTORY : has

    INVENTORY ||--o{ INVENTORY_TRANSACTION : records
    USER o|--o{ INVENTORY_TRANSACTION : performs
    ORDER o|--o{ INVENTORY_TRANSACTION : causes
    INVENTORY_TRANSACTION ||--o| INVENTORY_TRANSACTION : manually_reverses
    INVENTORY_TRANSACTION ||--o| INVENTORY_TRANSACTION : restores

    USER ||--o{ ORDER : places
    USER o|--o{ ORDER : cancels
    CURRENCY ||--o{ ORDER : denominates
    ORDER ||--|{ ORDER_ITEM : contains
    PRODUCT ||--o{ ORDER_ITEM : referenced_by

    ORDER ||--o{ PAYMENT_ATTEMPT : has
    USER ||--o{ CHECKOUT_IDEMPOTENCY : owns
    ORDER o|--o{ CHECKOUT_IDEMPOTENCY : result_for

    USER ||--o{ SAVED_ADDRESS : owns
    ORDER ||--|| ORDER_ADDRESS_SNAPSHOT : snapshots

    USER ||--o{ CART : owns_history
    CART ||--o{ CART_ITEM : contains
    PRODUCT ||--o{ CART_ITEM : referenced_by
```

## 5. Primary Keys and Foreign Keys

### Primary keys

The physical implementation uses `id BIGINT UNSIGNED AUTO_INCREMENT` for
entity primary keys; `USER_ROLE` uses the composite primary key
`(user_id, role_id)` with both columns `BIGINT UNSIGNED`. `CURRENCY` uses
`currency_code CHAR(3)` as its primary key.

All foreign keys use `ON DELETE RESTRICT ON UPDATE RESTRICT`.

### Required foreign keys

- `PRODUCT.category_id` → `CATEGORY.id`
- `PRODUCT_PRICE.product_id` → `PRODUCT.id`
- `PRODUCT_PRICE.currency_code` → `CURRENCY.currency_code`
- `INVENTORY.product_id` → `PRODUCT.id` (unique)
- `INVENTORY_TRANSACTION.inventory_id` → `INVENTORY.id`
- `ORDER.customer_id` → `USER.id`
- `ORDER.order_currency` → `CURRENCY.currency_code`
- `ORDER_ITEM.order_id` → `ORDER.id`
- `ORDER_ITEM.product_id` → `PRODUCT.id`
- `PAYMENT_ATTEMPT.order_id` → `ORDER.id`
- `SAVED_ADDRESS.user_id` → `USER.id`
- `ORDER_ADDRESS_SNAPSHOT.order_id` → `ORDER.id` (unique)
- `CART.user_id` → `USER.id`
- `CART_ITEM.cart_id` → `CART.id`
- `CART_ITEM.product_id` → `PRODUCT.id`
- `CHECKOUT_IDEMPOTENCY.customer_id` → `USER.id`
- `USER_ROLE.user_id` → `USER.id`
- `USER_ROLE.role_id` → `ROLE.id`

### Nullable foreign keys

- `INVENTORY_TRANSACTION.user_id` → `USER.id`
- `INVENTORY_TRANSACTION.order_id` → `ORDER.id`
- `INVENTORY_TRANSACTION.reversal_of_transaction_id` → `INVENTORY_TRANSACTION.id`
- `INVENTORY_TRANSACTION.restores_transaction_id` → `INVENTORY_TRANSACTION.id`
- `ORDER.cancelled_by` → `USER.id`
- `CHECKOUT_IDEMPOTENCY.order_id` → `ORDER.id`

`ORDER.customer_id` and `ORDER.cancelled_by` have different meanings. The former is mandatory ownership; the latter is optional cancellation attribution.

## 6. Important Database Constraints

### Confirmed constraints

- SKU is required `VARCHAR(64)`, trimmed, ASCII-only, 1–64 characters, manually supplied at Product creation, globally unique with case-insensitive comparison, and immutable after creation. No SKU naming pattern is required. Archived Products retain their SKU, which cannot be reassigned.
- `(PRODUCT_PRICE.product_id, PRODUCT_PRICE.currency_code)` is unique, so each Product/Currency combination with a price has exactly one current record. Selling Price and Cost Price are required in the same currency.
- Product Price `price_version` starts at 1. Each actual Selling Price change increments it by exactly one, including restoring a prior value; Cost Price and other field changes do not increment it. Selling Price and version changes are atomic, and changing one currency record does not affect others. The current record is updated in place; no Price History entity or table is added.
- Category names are unique among Active Categories using case-insensitive, accent-sensitive comparison after trimming leading and trailing whitespace. Archived Category names may be reused, and reactivation must reject an active-name conflict.
- A Product has at most one Inventory row; Product creation and availability
  reads do not create it. Missing Inventory is `OUT_OF_STOCK` for Customers.
- Inventory quantities are changed through controlled Inventory Transactions. Operations that would make stock negative must be rejected.
- `INVENTORY_TRANSACTION.quantity > 0`; `movement_direction` is `IN` or `OUT`. Quantity is positive `INT UNSIGNED`; transaction type and direction use VARCHAR fields with database CHECK constraints, while backend validation enforces allowed type/direction combinations.
- Inventory Transaction reference numbers are unique and system-generated.
- A manual reversal links to one eligible original manual transaction through `reversal_of_transaction_id`. Each eligible original can have only one manual reversal, and a manual reversal cannot itself be reversed.
- A Cancellation Restoration links to one Sales Deduction through `restores_transaction_id`. Each Sales Deduction can have only one Cancellation Restoration.
- Each Restoration references a specific Sales Deduction for the same Order and Inventory. Multiple Sales Deduction/Restoration pairs may belong to one Order; restoration uniqueness is per Sales Deduction, not per Order.
- Sales Deduction and Cancellation Restoration transactions cannot be directly reversed.
- Inventory Transaction `idempotency_key VARCHAR(128)` is globally unique when non-NULL; system-generated transactions may have a null key. `reason VARCHAR(500)` is nullable, `created_at` is UTC `DATETIME(6)`, and immutable Inventory Transactions have no `updated_at`.
- `(CHECKOUT_IDEMPOTENCY.customer_id, CHECKOUT_IDEMPOTENCY.idempotency_key)` is unique. The record's nullable `order_id` is set when the corresponding Checkout succeeds.
- `(PAYMENT_ATTEMPT.order_id, PAYMENT_ATTEMPT.idempotency_key)` is unique.
- Payment Attempt status transitions are Pending to Paid or Failed. Paid and Failed attempts are terminal; payment retries create new attempts.
- An Order has at most one Pending Payment Attempt. A success marker remains persisted while an unfinalized attempt is Pending. The exact lock ordering for attempt creation and finalization remains an Open Decision.
- Each Pending Payment Attempt occupies the unique generated `pending_order_id` for its Order; terminal attempts have a null generated value, allowing multiple historical attempts.
- Payment Failure cannot mark a Pending attempt Failed after `success_confirmed_at` is persisted. Recovery must retry Phase 2 without re-simulating payment; recovery/expiry automation and its cadence are planned work and remain open.
- Each Order has at least one Order Item.
- `ORDER_ADDRESS_SNAPSHOT.order_id` is unique, supporting one snapshot per Order.
- `(cart_id, product_id)` is unique for Cart Items.
- A User may have multiple historical Carts but can have at most one Active Cart. The approved generated `active_user_id` plus UNIQUE index enforces this without making `CART.user_id` globally unique.
- Active Category names are unique case-insensitively and accent-sensitively after trimming leading and trailing whitespace, equivalent to `LOWER(TRIM(name))` with an accent-sensitive comparison.
- Saved Addresses belong only to their owning User and store country as `CHAR(2)` ISO alpha-2. At most one Saved Address per User is Default; the approved generated `default_user_id` plus UNIQUE index enforces this. A valid designated Default is required for Checkout even when another eligible address is selected. Deleting the current Default requires designating another valid Default first.
- Product and Category `is_active` use `TINYINT(1) NOT NULL DEFAULT 1`, so both are Active by default. Product `description` is optional in the confirmed design. `image_reference` is nullable `VARCHAR(512)` and stores a relative Storage Key, not an absolute path or complete URL.
- `CART_ITEM.quantity` is `INT UNSIGNED` and must pass `CHECK(quantity > 0)`.
- `ORDER_ITEM.sku_snapshot` is required as `VARCHAR(64)`.
- Checkout Idempotency uses `idempotency_key VARCHAR(128) NOT NULL` and a server-generated SHA-256 `intent_fingerprint BINARY(32)`. Canonical serialization followed by SHA-256 is confirmed; exact fingerprint field set and response-storage schema remain open. Records are permanently retained for the MVP and have no `record_status`.
- Payment Attempts store `method VARCHAR(32) NOT NULL` and `idempotency_key VARCHAR(128) NOT NULL`; key comparison is case-sensitive. They do not store Attempt Amount, Currency, `finalized_at`, `failed_at`, or `expired_at`.

### Approved Conditional Uniqueness Strategies

The logical rules and generated-column plus UNIQUE-index strategies below are
approved. A nullable generated value is NULL when its condition is false, so
multiple inactive or non-default rows remain allowed.

#### Approved: One Active Cart per Customer

Generated `active_user_id`:

```sql
CASE WHEN is_active = TRUE THEN user_id ELSE NULL END
```

Add `UNIQUE(active_user_id)`. Multiple inactive historical Carts remain
allowed. Backend logic must safely coordinate concurrent creation or
re-enabling of Active Carts, reuse an existing Active Cart when present, and
rely on the database unique constraint as final protection. The exact lock
ordering remains open.

#### Approved: Unique Active Category Name

Generated `active_category_name`:

```sql
CASE WHEN is_active = TRUE THEN LOWER(TRIM(name)) ELSE NULL END
```

Add `UNIQUE(active_category_name)` using a case-insensitive, accent-sensitive
comparison. Multiple Archived Categories may share a name and an archived
name may be reused by a new Active Category. Reactivation checks for conflicts;
the database unique constraint is final protection.

#### Approved (M-09): One Pending Payment Attempt per Order

Generated `pending_order_id`:

```sql
CASE WHEN attempt_status = 'Pending' THEN order_id ELSE NULL END
```

Add `UNIQUE(pending_order_id)`. This approved strategy allows multiple
historical terminal attempts while permitting at most one Pending attempt per
Order. Creation and finalization require concurrency-safe transactions; their
exact lock ordering remains open.

#### Approved: One Default Address per Customer

Generated `default_user_id`:

```sql
CASE WHEN is_default = TRUE THEN user_id ELSE NULL END
```

Add `UNIQUE(default_user_id)`. This guarantees at most one Default Address per
User, not at least one. Backend transaction and Checkout validation ensure a
valid designated Default exists. Changing the Default Address validates
ownership and eligibility, unsets the old Default, and sets the new Default in
one transaction. Deleting the current Default requires another valid Default
first; the exact locking strategy remains open.

### Enforcement beyond ordinary foreign keys

Foreign keys establish valid references, but they cannot enforce every confirmed workflow rule. Application-level validation and database transaction boundaries are required for at least the following:

- Create a submitted Order together with one or more Order Items and exactly one Order Address Snapshot. A standalone FK cannot guarantee mandatory child records at all points in the workflow.
- Update Account Country and derive default currency in one transaction; clear Active Cart Items if and only if default currency changes. Do not modify Saved Addresses. The exact concurrency and locking strategy remains open.
- Commit successful Checkout Order creation, Order Items, Inventory updates,
Sales Deduction Inventory Transactions, consumed Cart Item deletion, the Order
Address Snapshot, and association of the Checkout Idempotency record with the
Order together in one transaction. Keep the existing Cart Active.
- Revalidate Product and Category status, current prices, eligible address, currency consistency, and stock at checkout before deducting inventory.
- Revalidate current Selling Price and `price_version` during Checkout using a concurrency-safe strategy. A changed version requires the Customer to review the latest Selling Price and version before proceeding. The Catalogue only includes Active Products in Active Categories with a complete Product Price record matching the Customer's Account Country-derived default currency; no fallback or conversion is allowed. Exact lock ordering remains open.
- Checkout always requires a valid designated Default Saved Address, even when an alternative eligible address is selected. The selected address must match Account Country; if the Default does not, Checkout is blocked until corrected or replaced.
- Prevent negative stock during concurrent stock operations and concurrent order submissions.
- Enforce Idempotency Key payload comparison and replay behaviour. The same committed Manual Inventory Operation or Checkout Key with a different request payload must be rejected; the same Key and payload replays its original result, including a completed business rejection. Concurrent same-key Checkout requests wait for the first request to finish. A completed `409 PRICE_CHANGED` remains bound to its original request; a changed-price submission requires a new key. Temporary system faults may be retried with the same key and fingerprint.
- Persist the Customer-scoped Checkout Idempotency Key-to-Fingerprint binding
so it remains available after `409 PRICE_CHANGED`, while leaving its `order_id`
null until successful Checkout. A `409` creates no Order, stock, or Cart
clearing effects. A successful replay returns the original Order and must not
clear Cart Items added after the original Checkout.
- Validate that `restores_transaction_id` references a Sales Deduction for the same Order and Inventory. Ordinary foreign keys cannot enforce the source transaction type, matching Order, or matching Inventory.
- Make payment success, payment-expiry cancellation, cancellation restoration, and their related Inventory Transactions concurrency-safe and idempotent so each Sales Deduction is restored at most once by its linked Cancellation Restoration; an Order may have multiple such pairs. Payment Simulation owns Payment Attempt records and statuses; Order Management alone owns aggregate Order Payment Status. An application-level coordinator validates the Order and Attempt and updates the attempt and corresponding aggregate status in the same MySQL transaction. Exact lock ordering remains open. Payment Success Phase 1 persists only the server-generated success marker; Phase 2 finalizes the Attempt and aggregate status atomically. Expiry changes remaining Pending attempts to Failed and updates the aggregate status as part of the expiry transaction.
- Recover a persisted `success_confirmed_at` without re-simulating payment; recovery and expiry scheduling/command details are planned work and remain open. A successful payment qualifies only when `success_confirmed_at < payment_deadline` (before deadline). Temporary failures retain the marker for retry.
- Enforce normal Order status transitions and the condition that Processing starts only after payment is Paid.
- Enforce cancellation permissions and require a cancellation reason for all roles.
- Enforce the confirmed logical uniqueness rules for one Active Cart per User, case-insensitively and accent-sensitively trimmed unique Active Category names, at most one Pending Payment Attempt per Order, and at most one Default Address per User. The generated nullable column plus UNIQUE-index strategies are approved for all four rules.
- Enforce reversal eligibility by transaction type and prevent duplicate reversals.

## 7. Historical Data and Snapshot Strategy

StockFlow preserves historical business facts rather than relying only on live Product or Saved Address data.

- **Order Item:** retains confirmed Product and price information for the completed purchase, including product-name, required `sku_snapshot VARCHAR(64)`, unit-price, and currency snapshots. Current Product Price changes must not alter historical Orders. No `price_version` snapshot is required.
- **Order:** retains the Order currency, shipping-fee snapshot, subtotal, and total created for that Order. Future Product Price, Account Country, currency-setting, or shipping-fee changes do not alter existing Orders.
- **Order Address Snapshot:** retains the selected recipient, phone, and full shipping address independently from Saved Address. Later address updates or deletion do not alter the Order record.
- **Inventory Transaction:** preserves the transaction type, movement, applicable reason, unique reference number, optional performer/order association, manual-reversal relationship, and cancellation-restoration relationship. Completed transactions are not directly edited or deleted.
- **Archived Product and Category records:** remain associated with historical Orders and Inventory data. Archival does not delete history or clear stock.

Historical inventory-cost field details are not yet fully specified. The requirements confirm that updating current Cost Price must not recalculate historical inventory costs; the exact transaction-level representation remains unresolved.

## 8. Remaining Deferred Technical Decisions (Updated Week 7 Closeout)

Previously open MVP schema/validation items (`checkout_idempotency` outcome
columns `outcome_status`/`http_status`/`response_payload`, Cart quantity limit
`1`–`999`, Product Image private UUID v4 storage and JPEG/PNG/WebP 2 MB rules,
ISO alpha-2 country codes `MY`/`SG`/`US`, and simulated Payment Attempt methods
`card`/`bank_transfer`/`e_wallet`) were approved and implemented in Week 7.
Remaining deferred items (outside MVP scope):

- **Inventory Transaction history:** historical inventory-cost representation
  remains unspecified (updating current Cost Price never recalculates
  historical inventory costs).
- **Non-MVP extensions:** real payment gateways, dynamic shipping-fee
  configuration tables, courier integration, and reporting.
## Source Scope

This document is derived from `docs/REQUIREMENTS.md`, `docs/SYSTEM_DESIGN.md`, and the approved Day 4 conceptual ERD review. Where the requirements identify an open question, this document preserves it as unresolved rather than making a new business decision.
