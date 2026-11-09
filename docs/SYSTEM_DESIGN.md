
# StockFlow System Design

**Status:** Draft  
**Phase:** Day 4 — System Architecture & Database Planning

## 1. System Overview

StockFlow is an Inventory and Order Management System with a hybrid business model.

The system consists of three primary technical components:

- Frontend: React + TypeScript + Vite
- Backend: PHP 8.4 + Laravel REST API
- Database: MySQL

The frontend communicates with the backend through REST APIs. The backend handles business logic, authorization, data validation, and database operations.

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

**Note:**

Detailed authentication implementation and session/token strategy remain to be decided during later technical design.


### 5.2 Product & Category Management

**Purpose:** Responsible for managing product information, product categories, and the customer-facing product catalogue.

**Responsibilities:**

- Create, update, archive, and reactivate products.
- Generate and manage unique Product SKUs.
- Manage product names, descriptions, product images, and independent currency-specific Product Price records.
- A Product may have zero or more Product Price records. Each record contains both Selling Price and Cost Price for one supported currency, initially MYR, SGD, or USD; `(product_id, currency)` is unique. Products without price records may remain Active.
- Each Product Price record has its own `price_version`, initially `1`. Every actual Selling Price change increments only that record's version; Cost Price changes do not. Selling Price and its version change atomically.
- Create, update, archive, and reactivate product categories.
- Manage product-to-category associations.
- Provide eligible product information for the customer-facing catalogue.
- Enforce product and category lifecycle rules.

**Access Control:**

- Admin and Manager can manage products and categories.
- Staff and Viewer have read-only access to products.
- Customers can browse eligible active products.
- Cost Price and internal SKU information must not be exposed to Customers.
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

Inventory transaction records store a positive `quantity` and separate
`movement_direction` (`IN` or `OUT`). Stock In is IN; Stock Out is OUT; Sales
Deduction is OUT; Cancellation Restoration is IN; Stock Adjustment may be IN or
OUT. The user may enter a positive or negative adjustment quantity; the backend
converts it to positive stored quantity and the corresponding direction, and
rejects zero. IN increases stock and OUT decreases stock. Database constraints
enforce positive quantity and valid direction; backend validation enforces the
allowed type/direction combinations. Physical quantity type/precision remains
undecided.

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
- Customers can cancel their own Pending orders.
- Admin and Manager can view orders and update statuses according to the defined transition rules.
- Admin, Manager, and Staff can cancel eligible Pending and Processing orders with a mandatory cancellation reason.
- Staff can view orders but cannot update order statuses.
- Viewer can view basic order information and statuses but cannot create, cancel, or update orders.
- Viewer cannot access Customer Shipping Addresses or additional Customer Personal Information through order viewing.

**Design Boundary:**

Order Management coordinates order-related business workflows.

Inventory Management owns stock quantity changes and inventory transaction records.

Payment Management handles payment attempts and payment status.

Shipping Address Management handles customer saved addresses. Order Management uses the selected address and preserves an order-specific address snapshot.

**Important Business Rules:**

- Stock is deducted immediately after successful order creation.
- Orders preserve historical price and shipping information.
- Customers cannot directly modify successfully created orders.
- Each Sales Deduction can have at most one corresponding Cancellation Restoration linked to that deduction; an Order may have multiple such pairs.
- Payment status and order status are managed separately.
- Orders automatically expire and are cancelled if payment is not successful within the original 24-hour validity period.
- Payment success and expiry cancellation must be concurrency-safe.

**Operational Scalability Consideration:**

Order processing may experience backlogs when the number of paid Pending orders exceeds the available administrative capacity.

The MVP retains the confirmed rule that Admin or Manager must authorize the transition from Pending to Processing.

Future versions may consider delegated order-processing permissions or batch status operations to support higher order volumes.

These enhancements are not part of the confirmed MVP scope.

### 5.5 Payment Management

**Purpose:** Responsible for handling simulated payment processing, payment status tracking, and payment attempt records.

**Responsibilities:**

