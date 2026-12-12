# StockFlow System Workflows

**Status:** Approved conceptual business workflows
**Scope:** Business steps and ownership; this document does not select Laravel, database, locking, transaction, scheduler, or messaging implementations.

Confirmed behavior is based on [REQUIREMENTS.md](./REQUIREMENTS.md). Module ownership is described in [MODULE_BREAKDOWN.md](./MODULE_BREAKDOWN.md). Approved transaction boundaries and schema decisions are reflected in [SYSTEM_DESIGN.md](./SYSTEM_DESIGN.md). The sections below describe intended workflows; only the backend subset identified here is implemented.

## Current implemented backend workflows — Week 5

The following backend workflows are implemented and verified in the current
repository (see [API_DOCUMENTATION.md](./API_DOCUMENTATION.md) and
[IMPLEMENTATION_STATUS.md](./IMPLEMENTATION_STATUS.md)):

- **Identity, Auth & Role Assignment:** Registration assigns Customer and maps
  `MY`, `SG`, `US` to `MYR`, `SGD`, `USD`; Sanctum cookie sessions govern
  login/logout; Admin replaces complete role sets using the Admin Role Row Mutex.
- **Category, Product, Product Price & Customer Catalogue:** Admin/Manager
  manage Categories, Products, and currency-specific Prices (`price_version`
  increments only on Selling Price changes). Customers browse active Products
  in active Categories with matching account-currency Prices and read-only
  `IN_STOCK`/`OUT_OF_STOCK` availability without creating Inventory rows.
- **Inventory Read, Transaction History & Manual Reversal:** Internal roles
  (`Admin`, `Manager`, `Staff`, `Viewer`) read `GET /api/inventory`,
  `GET /api/inventory/{productId}`, and `GET /api/inventory/transactions`.
  `Admin` and `Manager` reverse eligible manual transactions (`Stock In`,
  `Stock Out`, `Stock Adjustment`) through
  `POST /api/inventory/transactions/{transactionId}/reverse` with idempotency
  and immutable history.
- **Stock Adjustment (Domain Service Only):** `StockAdjustmentService` and
  `StockAdjustmentCalculator` implement signed adjustments, first-time
  Inventory creation on positive adjustments, `INV-YYYYMMDD-NNNNNN` reference
  generation, and idempotency replay/conflict handling. **`POST /api/inventory/{productId}/adjustments`
  is not yet registered as a production HTTP route.**
- **Order Query, Status Transitions & Atomic Cancellation Restoration:**
  Authenticated roles read `GET /api/orders` and `GET /api/orders/{orderId}`
  within role-specific ownership and field-visibility rules. `Admin` and
  `Manager` advance statuses (`Pending` → `Processing` when `Paid`;
  `Processing` → `Completed`) via `PATCH /api/orders/{orderId}/status`.
  `Admin`, `Manager`, `Staff` (`Pending`/`Processing`) and `Customer` (own
  `Pending` only) cancel orders via `POST /api/orders/{orderId}/cancel`,
  atomically restoring every associated `Sales Deduction` via a linked
  `Cancellation Restoration` and incrementing affected `inventories.current_stock`.

### Cross-module relationships and lock ordering (implemented in Week 5)

- **Entity linkage:** An `Order` owns `OrderItem` snapshots and
  `OrderAddressSnapshot`. `Sales Deduction` rows in `inventory_transactions`
  reference both `orders.id` and `inventories.id` (which belongs to `products.id`).
  On cancellation, `InventoryCancellationRestorationService` creates one
  `Cancellation Restoration` (`movement_direction = 'IN'`, `user_id = NULL`,
  `restores_transaction_id` referencing the original `Sales Deduction`) per
  deduction, increases `inventories.current_stock` (making zero-stock Products
  transition from `OUT_OF_STOCK` to `IN_STOCK` in the Customer Catalogue), and
  leaves both `Sales Deduction` and `Cancellation Restoration` permanently
  non-reversible through manual reversal (`409 REVERSAL_NOT_ALLOWED`).
- **Stock Adjustment & Transaction History:** `StockAdjustmentService` updates
  (or creates on positive adjustment) `inventories.current_stock` and writes an
  immutable `Stock Adjustment` `InventoryTransaction` visible in
  `GET /api/inventory/transactions`, eligible for at-most-once manual reversal.
