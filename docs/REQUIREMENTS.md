# StockFlow Requirements

**Checkpoint:** Checkpoint 8 (Questions 1–83)

This document records confirmed decisions from Checkpoints 1, 2, 3, 4, 5, 6, 7, and 8. Items under
**Proposed Recommendations** are suggestions only and are not approved
requirements. Unresolved details and remaining decisions are listed under
**Open Questions and Unresolved Decisions**.

## 1. Project Overview

StockFlow is a personal software development project to build an Inventory and
Order Management System. It is intended to practice software development and
AI-assisted development workflows and demonstrate skills relevant to junior
backend and software engineering roles.

This document records 83 requirement decisions made across eight checkpoints.
It does not specify the full application implementation or resolve the open
questions listed below.

## 2. Business Model and User Types

### Confirmed Requirements

- StockFlow uses a hybrid business model.
- Internal employees manage products, inventory, and orders.
- External customers can browse products and place orders.
- Customers must register and log in before placing orders.
- Customers may access only their own orders and must not access internal
  management functions.
- Customers can browse active products available for purchase, including
  products that are currently out of stock.

### User types identified

- **Customer:** An external user who can browse active products and, after
  registering and logging in, place orders and access their own order history.
- **Admin, Manager, Staff, and Viewer:** Internal role names used by the
  product, inventory, and order permission rules below. Permissions outside
  the functions specified here are not fully defined. Viewer can view basic
  information and statuses for all orders, but cannot create, cancel, or
  update orders, view Customer Shipping Addresses, or access additional
  Customer Personal Information through order viewing.
- **Internal employee:** The general user category responsible for managing
  products, inventory, and orders; the complete role structure is unresolved.

## 3. Confirmed Functional Requirements

### Customer and order functions

- Customers can register and log in before placing orders.
- Customers can browse active products, including products with zero stock.
- Customers can manage their shopping cart by changing item quantities,
  removing individual items, and clearing the cart.
- Customers can place orders only when product availability and stock have
  been validated by the backend.
- During checkout, the backend revalidates product availability, current stock,
  current product prices, and both Product and Category status. Archiving a
  Product or Category does not automatically remove related cart items, and
  Customers can still view them. If a Product or its Category is Archived,
  Checkout is blocked until the Customer removes that cart item.
- If a cart item's price has changed, the customer must be notified of and
  shown the updated price. Customer confirmation is required before proceeding;
  the customer may stop checkout instead.
- Customers can view all their own Pending, Processing, Completed, and
  Cancelled orders, including item details, amounts, order status, and payment
  status. They must never access another customer's orders.
- Admin and Manager can view orders and update order statuses. Staff can view
  orders but cannot update order statuses. Customers can view only their own
  orders and can cancel their own Pending orders under the confirmed
  cancellation rules. Viewer can view basic information and statuses for all
  orders, but cannot create, cancel, or update orders; cannot view Customer
  Shipping Addresses; and gains no additional Customer Personal Information
  through order viewing.
- Normal order status progression is Pending to Processing to Completed.
  Statuses cannot be skipped; Pending cannot transition directly to Completed.
  Admin and Manager may move a Pending order to Processing only after its
  Payment Status is Paid and they confirm processing is starting. They may
  move a Processing order to Completed after processing and delivery are
  complete and they confirm completion. A Completed order cannot return to
  Processing. Cancelled is a separate terminal status. Cancellation permissions and restrictions are defined in the Cancellation rules below.
- Customers can cancel their own Pending orders.
- Admin, Manager, and Staff can cancel Pending and Processing orders and must
  provide a cancellation reason.
- Customers cannot directly modify an order after successful creation,
  including its products, quantities, or shipping address. To change order
  details, the original order must be cancelled and a new order created; the
  new order undergoes stock and current-price validation and receives its own
  price and shipping-address snapshots.
- Customers can register without a Shipping Address, browse products, and
  manage a Cart without one. Before Checkout, they must have at least one valid
  saved Shipping Address and a designated Default Shipping Address.
- Customers can maintain multiple saved Shipping Addresses, designate one as
  Default, and view, use, modify, or delete only their own addresses. Customers
  cannot share saved addresses with other accounts.