- Process simulated customer payment attempts.
- Maintain payment status separately from order status.
- Record individual payment attempts.
- Support customer payment retries.
- Enforce the original 24-hour payment validity period.
- Reject payment attempts for expired or cancelled orders.
- Coordinate payment success and expiry handling with Order Management.

**Payment Statuses:**

- Unpaid
- Pending
- Paid
- Failed

Payment attempts are recorded separately from the overall payment status.

**Design Boundary:**

Payment Management owns payment-related processing, payment status, and payment attempt records.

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
- Cancellation does not automatically issue a refund or change the payment status.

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

- The entire Checkout operation uses one database transaction.
- Critical information is revalidated inside the transaction.
- The Parent Cart is locked before accessing or modifying its Cart Items.
- Relevant Customer, Saved Address, Category, Product, and Inventory records are locked.
- The transaction revalidates Product and Category activity, current Product Price versions and Selling Prices, Customer country and currency, address ownership and eligibility, and stock.
- The transaction locks relevant Product Price rows and revalidates their current `price_version` and Selling Price. Selling Price and its version change atomically.
- If the submitted version is stale, Checkout returns `409 PRICE_CHANGED` with the latest Selling Price and version; the response does not consume the Checkout idempotency key. After reviewing the latest information, the Customer resubmits the same Checkout intent and key with the newly observed version(s) in `price_versions`. The backend never trusts a client-submitted price amount.
- The transaction creates the Order, Order Items, Sales Deduction Inventory Transactions, and Order Address Snapshot.
- Inventory is deducted and Cart Items are cleared within the same transaction.
- Customer confirmation is required before Checkout can proceed when prices have changed.

#### Payment Attempt Creation

- Creation uses one transaction and locks the Order before checking or creating a Payment Attempt.
- At most one Pending attempt may exist per Order. A Pending attempt with `success_confirmed_at` still blocks another attempt. A new attempt is allowed after previous attempts are Failed if the Order remains eligible and within the original deadline.
- Paid, expired, and cancelled Orders cannot accept attempts. Concurrent creation requests serialize through the Order lock.

#### Manual Inventory Operations

- Stock In, Stock Out, and Stock Adjustment each use one database transaction.
- Inventory updates and Inventory Transaction records must succeed or roll back together.
- An Idempotency Key prevents duplicate submissions from applying the same operation more than once.

#### Payment Failure

- Payment Failure uses one database transaction.
- The transaction locks the Order before the Payment Attempt and revalidates that the Order and attempt are eligible for failure processing.
- It changes a Pending Payment Attempt to Failed and updates the aggregate Order Payment Status atomically.
- Payment Failure rejects an attempt with `success_confirmed_at` already persisted; a valid success event cannot be marked Failed.
- Payment Failure coordinates with Payment Expiry through the shared Order-before-Payment-Attempt lock order. If expiry has taken effect, the attempt is not independently changed; expiry marks remaining Pending attempts as Failed with `failure_reason = order_expired`.
- Paid and Failed Payment Attempts are terminal and cannot be reopened. Payment failure does not cancel the Order or restore inventory.

#### Order Cancellation

- Order Cancellation uses one database transaction.
- The Order is locked first, and cancellation eligibility and current Order Status are validated after locking.
- Affected Inventory records are locked in ascending `inventory_id` order.
- For each Sales Deduction on the Order, the transaction creates at most one corresponding Cancellation Restoration, links it through `restores_transaction_id`, and restores that deduction's quantity. It then updates Order Status and cancellation attribution.
- Duplicate restoration is prevented through Order locking, state validation, and database uniqueness constraints.
- `restores_transaction_id` is separate from `reversal_of_transaction_id`.

#### Payment Success

