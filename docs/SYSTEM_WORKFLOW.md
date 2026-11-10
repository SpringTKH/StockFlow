# StockFlow System Workflows

**Status:** Approved conceptual business workflows
**Scope:** Business steps and ownership; this document does not select Laravel, database, locking, transaction, scheduler, or messaging implementations.

Confirmed behavior is based on [REQUIREMENTS.md](./REQUIREMENTS.md). Module ownership is described in [MODULE_BREAKDOWN.md](./MODULE_BREAKDOWN.md). Specific API, transaction, lock, and scheduler details in [SYSTEM_DESIGN.md](./SYSTEM_DESIGN.md) remain draft technical design, not finalized workflow mechanisms.

## 1. Customer Registration and Login

- **Actors:** Unauthenticated prospective Customer; registered Customer or internal employee at login.
- **Preconditions:** Registration requires supported account details and an Account Country. Login requires an existing account.
- **Main steps:** A prospective Customer registers; registration assigns Customer rather than accepting a client-selected internal role. A user submits credentials to authenticate. Protected operations then use the authenticated actor's role and ownership context.
- **Responsible modules:** Identity & Access; Laravel API Boundary for backend enforcement.
- **State changes:** New Customer identity, role assignment, and account-country/default-currency context on registration; authentication context on login.
- **Rules and invariants:** Customers must authenticate before ordering. Internal roles are not selected during Customer registration. Admin + Manager is allowed; Staff + Viewer is prohibited; Customer cannot combine with an internal role; other combinations are unspecified.
- **Failure/rejection:** Invalid credentials are rejected. Registration must not grant internal privileges. Protected operations without valid authentication are rejected.
- **Unresolved:** Authentication mechanism, token/session lifecycle, effects of role changes on existing sessions, password recovery, email verification, privacy/session behavior, and complete internal account administration. Specific login response behavior in System Design is draft.

## 2. Product Browsing

- **Actors:** Customer; Admin, Manager, Staff, Viewer.
- **Preconditions:** Customer catalogue browsing is a confirmed capability, including for zero-stock active products. Whether unauthenticated users may browse the catalogue is an Open Question; internal views require the applicable authenticated role.
- **Main steps:** Product & Category provides role-appropriate catalogue/product information. Availability may be composed from Inventory information without transferring stock ownership to Product.
- **Responsible modules:** Product & Category owns catalogue data and filtering; Inventory owns availability; Identity & Access supplies role and Customer country/currency context.
- **State changes:** None for browse operations.
- **Rules and invariants:** Customers see active products in active categories with a complete price record for their Account Country-derived default currency. No fallback price or conversion is used. Active zero-stock products remain visible as Out of Stock. Customer responses do not expose SKU, Cost Price, or other-currency price records. Admin/Manager may see all supported currency records and Cost Price; Staff/Viewer can view Selling Price but never Cost Price, subject to API authorization.
- **Failure/rejection:** Archived/ineligible products are excluded from the Customer purchasable catalogue. Missing matching currency price means no Customer catalogue entry.
- **Unresolved:** Whether unauthenticated users may browse the catalogue; Staff/Viewer SKU visibility and exact product-field visibility beyond confirmed rules. Catalogue composition mechanism is not selected.

## 3. Cart Management

- **Actors:** Customer.
- **Preconditions:** Authenticated Customer; Cart may be empty or contain items.
- **Main steps:** Customer adds a product, changes quantity, removes an item, or clears the Cart. Cart contents are available to Checkout as purchase intent.
- **Responsible modules:** Cart owns Cart and Cart Items; Product & Category supplies product display information.
- **State changes:** Cart and Cart Item contents/quantities.
- **Rules and invariants:** Cart activity does not reserve stock or lock prices. Product/Category archival does not automatically remove an existing Cart Item; Customer can still view it. If Account Country change changes default currency, confirmed rules clear the existing Cart and notify the Customer.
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
  7. On successful Checkout, inventory is deducted as part of the successful Order outcome.
- **Responsible modules:** Checkout Workflow coordinates; Cart supplies intent; Product & Category owns product/price checks; Shipping Address owns address validation; Inventory owns stock and deductions; Order Management owns Order/Items and snapshots.
- **State changes:** Order, Order Items, price/currency/shipping/address snapshots, Sales Deduction records, and stock balances. Whether Cart Items are cleared after successful Checkout is not stated as a confirmed business requirement; the draft Database Design includes clearing them in its transaction outline.
- **Rules and invariants:** Backend revalidates product and category status, current prices, currency consistency, address eligibility, and stock. Backend reads authoritative prices and never trusts a client-submitted amount. An Order uses a single currency. Order price, shipping fee, and selected address are snapshotted. Order creation and its required Sales Deduction must form one all-or-nothing business outcome: no Order without its required deduction and no deduction without successful Order creation.
- **Failure/rejection:** Insufficient stock, archived Product/Category, invalid or mismatched address, invalid Default Address, mixed Cart currencies, or unconfirmed changed price blocks Checkout. Invalid requests cannot bypass backend validation.
- **Unresolved:** The technical mechanism enforcing cross-module all-or-nothing consistency; Checkout intent and idempotency semantics; address validation/snapshot consistency during concurrent changes; Cart clearing after successful Checkout; currency precision and rounding. Do not treat the one-database-transaction approach in draft design as finalized architecture.

