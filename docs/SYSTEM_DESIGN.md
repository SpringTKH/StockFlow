
# StockFlow System Design

**Status:** Draft  
**Phase:** Day 4 — System Architecture & Database Planning

This document remains a draft overall. Approved physical-schema, transaction,
locking, recovery, and expiry decisions from the six Task 2.5 reviews are
authoritative where recorded here; remaining API examples and explicitly
deferred implementation details are not approved by implication.

## 1. System Overview

StockFlow is an Inventory and Order Management System with a hybrid business model.

The system consists of three primary technical components:

- Frontend: React + TypeScript + Vite
- Backend: PHP 8.4 + Laravel REST API
- Database: MySQL

The approved frontend communicates with the backend through REST APIs. The backend handles business logic, authorization, data validation, and database operations. The React frontend and browser integration are not implemented in the Week 3 scope; see [IMPLEMENTATION_STATUS.md](./IMPLEMENTATION_STATUS.md).

## 2. System Users

### Internal Users

- Admin
- Manager
- Staff
- Viewer

### External Users

- Customer

Internal users access management functions according to their assigned roles and permissions.

Customers access customer-facing shopping and order functions.

## 3. High-Level System Architecture

```mermaid
flowchart TD
    Admin[Admin]
    Manager[Manager]
    Staff[Staff]
    Viewer[Viewer]
    Customer[Customer]

    Frontend[React + TypeScript + Vite]
    Backend[Laravel REST API]
    Database[(MySQL Database)]

    Admin --> Frontend
    Manager --> Frontend
    Staff --> Frontend
    Viewer --> Frontend
    Customer --> Frontend

    Frontend -->|HTTP Requests / Responses + REST API| Backend
    Backend -->|Database Operations| Database
```

**Note:** This is an initial conceptual architecture. Detailed component responsibilities, API contracts, database relationships, and transaction handling will be defined in subsequent design sections.

## 4. Business Scale and Architectural Approach

### 4.1 Business Scale

StockFlow MVP is designed for a small business with a centralized management and inventory operation model.

The system supports internal employees and external customers through a single application.

### 4.2 Operational Roles

- Admin: Overall system and business management.
- Manager: Daily operational and order management.
- Staff: Inventory operations and order fulfillment.
- Viewer: Read-only access to permitted business information.
- Customer: Customer-facing shopping and order functions.

### 4.3 Architectural Approach

StockFlow adopts a Modular Monolith approach for the MVP.

The application uses:

- One React frontend.
- One Laravel REST API backend.
- One MySQL database.

Backend responsibilities are organized into logical business components without requiring independently deployed microservices.

### 4.4 Order Processing Approach

- Admin and Manager authorize order status transitions.
- Staff perform operational order fulfillment tasks.
- Staff cannot directly update order statuses.
- Dedicated order assignment and batch-processing features are outside the MVP scope.

### 4.5 Future Scalability Considerations

Future versions may introduce delegated order-processing permissions, order assignment, or batch operations if business volume increases.

These enhancements are not part of the confirmed MVP scope.

## 5. Backend Components

### 5.1 Authentication & Authorization

**Purpose:** Responsible for verifying user identities and controlling access to StockFlow functions based on user roles and permissions.

**Responsibilities:**

- Authenticate users before accessing protected functions.
- Handle user login and logout.
- Identify the authenticated user's role.
- Verify permissions before allowing protected operations.
- Prevent unauthorized access to internal management functions and other customers' data.
- Enforce access restrictions on the backend.

**Design Boundary:**

Authentication verifies who the user is, while Authorization determines what the user is allowed to do.

Frontend visibility restrictions must not replace backend authorization checks.

```mermaid
flowchart TD
    User[Authorized User]
    Auth[Authentication & Authorization]
    Product[Product Management]
    Category[Category Management]
    Inventory[Inventory Management]
    Catalogue[Customer Product Catalogue]

    User --> Auth
    Auth --> Product
    Auth --> Category
    Product --> Category
    Product --> Inventory
    Product --> Catalogue
```

**Implementation decision:**

Cookie-based SPA authentication uses Laravel Sanctum and the session guard.
Role authorization remains backend-enforced work; role assignments are read
from current database state on each request rather than treated as session
data.

**Approved authorization architecture:**

- `auth:sanctum` handles authentication. Laravel Policies are the primary
  resource-level authorization mechanism; Gates are reserved for genuinely
  resource-independent abilities. Laravel's `can` middleware invokes the
  applicable authorization check at the request boundary.
- A code-defined Role-to-Ability Map grants only explicitly approved abilities.
  Effective abilities use the union of grants from current database roles
  only when the user's role combination is valid, as defined in
  [DATABASE_DESIGN.md](./DATABASE_DESIGN.md) Section 2.2. Invalid role
  combinations provide no effective role grants for protected operations.
  There is no global Admin bypass, explicit-deny override, Permission table,
  Role Permission junction table, or third-party RBAC package.
- Resource ownership and field visibility remain independent restrictions on
  role grants. Collection endpoints use authorization-aware query scoping;
  resource or DTO allowlists enforce field-level visibility.
- Role checks must not be duplicated across middleware, controllers, Gates,
  and Policies. Not Specified abilities are not inferred as granted.

The approved mechanism selection does not complete the Role-to-Ability Map or
resolve the open decisions listed in Section 7.8.4.


### 5.2 Product & Category Management

**Purpose:** Responsible for managing product information, product categories, and the customer-facing product catalogue.

**Responsibilities:**

- Create, update, archive, and reactivate products.
- Require Admin or Manager to manually provide a SKU when creating a Product. SKU is globally unique, is not generated by the backend, and cannot be changed after creation. Archived Products retain their SKU, which cannot be reassigned.
- Manage product names, descriptions, product images, and independent currency-specific Product Price records.
- A Product may have zero or more Product Price records. Each Product/Currency combination has at most one current record, enforced by `UNIQUE(product_id, currency_code)`. Existing records are updated in place; no separate Price History entity or table is introduced in the MVP. Products without price records may remain Active.
- Each Product Price record has its own `price_version`, initially `1`. Every actual Selling Price change increments it by exactly one, including changing the Selling Price back to a previously used value. Cost Price and other Product Price field changes do not increment it. Changes to one currency-specific Product Price record do not affect records for other currencies. Selling Price changes and their version increments are atomic.
- Create, update, archive, and reactivate product categories.
- Manage product-to-category associations.
- Provide eligible product information for the customer-facing catalogue.
- Enforce product and category lifecycle rules.

**Access Control:**

- Admin and Manager can manage products and categories.
- Staff and Viewer have read-only access to products.
- Unauthenticated Visitors may browse the public Product Catalogue.
- Visitors and Customers may view Product List and Details only for Active
  Products belonging to Active Categories.
- Visitor responses may expose Product Name, Description, Category, and Image
  Reference. Visitor responses hide SKU, Selling Price, Cost Price, and
  internal-only fields.
- Visitor Selling Price remains hidden because a Visitor has no Account
  Country from which to derive a currency. StockFlow must not add a default
  currency, geolocation-based currency selection, or currency conversion.
- Customer responses expose only the matching Account Country-derived currency
  Selling Price and do not expose SKU or Cost Price.
- Cart operations and Checkout require an authenticated Customer. Customer
  order access remains Own Only.
- Visitor is not a database role and must not be added to RoleSeeder,
  RoleSetRules, or RoleAbilityMap.
- Cost Price and internal SKU information must not be exposed to Visitors or
  Customers.
- Admin and Manager may view all supported Product Price currency records and Cost Price. Staff and Viewer may view Selling Price but never Cost Price, subject to API authorization. Customers may view only the Product Price record matching their Account Country-derived default currency and never see other currency records or Cost Price.
- Only authorized users can modify product and category information.

**Design Boundary:**

Product Management handles product information and category associations.

Inventory Management handles stock quantities and inventory transactions. Product information changes must not directly modify stock quantities.

**Note:**

Product and Category lifecycle rules must be respected. Archiving a Category does not automatically archive its Products. Products associated with Archived Categories are excluded from the customer-facing catalogue.


### 5.3 Inventory Management

**Purpose:** Responsible for maintaining current stock quantities and recording all inventory changes.

**Responsibilities:**

- Display current inventory quantities.
- Perform Stock In operations.
- Perform Stock Out operations.
- Perform Stock Adjustment operations.
- Record and maintain inventory transaction history.
- Prevent inventory operations that would result in negative stock.
- Support inventory restoration through order cancellation workflows.
- Preserve completed inventory transaction records.

**Transaction Types:**

- Stock In
- Stock Out
- Stock Adjustment
- Sales Deduction
- Cancellation Restoration

Inventory transaction records store a positive `quantity` using `INT UNSIGNED` and separate
`movement_direction` (`IN` or `OUT`). Stock In is IN; Stock Out is OUT; Sales
Deduction is OUT; Cancellation Restoration is IN; Stock Adjustment may be IN or
OUT. The user may enter a positive or negative adjustment quantity; the backend
converts it to positive stored quantity and the corresponding direction, and
rejects zero. IN increases stock and OUT decreases stock. Database constraints
enforce positive quantity and valid direction; backend validation enforces the
allowed type/direction combinations. Fractional quantities are unsupported.

