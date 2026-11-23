# StockFlow Requirements

**Checkpoint:** Checkpoint 8 (Questions 1–83)

This document records confirmed decisions from Checkpoints 1, 2, 3, 4, 5, 6, 7, and 8. Items under **Proposed Recommendations** are suggestions only and are not approved requirements. Unresolved details and remaining decisions are listed under **Open Questions and Unresolved Decisions**.

## 1. Project Overview

StockFlow is a personal software development project to build an Inventory and Order Management System. It is intended to practice software development and AI-assisted development workflows and demonstrate skills relevant to junior backend and software engineering roles.

This document records 83 requirement decisions made across eight checkpoints. It does not specify the full application implementation or resolve the open questions listed below.

### Week 3 implementation status — 2026-11-23

This status does not alter the requirements below. Authentication and Customer
registration, role replacement and authorization for implemented resources,
Category and Product management, Product Price management, Customer catalogue
filtering and read-only Inventory availability are implemented. Their selected
test evidence and remaining verification gaps are recorded in
[IMPLEMENTATION_STATUS.md](./IMPLEMENTATION_STATUS.md).

Full Inventory Management, Cart, Checkout, Orders, Payments, fulfilment and
Shipping Address Management are not implemented. First Admin provisioning and
other account lifecycle work remain deferred; unspecified workflow details
remain blocked by open decisions. The React frontend and browser integration
are deferred to proposed Week 4 work.

### Task 2.7 implementation status (review snapshot)

This status is evidence about the reviewed implementation, not a change to the
confirmed business requirements. The Laravel backend and MySQL schema are
partially implemented; all 23 migrations were applied in the inspected
environment. Sanctum cookie-based session authentication, including Customer
registration, login, logout, and the current-user endpoint, is implemented.
RBAC authorization, customer isolation, business workflows, payment handling,
scheduler commands, and most application-level integrity rules remain future
work. At the time of this review, the confirmed optional Product
`image_reference` requirement was absent from the reviewed migration and live
schema; it was implemented by a later additive migration.
See [WEEK2_REVIEW.md](./WEEK2_REVIEW.md) for the review findings and Human
Review decisions.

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
product, inventory, and order permission rules below. Permissions outside the functions specified here are not fully defined. Viewer can view basic information and statuses for all orders, but cannot create, cancel, or update orders, view Customer Shipping Addresses, or access additional Customer Personal Information through order viewing.
- Confirmed role combinations: Admin + Manager is allowed; Staff + Viewer is
prohibited; Customer cannot be combined with any internal role. Other
multi-role combinations remain unspecified and are rejected until explicitly
approved.
- **Internal employee:** The general user category responsible for managing
products, inventory, and orders; permissions beyond the confirmed role
combinations and functions remain unspecified.

### Role Management

StockFlow uses Role-Based Access Control (RBAC) to control user access to
system features and data. The supported roles are Admin, Manager, Staff,
Viewer, and Customer.

#### Confirmed Requirements

- The canonical system-defined roles are Admin, Manager, Staff, Viewer, and
Customer. Role assignment must use these canonical roles only; the existence
of a row in the `roles` table does not by itself make it a valid role.
- Only an actor with valid Admin authorization may assign or replace another
user's roles. Manager, Staff, Viewer, and Customer may not do so. An Admin
may replace their own non-Admin roles only if the complete resulting role set
retains Admin; they cannot remove their own Admin role. Legacy Role
Correction must target another user.
- Role assignment and replacement must be enforced by the backend.
- Role assignment is complete role-set replacement. The submitted set is the
target user's complete final role set, and omitted roles are removed.
Additive assignment is not the default behavior.
- Single-role assignments are valid. Admin + Manager is an allowed
combination. Staff + Viewer and Customer + any internal role are prohibited.
Other multi-role combinations are unspecified and must be rejected until
explicitly approved. A set containing a prohibited combination remains
prohibited even if it also contains an otherwise allowed combination.
- An empty role set is permitted, subject to last-Admin protection. A user
with no roles cannot perform protected operations.
- Role changes must not leave the system with zero effective Admin users.
Only users with valid, approved role combinations that grant Admin count
toward this invariant. The condition must be enforced atomically, including
for concurrent role changes; a non-serialized count-then-update is
insufficient.
- Existing users with prohibited or not-explicitly-approved role combinations
must have no effective roles for protected operations until reviewed.
Preserve their User and role-assignment records until review; do not
automatically delete or rewrite them or grant protected permissions through
any role in an invalid combination. Public operations that do not require an
assigned role must not be blocked solely because of an invalid assignment.
- An authorized Admin may explicitly correct another user's prohibited or
not-explicitly-approved legacy role combination through complete role-set
replacement. The replacement must satisfy all approved canonical-role and
combination rules. Existing role assignments remain unchanged until that
replacement succeeds; validation or transaction failure must leave them
unchanged. A successful replacement corrects the legacy assignment, after
which the valid role set receives its approved Union grants. This does not
permit automatic cleanup or bypass authorization, ownership, field-visibility,
or Last-Admin protections.
- Customer registration automatically assigns the Customer role. Customers
cannot select or assign internal roles during registration.
- Role assignment does not grant permissions beyond those defined for the
assigned role.
- Existing authenticated sessions remain valid after role changes. Current
role assignments must be checked from the database on subsequent API requests,
not from a stale role snapshot in the session.
- The supported Role reference data is seeded idempotently; repeated seeding
must not create duplicate roles.
- Combined-role authorization uses Union semantics only for valid role
combinations. Invalid combinations provide no effective role grants for
protected operations. Role grants do not override resource ownership or field
visibility restrictions, and Not Specified is not an implicit permission
grant.

Role assignment and replacement are distinct from complete internal account
administration. Complete internal account provisioning, internal account
activation/deactivation, account deletion, password recovery, and other
account lifecycle workflows are outside the confirmed MVP requirements unless
separately approved.