- **Implemented lock acquisition order (MySQL 8.4 InnoDB):**
  - Order Cancellation + Restoration:
    `orders` → `inventory_transactions` (`Sales Deduction`, `ORDER BY id ASC`) → `products` (`ORDER BY id ASC`) → `inventories` (`ORDER BY id ASC`).
  - Manual Reversal:
    `inventory_transactions` (target row) → `products` → `inventories`.
  - Stock Adjustment:
    `products` → `inventories`.
  - Order Status Transition:
    `orders` row only.
  - All participating Inventory/Order services follow compatible `Product → Inventory`
    ordering, and multi-item cancellation locks Products and Inventories in
    ascending ID order. Independent-process concurrency tests (Week 5 Day 5
    Stage 3) verified tested cross-module and opposite-order scenarios without
    deadlocks; concurrency testing validates tested interleavings and is not a
    mathematical proof that every conceivable database interleaving is
    deadlock-free.

Cart, Checkout (Order creation), Payment Simulation, Saved Shipping Addresses,
Stock In / Stock Out HTTP endpoints, the Stock Adjustment production HTTP route,
the 24-hour Payment Expiry scheduler, and Inventory/Order React frontend screens
remain unimplemented.

## 1. Customer Registration and Login

- **Actors:** Unauthenticated prospective Customer; registered Customer or internal employee at login.
- **Preconditions:** Registration requires supported account details and an Account Country. Login requires an existing account.
- **Main steps:** A prospective Customer registers; registration assigns Customer rather than accepting a client-selected internal role. A user submits credentials to authenticate. Protected operations then use the authenticated actor's role and ownership context.
- **Responsible modules:** Identity & Access; Laravel API Boundary for backend enforcement.
- **State changes:** New Customer identity, role assignment, and account-country/default-currency context on registration; authentication context on login.
- **Rules and invariants:** Customers must authenticate before ordering. Internal roles are not selected during Customer registration. Authentication uses Sanctum cookie-based SPA sessions. Existing sessions remain valid after role changes, but subsequent requests must use current database role assignments. Admin + Manager is allowed; Staff + Viewer is prohibited; Customer cannot combine with an internal role; other combinations are unspecified.
- **Failure/rejection:** Invalid credentials are rejected. Registration must not grant internal privileges. Protected operations without valid authentication are rejected.
- **Unresolved:** Login rate-limit values, password recovery, email verification, additional privacy/session behavior, and complete internal account administration.

## 2. Product Browsing

- **Actors:** Visitor (unauthenticated); Customer (registered and authenticated); Admin, Manager, Staff, Viewer.
- **Preconditions:** Unauthenticated Visitors may browse the public Product List and Details without registration or login. Visitors may see only Active Products belonging to Active Categories. Customer catalogue browsing is also confirmed, including for zero-stock active products. Visitor and Customer public reads do not grant Cart, Checkout, or Order permissions; Cart and Checkout require authenticated Customer identity, and Customer order access remains Own Only. Internal views require the applicable authenticated role.
- **Main steps:** Product & Category provides role-appropriate catalogue/product information. Availability may be composed from Inventory information without transferring stock ownership to Product.
- **Responsible modules:** Product & Category owns catalogue data and filtering; Inventory owns availability; Identity & Access supplies role and Customer country/currency context.
- **State changes:** None for browse operations.
- **Rules and invariants:** Visitor and Customer catalogue reads are restricted to Active Products belonging to Active Categories. Both audiences may view Product Name, Description, Category, and Image Reference. The public field table is: SKU Hidden for both Visitor and Customer; Selling Price Hidden for Visitor and Account-Country-derived currency only for Customer; Cost Price Hidden for both. Visitors do not see any currency price. Customer catalogue entries require a complete matching Product Price record for the Account Country-derived default currency. Customer responses do not expose SKU, Cost Price, or other-currency price records. No default currency, geolocation currency selection, or conversion is used for Visitors. Active zero-stock products remain visible to Customers as Out of Stock. Admin and Manager may view all internal Product fields except the public-only restrictions do not apply; Staff and Viewer may view Name, Description, Category, Image Reference, SKU, and Selling Price, but not Cost Price. Admin, Manager, Staff, and Viewer may view Archived Products. Visitor is not a database role.
- **Failure/rejection:** Archived/ineligible Products are excluded from both Visitor and Customer public catalogue views. Missing matching currency price means no Customer catalogue entry. It does not hide a Visitor entry or create a fallback Visitor price.