A reversal is not a separate transaction type: it retains the original type,
uses equal quantity and opposite direction, and links through
`reversal_of_transaction_id`. Correction reason is mandatory, original
transactions remain immutable, an original may be reversed once, and a reversal
cannot itself be reversed. Reject a reversal that would make inventory negative.
Only manual Stock In, Stock Out, and Stock Adjustment may be reversed; Sales
Deduction and Cancellation Restoration cannot.

Sales Deduction is created only through successful Checkout and Cancellation
Restoration only through successful Order Cancellation. Employees cannot
manually create, modify, delete, or reverse these system-generated records.
Checkout and cancellation atomically update stock, create records, and update
the relevant Order. Every Cancellation Restoration links to its specific Sales
Deduction through nullable unique `restores_transaction_id`; each deduction has
at most one restoration, while an Order may have multiple deduction/restoration
pairs. Idempotency prevents duplicate restoration.

**Access Control:**

- Admin and Manager can perform all supported inventory operations.
- Staff can perform Stock In and Stock Out.
- Staff cannot perform Stock Adjustment.
- Viewer has read-only access to inventory and transaction history.
- Customers cannot access internal inventory management functions.

**Design Boundary:**

Inventory Management owns stock quantity changes and inventory transaction records.

Order Management initiates inventory deductions when orders are successfully created and inventory restoration when eligible orders are cancelled.

System-generated inventory transactions must be handled through their corresponding order business workflows.

**⚠️ Important Business Rules:**

- Inventory must never become negative.
- Stock In, Stock Out, and Stock Adjustment require a reason.
- Completed inventory transactions cannot be directly edited or deleted.
- Eligible manual inventory transactions may be reversed.
- Sales Deduction and Cancellation Restoration cannot be directly reversed.

### 5.4 Order Management

**Purpose:** Responsible for coordinating the order lifecycle, from customer checkout and order creation to completion or cancellation.

**Responsibilities:**

- Process customer cart checkout.
- Validate product and category availability, current prices, and stock before order creation.
- Require customer confirmation when product prices change.
- Maintain the Customer-scoped Checkout Idempotency Key-to-Fingerprint binding and associate it with the Order after successful Checkout.
- Create orders and order items.
- Preserve order item price, shipping fee, currency, and shipping address snapshots.
- Coordinate inventory deduction during successful order creation.
- Manage order status transitions.
- Process eligible order cancellations.
- Coordinate inventory restoration during order cancellation.
- Provide order history and order details according to user permissions.

**Order Lifecycle:**

- Pending
- Processing
- Completed
- Cancelled

Normal order progression:

`Pending` → `Processing` → `Completed`

Cancelled is a separate terminal status.

Order status transitions must follow the confirmed business rules. Skipping normal statuses is not allowed.

**Access Control:**

- Customers can create orders and view only their own orders.
- Customers can cancel their own Pending orders with a mandatory reason.
- Admin and Manager can view orders and update statuses according to the defined transition rules.
- Admin, Manager, and Staff can cancel eligible Pending and Processing orders with a mandatory cancellation reason.
- Staff can view orders but cannot update order statuses.
- Viewer can view basic order information and statuses but cannot create, cancel, or update orders.
- Viewer cannot access Customer Shipping Addresses or additional Customer Personal Information through order viewing.

**Design Boundary:**

Order Management owns aggregate Order Payment Status and Order Status.

Inventory Management owns stock quantity changes and inventory transaction records.

Payment Simulation owns Payment Attempts and their statuses; it coordinates
attempt outcomes with Order Management for aggregate status updates.

Shipping Address Management handles customer saved addresses. Order Management uses the selected address and preserves an order-specific address snapshot.

**Important Business Rules:**

- Stock is deducted immediately after successful order creation.
- Orders preserve historical price and shipping information.
- Customers cannot directly modify successfully created orders.
- Each Sales Deduction can have at most one corresponding Cancellation Restoration linked to that deduction; an Order may have multiple such pairs.
- Order Management owns aggregate Payment Status and Order Status separately; Payment Simulation owns Payment Attempt records and statuses.
- Orders automatically expire and are cancelled if payment is not successful within the original 24-hour validity period.
- Payment success and expiry cancellation must be concurrency-safe.

**Operational Scalability Consideration:**

Order processing may experience backlogs when the number of paid Pending orders exceeds the available administrative capacity.

The MVP retains the confirmed rule that Admin or Manager must authorize the transition from Pending to Processing.

Future versions may consider delegated order-processing permissions or batch status operations to support higher order volumes.

These enhancements are not part of the confirmed MVP scope.

### 5.5 Payment Simulation

**Purpose:** Responsible for handling simulated payment processing and Payment Attempt records and statuses.

**Responsibilities:**

- Process simulated customer payment attempts and record their outcomes for Order Management's aggregate Payment Status updates.
- Create and record individual Payment Attempts.
- Support customer payment retries.
- Enforce the original 24-hour payment validity period.
- Reject payment attempts for expired or cancelled orders.
- Coordinate payment success and expiry handling with Order Management.

**Aggregate Order Payment Statuses:**

- Unpaid
- Pending
- Paid
- Failed

Payment attempts are recorded separately from the overall payment status.
Order Management owns this aggregate status; Payment Simulation owns each
Payment Attempt status and outcome.

**Design Boundary:**

Payment Simulation owns Payment Attempt records and their statuses. Order
Management exclusively owns aggregate Order Payment Status and Order Status.
Attempt outcomes and aggregate-status updates are coordinated atomically.

Order Management owns order status and cancellation workflows.

Inventory Management owns stock deduction and restoration.

Payment success does not automatically move an order from Pending to Processing.

**Important Business Rules:**

- Payment is simulated in the MVP.
- No real payment gateway or actual money transfer is involved.
- Customers may retry failed payments without a fixed attempt limit within the original 24-hour validity period.
- Payment retries do not extend or reset the deadline.
- Failed payment attempts do not cancel the order or restore inventory.
- Expired orders cannot accept further payment attempts.
- Each Sales Deduction can have at most one corresponding Cancellation Restoration linked to that deduction; an Order may have multiple such pairs.
- Payment success and expiry cancellation must be concurrency-safe.
- Order cancellation alone does not change aggregate Payment Status or issue a refund. Payment Expiry changes remaining Pending attempts to Failed and updates the aggregate status in its transaction.

### 5.6 Shipping Address Management

**Responsibilities:**

- Manage Customer Saved Shipping Addresses.
- Support multiple saved addresses and Default Address selection.
- Validate address eligibility during Checkout.
- Provide the selected shipping address to Order Management for order creation.

**Address Management Rules:**

- Customers can view, create, update, and delete only their own saved addresses.
- Customers must designate another address as Default before deleting their current Default Address.
- A valid Default Shipping Address is required before Checkout.
- Shipping Address Country must match the Customer's current Account Country.
- Account Country and Shipping Address Country are maintained separately.

**Order Address Snapshot:**

- The selected Shipping Address is stored as an Order Shipping Address Snapshot during order creation.
- Later changes or deletion of a saved address do not modify historical Order records.
- Customers cannot directly modify an Order's Shipping Address after successful creation.

**Access Control:**

- Customers can manage only their own saved addresses.
- Admin and Manager can view address information only through relevant Orders and cannot directly manage Customer Saved Addresses.
- Staff can access address information only when required for relevant order handling or delivery.
- Viewer cannot access Shipping Addresses through general Order viewing permissions.

## 6. Transaction Design

### 6.1 Transaction Boundaries

The following operations use the approved database transaction boundaries. Each transaction commits only when all required database operations succeed; any necessary failure rolls back the complete transaction.

#### Customer Checkout

- Successful Checkout creates the Order and Order Items, Sales Deduction Inventory Transactions, Order Address Snapshot, consumed Cart Item deletions, and Checkout Idempotency Order association in one database transaction.
- Critical information is revalidated inside the transaction.
- The Parent Cart and its Cart Items are locked as required within the
transaction; their lock acquisition order remains open.
- Relevant Customer, Saved Address, Category, Product, and Inventory records are locked.
- The transaction revalidates Product and Category activity, current Product Price versions and Selling Prices, Customer country and currency, address ownership and eligibility, and stock.
- The transaction locks relevant Product Price rows and revalidates their current `price_version` and Selling Price. Selling Price and its version change atomically.
- Each Customer-scoped Idempotency Key is permanently bound to its original
request and fingerprint. Fingerprints use canonical serialization followed by
SHA-256, so equivalent business data has the same fingerprint regardless of
JSON property ordering. The exact fingerprint field composition remains open.
- If the submitted version is stale, Checkout returns `409 PRICE_CHANGED` with
the latest Selling Price and version. This is a completed business rejection
permanently bound to the original request and key. No Order or stock deduction
occurs, and Cart Items are not cleared. After reviewing the latest information,
the Customer must submit a new request with a new Idempotency Key. The backend
never trusts a client-submitted price amount.
- The transaction creates the Order, Order Items, Sales Deduction Inventory Transactions, and Order Address Snapshot.
- Inventory is deducted and only Cart Items consumed by this Checkout are removed within the same transaction. The Cart remains Active; failed Checkout preserves the Cart.
- Customer confirmation is required before Checkout can proceed when prices have changed.
- A successful replay returns the original Order without repeating stock or Cart effects, including without clearing Cart Items added after that Order was created.

#### Payment Attempt Creation