#### Open Questions

- Detailed internal account provisioning and administration workflows.

## 3. Confirmed Functional Requirements

### Customer and order functions

- Unauthenticated Visitors may browse the public Product Catalogue without
  registering or logging in.
- Visitors may view Product List and Product Details. They may view Product
  Name, Description, Category, and Image Reference.
- Visitors are restricted to Active Products belonging to Active Categories.
  They must not see Archived or ineligible Products.
- Visitor Catalogue responses hide SKU, Selling Price, Cost Price, and all
  other internal-only fields. Visitors have no Account Country, so no currency
  may be derived or displayed to them. StockFlow must not introduce a default
  currency, geolocation-based currency selection, or currency conversion.

| Field | Visitor | Customer |
|---|---|---|
| SKU | Hidden | Hidden |
| Selling Price | Hidden | Account Country-derived currency only |
| Cost Price | Hidden | Hidden |

Visitors and Customers may view Product Name, Description, Category, and
Image Reference. Visitor and Customer Product Details are subject to the same
Active Product and Active Category eligibility restriction.
- Cart operations require authenticated Customer identity. Checkout requires
  authenticated Customer identity, and Customer order access is Own Only.
- Customers can register and log in before placing orders.
- Customers can browse active products, including products with zero stock.
- Customers can manage their shopping cart by changing item quantities,
removing individual items, and clearing the cart.
- A Customer may have multiple historical Carts but at most one Active Cart.
Successful Checkout removes only the Cart Items consumed by that Checkout and
keeps the Cart Active for reuse.
- Cart Item quantity must be a positive whole number; any upper quantity limit
remains unspecified.
- Failed Checkout preserves the Cart and its Cart Items. Replaying a successful
Checkout returns the original Order without clearing Cart Items again, including
items added to the Active Cart after that Order was created.
- Customers can place orders only when product availability and stock have
been validated by the backend.
- During checkout, the backend revalidates product availability, current stock,
current product prices, and both Product and Category status. Archiving a Product or Category does not automatically remove related cart items, and Customers can still view them. If a Product or its Category is Archived, Checkout is blocked until the Customer removes that cart item.
- If a cart item's price has changed, the customer must be notified of and
shown the updated price. Customer confirmation is required before proceeding; the customer may stop checkout instead.
- Customers can view all their own Pending, Processing, Completed, and
Cancelled orders, including item details, amounts, order status, and payment status. They must never access another customer's orders.
- Admin and Manager can view orders and update order statuses. Staff can view
orders but cannot update order statuses. Customers can view only their own orders and can cancel their own Pending orders under the confirmed cancellation rules. Viewer can view basic information and statuses for all orders, but cannot create, cancel, or update orders; cannot view Customer Shipping Addresses; and gains no additional Customer Personal Information through order viewing.
- Normal order status progression is Pending to Processing to Completed.
Statuses cannot be skipped; Pending cannot transition directly to Completed. Admin and Manager may move a Pending order to Processing only after its Payment Status is Paid and they confirm processing is starting. They may move a Processing order to Completed after processing and delivery are complete and they confirm completion. A Completed order cannot return to Processing. Cancelled is a separate terminal status. Cancellation permissions and restrictions are defined in the Cancellation rules below.
- Customers can cancel their own Pending orders and must provide a cancellation
reason.
- Admin, Manager, and Staff can cancel Pending and Processing orders and must
provide a cancellation reason.
- Customers may view Payment Attempts for their own Orders only. Admin,
Manager, and Staff may view Payment Attempts across Orders according to their
internal access. Viewer cannot view Payment Attempts. Customer responses may
include only the attempt identifier, method, status, applicable timestamps, and
failure reason; they must not expose credentials or internal diagnostic data.
- Customers cannot directly modify an order after successful creation,
including its products, quantities, or shipping address. To change order details, the original order must be cancelled and a new order created; the new order undergoes stock and current-price validation and receives its own price and shipping-address snapshots.
- Customers can register without a Shipping Address, browse products, and
manage a Cart without one. Before Checkout, they must have at least one valid saved Shipping Address and a designated Default Shipping Address.
- Customers can maintain multiple saved Shipping Addresses, designate one as
Default, and view, use, modify, or delete only their own addresses. Customers cannot share saved addresses with other accounts.
- The Default Shipping Address is preselected at Checkout. Customers may
select another eligible saved address. The selected address is preserved as an Order Shipping Address Snapshot; later address changes or deletion do not alter historical Order records. An Order's shipping address cannot be directly modified after creation.
- Customers can change their own Account Country after registration. The
system determines their default currency again from the updated country; Customers cannot choose currency manually. The updated currency applies to subsequent shopping and new Orders.
- Admin, Manager, and Staff can view an address only when associated with a
relevant Order and needed for order handling or delivery. They cannot freely browse all Customer Saved Addresses. Viewer does not automatically receive address access through Order viewing.
- Payment is simulated in the MVP; there is no real payment gateway or actual
money transfer. Customers can retry failed payments, and payment attempts are recorded separately.
- Payment statuses are Unpaid, Pending, Paid, and Failed, with meanings defined
in the Payment rules. Customers may retry failed payments without a fixed attempt limit during the original 24-hour validity period. Retries do not extend the deadline; payment cannot continue against an expired, automatically cancelled order.
- The 24-hour payment period begins at successful order creation. If payment
has not succeeded within that period, the order is automatically cancelled and
inventory is restored through Cancellation Restoration records. Each record
links to a specific Sales Deduction; an Order may have multiple such pairs.
- StockFlow uses internal order fulfillment. Internal employees manage the
delivery workflow. Admin and Manager update order statuses; Staff can view orders but cannot update statuses. Third-party courier integration and customer self-pickup are outside the confirmed MVP policy.

### Product functions