## 3. Cart Management

- **Actors:** Customer.
- **Preconditions:** Authenticated Customer; Cart may be empty or contain items.
- **Main steps:** Customer adds a product, changes quantity, removes an item, or clears the Cart. Cart contents are available to Checkout as purchase intent.
- **Responsible modules:** Cart owns Cart and Cart Items; Product & Category supplies product display information.
- **State changes:** Cart and Cart Item contents/quantities.
- **Rules and invariants:** Cart activity does not reserve stock or lock prices. Product/Category archival does not automatically remove an existing Cart Item; Customer can still view it. A Customer may have multiple historical Carts but at most one Active Cart. If Account Country change changes default currency, confirmed rules clear the existing Cart Items and notify the Customer.
- **Failure/rejection:** Cart operations must be limited to the owning Customer. An archived Product/Category Cart Item cannot proceed through Checkout until removed.
- **Unresolved:** Cart quantity limits and other unspecified cart/order-editing rules.

## 4. Customer Checkout

- **Actors:** Authenticated Customer.
- **Preconditions:** Cart contains purchase intent; Customer has a valid designated Default Saved Address and at least one valid Saved Address; selected address is eligible; products/categories and stock can be validated.
- **Main steps:**

  The steps below describe logical responsibilities, not a mandatory technical execution order.

  1. Cart provides item identifiers and requested quantities as purchase intent; Cart does not reserve stock.
  2. Checkout Workflow coordinates validation and requests owner-controlled operations.
  3. Product & Category validates active Product and Category state, authoritative current Selling Price, matching currency, and observed price versions.
  4. Shipping Address validates Customer ownership, default-address requirement, selected-address eligibility, and country match.
  5. Inventory validates current stock and owns each Sales Deduction.
  6. Order Management creates the Order and Order Items and owns their snapshots and Order Status.
  7. On successful Checkout, Inventory records the required Sales Deduction as part of the successful Order outcome. Only the Cart Items consumed by that Checkout are removed; the Cart remains Active. Failed Checkout preserves the Cart. A successful replay returns the original Order and does not clear items added to the Cart afterward.
- **Responsible modules:** Checkout Workflow coordinates; Cart supplies intent; Product & Category owns product/price checks; Shipping Address owns address validation; Inventory owns stock and deductions; Order Management owns Order/Items and snapshots.
- **State changes:** Order, Order Items, price/currency/shipping/address snapshots, Sales Deduction records, stock balances, and association of the Checkout Idempotency record with the Order. On success, only consumed Cart Items are removed; the Cart stays Active.
- **Rules and invariants:** Backend revalidates product and category status, current prices, currency consistency, address eligibility, and stock. Backend reads authoritative prices and never trusts a client-submitted amount. An Order uses a single currency. Order price, shipping fee, and selected address are snapshotted. Order creation and its required Sales Deduction must form one all-or-nothing business outcome: no Order without its required deduction and no deduction without successful Order creation. Checkout Idempotency follows the confirmed lifecycle in Section 5: canonical request serialization then SHA-256, same-key/same-request replay, different-request rejection, and permanent retention.
- **Failure/rejection:** Insufficient stock, archived Product/Category, invalid or mismatched address, invalid Default Address, mixed Cart currencies, or unconfirmed changed price blocks Checkout. Invalid requests cannot bypass backend validation.
- **Unresolved:** Exact Checkout Idempotency fingerprint field set and response-storage schema; address validation details; money presentation/serialization; and lock ordering. The approved successful-Checkout transaction boundary is recorded in [SYSTEM_DESIGN.md](./SYSTEM_DESIGN.md).

### Checkout Idempotency Lifecycle

- For the same Customer, same Key, and same Request, return the original
processing result. Reusing the Key with a different Request is rejected; a
different Key is an independent request.
- Concurrent requests with the same Key wait for the first request to complete
and then return its result.
- Canonical serialization followed by SHA-256 is required. Equivalent JSON
objects with different key ordering produce the same fingerprint. The exact
canonical field set and response-storage schema are Open Decisions; no response
or status columns are implied.
- `409 PRICE_CHANGED` is a completed business rejection and permanently binds
the old Key to its original request. After reviewing the changed price, the
Customer submits the changed-price request with a new Key. Business rejections
are replayed; temporary system faults are not completed results and may be
retried with the same Key and fingerprint.
- Idempotency records are retained permanently. A completed successful replay
returns the original Order without repeating stock or Cart effects, including
without clearing later Cart Items.