- Payment Success uses the approved two-phase persistence design.
- Phase 1 and Phase 2 are separate database transactions. Phase 1 locks the Order before the Payment Attempt, validates Order eligibility and the deadline, generates the server-side `success_confirmed_at` value, and commits that persisted confirmation.
- Phase 2 runs in a separate database transaction, locks the Order before the Payment Attempt, finalizes the Payment Attempt, and updates the Order Payment Status.
- If Phase 2 fails, the Phase 1 success confirmation remains committed and can be used by a later finalization retry.
- Phase 2 failure does not mark the attempt Failed or discard the success marker. The API returns `202 Accepted` when a successful event is persisted but finalization remains incomplete; this does not mean the attempt is already Paid.
- Order Status remains Pending after successful payment.
- A persisted success confirmation within the deadline must be respected by expiry handling.
- A separate Laravel Scheduler Artisan Command runs every minute. It scans attempts with non-null `success_confirmed_at` and Pending status, then retries the same idempotent Phase 2 flow, preserving Order-before-Payment-Attempt locking. Temporary database, connection, or deadlock failures leave the marker for a later scan. Persistent invariant failures retain the successful event and are logged/alerted to internal operators. No retry cap discards a valid success event; Queue infrastructure is not required.

#### Payment Expiry

- Payment Expiry locks the Order and then its related Payment Attempts.
- The deadline and current Order Status are rechecked after obtaining locks.
- If a valid persisted success confirmation exists within the deadline, the Order is not expired.
- Otherwise, the transaction cancels the Order, creates one Cancellation Restoration for each Sales Deduction, and marks remaining Pending Payment Attempts as Failed with `failure_reason = order_expired`.
- Automatic expiry uses `cancelled_by = NULL`.

#### Order Status Transition

- Order Status Transition uses one database transaction and locks the Order.
- The current state and permitted transition are validated after locking.
- Pending to Processing requires Payment Status Paid and Admin or Manager confirmation.
- Processing to Completed requires processing and delivery completion plus Admin or Manager confirmation.
- Skipped and reversed transitions are not allowed.
- No inventory movement occurs during status transitions.

### 6.2 Concurrency Control and Locking

The following are approved locking principles. Exact global table-level lock ordering remains an implementation-level detail that requires validation when the persistence design is implemented.

- Inventory-sensitive operations use Pessimistic Row Locking.
- Every Cart mutation locks the Parent Cart before processing Cart Items.
- Active Cart creation/re-enabling locks the owning Customer User and reuses an existing Active Cart if one exists.
- Checkout locks relevant Product and Category records and revalidates them.
- Checkout locks the Customer User Row and selected Saved Address Row and revalidates them.
- Order locking is used for cancellation, payment success, payment failure, payment expiry, and order status transitions.
- Multi-row Inventory locks are acquired in ascending `inventory_id` order.
- All multi-row operations use deterministic, repeatable lock acquisition order.
- Eligible database deadlock errors use bounded retries.
- Each retry reruns the entire transaction, reacquires locks, and rereads data.
- Business validation failures are not retried.
- External side effects must not occur before transaction commit.

### 6.3 Idempotency and Duplicate Prevention

#### Manual Inventory Operations

- The Frontend generates a UUID Idempotency Key for each new logical operation.
- The same Key must be reused when retrying that same operation, while a new logical operation uses a new Key.
- The same Key with the same request payload returns the original Inventory Transaction result without repeating the stock change.
- The same Key with a different request payload returns an Idempotency Conflict.
- A fully rolled-back operation leaves no committed Key and may be retried.

#### Checkout

- The Frontend generates a UUID Checkout Idempotency Key for each logical Checkout.
- The same Key must be reused for retries, while a new Checkout uses a new Key.
- The same Key with the same request returns the originally created Order.
- The same Key with a different request payload returns a Conflict.
- Concurrent requests using the same Key must not create duplicate Orders or deduct inventory twice.

#### Other Duplicate Prevention

- Cancellation and expiry use Order locking, status validation, and unique restoration associations.
- Order Status Transition does not require an additional Idempotency Key; Order locking and state validation are sufficient.

### 6.4 Payment Concurrency and Lifecycle

Payment Attempt statuses are Pending, Paid, and Failed. Pending can transition to Paid or Failed; Paid and Failed are terminal states. Retrying payment creates a new Payment Attempt, and existing attempts are not overwritten.