- Creation uses one transaction, locks the Order and relevant Payment Attempt
records, and revalidates eligibility and existing attempts. Their lock
acquisition order remains open.
- At most one Pending attempt may exist per Order. A Pending attempt with `success_confirmed_at` still blocks another attempt. A new attempt is allowed after previous attempts are Failed if the Order remains eligible and within the original deadline.
- Paid, expired, and cancelled Orders cannot accept attempts. Concurrent
creation requests serialize through database locking and transaction
validation.

#### Manual Inventory Operations

- Stock In, Stock Out, and Stock Adjustment each use one database transaction.
- Inventory updates and Inventory Transaction records must succeed or roll back together.
- An Idempotency Key prevents duplicate submissions from applying the same operation more than once.

#### Payment Failure

- Payment Failure uses one database transaction.
- The transaction locks the Order and Payment Attempt as required and
revalidates their eligibility for failure processing. The lock acquisition
order remains open.
- It changes a Pending Payment Attempt to Failed and updates the aggregate Order Payment Status atomically.
- Payment Failure rejects an attempt with `success_confirmed_at` already persisted; a valid success event cannot be marked Failed.
- Payment Failure coordinates with Payment Expiry through transactional
validation and locking. If expiry has taken effect, the attempt is not
independently changed; expiry marks remaining Pending attempts as Failed with
`failure_reason = order_expired`.
- Paid and Failed Payment Attempts are terminal and cannot be reopened. Payment failure does not cancel the Order or restore inventory.

#### Order Cancellation

- Order Cancellation uses one database transaction.
- The Order and affected Inventory records are locked as required within the
transaction. Cancellation eligibility and current Order Status are
revalidated; the lock acquisition order remains open.
- For each Sales Deduction on the Order, the transaction creates at most one corresponding Cancellation Restoration, links it through `restores_transaction_id`, and restores that deduction's quantity. It then updates Order Status and cancellation attribution.
- Duplicate restoration is prevented through Order locking, state validation, and database uniqueness constraints.
- `restores_transaction_id` is separate from `reversal_of_transaction_id`.

#### Payment Success

- Payment Success uses the approved two-phase persistence design.
- Phase 1 and Phase 2 are separate database transactions. Phase 1 locks the
Order and relevant Payment Attempt records, validates Order eligibility and
the deadline, generates the server-side `success_confirmed_at` value, and
commits that persisted confirmation.
- Phase 2 runs in a separate database transaction, locks the Order and
relevant Payment Attempt records, finalizes the Payment Attempt, and updates
the Order Payment Status. The lock acquisition order remains open.
- If Phase 2 fails, the Phase 1 success confirmation remains committed and can be used by a later finalization retry.
- Phase 2 failure does not mark the attempt Failed or discard the success marker. The API returns `202 Accepted` when a successful event is persisted but finalization remains incomplete; this does not mean the attempt is already Paid.
- Order Status remains Pending after successful payment.
- Only a persisted success confirmation with `success_confirmed_at < payment_deadline` qualifies and must be respected by expiry handling.
- Automated Payment Success finalization/recovery is Planned Work. It must be
able to retry the same idempotent Phase 2 flow using concurrency-safe locking;
its execution mechanism and cadence remain open. Temporary database,
connection, or deadlock failures must not discard the committed success
marker. Persistent invariant failures retain the successful event and are
logged or alerted to internal operators. No retry cap may discard a valid
success event.

#### Payment Expiry

- Payment Expiry locks the Order and its related Payment Attempts as required;
the lock acquisition order remains open.
- The deadline and current Order Status are rechecked after obtaining locks.
- If a valid persisted success confirmation exists with `success_confirmed_at < payment_deadline`, the Order is not expired.
- Otherwise, the transaction cancels the Order, creates one Cancellation Restoration for each Sales Deduction, and marks remaining Pending Payment Attempts as Failed with `failure_reason = order_expired`.
- The same transaction updates aggregate Order Payment Status to reflect the final Payment Attempt states; a successful Paid outcome remains Paid, and an Order with no attempts remains Unpaid.
- Automatic expiry uses `cancelled_by = NULL`.

#### Order Status Transition

- Order Status Transition uses one database transaction and locks the Order.
- The current state and permitted transition are validated after locking.
- Pending to Processing requires Payment Status Paid and Admin or Manager confirmation.
- Processing to Completed requires processing and delivery completion plus Admin or Manager confirmation.
- Skipped and reversed transitions are not allowed.
- No inventory movement occurs during status transitions.

### 6.2 Concurrency Control and Locking

Pessimistic Row Locking remains the approved concurrency-control approach for
inventory-sensitive operations. Relevant records must be locked and their
business state revalidated within the applicable transaction. The final lock
acquisition ordering across related records and tables is an **Open Decision**;
it requires a later technical design and concurrency review. This document
does not prescribe or approve a replacement sequence.

- Inventory-sensitive operations use Pessimistic Row Locking.
- Every Cart mutation locks the Parent Cart and relevant Cart Items as
required; the acquisition order is open.
- Active Cart creation/re-enabling locks the owning Customer User as required
and reuses an existing Active Cart if one exists. The order of acquiring User
and Cart locks remains open.
- At most one Active Cart per User is enforced by the approved generated
`active_user_id` plus UNIQUE-index strategy.
- At most one Default Saved Address per User is enforced by the approved
generated `default_user_id` plus UNIQUE-index strategy.
- Active Category name uniqueness is enforced by the approved generated
`active_category_name` plus UNIQUE-index strategy, comparing trimmed names
case-insensitively and accent-sensitively.
- Checkout locks relevant Product and Category records and revalidates them.
- Checkout locks the Customer User Row and selected Saved Address Row and revalidates them.
- Order locking is used for cancellation, payment success, payment failure, payment expiry, and order status transitions.
- Multi-row Inventory records are locked as required; their acquisition order
remains open.
- The final lock acquisition order for multi-row operations remains open
pending technical design and concurrency review.
- Eligible database deadlock errors use bounded retries.
- Each retry reruns the entire transaction, reacquires locks, and rereads data.
- Business validation failures are not retried.
- External side effects must not occur before transaction commit.
- Checkout and Account Country changes must preserve their approved
transaction and business consistency rules while locking relevant Customer
User, Cart, and other records as required. The acquisition order across these
records remains open pending technical design and concurrency review.

### 6.3 Idempotency and Duplicate Prevention

#### Manual Inventory Operations

- The Frontend generates a UUID Idempotency Key for each new logical operation.
- The same Key must be reused when retrying that same operation, while a new logical operation uses a new Key.
- The same Key with the same request payload returns the original Inventory Transaction result without repeating the stock change.
- The same Key with a different request payload returns an Idempotency Conflict.
- A fully rolled-back operation leaves no committed Key and may be retried.
- Inventory Transaction keys are `VARCHAR(128)` and globally unique when
non-NULL. System-generated transactions may have a NULL key.

#### Checkout

- The Frontend generates a UUID Checkout Idempotency Key scoped to the Customer for each logical Checkout.
- `idempotency_key` is stored as `VARCHAR(128) NOT NULL`; its server-computed
SHA-256 intent fingerprint is stored as `BINARY(32)`.
- Checkout Idempotency records are permanently retained for the MVP.
- Fingerprints use canonical serialization followed by SHA-256. Equivalent
business data produces the same fingerprint regardless of JSON property
ordering. The exact fingerprint field composition remains open.
- The same Customer, Key, and Request returns the original processing result,
including any completed business rejection. The same Customer and Key with a
different Request is rejected; a different Key represents an independent
request.
- A completed `409 PRICE_CHANGED` permanently binds the original Key to the
original Request and rejection. After reviewing the updated price, proceeding
requires a new request with a new Key. Other completed business rejections also
permanently bind the Key and Request, and their original results are replayed.
- Temporary system faults are not completed business results and may be
retried with the same Key and fingerprint.
- Concurrent requests using the same Key wait for the first request to
complete, then return its result.
- Exact fingerprint field composition and response-storage schema remain open;
these rules do not approve response or status columns.

#### Other Duplicate Prevention

- Cancellation and expiry use Order locking, status validation, and unique restoration associations.
- Order Status Transition does not require an additional Idempotency Key; Order locking and state validation are sufficient.
- Payment Attempt keys are `VARCHAR(128) NOT NULL`, unique within their Order,
and compared case-sensitively.

### 6.4 Payment Concurrency and Lifecycle

Payment Attempt statuses are Pending, Paid, and Failed. Pending can transition to Paid or Failed; Paid and Failed are terminal states. Retrying payment creates a new Payment Attempt, and existing attempts are not overwritten. Payment Simulation owns Payment Attempt records and statuses; Order Management owns aggregate Order Payment Status and Order Status.

- `success_confirmed_at` is generated by the Backend, not the Frontend.
- Payment Success Phase 1 and Phase 2 are separate database transactions; each
locks the Order and relevant Payment Attempt records as required. Their lock
acquisition order remains open.
- Phase 1 commits `success_confirmed_at`. If Phase 2 fails, this committed confirmation remains available for a later finalization retry.
- Payment Expiry locks the Order and related Payment Attempts as required to
serialize the critical payment-success and expiry decision. The lock
acquisition order remains open.
- Payment failure does not cancel the Order or restore inventory.
- Payment Expiry marks remaining Pending attempts as Failed with `failure_reason = order_expired`.
- Order Payment Status aggregation follows the approved precedence: Paid > Pending > Failed > Unpaid.
- A valid successful attempt means the Order Payment Status is Paid.
- Payment success does not change Order Status from Pending.