- The Default Shipping Address is preselected at Checkout. Customers may
  select another eligible saved address. The selected address is preserved as
  an Order Shipping Address Snapshot; later address changes or deletion do not
  alter historical Order records. An Order's shipping address cannot be
  directly modified after creation.
- Customers can change their own Account Country after registration. The
  system determines their default currency again from the updated country;
  Customers cannot choose currency manually. The updated currency applies to
  subsequent shopping and new Orders.
- Admin, Manager, and Staff can view an address only when associated with a
  relevant Order and needed for order handling or delivery. They cannot freely
  browse all Customer Saved Addresses. Viewer does not automatically receive
  address access through Order viewing.
- Payment is simulated in the MVP; there is no real payment gateway or actual
  money transfer. Customers can retry failed payments, and payment attempts are
  recorded separately.
- Payment statuses are Unpaid, Pending, Paid, and Failed, with meanings defined
  in the Payment rules. Customers may retry failed payments without a fixed
  attempt limit during the original 24-hour validity period. Retries do not
  extend the deadline; payment cannot continue against an expired, automatically
  cancelled order.
- The 24-hour payment period begins at successful order creation. If payment
  has not succeeded within that period, the order is automatically cancelled,
  inventory is restored, and an inventory transaction record is created.
- StockFlow uses internal order fulfillment. Internal employees manage the
  delivery workflow. Admin and Manager update order statuses; Staff can view
  orders but cannot update statuses. Third-party courier integration and
  customer self-pickup are outside the confirmed MVP policy.

### Product functions

- Admin and Manager can view, create, update, archive, and reactivate products.
- Staff and Viewer can view products but cannot create, update, archive, or
  reactivate them.
- Customers can view active products. Archived products do not appear in the
  customer-facing purchasable product list and cannot be used to create new
  orders.
- Products with zero stock remain visible to customers with an “Out of Stock”
  status. Customers cannot order them. They can become purchasable again when
  replenished if they remain active.
- Products are archived or deactivated rather than permanently deleted.
  Historical orders and inventory transaction records are preserved, and
  archiving does not automatically clear existing stock records.

| Operation | Admin | Manager | Staff | Viewer | Customer |
|---|---|---|---|---|---|
| View Products | Yes | Yes | Yes | Yes | Yes, active products |
| Create Products | Yes | Yes | No | No | No |
| Update Products | Yes | Yes | No | No | No |
| Archive Products | Yes | Yes | No | No | No |
| Reactivate Products | Yes | Yes | No | No | No |

### Product identification, categories, images, and cost data (Questions 31–38)

- The system automatically generates a unique SKU when a product is created.
  Admin and Manager can modify the SKU during creation or afterward. SKU must
  remain unique across products and does not change automatically when the
  product name or selling price changes. Staff and Viewer cannot modify SKUs.
- Each product belongs to exactly one category; a category can contain
  multiple products. Admin and Manager can create, modify, and manage
  categories, including archiving and reactivating them.
- Categories are archived rather than permanently deleted. Existing products
  retain their category association, and archived categories cannot be
  assigned to new products.
- A product can have at most one image. Admin and Manager can upload or replace
  it. Images are optional; a product without an image can still be created,
  and a default placeholder image is displayed when no product image exists.
- Each product stores its current Selling Price and Cost Price. Only Admin and
  Manager can view or access Cost Price; Staff, Viewer, and Customers cannot
  view or access it. Cost Price stores the latest value. Updating Cost Price
  does not recalculate historical inventory costs. FIFO and Weighted Average
  Cost methods are outside the MVP.

### Product catalogue and category rules (Questions 51–56)

- The Customer-facing Product Catalogue displays Product Name, Category,
  Product Description when present, Product Image, Selling Price, and Stock
  Availability or Out of Stock status. SKU and Cost Price are not displayed to
  Customers. Existing rules for archived Products and zero-stock visibility
  continue to apply.
- Product Description is optional. Admin and Manager can enter or modify it;
  a Product can be created without one, and the Catalogue may omit the
  Description section when it is absent.
- Duplicate Product Names are allowed. Product Name has no uniqueness
  requirement; SKU remains the unique primary business identifier.
- Archiving a Category does not automatically archive associated Products.
  Products retain their Active or Archived status and their association with
  the archived Category until explicitly reassigned. Archived Categories are
  not shown in the Customer-facing Catalogue. An Active Product associated
  with an Archived Category is also excluded from that Catalogue. Admin and
  Manager can reassign Products to another Active Category; Product and
  Category lifecycles remain independent.