- Admin and Manager can view, create, update, archive, and reactivate products.
- Staff and Viewer can view products but cannot create, update, archive, or
reactivate them.
- Admin, Manager, Staff, and Viewer can view both Active and Archived Products
in Product List and Product Details.
- Product List is paginated with a default page size of 20 and a maximum page
size of 100. Default ordering is Product ID ascending. Search, filtering, and
custom sorting are not currently included.
- Customers can view active products. Archived products do not appear in the
customer-facing purchasable product list and cannot be used to create new orders.
- Products with zero stock remain visible to customers with an “Out of Stock”
status. Customers cannot order them. They can become purchasable again when replenished if they remain active.
- Products are archived or deactivated rather than permanently deleted.
Historical orders and inventory transaction records are preserved, and archiving does not automatically clear existing stock records.

| Operation | Admin | Manager | Staff | Viewer | Customer |
|---|---|---|---|---|---|
| View Products | Yes | Yes | Yes | Yes | Yes, active products |
| Create Products | Yes | Yes | No | No | No |
| Update Products | Yes | Yes | No | No | No |
| Archive Products | Yes | Yes | No | No | No |
| Reactivate Products | Yes | Yes | No | No | No |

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

### Product identification, categories, images, and cost data (Questions 31–38)

- SKU is required when creating a Product. Admin and Manager must provide it;
the system does not generate it automatically.
- SKU must be globally unique and is immutable after Product creation. Admin and
Manager cannot modify an existing Product's SKU.
- SKU uses `VARCHAR(64)` and uniqueness comparison is case-insensitive.
SKU format remains open beyond ASCII-only character content: no pattern such as
`SKU-001` is required. Leading and trailing whitespace must be trimmed.
SKU length must be from 1 through 64 characters, and comparison is
globally case-insensitive.
- Product Name is required, trimmed, and maximum 255 characters.
- Description is optional, nullable, and maximum 65,535 characters.
- An archived Product retains its SKU, and that SKU cannot be reassigned to
another Product.
- Each product belongs to exactly one category; a category can contain
multiple products. Admin and Manager can create, modify, and manage categories, including archiving and reactivating them.
- Active Category names are unique case-insensitively and accent-sensitively
after trimming leading and trailing whitespace. Archived names may be reused;
reactivation must reject a conflict.
- Products and Categories are Active by default.
- Categories are archived rather than permanently deleted. Existing products
retain their category association, and archived categories cannot be assigned to new products.
- A Product can have at most one image. Images are optional.
- `image_reference` is a nullable `VARCHAR(512)` Product attribute with a
Storage Key relative to the image storage root. Complete URLs and absolute
filesystem paths must not be stored. `null` means no image.
- The Product API accepts and returns `image_reference` strings but does not
handle image uploads. Upload, storage, and deletion are deferred independent
file-management work.
- Each Product may have zero or more independent Product Price Records, each
for one supported currency and containing both Selling Price and Cost Price in
the same currency. A Product may be created without a price record and may
remain Active. The `(product_id, currency_code)` pair is unique. Only Admin and
Manager can view or manage Cost Price; Staff, Viewer, and Customers cannot
access it. Cost Price is the current reference cost, not necessarily the cost
paid on a particular supplier invoice. FIFO, Weighted Average Cost, full
inventory valuation, and complete accounting/profit functionality are outside
the MVP.
- Selling Price and Cost Price use nonnegative `DECIMAL(12,2)` values; zero is
allowed.

### Product API lifecycle and HTTP contract

- Create, Update, Archive, and Reactivate use the common `data` success wrapper.
- Create returns `201`; Update, Archive, and Reactivate return `200`.
- Malformed and nonexistent Product IDs both return `404 NOT_FOUND`.
- Duplicate SKU returns `409 CONFLICT`.
- Validation failures and unknown request fields return
`422 VALIDATION_ERROR`.
- Create does not require a `Location` header.
- Archive changes lifecycle state only and is idempotent. It does not delete
the Product, Inventory records, or historical data. It accepts an empty body
and rejects unknown fields.
- Reactivate is idempotent and succeeds only while the associated Category is
Active. A reactivation conflict returns `409 CONFLICT`, leaves the Product
Archived, and accepts an empty body. Unknown fields return
`422 VALIDATION_ERROR`.

### Product catalogue and category rules (Questions 51–56)

- The Customer-facing Product Catalogue displays Product Name, Category,
Product Description when present, Product Image, Selling Price, and Stock Availability or Out of Stock status. SKU and Cost Price are not displayed to Customers. Existing rules for archived Products and zero-stock visibility continue to apply.
- Product Description is optional. Admin and Manager can enter or modify it;
a Product can be created without one, and the Catalogue may omit the Description section when it is absent.
- Duplicate Product Names are allowed. Product Name has no uniqueness
requirement; SKU remains the unique primary business identifier.
- Archiving a Category does not automatically archive associated Products.
Products retain their Active or Archived status and their association with the archived Category until explicitly reassigned. Archived Categories are not shown in the Customer-facing Catalogue. An Active Product associated with an Archived Category is also excluded from that Catalogue. Admin and Manager can reassign Products to another Active Category; Product and Category lifecycles remain independent.
- Category Names must be unique among Active Categories. Archived Categories
are excluded from this uniqueness check, so an archived name may be reused by a new Active Category. Before an Archived Category is reactivated, the system checks for an Active Category with the same name and rejects reactivation until the conflict is resolved.
- A Product can be reactivated only when associated with an Active Category.
If its Category is Archived, Admin or Manager must reassign the Product to an Active Category before reactivating it. The system does not automatically reactivate the Category.

### Inventory functions