## 5. Price Change Confirmation

- **Actors:** Customer; Checkout Workflow; Product & Category.
- **Preconditions:** Customer has initiated Checkout with observed Product Price versions.
- **Main steps:** Backend compares submitted `price_versions` with current database versions. When a Selling Price version changed, Checkout returns `409 PRICE_CHANGED` with the latest price and version for Customer review. After reviewing, Customer may resubmit the same Checkout intent and Idempotency Key with newly observed version(s).
- **Responsible modules:** Product & Category owns current prices and versions; Checkout Workflow coordinates the response and retry; Order Management snapshots the accepted price on successful Order creation.
- **State changes:** No Order or committed Checkout effect occurs on the `409 PRICE_CHANGED` response; on eventual success, Order Item price snapshots are created.
- **Rules and invariants:** A `409 PRICE_CHANGED` does not consume the Idempotency Key. No separate confirmation token or client-submitted authoritative price amount is introduced. Backend always reads the authoritative database price.
- **Failure/rejection:** A stale version requires another review; the Customer may stop Checkout. Other stale business state is rejected rather than silently accepted.
- **Unresolved:** Exact definition of “same Checkout intent” across changed observed versions and intervening Cart/address changes. Draft API semantics are informative, not a finalized persistence design.

## 6. Payment Simulation and Retry

- **Actors:** Customer; Payment Simulation; Order Management.
- **Preconditions:** Customer owns an eligible, uncancelled Order within its original 24-hour payment period.
- **Main steps:** Payment Simulation records a Payment Attempt and simulated result. A failed attempt remains recorded; Customer may make another attempt within the same original validity period. A successful attempt changes payment outcome but does not advance Order Status.
- **Responsible modules:** Payment Simulation owns Payment Attempts; Order Management owns Order Status and is the approved proposal direction for aggregate Order Payment Status. The interaction contract between these owners remains pending reconciliation with draft System Design.
- **State changes:** Payment Attempt status/record; aggregate Order Payment Status according to the pending owner contract. Order Status remains Pending on payment success.
- **Rules and invariants:** No real payment gateway or money transfer is involved. Retries do not extend the deadline and have no fixed attempt limit during the valid period. Failed payment neither cancels the Order nor restores inventory. Payment success does not automatically move Order Status to Processing.
- **Failure/rejection:** Cancelled, expired, or otherwise ineligible Orders cannot accept further payment attempts. Viewer access to Payment Attempts is not confirmed; the draft API excludes Viewer.
- **Unresolved:** Aggregate Payment Status ownership/interaction contract; internal Payment Attempt visibility; payment trigger details; concurrency-safe success/failure handling; exact behavior at the deadline. Specific two-phase finalization and recovery in System Design are draft only.

## 7. Payment Expiry

- **Actors:** System expiry process; Payment Simulation; Order Management; Inventory.
- **Preconditions:** Order has reached its original 24-hour payment deadline without a qualifying successful payment and remains eligible for expiry.
- **Main steps:** Expiry and success are arbitrated safely using a system-recognized successful payment result and its authoritative timestamp, never a client-submitted timestamp. If expiry takes effect, Order Management cancels the eligible Order, Payment Simulation handles remaining pending attempts under its ownership, and Inventory restores each associated Sales Deduction through its unique Cancellation Restoration.
- **Responsible modules:** Order Management owns cancellation and Order Status; Payment Simulation owns Payment Attempts; Inventory owns stock restoration; a focused workflow coordinates the outcome.
- **State changes:** Order becomes Cancelled; eligible Payment Attempts are handled; stock is restored and Restoration records are created.
- **Rules and invariants:** The period starts at successful Order creation; retries do not reset it. Expired Orders cannot accept payments. Each Sales Deduction has at most one linked Cancellation Restoration; an Order may contain multiple deduction/restoration pairs. Restoration is idempotent. Expiry and success must be concurrency-safe; no partial cancellation/restoration outcome is allowed.
- **Failure/rejection:** If a qualifying success wins, expiry must not cancel the Order or restore inventory. Duplicate expiry processing must not duplicate restoration. No successful payment after expiry is accepted.
- **Unresolved:** Whether success exactly at the 24-hour deadline qualifies remains a business decision. The requirement says success before deadline wins and expiry takes priority once the deadline has been reached and taken effect; exact equality arbitration needs owner clarification. Technical scheduling, transaction, locking, and recovery mechanisms are not selected.

## 8. Order Processing and Completion