- Category Names must be unique among Active Categories. Archived Categories
  are excluded from this uniqueness check, so an archived name may be reused
  by a new Active Category. Before an Archived Category is reactivated, the
  system checks for an Active Category with the same name and rejects
  reactivation until the conflict is resolved.
- A Product can be reactivated only when associated with an Active Category.
  If its Category is Archived, Admin or Manager must reassign the Product to an
  Active Category before reactivating it. The system does not automatically
  reactivate the Category.

### Inventory functions

- Admin, Manager, and Staff can view inventory, perform Stock In and Stock Out,
  and view inventory transaction history. Admin and Manager can perform Stock
  Adjustment. Viewer can view inventory and its transaction history but cannot
  change stock. Customer has no access to internal inventory operations or
  inventory transaction history.
- Stock In, Stock Out, and Stock Adjustment require a reason.
- Users with Stock Adjustment permission enter a positive or negative
  adjustment quantity; the system calculates the resulting stock from the
  existing stock and the adjustment quantity.
- Any inventory operation that would make stock negative is rejected.

## 4. Confirmed Business Rules

### Order submission, cart, and pricing

- Adding a product to a cart does not reserve or deduct inventory.
- Inventory is deducted immediately when an order is successfully submitted.
- Order submission is prevented if stock is insufficient. The backend checks
  stock even if frontend restrictions are bypassed.
- Inventory must never become negative, including through order deductions,
  Stock Out, or Stock Adjustment.
- Cart items do not lock product prices. The current price is checked at
  checkout; if it changed, the customer must confirm the updated price before
  proceeding or may stop checkout.
- The order stores the confirmed current product unit price as a snapshot.
  Later product price changes do not change historical orders.
- Products store their current Selling Price. A change to Selling Price affects
  future orders only; existing orders retain the price captured when they were
  created.
- Subtotal is calculated from item quantities and unit prices. Order total is
  product subtotal plus one fixed shipping fee per order.
- The fixed shipping fee is charged once per order and does not depend on item
  quantity or order value:

  | Country | Currency | Fixed Shipping Fee |
  |---|---|---:|
  | Malaysia | MYR | 0.00 |
  | Singapore | SGD | 5.00 |
  | United States | USD | 10.00 |

- The Shipping Fee Snapshot is saved when the order is created. Historical
  orders retain their original shipping fee and currency if current fees
  change. These are MVP pricing values, not actual courier quotations.
- Discounts, coupons, and taxes are not currently included.

### Currency and pricing rules (Questions 57–60)

- StockFlow supports multiple currencies; it is not restricted to one currency.
  Product Selling Price, Product Cost Price, Order Item Price Snapshot, and
  Shipping Fee each have an explicitly identifiable currency.
- Historical Orders retain their original order currency. Changes to current
  Product pricing or currency settings do not alter historical Order records.
- Each Order uses a single currency. Products in the same Cart must use the
  same currency before Checkout. If currencies differ, Checkout is blocked and
  the Customer is informed that the Cart currencies are inconsistent.
- Order Item Price Snapshots and the Shipping Fee use the Order's currency.
  Mixed-currency Orders and automatic currency conversion during Checkout are
  not supported in the MVP.
- Currency assignment is system-assigned. Customers do not select currency in
  the Product Catalogue or Checkout. The system determines and consistently
  applies the Customer's default currency throughout shopping and ordering.
- The Customer Account Country is the basis for the default currency, using a
  Country-to-Currency mapping. Do not assume every Country has only one
  possible currency.
#### Account Country changes (Questions 61–64)

- **Q61 — Customer Country Modification:** Customers may change their Account
  Country after registration. The system
  determines their default currency again using the updated Country-to-
  Currency mapping; the Customer does not select it manually. The changed
  currency applies to subsequent shopping and new Orders.
- **Q62 — Existing Cart After Currency Change:** If the assigned default
  currency changes after an Account Country change,
  the system clears the existing Cart, does not convert its item prices, and
  notifies the Customer that the Cart was cleared due to the currency change.
  The Customer may browse the Catalogue and add Products to a new Cart.