- Admin, Manager, and Staff can view inventory, perform Stock In and Stock Out,
and view inventory transaction history. Admin and Manager can perform Stock Adjustment. Viewer can view inventory and its transaction history but cannot change stock. Customer has no access to internal inventory operations or inventory transaction history.
- Stock In, Stock Out, and Stock Adjustment require a reason.
- Users with Stock Adjustment permission enter a positive or negative
adjustment quantity; the system calculates the resulting stock from the existing stock and the adjustment quantity.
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
checkout; if it changed, the customer must confirm the updated price before proceeding or may stop checkout.
- The order stores the confirmed current product unit price as a snapshot.
Later product price changes do not change historical orders.
- Product Price Records store current Selling Prices. A change affects future
orders only; existing orders retain the price captured when they were created.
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
orders retain their original shipping fee and currency if current fees change. These are MVP pricing values, not actual courier quotations.
- Discounts, coupons, and taxes are not currently included.

### Currency and pricing rules (Questions 57–60)

- StockFlow supports multiple currencies; it is not restricted to one currency.
Each Product may have zero or more Product Price Records, each containing both
Selling Price and Cost Price for one currency. The supported currencies are
MYR, SGD, and USD; a Product need not have a record for every currency and may
have none. Order Item Price Snapshot and Shipping Fee also have an explicitly
identifiable currency.
- Historical Orders retain their original order currency. Changes to current
Product pricing or currency settings do not alter historical Order records.
- Each Order uses a single currency. Products in the same Cart must use the
same currency before Checkout. If currencies differ, Checkout is blocked and the Customer is informed that the Cart currencies are inconsistent.
- Order Item Price Snapshots and the Shipping Fee use the Order's currency.
Mixed-currency Orders and automatic currency conversion during Checkout are not supported in the MVP.
- Currency assignment is system-assigned. Customers do not select currency in
the Product Catalogue or Checkout. The system determines and consistently applies the Customer's default currency throughout shopping and ordering.
- The Customer Account Country is the basis for the default currency, using a
Country-to-Currency mapping. The currently supported countries each have one
default currency; do not assume every Country has only one possible currency in
general.
- Account Country is stored as nullable `CHAR(2)` ISO alpha-2. Saved Address
and Order Address Snapshot country values use `CHAR(2)` ISO alpha-2; Currency
codes use `CHAR(3)`. Whether API inputs use country names or alpha-2 codes
remains undecided.
- A Customer Catalogue displays a Product only if the Product and its Category
are Active and the Product has a complete Product Price Record matching the
Customer's default currency. A Product without a matching currency record is
hidden. There is no fallback price or currency conversion.
- Public Visitor Catalogue responses use the same Active Product and Active
  Category eligibility scope, but do not require a Product Price or expose
  Selling Price. Visitors see Product Name, Description, Category, and Image
  Reference only. SKU, Selling Price, Cost Price, and other internal-only fields
  remain hidden.
- Visitor is not a database role and must not be added to RoleSeeder,
  RoleSetRules, or RoleAbilityMap.
- Only Admin and Manager can view or manage Cost Price; Staff, Viewer, and
Customers cannot access it.

### Product Price Version and Checkout Confirmation

- Each Product Price Record has its own `price_version`, initially `1`.
- Product Price Selling Price and Cost Price must be nonnegative; zero is
valid. Monetary values use `DECIMAL(12,2)`.
- Each Product/Currency combination with a current price has exactly one
current Product Price Record, updated in place when its values change. A
Product need not have a record for every supported currency. No separate Price
History entity or table is introduced in the MVP.
- Every actual Selling Price change increments that record's `price_version`
by exactly one, including changing the price back to a previously used value.
Cost Price changes and other Product Price field changes do not increment it.
Changes to one currency record do not affect other currency records.
- The backend returns the current version with relevant Customer Cart/price
information. Checkout submits the version the Customer saw and compares it with
the current database version.
- If the version differs, Checkout returns HTTP `409 PRICE_CHANGED` with the
latest price and version. This is a completed business rejection bound
permanently to the original request and key. After reviewing the updated
price, the Customer must submit the changed-price request with a new
Idempotency Key. The backend always reads the authoritative amount from the
database and never trusts a client-submitted price amount.
- Checkout revalidates version and current price using a concurrency-safe
strategy. Price changes and their version increments are atomic; exact lock
ordering remains open.
- Cart Items are purchase intent, not permanent price snapshots. A successfully
created Order Item retains the actual purchased `unit_price_snapshot` and
currency; later Product Price updates do not alter it. No price-version
snapshot or separate price-confirmation token is required.
- Each Order Item preserves the Product SKU at purchase in required
`sku_snapshot VARCHAR(64)`, without changing customer-facing SKU visibility.

#### Checkout Idempotency and Same Intent

- Each Customer-scoped Idempotency Key is bound to a Checkout Intent
Fingerprint based on canonical serialization of request-affecting inputs.
Exactly which fields are included remains open.
- The fingerprint is produced by canonical serialization followed by SHA-256.
Equivalent JSON objects with different key ordering produce the same
fingerprint. The exact canonical field set and response-storage design remain
open. The key is stored as `VARCHAR(128) NOT NULL`, the fingerprint as
`BINARY(32)`, and records are retained permanently for the MVP.
- For the same Customer, the same Key and same Request return the original
processing result; the same Key with a different Request is rejected. A
different Key is an independent request. Concurrent requests using the same
Key wait for the first request to complete and then receive its result.
- `409 PRICE_CHANGED` permanently binds the old Key to the original request.
The changed-price request must use a new Key. Business rejections are completed
results and are replayed; temporary system faults are not completed results
and may be retried with the same Key and fingerprint.
- Successful Checkout associates the idempotency record with the resulting
Order. Replaying a completed successful request returns that Order without
repeating Checkout effects or clearing later Cart Items. These lifecycle rules
do not approve response columns, status columns, or other schema fields.
#### Account Country changes (Questions 61–64)