## 7. API Overview

### 7.1 API Conventions

StockFlow exposes a REST-style Laravel API under the `/api` prefix. A React + TypeScript frontend is the intended consumer, not a verified existing integration. See [API_DOCUMENTATION.md](./API_DOCUMENTATION.md) for implemented endpoints; future examples below are design only.

#### 7.1.1 General Conventions

- JSON is used for request and response bodies.
- Authentication is required unless an endpoint is explicitly marked Public.
- Authorization must always be enforced by the backend. Hiding frontend controls is not an authorization mechanism.
- **Approved Technical Decision:** Reject unknown request fields. Do not silently ignore unrecognized body properties.
- **Approved Technical Decision:** Role lists in API responses use the deterministic order Admin, Manager, Staff, Viewer, Customer.
- The backend is responsible for calculating prices, currency, shipping fees, stock changes, payment deadlines, and aggregate statuses. Clients must not submit authoritative values for these fields.
- Customer-facing responses must not expose internal-only fields such as Cost Price or SKU.
- List endpoints may support pagination, filtering, and sorting. Exact query parameters and pagination format remain implementation details.
- Timestamps are generated by the server. Payment confirmation timestamps must never be supplied by the client.

#### 7.1.2 Common HTTP Status Codes

| HTTP Status | Meaning |
|---|---|
| `200` | Successful operation |
| `201` | Resource successfully created |
| `202` | Request accepted; processing or finalization is not yet complete |
| `400` | Malformed request |
| `401` | Authentication required or invalid credentials |
| `403` | User is not permitted to perform the operation |
| `404` | Requested resource does not exist or is not accessible |
| `409` | Business-state conflict, duplicate operation, or stale business data |
| `422` | Request validation failed |
| `429` | Rate limit exceeded |

**Approved Technical Decision — Common Error Response Envelope:** All API
errors use a machine-readable code and human-readable message:

```json
{
  "error": {
    "code": "...",
    "message": "..."
  }
}
```

Validation errors may also include `errors` for field-specific details.
Specific error codes and messages remain endpoint-specific unless separately
approved.

#### 7.1.3 Idempotency

Idempotency keys are required for operations where repeated requests could create duplicate business effects:

- Checkout: client-generated UUID.
- Manual Inventory Operations: client-generated UUID.
- Payment Attempt creation: client-generated UUID scoped to the Order.

Rules:

- For Checkout, the same Customer, Key, and Request returns the original
processing result, including a completed business rejection. Reusing the same
Customer-scoped Key for a different Request is rejected; a different Key is an
independent request. Concurrent requests using the same Key wait for the first
request to complete, then return its result.
- A completed `409 PRICE_CHANGED` permanently binds the original Key to the
original Request and rejection. After reviewing the updated price, the
Customer must submit a new request with a new Key. Other completed business
rejections also permanently bind the Key and Request and are replayed.
- Temporary system faults are not completed results and may be retried with
the same Key and fingerprint. Fingerprints use canonical serialization
followed by SHA-256, with equivalent business data producing the same
fingerprint regardless of JSON property ordering. Exact fingerprint field
composition and response-storage schema remain open.
- For Manual Inventory Operations and Payment Attempt creation, the same key and payload returns the original committed result; using the same key with a different payload returns `409 IDEMPOTENCY_CONFLICT`.
- The successful Checkout Order association is committed only with the
associated business transaction. A completed `409 PRICE_CHANGED` has no Order
association, but its original Key and Request remain permanently bound.

### 7.2 Authentication & Authorization API

#### 7.2.1 Endpoints

| Method | Endpoint | Purpose | Access |
|---|---|---|---|
| POST | `/api/register` | Register a Customer account | Public |
| POST | `/api/login` | Authenticate a user | Public |
| POST | `/api/logout` | Log out the current user | Authenticated |
| GET | `/api/me` | Retrieve current user profile and roles | Authenticated |
| PATCH | `/api/me/account-country` | Update Customer Account Country | Customer |
| PUT | `/api/users/{userId}/roles` | Replace a user's complete role set | Admin; self-edit only while retaining Admin |

#### 7.2.2 Registration

Request:

```json
{
  "name": "Alex Tan",
  "email": "alex@example.com",
  "password": "********",
  "account_country": "Malaysia"
}
```

Rules:

- Registration always assigns the `Customer` role. Users cannot select internal roles during registration.
- `name`, `email`, `password`, and `account_country` are required.
- `username` is generated by the backend and must be unique in this draft API
example. `username` is not part of the approved User schema and remains an
unapproved API detail.
- `default_currency` is derived from `account_country`.
- Initial country/currency mapping: Malaysia/MYR, Singapore/SGD, United States/USD.
- Account Country is stored as nullable `CHAR(2)` ISO alpha-2. The example
value `"Malaysia"` is illustrative and does not approve an API input format;
whether API inputs use country names or alpha-2 codes remains undecided.
- Registration does not require a Shipping Address.
- The response returns `user_id`, `username`, `name`, `email`, `account_country`, `default_currency`, and `roles`.
- Any `username` field in this example is an unapproved draft API detail, not
part of the approved User schema.
- Passwords and password hashes must never be returned.

Expected errors: `400`, `409` (duplicate email), `422`.

#### 7.2.3 Login, Logout and Current User

- Login accepts `email` and `password`, authenticates through the session guard,
and regenerates the session ID after success. Invalid credentials return a
generic `401` without revealing which credential was incorrect. Successful
login returns an allowlisted profile and roles; no Bearer Token is issued.
- Logout requires authentication, invalidates only the current session, and
regenerates the CSRF token.
- `GET /api/me` requires authentication and returns the current profile and
database role assignments without passwords, hashes, tokens, session IDs, or
other authentication secrets. Role changes do not invalidate existing
sessions, but subsequent requests must use the current database assignments.
- Sanctum cookie-based SPA authentication is the approved mechanism. Laravel
rate-limiting facilities are available, but a numeric login-attempt policy is
not approved or configured.
- Password reset and email verification remain outside the approved scope.

`PATCH /api/me/account-country` request:

```json
{ "country": "Singapore" }
```

The country-name example is illustrative only; API input representation
remains undecided. The stored Account Country is `CHAR(2)` ISO alpha-2.

Rules:

- Validate `country` against the supported country list.
- In one database transaction, lock and revalidate the Customer User and
relevant Cart records as required, then update Account Country and its derived
default currency. The lock acquisition order remains open.
- Clear Active Cart Items in that transaction if and only if the derived default currency changes. A country change that leaves currency unchanged does not clear the Cart.
- Notify the Customer after successful commit. Do not automatically modify Saved Addresses; a Saved Address whose country does not match Account Country is ineligible for Checkout.
- Existing Orders and snapshots remain unchanged; no FX conversion occurs.

#### 7.2.4 Role Assignment

**Approved API Contract:**

```json
{
  "roles": ["Admin", "Manager"]
}
```

Rules:

- Only an actor with valid Admin authorization may assign or replace another
user's roles. An Admin may replace their own non-Admin roles only if the
complete resulting set retains Admin; they cannot remove their own Admin
role.
- Require a `roles` array of canonical role-name strings. Reject duplicate
values and unknown role names. An empty array is allowed subject to Last
Admin Protection. Unknown request fields are rejected under the global API
standard in Section 7.1.1.
- Legacy Role Correction must target another user. The submitted set must
replace that user's complete existing role set and satisfy all approved
canonical-role and combination rules.
- Role assignment replaces the target user's complete role set. Omitted
roles are removed; an empty set is permitted subject to last-Admin
protection. Single-role assignments are valid.
- Assign only the canonical system-defined roles: Admin, Manager, Staff,
Viewer, and Customer. A database row existing in `roles` is not by itself
sufficient to establish that it is a valid canonical role.
- `Admin + Manager` is allowed. `Staff + Viewer` and Customer with any
internal role are prohibited. Other multi-role combinations must be rejected
until explicitly approved. Any set containing a prohibited combination
remains prohibited even if it also contains Admin and Manager.
- Last Admin Protection must prevent the system from reaching zero valid
effective Admin users. Only users with valid, approved role combinations
that grant Admin count toward this invariant. Invalid or unapproved legacy
combinations do not count.
- Existing users with prohibited or not-explicitly-approved role combinations
must be treated as having no effective roles for protected operations until
reviewed. Preserve existing user and role-assignment records; do not
automatically delete or rewrite them or grant protected permissions through
any role in an invalid combination. Public operations that do not require an
assigned role are not blocked solely because of an invalid assignment.
- An authorized Admin may explicitly correct another user's invalid or
unapproved legacy combination through this complete replacement operation.
The submitted set must satisfy all approved canonical-role and combination
rules. Existing assignments are not modified until that explicit replacement
succeeds; validation or transaction failure leaves the original assignments
unchanged. Last-Admin protection applies. A successful correction grants
only the effective Union permissions of the resulting valid role set, subject
to ownership and field visibility. No automatic cleanup is permitted.
- A user with no roles cannot perform protected operations.
- Role changes do not invalidate existing sessions. Subsequent API requests
must use the latest database role assignments.

**Approved Technical Decision — Admin Role Row Mutex and Transaction Protocol:**