- **Q63 — Country Change and Existing Orders:** Country changes do not modify
  or automatically cancel existing Orders. Existing Order currency, amounts,
  Order Item Price Snapshots, Shipping Fee snapshots, and Shipping Address
  Snapshots remain unchanged. Subsequent new Orders use the updated default
  currency.
- **Q64 — Country Change and Account Address:** Changing Account Country does
  not change the Customer's Default Shipping
  Address. Account Country and Shipping Address Country are separate. If the
  saved address no longer matches the Account Country, it is not eligible for
  Checkout until updated. Customers must update their Shipping Address
  themselves if their actual delivery destination changes.

### Shipping destination and address rules (Questions 65–73)

- **Q65 — Shipping Destination Restrictions:** MVP shipping is limited to
  addresses in the same Country as the Customer's
  current Account Country. Customers may use different addresses within that
  Country; cross-country shipping is not supported. A previously saved address
  that does not match the current Account Country is ineligible for Checkout
  until updated. Existing Orders and their address snapshots are unaffected.
- **Q66 — Shipping Address Management:** Customers may save multiple Shipping
  Addresses and designate one saved
  address as the Default. Checkout preselects the Default, and Customers may
  select another eligible saved address. A selected address is saved as an
  Order Shipping Address Snapshot. Later modification or deletion of a saved
  address does not change historical Order address records.
- **Q67 — Default Shipping Address Deletion:** A Customer must designate
  another saved address as Default before deleting
  the current Default. The system does not automatically select a replacement.
  If only one saved address exists, the Customer must add and designate
  another address before deleting the existing one.
- **Q68 — Minimum Shipping Address Requirement:** A Shipping Address is
  required before Checkout, not during registration.
  Customers may browse Products and manage a Cart without one. Checkout
  requires at least one valid saved address and a designated Default; if none
  is available, Checkout is blocked and the Customer is prompted to add or
  update an address.
- **Q69 — Shipping Address Required Fields:** Each saved Shipping Address
  requires Recipient Full Name, Contact Phone
  Number, Address Line 1, City / Town, State / Province, Postal Code, and
  Country. Address Line 2 is optional.
- **Q70 — Shipping Address Contact Phone:** Each Shipping Address has its own
  required Contact Phone Number, which need
  not match the Customer Account Phone Number. Different saved addresses may
  have different contact numbers. The selected address Contact Phone is part
  of the Order Shipping Address Snapshot; later changes to the saved address
  or Account Phone do not alter historical Order records.
- **Q71 — Shipping Address Ownership and Sharing:** Saved Shipping Addresses
  belong exclusively to the Customer who created
  them. Customers can view, use, modify, and delete only their own saved
  addresses. Addresses cannot be shared between Customer accounts, even when
  two Customers use the same physical location.
- **Q72 — Internal Access to Customer Shipping Addresses:** Admin, Manager,
  and Staff may access Shipping Address information only when
  it is associated with a relevant Order and required for order handling or
  delivery. They cannot freely browse all Customer Saved Addresses. Customer
  Saved Addresses and Order Shipping Address Snapshots are separate. Viewer
  does not automatically receive Shipping Address access based on Order
  viewing permissions.
- **Q73 — Customer Saved Address Management by Admin / Manager:**
  Admin and Manager may view Customer Saved Addresses only through relevant
  Orders. They cannot directly browse, create, modify, or delete Customer
  Saved Addresses. Customers remain responsible for managing their own
  saved addresses.

### Product availability and archival

- Only active products may be purchased.
- Archived products are excluded from the customer-facing purchasable list and
  cannot be used to create new orders.
- Archiving a Product or Category does not automatically remove related items
  from Customer Carts. Customers can still view those items. Checkout must
  revalidate both Product and Category status; if either is Archived, Checkout
  is blocked until the Customer removes the ineligible item.
- Zero-stock products remain visible and are marked Out of Stock; they cannot
  be ordered until replenished, provided they remain active.
- Archiving a product preserves its historical orders, inventory transaction
  records, and existing stock records. Archiving does not automatically clear
  stock.

### Inventory operations and permissions

- Stock In, Stock Out, and Stock Adjustment require a reason to support an
  understandable audit trail for inventory changes.
- A Stock Adjustment is entered as a positive or negative quantity, and the
  resulting quantity is calculated from existing stock plus the adjustment.