## 5. Price Change Confirmation

- **Actors:** Customer; Checkout Workflow; Product & Category.
- **Preconditions:** Customer has initiated Checkout with observed Product Price versions.
- **Main steps:** Backend compares submitted `price_versions` with current database versions. When a Selling Price version changed, Checkout returns `409 PRICE_CHANGED` with the latest price and version for Customer review. After reviewing, Customer submits the changed-price request with a new Idempotency Key.
- **Responsible modules:** Product & Category owns current prices and versions; Checkout Workflow coordinates the response and retry; Order Management snapshots the accepted price on successful Order creation.
- **State changes:** The old Key is permanently bound to the original request and completed `409 PRICE_CHANGED` result; no Order, stock deduction, or Cart clearing effect occurs. A subsequent request after price review uses a new Key. On success, the new record is associated with the Order and Order Item price snapshots are created.
- **Rules and invariants:** `409 PRICE_CHANGED` is replayed for the original Key; it does not permit that Key to be reused for the changed-price request. No separate confirmation token or client-submitted authoritative price amount is introduced. Backend always reads the authoritative database price.
- **Failure/rejection:** A stale version requires another review; the Customer may stop Checkout. Other stale business state is rejected rather than silently accepted.
- **Unresolved:** Exact fingerprint field set and response-storage schema. Canonical serialization followed by SHA-256, handling of concurrent same-key requests, permanent retention, and replay of completed business rejections are approved. A changed Cart, quantity, selected address, price observation after `PRICE_CHANGED`, or other changed request uses a new Key.

## 6. Payment Simulation and Retry

- **Actors:** Customer; Payment Simulation; Order Management.
- **Preconditions:** Customer owns an eligible, uncancelled Order within its original 24-hour payment period.
- **Main steps:** Payment Simulation records a Payment Attempt and simulated result. A failed attempt remains recorded; Customer may make another attempt within the same original validity period. A successful attempt changes payment outcome but does not advance Order Status.
- **Responsible modules:** Payment Simulation owns Payment Attempts and their statuses; Order Management owns Order Status and aggregate Order Payment Status. They coordinate attempt outcomes and aggregate-status updates.
- **State changes:** Payment Attempt status/record and aggregate Order Payment Status; Order Status remains Pending on payment success.
- **Rules and invariants:** No real payment gateway or money transfer is involved. Retries do not extend the deadline and have no fixed attempt limit during the valid period. A payment qualifies only when `success_confirmed_at < payment_deadline`; a success at equality or later does not qualify. Failed payment neither cancels the Order nor restores inventory. Payment success does not automatically move Order Status to Processing. Customers may view attempts for their own Orders; Admin, Manager, and Staff may view attempts across Orders; Viewer cannot view attempts.
- **Failure/rejection:** Cancelled, expired, or otherwise ineligible Orders cannot accept further payment attempts.
- **Unresolved:** Payment simulation trigger details. Approved transaction, locking, recovery, and scheduling behavior is recorded in [SYSTEM_DESIGN.md](./SYSTEM_DESIGN.md).

## 7. Payment Expiry

- **Actors:** System expiry process; Payment Simulation; Order Management; Inventory.
- **Preconditions:** Order has reached its original 24-hour payment deadline without a qualifying successful payment and remains eligible for expiry.
- **Main steps:** Expiry and success are arbitrated safely using a system-recognized successful payment result and its authoritative timestamp, never a client-submitted timestamp. If expiry takes effect, Order Management cancels the eligible Order, Payment Simulation handles remaining pending attempts under its ownership, and Inventory restores each associated Sales Deduction through its unique Cancellation Restoration.
- **Responsible modules:** Order Management owns cancellation and Order Status; Payment Simulation owns Payment Attempts; Inventory owns stock restoration; a focused workflow coordinates the outcome.
- **State changes:** Order becomes Cancelled; remaining Pending Payment Attempts become Failed and aggregate Order Payment Status is updated; stock is restored and Restoration records are created.
- **Rules and invariants:** The period starts at successful Order creation; retries do not reset it. A payment qualifies only when `success_confirmed_at < payment_deadline`; a success at equality or later does not qualify. Expired Orders cannot accept payments. Each Sales Deduction has at most one linked Cancellation Restoration; an Order may contain multiple deduction/restoration pairs. Restoration is idempotent. Expiry and success must be concurrency-safe; no partial cancellation/restoration outcome is allowed.
- **Failure/rejection:** If a qualifying success wins, expiry must not cancel the Order or restore inventory. Duplicate expiry processing must not duplicate restoration. No successful payment after expiry is accepted.