- Acquire a lock on the canonical Admin Role row inside the same database
  transaction as the role replacement, before authoritative role-state reads.
- Use this lock order: Admin Role row, affected User rows in ascending ID
  order, then pivot rows.
- Re-read actor authorization and effective Admin state after locking. Perform
  the role replacement and Last Admin check in the same transaction.
- A missing canonical Admin Role row fails closed. Every production path that
  changes effective Admin membership, including First Admin provisioning
  under TD-11, must use this mutex protocol.
- Concurrent replacements targeting the same User are serialized. Last
  Successful Write Wins in transaction order.
- A failed operation rolls back completely. A Laravel transaction retry must
  repeat the entire transaction callback. External side effects, if any, may
  occur only after commit.
- This application-level protocol does not protect against writes that bypass
  it. Concurrency tests must use independent database connections.

The approved request is a complete role-set replacement. The successful
response is `200 OK` and contains only the target User ID and final roles.
Role names in the response use the deterministic ordering defined in
Section 7.1.1.
The previously proposed `data` wrapper remains an example format; the
approved decision does not require that outer wrapper:

```json
{
  "data": {
    "id": 123,
    "roles": ["Admin", "Manager"]
  }
}
```

The response contains no username, email, Account Country, or unrelated
profile data.

**Approved Target ID Error:** A malformed `userId` and a well-formed ID with
no matching User both return `404 NOT_FOUND` using the same error response
structure and a generic message.

All other failures use the approved common error envelope in Section 7.1.2.
Exact error codes and messages beyond `NOT_FOUND` remain endpoint-level
implementation details unless separately approved.

### 7.3 Product & Category Management API

#### 7.3.1 Product Endpoints

| Method | Endpoint | Purpose | Access |
|---|---|---|---|
| GET | `/api/products` | List products / Customer catalogue | All roles, with visibility filtering |
| GET | `/api/products/{productId}` | Retrieve product details | All roles, with visibility filtering |
| POST | `/api/products` | Create a product | Admin, Manager |
| PUT | `/api/products/{productId}` | Update product information | Admin, Manager |
| PATCH | `/api/products/{productId}/archive` | Archive a product | Admin, Manager |
| PATCH | `/api/products/{productId}/reactivate` | Reactivate a product | Admin, Manager |
| GET | `/api/products/{productId}/prices` | List Product Price records with role-based field visibility | All roles |
| PUT | `/api/products/{productId}/prices/{currency_code}` | Create or update a currency price record | Admin, Manager |

The six base Product endpoints were implemented on Day 5. The separate Product
Price endpoints were implemented on Day 6; see
[API_DOCUMENTATION.md](./API_DOCUMENTATION.md) for the current contract.

The six base Product endpoints use the common `{"data": ...}` success
response wrapper. Create returns `201`, Update returns `200`, Archive returns
`200`, and Reactivate returns `200`. Malformed and nonexistent Product IDs
both return `404 NOT_FOUND`. Duplicate SKU returns `409 CONFLICT`, validation
failures return `422 VALIDATION_ERROR`, and unknown request fields are
rejected as validation failures. Create does not require a `Location` header.

Product List is paginated. The default page size is 20, the maximum is 100,
and default ordering is Product ID ascending. Search, filtering, and custom
sorting are not included.

#### 7.3.2 Product Rules and Data Visibility

- Unauthenticated Visitors may access the public Product List and Details
  without registration or login.
- Visitor and Customer public reads are restricted to Active Products belonging
  to Active Categories.
- Visitor-visible fields are Product Name, Description, Category, and Image
  Reference. Visitor responses hide SKU, Selling Price, Cost Price, and
  other internal-only fields.
- Customer-visible fields follow the existing Account Country-to-Currency
  mapping for Selling Price. Customers do not receive SKU or Cost Price.

| Field | Visitor | Customer |
|---|---|---|
| SKU | Hidden | Hidden |
| Selling Price | Hidden | Account Country-derived currency only |
| Cost Price | Hidden | Hidden |

- Visitor Selling Price is hidden: no default currency, geolocation-based
  currency selection, or currency conversion is permitted.
- Cart operations require authenticated Customer identity. Checkout requires
  authenticated Customer identity. Customer order access remains Own Only.
- Public Product List and Details must not require Sanctum authentication.
- Visitor must remain separate from database roles and must not appear in
  RoleSeeder, RoleSetRules, or RoleAbilityMap.
- Admin and Manager may view SKU and Cost Price.
- Under approved TD-10, Staff and Viewer may view SKU but not Cost Price.
  Customer responses must not expose either SKU or Cost Price.
- Staff and Viewer can receive Selling Price but never Cost Price; Customer product responses include only the matching default-currency Selling Price.
| Field | Admin | Manager | Staff | Viewer |
|---|---|---|---|---|
| Product Name | Yes | Yes | Yes | Yes |
| Description | Yes | Yes | Yes | Yes |
| Category | Yes | Yes | Yes | Yes |
| Image Reference | Yes | Yes | Yes | Yes |
| SKU | Yes | Yes | Yes | Yes |
| Selling Price | Yes | Yes | Yes | Yes |
| Cost Price | Yes | Yes | No | No |
| `is_active` | Yes | Yes | Yes | Yes |
- For Customer requests to `GET /api/products/{productId}/prices`, return only the Product Price Record matching that Customer's Account Country-derived default currency. Never expose other currency records or Cost Price to Customers. Admin and Manager may view all supported currency records and Cost Price. Staff and Viewer may view Selling Price but never Cost Price, subject to the documented API authorization rules.
- Customers see only Active Products belonging to Active Categories with a complete Product Price record matching the Account Country-derived default currency. Products without a matching record are hidden; there is no fallback price or conversion.
- Active Products with zero available stock remain visible as Out of Stock.
The implemented base Product API does not yet compose stock availability.
- Product creation accepts `name`, `category_id`, a manually supplied `sku`,
optional `description`, and optional `image_reference` from Admin or Manager.
It does not accept Product Price records. A Product may have no price record
and remain Active.
- SKU must be globally unique and cannot be changed through Product updates. The backend does not generate it. Archiving retains the SKU, which cannot be reassigned to another Product.
- SKU is required, trimmed, ASCII-only, 1–64 characters, and globally
case-insensitively unique. Edge whitespace is trimmed; NUL bytes are preserved,
including at either edge. No SKU naming pattern is approved.
- Product Name is required, trimmed, and limited to 255 characters.
- Description is optional and nullable, with a maximum of 65,535 characters.
- Category names are unique among Active Categories after trimming leading
and trailing whitespace, using case-insensitive, accent-sensitive comparison.
The approved generated-column plus UNIQUE-index strategy enforces this rule.
- Product and Category are Active by default. Product Price Selling Price and
Cost Price are nonnegative `DECIMAL(12,2)` values; zero is allowed.
- Optional `image_reference` is implemented as nullable `VARCHAR(512)` by the
Product Image Reference migration. It stores a Storage Key relative to the image
storage root, not an absolute filesystem path or complete URL. `null` means no
image. The Product API accepts and returns the string; image upload, processing,
and storage lifecycle management remain future work.
- A Product belongs to one Category. The Category must be Active when creating a Product or changing its Category.
- Product creation does not accept stock quantity. Inventory is changed only through Inventory APIs.
- Product status is managed through archive/reactivate operations.
- Archive changes only lifecycle state and is idempotent. It does not delete
the Product, Inventory data, or historical data. Repeated Archive requests
return `200 OK` and accept an empty body; unknown fields return
`422 VALIDATION_ERROR`.
- Reactivate is idempotent and returns `200 OK` when successful or repeated.
Reactivate succeeds only if the associated Category is Active. A reactivation
of a Product whose Category is Archived returns `409 CONFLICT` and leaves the
Product Archived. Reactivate accepts an empty body and rejects unknown fields
with `422 VALIDATION_ERROR`.
- Product Price records are managed independently by Admin and Manager. Each record uses a `currency_code` and contains Selling Price and Cost Price in that currency. A Product/Currency combination has at most one current record; changes update that record in place. `price_version` starts at 1 and increments by exactly one only for an actual Selling Price change. Cost Price and other field changes do not increment it, and changes to one currency-specific record do not affect another. Only Admin and Manager can view or manage Cost Price.
- Archiving does not physically delete the Product, its stock/history, or existing Cart Items.
- Reactivation is blocked if the Product's Category is Archived.
- Archived Products may remain visible in an existing Customer Cart, but checkout is blocked until the affected Cart Item is removed.

#### 7.3.3 Category Endpoints

| Method | Endpoint | Purpose | Access |
|---|---|---|---|
| GET | `/api/categories` | List categories | Visitor and Customer: Active Categories only; internal roles: all lifecycle states |
| GET | `/api/categories/{categoryId}` | Retrieve category details | Visitor and Customer: Active Categories only; internal roles: all lifecycle states under the existing Policy |
| POST | `/api/categories` | Create a category | Admin, Manager |
| PUT | `/api/categories/{categoryId}` | Update a category | Admin, Manager |
| PATCH | `/api/categories/{categoryId}/archive` | Archive a category | Admin, Manager |
| PATCH | `/api/categories/{categoryId}/reactivate` | Reactivate a category | Admin, Manager |

Approved Category API decisions:

- Visitor access to Category List and Details is unauthenticated and Active-only. Visitor is not a database role and is not added to the roles table or RoleAbilityMap.
- Category visibility depends on the Category's own lifecycle state, not Product availability. An Active Category remains visible even if it has no Active Products.
- Public responses for Visitors and Customers contain only `id` and `name`. Internal responses for Admin, Manager, Staff, and Viewer contain only `id`, `name`, and `is_active`. Do not expose additional fields without separate approval. Category `description` is not part of the current schema.
- Archived Categories may be renamed, and an update preserves Archived state. An Archived Category may reuse a name currently used by an Active Category, but it must pass the Active-name uniqueness check if later reactivated.
- Archiving an already Archived Category and reactivating an already Active Category both succeed without changing state.
- Duplicate Active Category names return HTTP `409 CONFLICT` whether detected by application validation or by the database UNIQUE constraint. Use the common API error envelope; do not expose SQL, constraint details, or database diagnostics.

Category rules:

- Newly created Categories are Active.
- Active Category names must be unique. Archived Category names may be reused.
- Active name comparison is case-insensitive and accent-sensitive after
trimming leading and trailing whitespace.
- The approved generated `active_category_name` and UNIQUE-index strategy
enforces Active Category name uniqueness; reactivation must reject conflicts.
- Updating an Active Category name must preserve the active-name uniqueness
rule. Archived Category updates preserve Archived state and may reuse a name
currently used by an Active Category; reactivation must pass the uniqueness
check.
- The database UNIQUE constraint is the final integrity guarantee for concurrent requests. Application validation provides understandable errors; a uniqueness race must be translated to the same `409 CONFLICT` status safely.
- Archiving a Category does not automatically archive its Products.
- Active Products in an Archived Category are hidden from the Customer Catalogue.
- Category API results are not filtered by Product availability; Active Categories remain visible even when they have no Active Products.
- Reactivation is blocked if another Active Category already uses the same name.
- Categories cannot be permanently deleted.