- Reject any order deduction, Stock Out, or Stock Adjustment that would result
  in negative stock.
- A failed payment does not automatically cancel an order. The order remains
  Pending and its inventory remains deducted.
- Expiry cancellation restores inventory and creates an inventory transaction
  record. Every successful cancellation restores deducted inventory exactly
  once, as detailed under Cancellation.

### Cancellation

- Customers can cancel only their own Pending orders.
- Admin, Manager, and Staff can cancel Pending and Processing orders and must
  provide a reason.
- A Cancelled order cannot be cancelled again.
- Completed orders cannot be cancelled through normal cancellation.
- Every successfully cancelled order restores its deducted inventory exactly
  once and creates an inventory transaction record. This includes customer
  cancellation of their own Pending orders, Admin, Manager, or Staff
  cancellation of Pending or Processing orders, and automatic cancellation
  after payment expiry.
- Cancelling an order does not automatically change its Payment Status and
  does not automatically trigger a refund. A Paid status remains Paid after
  cancellation; an Unpaid status remains unchanged. Payment and order statuses
  are independent.

### Order status

- The normal order status progression is Pending → Processing → Completed.
- An order cannot skip a status; Pending cannot transition directly to
  Completed.
- Pending → Processing requires Payment Status `Paid` and Admin / Manager
  confirmation that processing is starting. Processing → Completed requires
  processing and delivery to be complete and Admin / Manager confirmation of
  completion. A Completed order cannot return to Processing.
- Admin and Manager must follow these conditions when updating order statuses.
- Cancelled is a separate terminal status. Existing cancellation permissions
  and restrictions apply, and Completed orders cannot be cancelled through
  normal cancellation.

### Order changes and shipping address

- Customers cannot directly modify products, quantities, or shipping address
  after successful order creation.
- A customer who needs order details changed must cancel the original order and
  create a new one. The new order must be revalidated for stock and current
  prices and stores its own price and shipping-address snapshots.
- The Customer's designated Default Shipping Address is preselected at
  Checkout, and another eligible saved address may be selected. The chosen
  address is associated with the Order as a snapshot and cannot be directly
  changed after Order creation. Later saved-address changes do not change
  historical Order addresses.

### Payment

- Payment status is separate from order status.
- The confirmed payment statuses are:
  - **Unpaid:** Payment has not been successfully completed.
  - **Pending:** A payment attempt is being processed.
  - **Paid:** Payment was successful.
  - **Failed:** A payment attempt failed.
- Customers can retry failed payments, and payment attempts are recorded
  separately. There is no fixed retry attempt limit, but retries must occur
  within the original order payment validity period.
- The 24-hour payment validity period starts at successful order creation and
  uses the original order creation timestamp. Failures and retries do not reset
  or extend the deadline.
- If payment has not succeeded within 24 hours, the order is automatically
  cancelled. The customer cannot continue payment attempts against that order.
- Cancellation does not change payment status or automatically issue a refund.
- Expiry cancellation restores inventory and creates an inventory transaction
  record. Expiry cancellation and payment success must be concurrency-safe.

## 5. Order and Payment Lifecycle

This summary captures confirmed behavior. Some operational details remain
open.

1. A customer adds products to a cart and may change quantities, remove items,
   or clear the cart. Cart activity does not reserve stock or lock prices.
2. At checkout, the backend checks that products are active and available,
   revalidates Product and Category status, stock, and current prices, and
   rejects insufficient stock. Archiving a Product or Category does not
   automatically remove related cart items, and Customers can still view
   them. If a Product or its Category is Archived, Checkout is blocked until
   the Customer removes that item. If a cart price changed, the customer sees
   the new price and must confirm it to continue. The customer may stop
   checkout.
3. On successful order submission, stock is deducted immediately. The order
   stores the confirmed current unit price for each item and the shipping fee
   at order creation. Subtotal is quantity times unit price; total is subtotal
   plus shipping. Checkout preselects the Customer's designated Default
   Shipping Address and allows another eligible saved address; the selected
   address is snapshotted on the Order.