## 8. Order Processing and Completion

- **Actors:** Admin or Manager; Customer, Staff, and Viewer may view within their access boundaries.
- **Preconditions:** Order is Pending to begin Processing; Order is Processing to complete.
- **Main steps:** Admin/Manager confirms that processing is starting and advances a Paid Pending Order to Processing. After processing and delivery are complete, Admin/Manager confirms completion and advances it to Completed.
- **Responsible modules:** Order Management owns Order Status and aggregate Order Payment Status and validates transitions; Payment Simulation owns Payment Attempt outcomes.
- **State changes:** Order Status changes Pending → Processing → Completed.
- **Rules and invariants:** Statuses cannot be skipped; Pending → Processing requires Payment Status Paid and Admin/Manager confirmation; Processing → Completed requires processing and delivery complete and Admin/Manager confirmation. Completed cannot return to Processing. Staff cannot advance statuses.
- **Failure/rejection:** Unpaid Orders cannot move to Processing. Viewer, Customer, and Staff cannot advance status. Invalid, skipped, reversed, or terminal transitions are rejected.
- **Unresolved:** Additional internal delivery workflow details. Order status transition concurrency control is implemented via `orders FOR UPDATE` row locking in `OrderStatusTransitionService`.

## 9. Order Cancellation and Inventory Restoration

- **Actors:** Customer; Admin, Manager, or Staff; system expiry workflow.
- **Preconditions:** Customer may cancel only their own Pending Order. Admin, Manager, and Staff may cancel Pending or Processing Orders. Completed Orders cannot be cancelled through normal cancellation.
- **Main steps:** Order Management validates actor, ownership/context, current status, and reason requirements and owns the cancellation reason as part of the Order's cancellation record. Inventory restores each Sales Deduction through a Cancellation Restoration linked to that specific deduction. The Order becomes Cancelled only as part of the successful coordinated business outcome.
- **Responsible modules:** Order Management owns eligibility, the cancellation reason in the Order's cancellation record, and Order Status; Inventory owns restoration records and stock; focused workflow coordinates state changes. Payment Simulation retains Payment Attempts and payment outcomes.
- **State changes:** Order Status becomes Cancelled; each eligible Sales Deduction is restored at most once; restoration increases stock. User-initiated cancellation alone does not change aggregate Payment Status or trigger a refund.
- **Rules and invariants:** Customers, Admin, Manager, and Staff must provide a
cancellation reason for user-initiated cancellation. Automatic expiry records a system-generated cancellation reason. A Cancelled Order cannot be cancelled again. Each Sales Deduction can have at most one corresponding Restoration; every Restoration references its specific Sales Deduction; an Order may have multiple pairs. Processing is idempotent. No partial cancellation/restoration outcome is permitted. System-generated Sales Deductions and Restorations are not manually reversed.
- **Failure/rejection:** Wrong owner, disallowed actor, ineligible/Completed/already-Cancelled state, missing required reason, or failed restoration validation rejects the operation. A repeated request must not duplicate stock restoration.
- Cancellation uses the approved all-or-nothing transaction boundary in `OrderCancellationService` + `InventoryCancellationRestorationService` with lock order `orders → inventory_transactions (ASC) → products (ASC) → inventories (ASC)`. Cancellation does not modify `payment_status` and must not be described as a refund.

## 10. Manual Inventory Operations