- **Q61 — Customer Country Modification:** Customers may change their Account
Country after registration. The system determines their default currency again using the updated Country-to- Currency mapping; the Customer does not select it manually. The changed currency applies to subsequent shopping and new Orders.
- **Q62 — Existing Cart After Currency Change:** If the assigned default
currency changes after an Account Country change, the system clears the existing Cart, does not convert its item prices, and notifies the Customer that the Cart was cleared due to the currency change. The Customer may browse the Catalogue and add Products to a new Cart.
- **Q63 — Country Change and Existing Orders:** Country changes do not modify
or automatically cancel existing Orders. Existing Order currency, amounts, Order Item Price Snapshots, Shipping Fee snapshots, and Shipping Address Snapshots remain unchanged. Subsequent new Orders use the updated default currency.
- **Q64 — Country Change and Account Address:** Changing Account Country does
not change the Customer's Default Shipping Address. Account Country and Shipping Address Country are separate. If the saved address no longer matches the Account Country, it is not eligible for Checkout until updated. Customers must update their Shipping Address themselves if their actual delivery destination changes.
- Customers may change Account Country using `PATCH /api/me/account-country`
with request `{ "country": "Singapore" }` (using any supported country). The
backend locks the Customer User, updates Account
Country and derives default currency in one transaction. Only if default
currency changes does the transaction clear Active Cart Items. The Customer is
notified after commit. Existing Orders and snapshots remain unchanged; the
Default Shipping Address is not automatically modified and no FX conversion
occurs.
- The example country name is illustrative only and does not approve the API
input representation. Stored Account Country remains ISO alpha-2 `CHAR(2)`.

### Shipping destination and address rules (Questions 65–73)

- **Q65 — Shipping Destination Restrictions:** MVP shipping is limited to
addresses in the same Country as the Customer's current Account Country. Customers may use different addresses within that Country; cross-country shipping is not supported. A previously saved address that does not match the current Account Country is ineligible for Checkout until updated. Existing Orders and their address snapshots are unaffected.
- **Q66 — Shipping Address Management:** Customers may save multiple Shipping
Addresses and designate one saved address as the Default. Checkout preselects the Default, and Customers may select another eligible saved address. A selected address is saved as an Order Shipping Address Snapshot. Later modification or deletion of a saved address does not change historical Order address records.
- **Q67 — Default Shipping Address Deletion:** A Customer must designate
another saved address as Default before deleting the current Default. The system does not automatically select a replacement. If only one saved address exists, the Customer must add and designate another address before deleting the existing one.
- **Q68 — Minimum Shipping Address Requirement:** A Shipping Address is
required before Checkout, not during registration. Customers may browse Products and manage a Cart without one. Checkout requires at least one valid saved address and a designated Default; if none is available, Checkout is blocked and the Customer is prompted to add or update an address.
- Checkout always requires at least one valid Saved Address and a valid
designated Default Address, even when the Customer selects another eligible
Saved Address. Checkout preselects the Default. If the Default Address country
does not match Account Country, Checkout is blocked until the Default is
corrected or replaced. Deleting the current Default requires another valid
Default to be designated first.
- **Q69 — Shipping Address Required Fields:** Each saved Shipping Address
requires Recipient Full Name, Contact Phone Number, Address Line 1, City / Town, State / Province, Postal Code, and Country. Address Line 2 is optional.
- **Q70 — Shipping Address Contact Phone:** Each Shipping Address has its own
required Contact Phone Number. Different saved addresses may have different
contact numbers. The selected address Contact Phone is part of the Order
Shipping Address Snapshot; later changes to the saved address do not alter
historical Order records. Whether a separate Customer Account Phone Number is
a requirement remains an Open Decision; no account-level phone field is
approved by this rule.
- **Q71 — Shipping Address Ownership and Sharing:** Saved Shipping Addresses
belong exclusively to the Customer who created them. Customers can view, use, modify, and delete only their own saved addresses. Addresses cannot be shared between Customer accounts, even when two Customers use the same physical location.
- **Q72 — Internal Access to Customer Shipping Addresses:** Admin, Manager,
and Staff may access Shipping Address information only when it is associated with a relevant Order and required for order handling or delivery. They cannot freely browse all Customer Saved Addresses. Customer Saved Addresses and Order Shipping Address Snapshots are separate. Viewer does not automatically receive Shipping Address access based on Order viewing permissions.
- **Q73 — Customer Saved Address Management by Admin / Manager:**
Admin and Manager may view Customer Saved Addresses only through relevant Orders. They cannot directly browse, create, modify, or delete Customer Saved Addresses. Customers remain responsible for managing their own saved addresses.

Staff access to fulfilment details is limited to
`GET /api/staff/orders/{orderId}/fulfilment`. The response contains only Order
ID and relevant status, recipient name and phone, shipping address, and necessary
Order Items. Address data comes from the immutable Order Address Snapshot. It
excludes Customer Account Profile, Account Country, Email, and the Customer's
Saved Address list. Admin and Manager may access address information through
relevant Orders. Viewer is denied this Fulfilment View, even if the Order ID is
known. This grants no Saved Address management or general browsing permission to
Staff.

### Product availability and archival

- Only active products may be purchased.
- Archived products are excluded from the customer-facing purchasable list and
cannot be used to create new orders.
- Archiving a Product or Category does not automatically remove related items
from Customer Carts. Customers can still view those items. Checkout must revalidate both Product and Category status; if either is Archived, Checkout is blocked until the Customer removes the ineligible item.
- Zero-stock products remain visible and are marked Out of Stock; they cannot
be ordered until replenished, provided they remain active.
- Archiving a product preserves its historical orders, inventory transaction
records, and existing stock records. Archiving does not automatically clear stock.

### Inventory operations and permissions