4. The normal order status progression is Pending → Processing → Completed.
   Pending → Processing requires Payment Status `Paid` and Admin / Manager
   confirmation that processing is starting. Processing → Completed requires
   processing and delivery to be complete and Admin / Manager confirmation of
   completion. Statuses cannot be skipped, and Completed cannot return to
   Processing. Cancelled is a separate terminal status. Admin and Manager can
   view orders and update statuses along these conditions; Staff can view but
   cannot update statuses. Viewer can view basic order information and
   statuses for all orders, but cannot create, cancel, or update orders or
   view Customer Shipping Addresses and additional Customer Personal
   Information through order viewing.
5. Payment is simulated and tracked separately from order status. The confirmed
   payment statuses are Unpaid, Pending, Paid, and Failed. Attempts are recorded
   separately. On failure, the order remains Pending, stock remains deducted,
   and the customer may retry without a fixed attempt limit.
6. Payment validity lasts 24 hours from successful order creation. Failures and
   retries do not reset or extend the deadline. Expiry automatically cancels
   the order, restores inventory exactly once, and creates an inventory
   transaction record. Expiry cancellation and payment success must be handled
   safely when concurrent.
7. Customers can view their own orders and their full order details. They may
   cancel only their own Pending orders. Admin, Manager, and Staff may cancel
   Pending and Processing orders with a mandatory reason. Completed orders
   cannot be cancelled through normal cancellation. Each successful
   cancellation restores deducted stock exactly once and creates an inventory
   transaction record. Cancellation does not change payment status or
   automatically trigger a refund.
8. Customers cannot directly modify products, quantities, or shipping address
   after order creation. They must cancel the original order and create a new
   order to change details. The new order is revalidated for stock and current
   prices and receives its own price and shipping address snapshots.

## 6. Inventory Rules

### Stock changes

- Order submission deducts inventory immediately after a successful
  submission; cart activity does not reserve inventory.
- Reject order submission when requested stock is unavailable.
- Stock In, Stock Out, and Stock Adjustment require a reason.
- Stock Adjustment uses an entered positive or negative adjustment quantity;
  the system calculates the resulting stock from the current stock.
- No order deduction, Stock Out, or Stock Adjustment may cause negative stock;
  reject any such operation.
- Payment failure leaves deducted inventory in place.
- Every successfully cancelled order restores its deducted inventory exactly
  once and creates an inventory transaction record, including customer
  cancellation of their own Pending order; Admin, Manager, or Staff
  cancellation of Pending or Processing orders; and automatic cancellation
  after payment expiry.
- Product archival does not clear its existing stock records.

### Stock quantity and inventory transaction types (Questions 39–40)

- Inventory quantities are managed through Inventory Transactions. Direct
  editing of stock quantities is not allowed; the system updates current stock
  through controlled inventory transaction operations.
- The MVP supports these Inventory Transaction types:
  - **Stock In** — manual operation.
  - **Stock Out** — manual operation.
  - **Stock Adjustment** — manual operation.
  - **Sales Deduction** — system-triggered operation associated with the
    relevant order.
  - **Cancellation Restoration** — system-triggered operation associated with
    the relevant order and cancellation operation. Restoration must not occur
    more than once for the same cancellation.

### Permissions

| Operation | Admin | Manager | Staff | Viewer | Customer |
|---|---|---|---|---|---|
| View Inventory | Yes | Yes | Yes | Yes | No |
| Stock In | Yes | Yes | Yes | No | No |
| Stock Out | Yes | Yes | Yes | No | No |
| Stock Adjustment | Yes | Yes | No | No | No |
| View Inventory Transaction History | Yes | Yes | Yes | Yes | No |
| Reversal Transaction | Yes | Yes | No | No | No |

### Inventory Management (Questions 41–45)

- Negative inventory is not allowed. Customer orders are rejected when
  available stock is insufficient; Stock Out is rejected if it exceeds
  current available stock; and Stock Adjustment is rejected if it would make
  stock negative. Backend validation is mandatory.
- Every Stock Adjustment, Stock In, and Stock Out must include a reason. A
  reason cannot be empty or contain only whitespace.

### Inventory Transactions (Questions 46, 49–50)

- Completed inventory transactions cannot be directly edited or deleted.
  Eligible manual Stock In, Stock Out, and Stock Adjustment transactions may
  be corrected only with a new Reversal Transaction, which applies the
  opposite inventory movement of the original and requires a correction reason.
- The eligible original transaction and its reversal must be associated, and
  the original record must be preserved. System-generated Sales Deduction and
  Cancellation Restoration transactions cannot be directly reversed; they are
  handled through their corresponding order business processes.