The approved endpoint request/response decisions and remaining Open Decisions
are recorded in
[WEEK_3_Day_4_Task_3.10_Review.md](./WEEK_3_Day_4_Task_3.10_Review.md#L77).

### 7.4 Inventory Management API

#### 7.4.1 Endpoints

| Method | Endpoint | Purpose | Access |
|---|---|---|---|
| GET | `/api/inventory` | List inventory balances | Admin, Manager, Staff, Viewer |
| GET | `/api/inventory/{productId}` | Retrieve a product's inventory balance | Admin, Manager, Staff, Viewer |
| GET | `/api/inventory/transactions` | List inventory transaction history | Admin, Manager, Staff, Viewer |
| POST | `/api/inventory/stock-in` | Record Stock In | Admin, Manager, Staff |
| POST | `/api/inventory/stock-out` | Record Stock Out | Admin, Manager, Staff |
| POST | `/api/inventory/adjustments` | Record manual Stock Adjustment | Admin, Manager |
| POST | `/api/inventory/transactions/{transactionId}/reverse` | Reverse an eligible manual transaction | Admin, Manager |

#### 7.4.2 Inventory Operation Rules

- Inventory balances must not be edited directly through Product APIs or a generic balance-update endpoint.
- Every stock change must be represented by an Inventory Transaction.
- Stock In, Stock Out, and manual Stock Adjustment require a reason.
- Manual inventory operations require an idempotency key.
- Inventory Transaction `reason` is nullable `VARCHAR(500)` and
`created_at` is UTC `DATETIME(6)`; immutable Inventory Transactions have no
`updated_at`.
- Each Inventory Transaction has an immutable, globally unique
  `INV-YYYYMMDD-NNNNNN` reference number. Generation must be concurrency-safe
  and must not use `COUNT(*) + 1`.
- Stock must never become negative.
- Stored transaction `quantity` is positive; `movement_direction` is `IN` or `OUT`. Stock In = IN, Stock Out = OUT, Sales Deduction = OUT, Cancellation Restoration = IN, and Stock Adjustment = IN or OUT. Backend converts positive/negative adjustment input to positive quantity and direction, and rejects zero. Database enforces positive quantity and valid direction; backend validates allowed type/direction combinations.
- Inventory balance updates and their corresponding transaction records must commit or roll back together.
- Completed transactions are immutable.
- Reversal creates a new transaction and preserves the original transaction.
- Reversal retains the original transaction type, has the same positive quantity and opposite direction, and links through `reversal_of_transaction_id`. A mandatory correction reason is stored. An original eligible manual transaction may have at most one reversal; a reversal cannot itself be reversed, and a reversal that would make stock negative is rejected.
- Only eligible manual Stock In, Stock Out, and Stock Adjustment transactions may be reversed.
- Sales Deduction and Cancellation Restoration cannot be manually reversed through this endpoint.
- Sales Deduction is created only through Checkout; Cancellation Restoration only through successful Order Cancellation. Employees cannot manually create, modify, delete, or reverse them. Each Restoration links to its specific Sales Deduction; one Sales Deduction can have at most one Restoration, and an Order may have multiple pairs.
- A manual transaction may be reversed only once. Reversal reason is required.
- Customer has no access to Inventory APIs.

### 7.5 Order Management API

#### 7.5.1 Cart Endpoints

| Method | Endpoint | Purpose | Access |
|---|---|---|---|
| GET | `/api/cart` | Retrieve current Customer Cart | Customer |
| POST | `/api/cart/items` | Add a Product to Cart | Customer |
| PUT | `/api/cart/items/{cartItemId}` | Update Cart Item quantity | Customer |
| DELETE | `/api/cart/items/{cartItemId}` | Remove one Cart Item | Customer |
| DELETE | `/api/cart/items` | Clear Cart | Customer |

Cart rules:

- A Cart belongs to its Customer.
- A Customer may have multiple historical Carts but at most one Active Cart.
- At most one Active Cart per User is enforced by the approved generated
`active_user_id` plus UNIQUE-index strategy.
- Adding a Product already in the Cart increases the existing Cart Item quantity.
- Cart Item quantity is `INT UNSIGNED` and must pass `CHECK(quantity > 0)`;
the upper quantity limit remains open.
- Cart Items represent purchase intent, not permanent price snapshots. Cart operations do not reserve stock or lock Product prices.
- Customers may update or remove Cart Items even if the associated Product or Category has been Archived.
- The Cart may display Archived and Out of Stock items. Checkout performs authoritative validation.
- Cart mutations must lock and revalidate the parent Cart and relevant Cart
Items within the transaction. Their lock acquisition order remains open.

#### 7.5.2 Checkout

| Method | Endpoint | Purpose | Access |
|---|---|---|---|
| POST | `/api/orders/checkout` | Validate Cart and create Order | Customer |

Request:

```json
{
  "shipping_address_id": 301,
  "idempotency_key": "client-generated-uuid",
  "price_versions": {
    "4": 1,
    "7": 3
  }
}
```

Each `price_versions` key is a Product Price ID; its value is the `price_version` observed by the Customer.

`shipping_address_id` is optional. If omitted, the backend uses the Customer's Default Saved Address.

Checkout rules:

- The backend calculates prices, currency, and shipping fees. Customers cannot submit authoritative totals.
- The backend revalidates Cart contents, Product and Category status, stock, current prices, currency, selected address ownership, and Country compatibility.
- The backend returns the current `price_version` with relevant Cart/price information. Checkout submits the version observed by the Customer for each relevant Product Price record; it never accepts an authoritative price amount from the client.
- The selected Shipping Address Country must match the Customer's Account Country.
- The backend calculates the applicable shipping fee.
- Archived Products or Categories block checkout until the affected Cart Items are removed.
- Insufficient stock blocks checkout.
- If the submitted version differs from the current database version, the API returns `409 PRICE_CHANGED` with the latest Selling Price and version for affected items.
- A completed `409 PRICE_CHANGED` permanently binds the original Customer-scoped Key to the original Request and rejection. No Order, stock deduction, or Cart clearing effect occurs. After reviewing the updated price, the Customer must submit a new request with a new Idempotency Key.
- Before committing, the backend revalidates all relevant business data, including Cart contents, Product and Category status, stock, current price/version under Product Price row locks, currency, and address ownership and eligibility. If the price changes again, Checkout returns another completed `409 PRICE_CHANGED`; proceeding requires a new key after review.
- Checkout fingerprints use canonical serialization followed by SHA-256. Equivalent business data produces the same fingerprint regardless of JSON property ordering. The exact fingerprint field composition remains open.
- Successful checkout creates an Order with Order Status `Pending` and Payment Status `Unpaid`.
- The payment deadline is 24 hours after successful Order creation. Retries do not extend it.
- Stock is deducted immediately and Sales Deduction transactions are created.
- Order Items preserve the Product name and the actual purchased unit price in `ORDER_ITEM.unit_price_snapshot`; later Product Price updates do not alter historical Order Item prices. No `price_version` snapshot is required.
- Order Items also preserve the Product SKU in required
`sku_snapshot VARCHAR(64)`.
- The Order preserves Shipping Address, currency, and shipping-fee snapshots.
- Successful Checkout removes only the Cart Items it consumed and keeps the Cart Active. Failed Checkout preserves the Cart.
- Successful Checkout is one database transaction: Order and required records, stock deductions, consumed Cart Item deletions, and the Checkout Idempotency record's Order association commit or roll back together.
- A successful replay returns the original Order without repeating effects or clearing Cart Items added after that Order was created.
- Customer-facing Checkout responses must not expose SKU or Cost Price.

Idempotency rules:

- The same Customer, Key, and Request returns the original processing result;
  the same Key with a different Request is rejected; a different Key is
  independent. Concurrent same-key requests wait for the first request to
  complete, then return its result.
- Completed business rejections, including `409 PRICE_CHANGED`, permanently
  bind the original Key and Request and are replayed. A changed-price request
  after `409 PRICE_CHANGED` requires a new Key.
- Temporary system faults are not completed business results and may be
  retried with the same Key and fingerprint. The response-storage schema
  remains an Open Decision; no response or status columns are implied.

#### 7.5.3 Order List and Details

| Method | Endpoint | Purpose | Access |
|---|---|---|---|
| GET | `/api/orders` | List Orders | Admin, Manager, Staff, Viewer; Customer (own Orders only) |
| GET | `/api/orders/{orderId}` | Retrieve Order details | Admin, Manager, Staff, Viewer; Customer (own Order only) |
| GET | `/api/staff/orders/{orderId}/fulfilment` | Retrieve limited fulfilment information | Staff |

Visibility rules:

- Admin and Manager may view Orders and their permitted operational details.
- Staff may view Orders according to their internal access. Shipping Address and fulfilment details are available only through the dedicated Fulfilment View when required for handling the relevant Order.
- Viewer may view basic Order information and status only. Viewer must not receive Shipping Address information or additional personal data.
- Customer may view only their own Orders.
- Customer Order details may include their own Shipping Address snapshot, but must not expose SKU or Cost Price.
- Order list responses do not include Shipping Address details for any role.
- No Order response exposes Cost Price.
- Staff access to fulfilment details is limited to the dedicated endpoint. Its response contains only Order ID and relevant Order Status, recipient name and phone, shipping address, and necessary Order Items, sourced from the immutable Order Address Snapshot. It excludes Customer Account Profile, Account Country, Email, and Saved Address list. This does not grant general Saved Address browsing or management. Viewer is denied even when the Order ID is known.
- Admin and Manager may access address information through relevant Orders.

The fulfilment endpoint applies Order access checks, returns only the listed fields, and does not expose a Customer profile or Saved Address resources. Viewer receives `403` (or the system's not-accessible response) and no address data.

#### 7.5.4 Order Cancellation

| Method | Endpoint | Purpose | Access |
|---|---|---|---|
| PATCH | `/api/orders/{orderId}/cancel` | Cancel an eligible Order | Customer (own Pending Order); Admin, Manager, Staff (Pending or Processing) |

Cancellation rules:

- Customer may cancel their own Pending Order and must provide a cancellation reason.
- Admin, Manager, and Staff may cancel Pending or Processing Orders. A reason is mandatory.
- Viewer cannot cancel Orders.
- Completed Orders cannot normally be cancelled.
- User-initiated cancellation sets Order Status to `Cancelled` but does not itself change aggregate Payment Status. No automatic refund is issued.
- Each Sales Deduction is restored by at most one Cancellation Restoration linked to that specific deduction; multiple pairs may exist for an Order.
- The original Sales Deduction transactions are preserved and linked to their corresponding Cancellation Restoration records.
- Automatic cancellation caused by payment expiry is a backend process, not a Customer-facing cancellation endpoint.
- Cancellation is performed in one database transaction: lock and revalidate
the Order and affected Inventory records, restore each Sales Deduction once,
create the corresponding Cancellation Restoration records, and update Order
status and attribution. Lock acquisition order remains open.
- Status guards and database uniqueness constraints prevent duplicate restoration.

#### 7.5.5 Order Status Transition

| Method | Endpoint | Purpose | Access |
|---|---|---|---|
| PATCH | `/api/orders/{orderId}/status` | Advance Order status | Admin, Manager |

Request examples:

```json
{ "status": "Processing" }
```

```json
{ "status": "Completed" }
```

Rules:

- Only Admin and Manager may advance Order Status.
- Allowed progression: `Pending` → `Processing` → `Completed`.
- `Pending` → `Processing` requires Payment Status `Paid`.
- `Processing` → `Completed` requires processing and delivery to be complete, followed by Admin/Manager confirmation.
- Status transitions cannot skip a stage or reverse a completed transition.
- `Cancelled` is terminal and cannot be advanced.
- Cancellation uses the separate cancellation endpoint.
- Order status transitions do not change inventory.
- The operation uses an Order row lock and validates the permitted transition within one database transaction.

### 7.6 Payment Simulation API

#### 7.6.1 Endpoints

| Method | Endpoint | Purpose | Access |
|---|---|---|---|
| GET | `/api/orders/{orderId}/payments` | List Payment Attempts | Customer (own Order), Admin, Manager, Staff |
| GET | `/api/orders/{orderId}/payments/{paymentAttemptId}` | Retrieve Payment Attempt | Customer (own Order), Admin, Manager, Staff |
| POST | `/api/orders/{orderId}/payments` | Create Payment Attempt or retry | Customer (own Order) |
| POST | `/api/orders/{orderId}/payments/{paymentAttemptId}/simulate-success` | Simulate payment success | Customer (own Order) |
| POST | `/api/orders/{orderId}/payments/{paymentAttemptId}/simulate-failure` | Simulate payment failure | Customer (own Order) |

Viewer is excluded from Payment APIs.

#### 7.6.2 Payment Attempt Data

Payment Attempt list and detail responses include:

- `payment_attempt_id`
- `order_id` (detail response)
- `attempt_number`
- `attempt_status`
- `failure_reason`
- `created_at`
- `success_confirmed_at`
- `method`

`method` is stored as `VARCHAR(32) NOT NULL`; the allowed Method Code values
are not established by the physical-schema review. Payment Attempt
`idempotency_key` is `VARCHAR(128) NOT NULL` and compared case-sensitively.

In this API response, `created_at` maps to the conceptual database field `attempted_at`. `attempt_number` is derived within its Order and is not a separate database field.

Payment is simulated for this project. No real payment gateway or actual transfer of money is involved.

#### 7.6.3 Create Payment Attempt / Retry

Request:

```json
{
  "idempotency_key": "client-generated-uuid"
}
```

Rules:

- A new attempt starts with status `Pending`.
- The transaction locks and revalidates the Order and relevant Payment Attempt
records as required. At most one Pending attempt may exist per Order; one with
`success_confirmed_at` still blocks creation of another. Lock acquisition
order remains open.
- Each retry creates a new Payment Attempt; a terminal attempt is not reopened.
- A retry is allowed while the original Order payment window remains valid and the Order is eligible for payment.
- The 24-hour deadline is not extended by retries.
- A cancelled, expired, or already-paid Order cannot accept another Payment Attempt.
- Payment Failure locks and revalidates the Order and Attempt as required and
rejects an attempt with `success_confirmed_at` already persisted. It changes a
Pending attempt to Failed and updates aggregate Order Payment Status
atomically; it does not cancel the Order or restore inventory. Lock
acquisition order remains open.
- Idempotency is scoped to the Order. Same key and same request replay the original result; same key with a different request returns `409 IDEMPOTENCY_CONFLICT`.

#### 7.6.4 Simulate Payment Success

The success endpoint has no request body. The server generates `success_confirmed_at`.

On successful finalization:

- The Payment Attempt becomes `Paid`.
- The Order Payment Status becomes `Paid`.
- The Order Status remains `Pending`. Payment success does not automatically move the Order to `Processing`.

Payment success uses two coordinated database phases:

1. Phase 1 locks and revalidates the Order and Payment Attempt as required,
validates eligibility and deadline, persists the server-generated
`success_confirmed_at`, and commits.
2. Phase 2 separately locks and revalidates the Order and Payment Attempt as
required, finalizes the attempt as `Paid`, and updates the Order Payment
Status. The lock acquisition order remains open.

If Phase 1 succeeds but Phase 2 cannot complete, the persisted success event remains available for later finalization. The API should return `202 Accepted` with a pending finalization indication rather than falsely reporting completed payment. Retrying finalization must not simulate payment again.

#### 7.6.5 Simulate Payment Failure

The failure endpoint has no request body. The Backend selects the simulated failure scenario and generates the corresponding `failure_reason`.

Rules:

- The Payment Attempt changes from `Pending` to `Failed`.
- The Customer cannot submit or choose an unrestricted `failure_reason`.
- Payment failure does not cancel the Order or restore stock.
- The Customer may create another Payment Attempt while the Order remains eligible and within the original deadline.
- A Payment Attempt in `Paid` or `Failed` status is terminal and cannot be reopened.

#### 7.6.6 Aggregate Order Payment Status

Order Payment Status is derived from its Payment Attempts using this precedence:

1. If any valid Payment Attempt has succeeded, the Order is `Paid`.
2. Otherwise, if at least one Payment Attempt is `Pending`, the Order is `Pending`.
3. Otherwise, if one or more attempts exist and all are `Failed`, the Order is `Failed`.
4. If no Payment Attempts exist, the Order is `Unpaid`.

Precedence: `Paid` > `Pending` > `Failed` > `Unpaid`.

Order Management exclusively owns aggregate Order Payment Status. Payment
Simulation owns individual Payment Attempt records and statuses and coordinates
attempt outcomes with Order Management for aggregate updates.

#### 7.6.7 Payment Expiry

Payment expiry is an automated backend operation, not a Customer API endpoint.
Automated Payment Expiry processing is Planned Work. Its execution mechanism
and cadence remain open.

- The payment deadline is fixed at Order creation plus 24 hours.
- Expiry locks the Order and its Payment Attempts as required; the lock
acquisition order remains open.
- A payment qualifies only when `success_confirmed_at < payment_deadline`. A success at the deadline or later does not qualify.
- If no qualifying success event exists when expiry takes effect, expiry wins: in one transaction the Order is cancelled, stock is restored, Cancellation Restoration transactions are created, and all still-Pending Payment Attempts are marked `Failed` with `failure_reason = order_expired`. Failed processing remains recoverable through later processing.
- Automatic expiry sets `cancelled_by` to `NULL`.
- Transactional locking and idempotency preserve concurrency safety. Concurrent
execution and overlap prevention strategy remain open.
- Payment success and expiry use transactional locking and validation to
serialize competing operations. Their lock acquisition order remains open.
- Expired Orders cannot accept further Payment Attempts.

Expected payment conflicts include `409 ORDER_EXPIRED`, `ORDER_CANCELLED`, `ORDER_ALREADY_PAID`, `PAYMENT_ATTEMPT_ALREADY_PAID`, `PAYMENT_ATTEMPT_ALREADY_FAILED`, `PAYMENT_SUCCESS_ALREADY_CONFIRMED`, and `IDEMPOTENCY_CONFLICT`, in addition to standard authentication, authorization, not-found, and validation errors.

### 7.7 Shipping Address Management API

#### 7.7.1 Endpoints

| Method | Endpoint | Purpose | Access |
|---|---|---|---|
| GET | `/api/shipping-addresses` | List Customer Saved Addresses | Customer |
| GET | `/api/shipping-addresses/{addressId}` | Retrieve a Saved Address | Customer (owner only) |
| POST | `/api/shipping-addresses` | Create a Saved Address | Customer |
| PUT | `/api/shipping-addresses/{addressId}` | Update a Saved Address | Customer (owner only) |
| PATCH | `/api/shipping-addresses/{addressId}/default` | Set a Saved Address as Default | Customer (owner only) |
| DELETE | `/api/shipping-addresses/{addressId}` | Delete a Saved Address | Customer (owner only) |

#### 7.7.2 Address Rules

- Customers may create and manage multiple Saved Addresses. Each address belongs to one Customer and cannot be shared.
- Customer registration does not require an address.
- Required fields: `recipient_name`, `contact_phone`, `address_line_1`, `city`, `state`, `postal_code`, and `country`.
- `address_line_2` is optional.
- The address contact phone is required and may differ from the Customer's account phone.
- Initial supported countries: Malaysia, Singapore, and United States.
- Saved Address and Order Address Snapshot country values are stored as
`CHAR(2)` ISO alpha-2. The examples above do not establish whether API inputs
use country names or alpha-2 codes.
- Shipping Address Country is distinct from Account Country. For checkout, the selected Shipping Address Country must match the Customer's Account Country.
- Customers may select an eligible Saved Address at checkout. If no address is specified, checkout uses the Default Saved Address.
- Setting an address as Default automatically demotes the previous Default Address.
- Default Address changes lock and revalidate the Customer User and relevant
address records, then unset the old Default and set the new one in a single
transaction after ownership validation. The lock acquisition order remains
open.
- Creating a new address does not automatically make it Default.
- A Customer must designate another Saved Address as Default before deleting the current Default Address.
- The system does not automatically select a replacement Default Address.
- If only one address exists, the Customer must add another address and designate it as Default before deleting the current Default Address.
- Updating or deleting a Saved Address must not alter historical Order Address snapshots.
- Checkout always requires at least one valid Saved Address and a valid designated Default Address, even if another eligible Saved Address is selected. The Default is preselected. If the Default Address country does not match Account Country, Checkout is blocked until it is corrected or replaced. Selecting an alternative cannot bypass this requirement.
- Deleting the current Default requires another valid Default to be designated first.
- Account Country changes do not automatically modify Saved Addresses. A Saved Address whose country no longer matches Account Country is ineligible for Checkout. Existing Orders retain their snapshots.

Admin, Manager, and Staff may access an address only through a relevant Order when needed for order operations. They do not receive general Saved Address browsing or CRUD access. Viewer must never receive Shipping Address details, including through Order viewing.

Expected errors include `401`, `403`, `404 ADDRESS_NOT_FOUND`, `409 DEFAULT_ADDRESS_REQUIRED`, and `422` validation or unsupported-country errors. Historical Orders alone do not prevent deletion of a Saved Address because Order Address data is stored as a snapshot.

### 7.8 Cross-API Business Rules and Implementation Notes

#### 7.8.1 Order, Inventory, and Payment Boundaries

- Order creation deducts stock immediately; Cart contents do not reserve stock.
- Order Item prices and Product information required for historical display are snapshots.
- Shipping Address, currency, and shipping fee are snapshotted at checkout.
- Cancelling an eligible Order creates at most one Cancellation Restoration per Sales Deduction; an Order may have multiple deduction/restoration pairs. It does not delete or rewrite original Sales Deduction transactions.
- Payment failure does not cancel an Order or restore stock.
- Payment expiry cancels an eligible Order and restores stock.
- Payment expiry also marks remaining Pending attempts as Failed and updates aggregate Order Payment Status in the same transaction; any aggregate change follows from the attempt transitions.
- Payment success changes Payment Status only. Admin/Manager separately advances Order Status to `Processing`.
- Cancellation does not automatically refund a payment.

#### 7.8.2 Country, Currency, and Shipping

Initial Account Country to default currency mapping:

| Account Country | Default Currency |
|---|---|
| Malaysia | MYR |
| Singapore | SGD |
| United States | USD |

Initial fixed shipping fees per Order:

| Shipping Address Country | Shipping Fee |
|---|---:|
| Malaysia | MYR 0 |
| Singapore | SGD 5 |
| United States | USD 10 |

The backend derives currency from Account Country and calculates shipping fees. Historical Orders retain their original currency and shipping-fee snapshots.

Account Country is nullable `CHAR(2)` ISO alpha-2. Currency codes use
`CHAR(3)`; Role and Currency reference data must be seeded idempotently.

Product Catalogue filtering requires Active Product, Active Category, and a
complete Product Price record matching the Customer's default currency. There
is no fallback price or conversion. Product Price records support MYR, SGD, and
USD; a Product may have no record for a currency or no records at all.
Account Country changes use `PATCH /api/me/account-country`; the Customer User
and relevant Active Cart records are locked and revalidated as required; the
country/default-currency update is atomic. Active Cart Items are cleared only
if default currency changes, and the Customer is notified after commit. The
lock acquisition order remains open. Saved Addresses are not automatically
changed.

Discounts, taxes, coupons, and foreign-exchange conversion are outside the current MVP scope.

#### 7.8.3 Concurrency and Transaction Coordination

The API layer must follow the transaction boundaries defined in Section 6:

- Checkout: one database transaction; lock and revalidate relevant Cart,
Product, Product Price, Category, Customer, Address, and Inventory records.
Create the Order and deduct stock only after validation succeeds. The lock
acquisition order remains open.
- Manual Inventory Operations: inventory balance update and transaction record are committed atomically.
- Payment Failure: in one transaction, lock and revalidate the Order and
Payment Attempt as required, then update the attempt and aggregate Order
Payment Status atomically. Lock acquisition order remains open.
- Order Cancellation: in one transaction, lock and revalidate the Order and
affected Inventory records; restore stock only after validation succeeds.
Lock acquisition order remains open.
- Payment Success and Expiry: lock and revalidate relevant Order and Payment
Attempt records as required to serialize competing operations. Lock
acquisition order remains open.
- Payment Expiry: when restoration is required, lock and revalidate affected
Inventory records. Their acquisition order remains open.
- Order Status Transition: lock the Order and validate the permitted transition within one transaction.
- Eligible deadlocks may use bounded retries of the entire transaction. Business validation failures must not be retried as deadlocks.
- External side effects, if introduced later, should occur only after commit.

#### 7.8.4 Decisions Intentionally Deferred

This API overview records the approved business-level contracts. It does not finalize implementation details that remain open, including:

- A numeric login rate-limit policy.
- Exact pagination, filtering, and sorting query parameters.
- Exhaustive field-level validation messages and endpoint-specific error codes beyond approved decisions.
- Exact SKU format.
- Product image storage and upload implementation.
- Money uses `DECIMAL(12,2)` and exact decimal arithmetic. Presentation and serialization details remain open.
- The final lock acquisition order across related records and tables for
  workflows other than Role Assignment. Role Assignment uses the approved
  Admin Role Row Mutex protocol in Section 7.2.4.
- Automated Payment Success finalization/recovery and Payment Expiry execution
  remain Planned Work. Execution cadence/frequency, execution mechanism and
  deployment arrangement, batch size and processing limits, concurrent
  execution and overlap prevention strategy, and retry scheduling/operational
  handling remain Open Decisions. Whether Laravel Scheduler, Queue workers, or
  another mechanism is used is undecided. These choices must not introduce an
  arbitrary retry cap that can discard a valid persisted payment success.

These items should be decided during implementation or a later technical-design pass without changing the approved business rules above.