- Stock In, Stock Out, and Stock Adjustment require a reason to support an
understandable audit trail for inventory changes.
- A Stock Adjustment is entered as a positive or negative quantity, and the
resulting quantity is calculated from existing stock plus the adjustment.
- Reject any order deduction, Stock Out, or Stock Adjustment that would result
in negative stock.
- A failed payment does not automatically cancel an order. The order remains
Pending and its inventory remains deducted.
- Expiry cancellation restores inventory through Cancellation Restoration
records. Each Sales Deduction may have at most one corresponding Restoration,
linked to that deduction; an Order may have multiple such pairs. Restoration
processing is idempotent and must not duplicate a Sales Deduction's restoration.

### Cancellation

- Customers can cancel only their own Pending orders.
- Admin, Manager, and Staff can cancel Pending and Processing orders and must
provide a reason.
- A Cancelled order cannot be cancelled again.
- Completed orders cannot be cancelled through normal cancellation.
- For each Sales Deduction, a successful cancellation creates at most one
corresponding Cancellation Restoration linked to that deduction; an Order may
have multiple such pairs. Restoration processing is idempotent. This applies to
customer cancellation of their own Pending orders, Admin, Manager, or Staff
cancellation of Pending or Processing orders, and automatic cancellation after
payment expiry.
- Cancelling an order does not automatically change its Payment Status and
does not automatically trigger a refund. A Paid status remains Paid after cancellation; an Unpaid status remains unchanged. Payment and order statuses are independent.

### Order status

- The normal order status progression is Pending → Processing → Completed.
- An order cannot skip a status; Pending cannot transition directly to
Completed.
- Pending → Processing requires Payment Status `Paid` and Admin / Manager
confirmation that processing is starting. Processing → Completed requires processing and delivery to be complete and Admin / Manager confirmation of completion. A Completed order cannot return to Processing.
- Admin and Manager must follow these conditions when updating order statuses.
- Cancelled is a separate terminal status. Existing cancellation permissions
and restrictions apply, and Completed orders cannot be cancelled through normal cancellation.

### Order changes and shipping address

- Customers cannot directly modify products, quantities, or shipping address
after successful order creation.
- A customer who needs order details changed must cancel the original order and
create a new one. The new order must be revalidated for stock and current prices and stores its own price and shipping-address snapshots.
- The Customer's designated Default Shipping Address is preselected at
Checkout, and another eligible saved address may be selected. The chosen address is associated with the Order as a snapshot and cannot be directly changed after Order creation. Later saved-address changes do not change historical Order addresses.

### Payment

- Payment status is separate from order status.
- The confirmed payment statuses are:
  - **Unpaid:** Payment has not been successfully completed.
  - **Pending:** A payment attempt is being processed.
  - **Paid:** Payment was successful.
  - **Failed:** A payment attempt failed.
- Customers can retry failed payments, and payment attempts are recorded
separately. There is no fixed retry attempt limit, but retries must occur within the original order payment validity period.
- Each Order may have at most one Pending Payment Attempt. Creating an attempt
must check eligibility and existing attempts transactionally. A Pending
attempt with `success_confirmed_at` still blocks another. Failed attempts may
be retried without a fixed count while the Order remains eligible within its
original payment period. Payment Failure cannot mark an attempt Failed after
its success marker is persisted. Exact lock ordering remains open.
- A Payment Attempt stores a required `method VARCHAR(32)` and
`idempotency_key VARCHAR(128)`. Keys are compared case-sensitively and unique
within their Order. Do not infer allowed Method Code values.
- Payment Success uses two transactions. Phase 1 validates
eligibility/deadline, stores server-generated `success_confirmed_at`, and
commits. Phase 2 separately finalizes the attempt as Paid and updates aggregate
Order Payment Status. If Phase 2 fails, the success marker remains, the attempt
is not marked Failed, and HTTP `202 Accepted` indicates finalization is
incomplete. A later recovery completes Phase 2 without simulating success
again. Exact lock ordering remains open.
- The 24-hour payment validity period starts at successful order creation and
uses the original order creation timestamp. Failures and retries do not reset or extend the deadline.
- If payment has not succeeded within 24 hours, the order is automatically
cancelled. The customer cannot continue payment attempts against that order.
- Order cancellation alone does not change aggregate Payment Status or issue a refund. Payment Expiry separately changes remaining Pending Payment Attempts to Failed and updates aggregate Order Payment Status in the same transaction; any resulting aggregate change follows from those attempt transitions. A successful Paid outcome remains Paid, and an Order with no attempts remains Unpaid.
- Expiry cancellation creates at most one Cancellation Restoration for each
Sales Deduction, linked to that deduction; an Order may have multiple such
pairs. Restoration processing is idempotent. Expiry cancellation and payment
success must be concurrency-safe.
### Payment Finalization Recovery and Expiry (Planned Work)

- Payment Finalization Recovery and Payment Expiry automation are planned
application work. Command/queue mechanism, cadence, batching, and scheduler
operations are not yet decided; queue infrastructure is not a confirmed
requirement.
- Finalization Recovery must retry the same idempotent Phase 2 process without
re-simulating success. Temporary failures leave the success marker intact for
retry. Persistent invariant failures must retain the successful event and be
surfaced to operators; alerting and retry policy details remain open.
- Payment Expiry processes Orders past their original 24-hour deadline that
are eligible for expiry. If a valid success marker exists strictly before the
deadline, the Order is not expired and Recovery completes finalization. A marker
at or after the deadline does not qualify. Otherwise the Order is automatically
cancelled, remaining Pending attempts become Failed with
`failure_reason = order_expired`, stock is restored, and Cancellation Restoration
records are created. These expiry cancellation changes occur in one transaction
and can be retried. Exact lock ordering and concurrency controls remain open.

## 5. Order and Payment Lifecycle

This summary captures confirmed behavior. Some operational details remain open.