- Each eligible original manual transaction can be reversed only once. A
  Reversal Transaction cannot itself be reversed. Further corrections must use
  a new Stock In, Stock Out, or Stock Adjustment transaction. Duplicate
  reversals must be prevented.
- Every inventory transaction receives an automatically generated unique
  Reference Number. Users cannot modify it manually. A Reversal Transaction
  receives its own Reference Number and remains associated with the original
  transaction.

### Audit Trail (Questions 42, 45–46, 50)

- Stock Adjustment, Stock In, and Stock Out reasons are stored with their
  corresponding inventory transactions. Historical reasons must be preserved.
- A correction reason is mandatory for a Reversal Transaction. The original
  transaction and its reversal retain their association, and the original
  record is preserved.
- Inventory transaction Reference Numbers are unique and system-generated;
  reversal records have their own Reference Numbers linked to their originals.

## 7. Non-functional Requirements

### Confirmed

- Automatic expiry cancellation and payment success must be concurrency-safe.
- Inventory must not become negative, including during concurrent order
  submissions and other stock-changing operations.
- Backend validation must enforce product availability and stock at checkout,
  even if frontend restrictions are bypassed.
- Customer access must be restricted to the customer's own orders. Customers
  must not access internal management functions or inventory operations.
- Requiring reasons for Stock In, Stock Out, and Stock Adjustment supports an
  understandable audit trail for inventory changes.

No other non-functional targets (such as performance, availability, retention,
accessibility, or supported environments) have been confirmed.

## 8. Proposed Recommendations

These remain recommendations only and are not confirmed business requirements.

- Define explicit, atomic state transitions for order, payment, expiry, and
  cancellation operations to support the confirmed concurrency and
  one-time-restoration rules.
- Consider consistent inventory transaction fields, such as Previous Stock,
  New Stock, Adjustment Quantity, Reason, Performed By, and Timestamp. These
  fields were suggested for Stock Adjustment and are not confirmed requirements.
- Define the remaining role permissions for order management and any other
  functions not covered by the confirmed product and inventory permission
  matrices.
- Specify consistent timestamps for records beyond the confirmed use of order
  creation time as the 24-hour payment expiry reference.
- Add acceptance criteria for order submission, cancellation, payment retries,
  and expiry, including concurrent requests.

## 9. Open Questions and Unresolved Decisions

### Remaining business decisions

- What quantity limits and other cart or order-editing rules apply? Cart item
  quantity changes, item removal, and cart clearing are confirmed; quantity
  validation boundaries are unspecified. Post-creation direct editing is not
  allowed; changing details requires cancellation and a new order, subject to
  the cancellation rules.
- What internal delivery workflow details, if any, are needed beyond the
  confirmed order status conditions? Third-party courier integration and
  customer self-pickup are outside the confirmed MVP policy.

### Technical design considerations

- Define how a simulated payment attempt is triggered and recorded. The
  confirmed business outcomes are that successful payment sets Payment Status
  to Paid, leaves Order Status Pending, and requires Admin / Manager
  confirmation to begin processing; expiry and payment success follow Q76.
- Define any inventory transaction fields beyond the five confirmed types and
  their required order/cancellation associations. Additional fields remain
  unspecified; suggested adjustment fields remain recommendations.
- Define transaction completion handling and the format or generation
  convention for unique Reference Numbers. Their uniqueness and automatic
  generation are confirmed.
- Define whether Reversal Transaction reasons use the same non-empty and
  non-whitespace validation as Stock In, Stock Out, and Stock Adjustment
  reasons; reason length and format are unspecified.
- Define currency precision and rounding implementation for the confirmed
  currencies and fees.
- Define address validation formats or limits for the confirmed required
  fields.
- Define SKU format and generation convention. Automatic unique generation
  and role-based modification are confirmed.
- Define Product Image file formats, size limits, and storage approach.
- Define the implementation approach for unique names among Active Categories
  while allowing duplicate names among Archived Categories.
- Define technical targets and implementation details for performance,
  availability, audit retention, accessibility, and supported environments;
  no numerical non-functional targets are confirmed.
- Define privacy, account recovery, and session behavior for customer
  registration and login where needed for MVP workflows.

### Deferred / out of current MVP scope