- `success_confirmed_at` is generated by the Backend, not the Frontend.
- Payment Success Phase 1 and Phase 2 are separate database transactions; each locks the Order before the Payment Attempt.
- Phase 1 commits `success_confirmed_at`. If Phase 2 fails, this committed confirmation remains available for a later finalization retry.
- Payment Expiry also locks the Order before related Payment Attempts to serialize the critical payment-success and expiry decision.
- Payment failure does not cancel the Order or restore inventory.
- Payment Expiry marks remaining Pending attempts as Failed with `failure_reason = order_expired`.
- Order Payment Status aggregation follows the approved precedence: Paid > Pending > Failed > Unpaid.
- A valid successful attempt means the Order Payment Status is Paid.
- Payment success does not change Order Status from Pending.

## 7. API Overview

### 7.1 API Conventions

StockFlow exposes a REST-style API under the `/api` prefix. The API is consumed by the React + TypeScript frontend and implemented by the Laravel backend.

#### 7.1.1 General Conventions

- JSON is used for request and response bodies.
- Authentication is required unless an endpoint is explicitly marked Public.
- Authorization must always be enforced by the backend. Hiding frontend controls is not an authorization mechanism.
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

Error responses should use consistent machine-readable error codes and human-readable messages. Validation errors should identify invalid fields where practical.

#### 7.1.3 Idempotency

Idempotency keys are required for operations where repeated requests could create duplicate business effects:

- Checkout: client-generated UUID.
- Manual Inventory Operations: client-generated UUID.
- Payment Attempt creation: client-generated UUID scoped to the Order.

Rules:

- For Checkout, a `409 PRICE_CHANGED` response leaves the key uncommitted. After reviewing the latest price and version, the Customer may resubmit the same Checkout intent with the newly observed version(s) in `price_versions` and the same key. After commit, that key replays the Order for the same intent; reusing it for a different Checkout intent returns `409 IDEMPOTENCY_CONFLICT`.
- For Manual Inventory Operations and Payment Attempt creation, the same key and payload returns the original committed result; using the same key with a different payload returns `409 IDEMPOTENCY_CONFLICT`.
- A key must not be considered committed if the associated business transaction rolls back.

### 7.2 Authentication & Authorization API

#### 7.2.1 Endpoints

| Method | Endpoint | Purpose | Access |
|---|---|---|---|
| POST | `/api/register` | Register a Customer account | Public |
| POST | `/api/login` | Authenticate a user | Public |
| POST | `/api/logout` | Log out the current user | Authenticated |
| GET | `/api/me` | Retrieve current user profile and roles | Authenticated |
| PATCH | `/api/me/account-country` | Update Customer Account Country | Customer |
| PUT | `/api/users/{userId}/roles` | Assign or replace a user's roles | Admin |

#### 7.2.2 Registration

Request:

```json
{
  "name": "Spring Ken Ho",
  "email": "ken@example.com",
  "password": "********",
  "account_country": "Malaysia"
}
```

Rules:

- Registration always assigns the `Customer` role. Users cannot select internal roles during registration.
- `name`, `email`, `password`, and `account_country` are required.
- `username` is generated by the backend and must be unique.
- `default_currency` is derived from `account_country`.
- Initial country/currency mapping: Malaysia/MYR, Singapore/SGD, United States/USD.
- Registration does not require a Shipping Address.
- The response returns `user_id`, `username`, `name`, `email`, `account_country`, `default_currency`, and `roles`.
- Passwords and password hashes must never be returned.

Expected errors: `400`, `409` (duplicate email), `422`.

#### 7.2.3 Login, Logout and Current User

- Login accepts `email` and `password`.
- Invalid credentials return a generic `401` response without revealing which credential was incorrect.
- Restricted accounts may return `403`; excessive login attempts may return `429`.
- Logout invalidates the current authentication context.
- `GET /api/me` returns the authenticated user's profile and roles without passwords, hashes, tokens, or other sensitive authentication data.

The concrete authentication mechanism (e.g. Laravel Sanctum or JWT), token/session lifecycle, password reset, and email verification remain implementation/design decisions.

`PATCH /api/me/account-country` request:

```json
{ "country": "Singapore" }
```

Rules:

- Validate `country` against the supported country list.
- Lock the Customer User and update Account Country plus its derived default currency in one database transaction.
- Clear Active Cart Items in that transaction if and only if the derived default currency changes. A country change that leaves currency unchanged does not clear the Cart.
- Notify the Customer after successful commit. Do not automatically modify Saved Addresses; a Saved Address whose country does not match Account Country is ineligible for Checkout.
- Existing Orders and snapshots remain unchanged; no FX conversion occurs.

#### 7.2.4 Role Assignment

Request:

```json
{
  "roles": ["Admin", "Manager"]
}
```

Rules:

- Only Admin may call this endpoint.
- The `roles` array represents the complete target role set.
- The backend validates permitted role combinations.
- `Admin + Manager` is an allowed combination.
- `Staff + Viewer` is not permitted.
- `Customer` cannot be combined with internal roles.
- Other role combinations remain unspecified and must not be inferred by implementation.
- The response returns the updated user's identifier, username, name, and roles.

Expected errors: `401`, `403`, `404`, `422`.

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
| PUT | `/api/products/{productId}/prices/{currency}` | Create or update a currency price record | Admin, Manager |

#### 7.3.2 Product Rules and Data Visibility

- Admin and Manager may view SKU and Cost Price.
- Staff and Viewer cannot view Cost Price.
- Customer responses must not expose SKU or Cost Price.
- Staff and Viewer can receive Selling Price but never Cost Price; Customer product responses include only the matching default-currency Selling Price.
- For Customer requests to `GET /api/products/{productId}/prices`, return only the Product Price Record matching that Customer's Account Country-derived default currency. Never expose other currency records or Cost Price to Customers. Admin and Manager may view all supported currency records and Cost Price. Staff and Viewer may view Selling Price but never Cost Price, subject to the documented API authorization rules.
- Customers see only Active Products belonging to Active Categories with a complete Product Price record matching the Account Country-derived default currency. Products without a matching record are hidden; there is no fallback price or conversion.
- Active Products with zero available stock remain visible as Out of Stock.
- Product creation accepts `name`, optional `description`, `category_id`, optional `sku`, zero or more currency-specific Product Price records, and optional `image`. A product may have no price record and remain Active.
- SKU must be unique. It may be generated by the backend and may be modified by Admin/Manager.
- A Product belongs to one Category. The Category must be Active when creating a Product or changing its Category.
- Product creation does not accept stock quantity. Inventory is changed only through Inventory APIs.
- Product status is managed through archive/reactivate operations.
- Product Price records are managed independently by Admin and Manager. Each record's Selling Price and Cost Price use its single currency. Only Admin and Manager can view or manage Cost Price.
- Archiving does not physically delete the Product, its stock/history, or existing Cart Items.
- Reactivation is blocked if the Product's Category is Archived.
- Archived Products may remain visible in an existing Customer Cart, but checkout is blocked until the affected Cart Item is removed.

#### 7.3.3 Category Endpoints

| Method | Endpoint | Purpose | Access |
|---|---|---|---|
| GET | `/api/categories` | List categories | Internal roles; Customer receives active catalogue categories only |
| GET | `/api/categories/{categoryId}` | Retrieve category details | Internal roles; Customer visibility limited to active catalogue data |
| POST | `/api/categories` | Create a category | Admin, Manager |
| PUT | `/api/categories/{categoryId}` | Update a category | Admin, Manager |
| PATCH | `/api/categories/{categoryId}/archive` | Archive a category | Admin, Manager |
| PATCH | `/api/categories/{categoryId}/reactivate` | Reactivate a category | Admin, Manager |

Category rules:

- Newly created Categories are Active.
- Active Category names must be unique. Archived Category names may be reused.
- Updating a Category name must preserve the active-name uniqueness rule.
- Archiving a Category does not automatically archive its Products.
- Active Products in an Archived Category are hidden from the Customer Catalogue.
- Reactivation is blocked if another Active Category already uses the same name.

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
- Adding a Product already in the Cart increases the existing Cart Item quantity.
- Cart operations do not reserve stock or lock Product prices.
- Customers may update or remove Cart Items even if the associated Product or Category has been Archived.
- The Cart may display Archived and Out of Stock items. Checkout performs authoritative validation.
- Cart mutations must lock the parent Cart before modifying Cart Items.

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
- After reviewing the latest Selling Price and version returned by `409 PRICE_CHANGED`, the Customer resubmits the same Checkout intent and Idempotency Key with the newly observed version(s) in `price_versions`; the backend uses its current database price and never trusts a client-submitted amount.
- A `409 PRICE_CHANGED` response does not consume the Checkout idempotency key. The Customer resubmits with the same key and intent.
- Before committing, the backend revalidates all relevant business data, including Cart contents, Product and Category status, stock, current price/version under Product Price row locks, currency, and address ownership and eligibility. If the price changes again, another confirmation is required.
- Price confirmation does not commit the Checkout idempotency key until the Order is successfully created.
- Successful checkout creates an Order with Order Status `Pending` and Payment Status `Unpaid`.
- The payment deadline is 24 hours after successful Order creation. Retries do not extend it.
- Stock is deducted immediately and Sales Deduction transactions are created.
- Order Items preserve Product name and selling-price snapshots.
- The Order preserves Shipping Address, currency, and shipping-fee snapshots.
- The Cart is cleared after successful checkout.
- Checkout is one database transaction. Any required operation failure causes a full rollback.
- Customer-facing Checkout responses must not expose SKU or Cost Price.

Idempotency rules:

- Same key and same Checkout intent, including the observed-version confirmation step: return the original Order after commit, or continue Checkout if the key has not yet been committed.
- Reusing a committed key for a different Checkout intent returns `409 IDEMPOTENCY_CONFLICT`.

#### 7.5.3 Order List and Details

| Method | Endpoint | Purpose | Access |
|---|---|---|---|
| GET | `/api/orders` | List Orders | Admin, Manager, Staff, Viewer; Customer (own Orders only) |
| GET | `/api/orders/{orderId}` | Retrieve Order details | Admin, Manager, Staff, Viewer; Customer (own Order only) |
| GET | `/api/staff/orders/{orderId}/fulfilment` | Retrieve limited fulfilment information | Staff |

Visibility rules:

- Admin, Manager, and Staff may view all Orders and their operational details.
- Staff may access Shipping Address information only when it is necessary to handle the relevant Order.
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

- Customer may cancel their own Pending Order. A cancellation reason is optional.
- Admin, Manager, and Staff may cancel Pending or Processing Orders. A reason is mandatory.
- Viewer cannot cancel Orders.
- Completed Orders cannot normally be cancelled.
- Cancellation sets Order Status to `Cancelled` but does not change Payment Status. No automatic refund is issued.
- Each Sales Deduction is restored by at most one Cancellation Restoration linked to that specific deduction; multiple pairs may exist for an Order.
- The original Sales Deduction transactions are preserved and linked to their corresponding Cancellation Restoration records.
- Automatic cancellation caused by payment expiry is a backend process, not a Customer-facing cancellation endpoint.
- Cancellation is performed in one database transaction: lock Order, lock affected Inventory rows in ascending `inventory_id` order, restore each Sales Deduction once, create the corresponding Cancellation Restoration records, and update Order status and attribution.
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

### 7.6 Payment Management API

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
- The transaction locks the Order before checking or creating attempts. At most one Pending attempt may exist per Order; one with `success_confirmed_at` still blocks creation of another.
- Each retry creates a new Payment Attempt; a terminal attempt is not reopened.
- A retry is allowed while the original Order payment window remains valid and the Order is eligible for payment.
- The 24-hour deadline is not extended by retries.
- A cancelled, expired, or already-paid Order cannot accept another Payment Attempt.
- Payment Failure locks Order before Attempt and rejects an attempt with `success_confirmed_at` already persisted. It changes a Pending attempt to Failed and updates aggregate Order Payment Status atomically; it does not cancel the Order or restore inventory.
- Idempotency is scoped to the Order. Same key and same request replay the original result; same key with a different request returns `409 IDEMPOTENCY_CONFLICT`.