1. A customer adds products to a cart and may change quantities, remove items,
or clear the cart. Cart activity does not reserve stock or lock prices.
2. At checkout, the backend checks that products are active and available,
revalidates Product and Category status, stock, and current prices, and rejects insufficient stock. Archiving a Product or Category does not automatically remove related cart items, and Customers can still view them. If a Product or its Category is Archived, Checkout is blocked until the Customer removes that item. If a cart price changed, the customer sees the new price and must confirm it to continue. The customer may stop checkout.
3. On successful order submission, stock is deducted immediately. The order
stores the confirmed current unit price for each item and the shipping fee at order creation. Subtotal is quantity times unit price; total is subtotal plus shipping. Checkout preselects the Customer's designated Default Shipping Address and allows another eligible saved address; the selected address is snapshotted on the Order.
4. The normal order status progression is Pending → Processing → Completed.
Pending → Processing requires Payment Status `Paid` and Admin / Manager confirmation that processing is starting. Processing → Completed requires processing and delivery to be complete and Admin / Manager confirmation of completion. Statuses cannot be skipped, and Completed cannot return to Processing. Cancelled is a separate terminal status. Admin and Manager can view orders and update statuses along these conditions; Staff can view but cannot update statuses. Viewer can view basic order information and statuses for all orders, but cannot create, cancel, or update orders or view Customer Shipping Addresses and additional Customer Personal Information through order viewing.
5. Payment is simulated and tracked separately from order status. The confirmed
payment statuses are Unpaid, Pending, Paid, and Failed. Attempts are recorded separately. On failure, the order remains Pending, stock remains deducted, and the customer may retry without a fixed attempt limit.
6. Payment validity lasts 24 hours from successful order creation. Failures and
retries do not reset or extend the deadline. Expiry automatically cancels the
order. For each Sales Deduction, cancellation creates at most one corresponding
Cancellation Restoration linked to that deduction; an Order may have multiple
such pairs. Restoration is idempotent, including on expiry retries. Expiry
cancellation and payment success must be handled safely when concurrent.
7. Customers can view their own orders and their full order details. They may
cancel only their own Pending orders. Admin, Manager, and Staff may cancel
Pending and Processing orders with a mandatory reason. Completed orders cannot
be cancelled through normal cancellation. Each Sales Deduction is restored by
at most one corresponding Cancellation Restoration linked to that deduction;
an Order may have multiple such pairs. Restoration is idempotent and must not
duplicate a Sales Deduction's restoration. Cancellation does not change payment
status or automatically trigger a refund.
8. Customers cannot directly modify products, quantities, or shipping address
after order creation. They must cancel the original order and create a new order to change details. The new order is revalidated for stock and current prices and receives its own price and shipping address snapshots.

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
- For each Sales Deduction, a successful cancellation creates at most one
corresponding Cancellation Restoration linked to that deduction; an Order may
have multiple such pairs. Restoration processing is idempotent. This includes
customer cancellation of their own Pending order; Admin, Manager, or Staff
cancellation of Pending or Processing orders; and automatic cancellation after
payment expiry.
- Product archival does not clear its existing stock records.

### Stock quantity and inventory transaction types (Questions 39–40)

- Inventory quantities are managed through Inventory Transactions. Direct
editing of stock quantities is not allowed; the system updates current stock through controlled inventory transaction operations.
- The MVP supports these Inventory Transaction types:
  - **Stock In** — manual operation.
  - **Stock Out** — manual operation.
  - **Stock Adjustment** — manual operation.
  - **Sales Deduction** — system-triggered operation associated with the
    relevant order.
  - **Cancellation Restoration** — system-triggered operation associated with
    the relevant Order and cancellation operation. Each Restoration references
    its specific Sales Deduction; each Sales Deduction can have at most one
    corresponding Restoration, while an Order may have multiple such pairs.
- Stored transaction quantity is always greater than zero and
`movement_direction` is `IN` or `OUT`. Stock In = IN; Stock Out = OUT; Sales
Deduction = OUT; Cancellation Restoration = IN; Stock Adjustment may be IN or
OUT. Adjustment input may be positive or negative; the backend stores a
positive quantity and corresponding direction. Zero adjustment is rejected.
IN increases stock and OUT decreases stock. Database constraints enforce
positive quantity and valid direction; the backend validates allowed
transaction-type/direction combinations. Stored quantities are whole units;
their approved physical type is documented in Database Design.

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
available stock is insufficient; Stock Out is rejected if it exceeds current available stock; and Stock Adjustment is rejected if it would make stock negative. Backend validation is mandatory.
- Every Stock Adjustment, Stock In, and Stock Out must include a reason. A
reason cannot be empty or contain only whitespace.

### Inventory Transactions (Questions 46, 49–50)

- Completed inventory transactions cannot be directly edited or deleted.
Eligible manual Stock In, Stock Out, and Stock Adjustment transactions may be corrected only with a new Reversal Transaction, which applies the opposite inventory movement of the original and requires a correction reason.
- The eligible original transaction and its reversal must be associated, and
the original record must be preserved. System-generated Sales Deduction and Cancellation Restoration transactions cannot be directly reversed; they are handled through their corresponding order business processes.
- Each eligible original manual transaction can be reversed only once. A
Reversal Transaction cannot itself be reversed. Further corrections must use a new Stock In, Stock Out, or Stock Adjustment transaction. Duplicate reversals must be prevented.
- Every inventory transaction receives an automatically generated, globally
unique and immutable Reference Number in the format
`INV-YYYYMMDD-NNNNNN`. A Reversal Transaction receives its own Reference Number
and remains associated with the original transaction.
- A Reversal is not a sixth transaction type: it retains the original
transaction type and links to the original through
`reversal_of_transaction_id`. Its quantity equals the original quantity and its
direction is opposite. A correction reason is mandatory. Original transactions
are immutable. A reversal that would cause negative inventory is rejected.
Database uniqueness prevents multiple reversals; the backend validates
eligibility and business rules.
- Sales Deduction is created only through successful Checkout; Cancellation
Restoration only through successful Order Cancellation. Employees cannot
manually create, modify, delete, or reverse these system-generated transactions.
Checkout/Cancellation atomically update stock, create transaction records, and
update the relevant Order. Each Restoration links to its specific Sales
Deduction through nullable unique `restores_transaction_id`; one Sales
Deduction can have at most one Restoration, while multiple deduction/restoration
pairs may exist for one Order. Restoration processing is idempotent and
prevents duplicate Restoration of any Sales Deduction.