- **Actors:** Admin or Manager; Customer, Staff, and Viewer may view within their access boundaries.
- **Preconditions:** Order is Pending to begin Processing; Order is Processing to complete.
- **Main steps:** Admin/Manager confirms that processing is starting and advances a Paid Pending Order to Processing. After processing and delivery are complete, Admin/Manager confirms completion and advances it to Completed.
- **Responsible modules:** Order Management owns Order Status and validates transitions; Payment Simulation provides payment outcome through the pending aggregate-status contract.
- **State changes:** Order Status changes Pending → Processing → Completed.
- **Rules and invariants:** Statuses cannot be skipped; Pending → Processing requires Payment Status Paid and Admin/Manager confirmation; Processing → Completed requires processing and delivery complete and Admin/Manager confirmation. Completed cannot return to Processing. Staff cannot advance statuses.
- **Failure/rejection:** Unpaid Orders cannot move to Processing. Viewer, Customer, and Staff cannot advance status. Invalid, skipped, reversed, or terminal transitions are rejected.
- **Unresolved:** Additional internal delivery workflow details and implementation of transition concurrency control.

## 9. Order Cancellation and Inventory Restoration

- **Actors:** Customer; Admin, Manager, or Staff; system expiry workflow.
- **Preconditions:** Customer may cancel only their own Pending Order. Admin, Manager, and Staff may cancel Pending or Processing Orders. Completed Orders cannot be cancelled through normal cancellation.
- **Main steps:** Order Management validates actor, ownership/context, current status, and reason requirements and owns the cancellation reason as part of the Order's cancellation record. Inventory restores each Sales Deduction through a Cancellation Restoration linked to that specific deduction. The Order becomes Cancelled only as part of the successful coordinated business outcome.
- **Responsible modules:** Order Management owns eligibility, the cancellation reason in the Order's cancellation record, and Order Status; Inventory owns restoration records and stock; focused workflow coordinates state changes. Payment Simulation retains Payment Attempts and payment outcomes.
- **State changes:** Order Status becomes Cancelled; each eligible Sales Deduction is restored at most once; restoration increases stock. Cancellation does not automatically change Payment Status or trigger a refund.
- **Rules and invariants:** Admin, Manager, and Staff must provide a cancellation reason. Whether a Customer must provide a cancellation reason is an Open Question. A Cancelled Order cannot be cancelled again. Each Sales Deduction can have at most one corresponding Restoration; every Restoration references its specific Sales Deduction; an Order may have multiple pairs. Processing is idempotent. No partial cancellation/restoration outcome is permitted. System-generated Sales Deductions and Restorations are not manually reversed.
- **Failure/rejection:** Wrong owner, disallowed actor, ineligible/Completed/already-Cancelled state, missing required employee reason, or failed restoration validation rejects the operation. A repeated request must not duplicate stock restoration.
- **Unresolved:** Whether a Customer must provide a cancellation reason; technical all-or-nothing mechanism and concurrency control. Cancellation must not be described as a refund.

## 10. Manual Inventory Operations

- **Actors:** Admin, Manager, Staff, Viewer.
- **Preconditions:** Authenticated role with the relevant operation permission and valid target Product/Inventory.
- **Main steps:** Authorized employee submits Stock In, Stock Out, or Stock Adjustment with a reason; Inventory validates the requested movement and records the movement and resulting balance. Eligible manual operations can be corrected by a linked Reversal Transaction.
- **Responsible modules:** Inventory owns balance, transaction history, and reversal eligibility; Identity & Access supplies role context.
- **State changes:** Inventory balance and immutable transaction history; a reversal creates another linked transaction rather than editing the original.
- **Rules and invariants:** Admin/Manager/Staff may Stock In and Stock Out; only Admin/Manager may Stock Adjust and reverse eligible manual Inventory Transactions. Staff, Viewer, and Customer cannot perform manual transaction reversals; Viewer is otherwise read-only. Reasons for Stock In, Stock Out, and Stock Adjustment are required and cannot be blank. Negative stock is prohibited. Each eligible manual transaction can be reversed at most once; reversal requires a correction reason, is not itself reversible, and cannot make stock negative. Sales Deductions and Cancellation Restorations cannot be manually reversed.
- **Failure/rejection:** Insufficient stock, unauthorized role, invalid/zero adjustment, or ineligible/duplicate reversal is rejected.
- **Unresolved:** Physical quantity precision, additional transaction fields, reference-number generation, reversal reason validation details, and technical duplicate-request mechanism.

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

### High priority

1. Cross-module all-or-nothing consistency mechanism for Checkout and Cancellation/Restoration.
2. Final aggregate Order Payment Status ownership and Payment Simulation interaction contract.
3. Whether a payment success exactly at the 24-hour deadline qualifies and how it is arbitrated against expiry.

### Medium priority

1. Checkout Idempotency Key and same-intent retry semantics.
2. Address validation and Order snapshot consistency under concurrent changes.
3. Effects of role changes on existing authenticated sessions.
4. Internal Payment Attempt visibility.
5. Staff/Viewer SKU visibility.
6. Shared-database module ownership enforcement.

### Other open or deferred questions

Authentication/session and account recovery behavior; cart quantity limits; product/address validation details; money and quantity precision; SKU/reference generation; image storage; inventory transaction fields; performance, availability, audit retention, accessibility, and supported environments; and additional internal delivery workflow details remain as described in [REQUIREMENTS.md](./REQUIREMENTS.md) and [SYSTEM_ARCHITECTURE.md](./SYSTEM_ARCHITECTURE.md). Reporting and real payment/courier integrations remain deferred unless separately approved.