- **Actors:** Admin, Manager, Staff, Viewer.
- **Preconditions:** Authenticated role with the relevant operation permission and valid target Product/Inventory.
- **Main steps:** Authorized employee submits Stock In, Stock Out, or Stock Adjustment with a reason; Inventory validates the requested movement and records the movement and resulting balance. Eligible manual operations can be corrected by a linked Reversal Transaction.
- **Responsible modules:** Inventory owns balance, transaction history, and reversal eligibility; Identity & Access supplies role context.
- **State changes:** Inventory balance and immutable transaction history; a reversal creates another linked transaction rather than editing the original.
- **Rules and invariants:** Admin/Manager/Staff may Stock In and Stock Out; only Admin/Manager may Stock Adjust and reverse eligible manual Inventory Transactions. Staff, Viewer, and Customer cannot perform manual transaction reversals; Viewer is otherwise read-only. Reasons for Stock In, Stock Out, and Stock Adjustment are required and cannot be blank. Negative stock is prohibited. Each eligible manual transaction can be reversed at most once; reversal requires a correction reason, is not itself reversible, and cannot make stock negative. Sales Deductions and Cancellation Restorations cannot be manually reversed.
- **Failure/rejection:** Insufficient stock, unauthorized role, invalid/zero adjustment, or ineligible/duplicate reversal is rejected.
- **Implementation boundary:** Transaction History (`GET /api/inventory/transactions`) and Manual Reversal (`POST /api/inventory/transactions/{transactionId}/reverse`) are implemented as production HTTP endpoints; Stock Adjustment is implemented as a domain service (`StockAdjustmentService`) without a registered production HTTP route; Stock In and Stock Out HTTP endpoints remain unimplemented.
- **Unresolved:** Stock In and Stock Out HTTP contract details and any additional future transaction metadata. Approved implemented fields include globally unique non-NULL `idempotency_key VARCHAR(128)` (ASCII, preserved verbatim), nullable `reason VARCHAR(500)` (trimmed, non-empty for manual adjustments/reversals), UTC `created_at DATETIME(6)` with no `updated_at`, `INT UNSIGNED` quantities, and `INV-YYYYMMDD-NNNNNN` reference numbers generated without `COUNT(*) + 1`.

## 11. Order Status Lifecycle

```mermaid
stateDiagram-v2
    [*] --> Pending: Order created
    Pending --> Processing: Payment Status Paid<br/>Admin or Manager confirms start
    Processing --> Completed: Processing and delivery complete<br/>Admin or Manager confirms completion
    Pending --> Cancelled: Eligible cancellation or payment expiry
    Processing --> Cancelled: Eligible employee cancellation
    Completed --> [*]
    Cancelled --> [*]
```

**Lifecycle constraints:** Normal progression is Pending → Processing → Completed. Pending cannot skip to Completed; Completed cannot return to Processing. Cancelled is a separate terminal state. Customer cancellation is limited to the Customer's own Pending Order. Admin, Manager, and Staff may cancel Pending or Processing Orders, with a mandatory reason. Payment expiry may cancel an eligible unpaid Order. Payment success alone does not advance the Order.

## 12. Pending Decisions and Implementation Blockers

### Approved mechanisms

Successful Checkout, cancellation/restoration, Payment Success, Payment Failure,
and Payment Expiry use the approved transaction boundaries documented in
[SYSTEM_DESIGN.md](./SYSTEM_DESIGN.md). Implemented Week 5 Inventory and Order
services use the lock hierarchy `orders → inventory_transactions (ASC) → products (ASC) → inventories (ASC)`
(with `StockAdjustmentService` and `ManualReversalService` following compatible
`Product → Inventory` order); lock ordering for unimplemented Checkout, Payment
Simulation, and Payment Expiry workflows remains open.
Payment Finalization Recovery and Payment Expiry automation are planned work;
command mechanism and cadence remain open.

### Medium priority

1. Checkout Idempotency fingerprint field set and response-storage schema.
2. Shared-database module ownership enforcement.
3. Lock ordering and related concurrency details for unimplemented Checkout, Payment, and Expiry workflows.

### Other open or deferred questions

Authentication/session and account recovery behavior; cart quantity limits; additional product/address validation details; money presentation/serialization; SKU format beyond the approved rules; image storage; additional inventory transaction fields; performance, availability, audit retention, accessibility, and supported environments; and additional internal delivery workflow details remain as described in [REQUIREMENTS.md](./REQUIREMENTS.md) and [SYSTEM_ARCHITECTURE.md](./SYSTEM_ARCHITECTURE.md). Reporting and real payment/courier integrations remain deferred unless separately approved.