### Audit Trail (Questions 42, 45–46, 50)

- Stock Adjustment, Stock In, and Stock Out reasons are stored with their
corresponding inventory transactions. Historical reasons must be preserved.
- A correction reason is mandatory for a Reversal Transaction. The original
transaction and its reversal retain their association, and the original record is preserved.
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

No other non-functional targets (such as performance, availability, retention, accessibility, or supported environments) have been confirmed.

## 8. Proposed Recommendations

These remain recommendations only and are not confirmed business requirements.

- Consider consistent inventory transaction fields, such as Previous Stock,
New Stock, Adjustment Quantity, Reason, Performed By, and Timestamp. These fields were suggested for Stock Adjustment and are not confirmed requirements.
- Define the remaining role permissions for order management and any other
functions not covered by the confirmed product and inventory permission matrices.
- Specify consistent timestamps for records beyond the confirmed use of order
creation time as the 24-hour payment expiry reference.
- Add acceptance criteria for order submission, cancellation, payment retries,
and expiry, including concurrent requests.

## 9. Open Questions and Unresolved Decisions

### Remaining business decisions

- What quantity limits and other cart or order-editing rules apply? Cart item
quantity changes, item removal, and cart clearing are confirmed; quantity validation boundaries are unspecified. Post-creation direct editing is not allowed; changing details requires cancellation and a new order, subject to the cancellation rules.
- What internal delivery workflow details, if any, are needed beyond the
confirmed order status conditions? Third-party courier integration and customer self-pickup are outside the confirmed MVP policy.

### Technical design considerations

- Define how a simulated payment attempt is triggered and recorded. The
confirmed business outcomes are that successful payment sets Payment Status to Paid, leaves Order Status Pending, and requires Admin / Manager confirmation to begin processing; expiry and payment success follow Q76.
- Define any inventory transaction fields beyond the five confirmed types and
their required order/cancellation associations. `idempotency_key VARCHAR(128)`
(globally unique when non-NULL), nullable `reason VARCHAR(500)`, and UTC
`created_at DATETIME(6)` with no `updated_at` are approved; other fields,
including historical inventory-cost representation, remain unspecified.
- Define any additional transaction completion handling. Reference Number
format, uniqueness, immutability, and automatic generation are confirmed; the
generation mechanism must be concurrency-safe and must not use `COUNT(*) + 1`.
- Define whether Reversal Transaction reasons use the same non-empty and
non-whitespace validation as Stock In, Stock Out, and Stock Adjustment reasons; reason length and format are unspecified.
- Define any presentation or serialization rules beyond the approved exact
decimal arithmetic and `DECIMAL(12,2)` monetary representation.
- Define address validation formats or limits for the confirmed required
fields.
- No SKU naming pattern is approved. The confirmed ASCII-only, trimmed,
1–64-character validation and global case-insensitive uniqueness remain in
force. SKU is manually supplied and is not generated or modifiable afterward.
- Define Product Image file formats, size limits, and storage approach.
- Define technical targets and implementation details for performance,
availability, audit retention, accessibility, and supported environments; no numerical non-functional targets are confirmed.
- Define any additional privacy/session behavior beyond approved Sanctum cookie
authentication, and account recovery requirements where needed for MVP
workflows.
- Exact Checkout Idempotency fingerprint field set and response-storage schema
remain unresolved. Exact lock ordering is also open. Canonical serialization
followed by SHA-256, same-key replay/rejection behavior, concurrent same-key
waiting, completed business-rejection replay, temporary-system-fault retry
behavior, and permanent MVP retention are confirmed.

### Deferred / out of current MVP scope

- Customer support or exception workflows for changing a Processing or
Completed order are not defined. Customers cannot directly modify submitted order details; changes use cancellation and a new order only where the confirmed cancellation rules allow it. No separate amendment workflow is confirmed.
- A future exchange-rate service, including its source and update frequency,
is not part of the confirmed MVP. The MVP uses the confirmed country and currency mapping and does not perform automatic currency conversion.
- Password recovery, logout specifics, account deactivation, and account
deletion are not specified as MVP requirements.
- Complete internal user/account administration is not specified as an MVP
workflow; the confirmed role permissions apply to the functions documented in this requirements document.
- Additional Category attributes beyond the confirmed association, active-name
uniqueness, and archive lifecycle rules are not established as MVP requirements.

## 10. Confirmed Supplementary Requirements (Questions 74–83)

### Q74 — Supported Country Scope

**Decision: Limited Country Support.**

StockFlow MVP supports a limited number of explicitly selected countries rather than global country support.

### Q75 — Initial Supported Countries and Currency Mapping

The initial supported countries and default currencies are:

| Country | Default Currency |
|---|---|
| Malaysia | MYR |
| Singapore | SGD |
| United States | USD |

Each supported country has one default currency in the MVP.
Account Country and address country storage use `CHAR(2)` ISO alpha-2;
currency codes use `CHAR(3)`. Country API input representation remains open.
Role and Currency reference data must be seeded idempotently.

### Q76 — Payment Success vs. 24-Hour Expiry

**Decision: Payment Success Wins Before Expiry.**

- If payment is confirmed successful before the 24-hour deadline, the order
remains valid and Payment Status becomes `Paid`.
- A success at or after the deadline does not qualify; equality does not win.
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
- The system creates at most one Cancellation Restoration for each Sales
Deduction, linked to that deduction; an Order may have multiple such pairs.
Restoration processing is idempotent.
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