#### 7.6.4 Simulate Payment Success

The success endpoint has no request body. The server generates `success_confirmed_at`.

On successful finalization:

- The Payment Attempt becomes `Paid`.
- The Order Payment Status becomes `Paid`.
- The Order Status remains `Pending`. Payment success does not automatically move the Order to `Processing`.

Payment success uses two coordinated database phases:

1. Phase 1 locks the Order and Payment Attempt, validates eligibility and deadline, persists the server-generated `success_confirmed_at`, and commits.
2. Phase 2 separately locks the Order and Payment Attempt, finalizes the attempt as `Paid`, and updates the Order Payment Status.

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

#### 7.6.7 Payment Expiry

Payment expiry is an automated backend operation, not a Customer API endpoint. A separate Laravel Scheduler Artisan Command runs every minute and scans eligible Orders past their original 24-hour deadline.

- The payment deadline is fixed at Order creation plus 24 hours.
- Expiry locks the Order before locking its Payment Attempts.
- If a persisted `success_confirmed_at` exists and is at or before the deadline, the success event wins and payment finalization must complete.
- If no qualifying success event exists when expiry takes effect, expiry wins: in one transaction the Order is cancelled, stock is restored, Cancellation Restoration transactions are created, and all still-Pending Payment Attempts are marked `Failed` with `failure_reason = order_expired`. Failed processing can be retried by a later scan.
- Automatic expiry sets `cancelled_by` to `NULL`.
- Scheduler overlap prevention may be used, but database locks and idempotency provide correctness; Queue infrastructure is not required.
- Payment success and expiry use the same Order → Payment Attempt lock order to serialize competing operations.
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
- Shipping Address Country is distinct from Account Country. For checkout, the selected Shipping Address Country must match the Customer's Account Country.
- Customers may select an eligible Saved Address at checkout. If no address is specified, checkout uses the Default Saved Address.
- Setting an address as Default automatically demotes the previous Default Address.
- Default Address changes lock the Customer User and unset the old Default and set the new one in a single transaction after ownership validation.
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

Product Catalogue filtering requires Active Product, Active Category, and a
complete Product Price record matching the Customer's default currency. There
is no fallback price or conversion. Product Price records support MYR, SGD, and
USD; a Product may have no record for a currency or no records at all.
Account Country changes use `PATCH /api/me/account-country`; the Customer User
is locked and country/default-currency update is atomic. Active Cart Items are
cleared only if default currency changes, and the Customer is notified after
commit. Saved Addresses are not automatically changed.

Discounts, taxes, coupons, and foreign-exchange conversion are outside the current MVP scope.

#### 7.8.3 Concurrency and Transaction Coordination

The API layer must follow the transaction boundaries defined in Section 6:

- Checkout: one database transaction; lock Cart before Cart Items; revalidate critical data and lock relevant records before creating the Order and deducting stock.
- Manual Inventory Operations: inventory balance update and transaction record are committed atomically.
- Payment Failure: in one transaction, lock Order before Payment Attempt and update the attempt and aggregate Order Payment Status atomically.
- Order Cancellation: lock Order, then lock affected Inventory rows in ascending `inventory_id` order before restoring stock.
- Payment Success and Expiry: use the consistent Order → Payment Attempt lock order.
- Payment Expiry: when restoration is required, lock Inventory rows in ascending `inventory_id` order.
- Order Status Transition: lock the Order and validate the permitted transition within one transaction.
- Eligible deadlocks may use bounded retries of the entire transaction. Business validation failures must not be retried as deadlocks.
- External side effects, if introduced later, should occur only after commit.

#### 7.8.4 Decisions Intentionally Deferred

This API overview records the approved business-level contracts. It does not finalize implementation details that remain open, including:

- The concrete Laravel authentication mechanism and token/session configuration.
- Exact pagination, filtering, and sorting query parameters.
- The final common error-response envelope and exhaustive field-level validation messages.
- Exact SKU generation format.
- Product image storage and upload implementation.
- Monetary rounding rules and other low-level serialization details.

These items should be decided during implementation or a later technical-design pass without changing the approved business rules above.