- Customer support or exception workflows for changing a Processing or
  Completed order are not defined. Customers cannot directly modify submitted
  order details; changes use cancellation and a new order only where the
  confirmed cancellation rules allow it. No separate amendment workflow is
  confirmed.
- A future exchange-rate service, including its source and update frequency,
  is not part of the confirmed MVP. The MVP uses the confirmed country and
  currency mapping and does not perform automatic currency conversion.
- Password recovery, logout specifics, account deactivation, and account
  deletion are not specified as MVP requirements.
- Complete internal user/account administration is not specified as an MVP
  workflow; the confirmed role permissions apply to the functions documented
  in this requirements document.
- Additional Category attributes beyond the confirmed association, active-name
  uniqueness, and archive lifecycle rules are not established as MVP
  requirements.

## 10. Confirmed Supplementary Requirements (Questions 74–83)

### Q74 — Supported Country Scope

**Decision: Limited Country Support.**

StockFlow MVP supports a limited number of explicitly selected countries
rather than global country support.

### Q75 — Initial Supported Countries and Currency Mapping

The initial supported countries and default currencies are:

| Country | Default Currency |
|---|---|
| Malaysia | MYR |
| Singapore | SGD |
| United States | USD |

Each supported country has one default currency in the MVP.

### Q76 — Payment Success vs. 24-Hour Expiry

**Decision: Payment Success Wins Before Expiry.**

- If payment is confirmed successful before the 24-hour deadline, the order
  remains valid and Payment Status becomes `Paid`.
- Once the 24-hour deadline has been reached and expiry has taken effect,
  automatic cancellation takes priority.
- Expired orders cannot accept further payment attempts.

### Q77 — Payment Success and Order Status

**Decision: Manual Order Processing.**

- Successful payment updates Payment Status to `Paid`.
- Order Status remains `Pending`.
- Admin / Manager must manually confirm the order and move it to `Processing`.
- Payment success does not automatically change Order Status.

### Q78 — Fixed Shipping Fees

The confirmed fixed shipping fees are:

| Country | Currency | Shipping Fee |
|---|---|---:|
| Malaysia | MYR | 0.00 |
| Singapore | SGD | 5.00 |
| United States | USD | 10.00 |

- Shipping fee is charged once per order and is not calculated from product
  quantity or order value.
- The Shipping Fee Snapshot is saved when the order is created.
- Existing orders are unaffected by future shipping fee changes.
- These amounts are StockFlow MVP business rules, not real-world courier
  quotations.

### Q79 — Order Status Transition Conditions

The confirmed order transitions are:

`Pending → Processing → Completed`

- `Pending → Processing`: Payment Status must be `Paid`, and Admin / Manager
  must confirm that order processing is starting.
- `Processing → Completed`: Order processing and delivery must be completed,
  and Admin / Manager must confirm completion.
- Skipping a status is not allowed.
- A Completed order cannot return to Processing.

### Q80 — Inventory Reversal for System-Generated Transactions

**Decision: Restrict System-Generated Transactions.**

- `Sales Deduction` cannot be directly reversed.
- `Cancellation Restoration` cannot be directly reversed.
- These transactions must be handled through their corresponding order
  business processes.
- Order cancellation automatically generates the corresponding
  `Cancellation Restoration`.

### Q81 — Admin Cancellation Permission

**Decision: Admin Has Full Cancellation Permission.**

- Admin can cancel `Pending` and `Processing` orders.
- A cancellation reason is mandatory.
- The system automatically restores the corresponding inventory.
- `Completed` orders cannot be cancelled through the normal cancellation
  process.

### Q82 — Viewer Order Permissions

**Decision: Viewer Can View Orders.**

- Viewer can view all orders' basic information and order statuses.
- Viewer cannot create, cancel, or update orders.
- Viewer cannot view Customer Shipping Addresses.
- Order viewing does not automatically grant access to additional Customer
  Personal Information.

### Q83 — Cart Handling After Product or Category Archival

**Decision: Keep Cart Item, Block Checkout.**

- Archiving a Product or Category does not automatically remove related items
  from Customer Carts.
- Customers can still view those cart items.
- Checkout must revalidate Product and Category status.
- If a Product is Archived or its Category is Archived, Checkout is blocked.
- The Customer must remove the ineligible item before proceeding.

