# StockFlow Module Breakdown

**Status:** Approved conceptual architecture baseline
**Scope:** Logical module responsibilities and ownership; no application or persistence implementation is specified here.

This document uses [REQUIREMENTS.md](./REQUIREMENTS.md) as the authority for confirmed business behavior. API details and persistence techniques appearing in [SYSTEM_DESIGN.md](./SYSTEM_DESIGN.md) and [DATABASE_DESIGN.md](./DATABASE_DESIGN.md) remain draft unless separately approved.

## 1. Module Responsibility Matrix

### 1.1 Identity & Access

- **Purpose:** Represent user identity and role context used by customer and internal workflows.
- **Responsibilities and owned rules:** Customer registration assigns Customer rather than an internally selected role; confirmed role-combination constraints; account identity and role assignments; account country and its default-currency context. Admin alone is authorized to assign or replace user roles, enforced by the backend.
- **Data owned:** User identity/profile, role assignments, Customer Account Country and the system's account-to-currency context.
- **Information/operations exposed:** Authenticated actor and applicable role/account context; Customer account-country updates and role assignment/replacement by Admin only. Role assignment grants no permissions beyond those defined for the assigned role.
- **Dependencies:** Other modules may consume actor identity and role/country context; Identity & Access does not own their business rules.
- **Must not control:** Product, Inventory, Cart, Order, Payment Attempt, or saved-address lifecycle and state.
- **Security boundary:** Registration automatically assigns Customer and cannot select an internal role. Only Admin may assign or replace user roles; Manager, Staff, Viewer, and Customer may not. Customers cannot be combined with internal roles; Admin + Manager is permitted; Staff + Viewer is prohibited. Other role combinations remain unspecified and are Open Questions; no additional combinations are inferred or approved. How role changes affect existing sessions, whether Admin may replace their own role, and protection of the last remaining Admin remain Open Questions. Authentication/session mechanism, complete internal account provisioning, and account lifecycle administration remain open/deferred. No further internal account-management permissions are implied.

### 1.2 Product & Category

- **Purpose:** Own catalogue information, category associations, SKU, and currency-specific price records.
- **Responsibilities and owned rules:** Product/Category lifecycle; SKU uniqueness; product-category association; price records and `price_version`; authoritative current Selling Price; role- and currency-filtered product/price visibility.
- **Data owned:** Products, Categories, SKU, Product Price records containing Selling Price and Cost Price, and price versions.
- **Information/operations exposed:** Eligible product/category details, authoritative current prices and observed versions, lifecycle checks, and catalogue information. Catalogue presentation may combine Product & Category information with Inventory availability information.
- **Dependencies:** Identity & Access for actor/country context; Inventory availability information may be composed for catalogue presentation through an explicit Inventory-owned interface or query contract. Checkout requests product/price validation from this owner.
- **Must not control:** Stock balances or inventory transactions; Order creation or snapshots; Cart state; shipping addresses; Payment Attempts. It must not change stock while editing product data.
- **Security boundary:** Admin/Manager manage products, categories, and prices and may view Cost Price. Staff/Viewer may view Selling Price but not Cost Price, subject to API authorization. Customers see only active eligible catalogue entries and the Product Price record matching their Account Country-derived default currency; they never see other currency records, Cost Price, or SKU. Zero-stock active products remain visible as Out of Stock.

Product & Category must not directly access or modify Inventory's internal persistence. Any cross-module information access, including catalogue availability composition, follows an explicit interface or query contract owned by the module that provides the information. This is a conceptual boundary; it does not prescribe a Laravel implementation mechanism.

### 1.3 Inventory

- **Purpose:** Own stock balances and the authoritative record of stock movements.
- **Responsibilities and owned rules:** Stock In, Stock Out, Stock Adjustment, Sales Deduction, Cancellation Restoration, eligible manual reversal, nonnegative stock, movement validation, and transaction history.
- **Data owned:** Stock balances and Inventory Transactions, including deduction/restoration associations and transaction reasons/reference information.
- **Information/operations exposed:** Current availability and transaction history; owner-controlled stock operations and order-linked deduction/restoration operations.
- **Dependencies:** Product identity for product-associated stock; Checkout and cancellation workflows request permitted movements. Inventory availability may be supplied to catalogue composition.
- **Must not control:** Product lifecycle/prices; Cart; Order status or cancellation eligibility; Payment Attempt status; Customer saved addresses.
- **Security boundary:** Admin/Manager can view and perform supported operations, including Stock Adjustment. Staff can view, Stock In, and Stock Out, but cannot adjust. Viewer is read-only. Customer has no internal inventory access. Customers cannot create Sales Deductions directly; employees cannot manually create or reverse system-generated Sales Deductions or Restorations.

### 1.4 Cart

- **Purpose:** Own a Customer's mutable purchase intent before order submission.
- **Responsibilities and owned rules:** Cart and Cart Item management, quantity changes, item removal, and cart clearing. A draft database design describes at most one active Cart per Customer; this is not elevated to a confirmed business requirement here.
- **Data owned:** Cart and Cart Items.
- **Information/operations exposed:** The Customer's cart contents as purchase intent for Checkout.
- **Dependencies:** Identity & Access for Customer identity; may refer to Product identity for display. It does not reserve stock or lock prices.
- **Must not control:** Product price or lifecycle; stock balances; address eligibility; Order creation/state; Payment Attempts. Archiving a Product or Category does not cause Cart to remove the item automatically.
- **Security boundary:** Customers manage only their own Cart. Checkout revalidates archived items and blocks until the Customer removes an ineligible item.

### 1.5 Order Management

- **Purpose:** Own Orders and their lifecycle, including the durable record of what was purchased.
- **Responsibilities and owned rules:** Create Orders and Order Items; preserve price, currency, fee, and address snapshots; Order ownership/read boundaries; Order Status transitions; cancellation eligibility and reason requirements.
- **Data owned:** Orders, Order Items, Order Status, and Order snapshots. **Aggregate Order Payment Status is the approved architecture proposal direction for Order Management ownership**, but its final contract with Payment Simulation remains pending reconciliation with the draft System Design. Order Status and Aggregate Order Payment Status are separate concepts.
- **Information/operations exposed:** Owner-controlled Order creation and Order lifecycle operations; order views filtered for the caller; order context needed by payment and fulfilment workflows.
- **Dependencies:** Checkout coordinates creation; Product & Category provides validated purchase prices/product state; Shipping Address provides eligibility and selected address data; Inventory provides deduction/restoration operations; Payment Simulation provides Payment Attempt outcome information under the pending aggregate-status contract.
- **Must not control:** Current Product Price records; stock balances or Inventory Transactions; Payment Attempt records; reusable Saved Address lifecycle; Cart state.
- **Security boundary:** Customers see only their own full Orders and can cancel only their own Pending Orders. Admin/Manager can view Orders and advance permitted statuses. Staff can view and cancel eligible Orders but cannot advance status. Viewer sees basic information/status only, not additional Customer personal information or Shipping Addresses.

**Status distinction:** Order Management owns Order Status and is the proposed owner of Aggregate Order Payment Status. Payment Attempt Status is owned by Payment Simulation. These three statuses describe different things and must not be treated as interchangeable; the Aggregate Order Payment Status interaction contract with Payment Simulation remains pending.

### 1.6 Payment Simulation

- **Purpose:** Simulate payment outcomes without a real gateway or money transfer.
- **Responsibilities and owned rules:** Create and record Payment Attempts, retry behavior, attempt outcomes, and payment eligibility within the original payment window.
- **Data owned:** Payment Attempts, including **Payment Attempt Status** and attempt timestamps.
- **Information/operations exposed:** Owner-controlled attempt creation, simulated success/failure, retry, and Payment Attempt Status/outcome information to authorized callers and cooperating workflows.
- **Dependencies:** Order Management supplies Order ownership, status, and eligibility context. Payment outcomes inform the aggregate Order Payment Status contract; Order Management owns Order Status.
- **Must not control:** Order creation, Order Status progression, Aggregate Order Payment Status ownership (proposed for Order Management), inventory movements, Order cancellation/restoration rules, or product prices.
- **Security boundary:** A Customer can operate on payment attempts only for their own eligible Order. Viewer and internal-role access to Payment Simulation endpoints and Payment Attempt details are not fully established by Requirements; the draft API excludes Viewer, and the final visibility policy requires confirmation. Payment success leaves Order Status Pending; it does not begin processing.

### 1.7 Shipping Address

- **Purpose:** Own reusable Customer-saved delivery addresses and their eligibility.
- **Responsibilities and owned rules:** Create, view, update, and delete a Customer's own Saved Addresses; Default selection; country/eligibility validation for Checkout.
- **Data owned:** Saved Addresses. The historical Order Address Snapshot is owned by Order Management, not by Shipping Address.
- **Information/operations exposed:** Eligible selected-address information for Checkout; Customer-owned address management operations.
- **Dependencies:** Identity & Access for Customer ownership and Account Country; Checkout requests eligibility and selected data; Order Management receives selected details to create a snapshot.
- **Must not control:** Order lifecycle or historical snapshots; Product, Inventory, Cart, or Payment Attempt data.
- **Security boundary:** Customers manage only their own addresses. Admin/Manager/Staff address access is limited to relevant Orders and operational need; Staff has limited fulfilment access. Viewer receives no address access merely by viewing Orders.

## 2. Application Workflow Layer

The application workflow layer coordinates specific cross-module use cases. It is not a business-data owner and must not become a generic service/manager layer that contains every business rule.

### Checkout Workflow

- Takes Cart contents as purchase intent.
- Coordinates Customer/Cart, Product & Category, Shipping Address, Inventory, and Order Management validation and operations.
- Calls each owner for that owner's rule and state change.
- Does not own Product, Inventory, Address, Order, Payment Attempt, or Cart data.
- Must preserve the all-or-nothing Checkout business invariant: no Order without its required stock deduction and no stock deduction without a successfully created Order. The mechanism enforcing this across owners remains pending.
- Coordinates `409 PRICE_CHANGED` confirmation and same-key retry behavior without trusting a client-submitted price amount.

### Cancellation and Expiry Coordination

Order Management owns cancellation eligibility and Order Status; Inventory owns restoration; Payment Simulation owns Payment Attempts. A focused cancellation/expiry workflow may coordinate these owners so the Order cancellation and all per-Sales-Deduction restorations form one non-partial, idempotent business outcome. Payment expiry also coordinates with Payment Simulation so a success/expiry race is handled safely.

This describes a responsibility boundary, not a selected transaction, scheduler, event, lock, or messaging implementation. The exact mechanism remains pending.

## 3. Data Ownership Matrix

| Data | Owner | Boundary notes |
|---|---|---|
| User identity and roles | Identity & Access | Role combinations and registration rules are enforced here; full internal account administration is unspecified. |
| Products, Categories, SKU, Product Prices, and `price_version` | Product & Category | Owns current product data and price; never owns stock. |
| Stock balances and Inventory Transactions | Inventory | Includes Sales Deductions and per-deduction Cancellation Restorations. |
| Cart and Cart Items | Cart | Purchase intent only; no stock reservation or price lock. |
| Orders, Order Items, Order Status, and Order snapshots | Order Management | Includes historical price, currency, shipping-fee, and address snapshots. |
| Payment Attempts and Payment Attempt Status | Payment Simulation | Attempt-level record and status; distinct from Aggregate Order Payment Status and Order Status. |
| Saved Addresses | Shipping Address | Reusable Customer-owned addresses; distinct from Order snapshots. |
| Aggregate Order Payment Status and Order Status | Order Management | Aggregate Order Payment Status ownership is the approved proposal direction; its Payment Simulation interaction contract remains pending reconciliation with draft System Design. Order Status is a separate lifecycle concept. |

## 4. Module Dependency Rules

Three relationship types must not be conflated:

1. **Business Data Ownership** — identifies which module is authoritative for a type of data and its state changes.
2. **Information Dependency** — identifies information another module or presentation needs; it does not transfer ownership or imply access to internal persistence.
3. **Workflow Coordination** — identifies a use case that asks owners to validate or change their state. The coordinator does not become an owner.

```mermaid
flowchart LR
    IA[Identity & Access]
    PC[Product & Category]
    INV[Inventory]
    CART[Cart]
    ORD[Order Management]
    PAY[Payment Simulation]
    ADDR[Shipping Address]
    WF[Application Workflow Layer<br/>Checkout / focused cancellation and expiry]
    UI[Catalogue and role-aware presentation]

    IA -. actor, role, country context .-> WF
    CART -. purchase intent .-> WF
    PC -. lifecycle and price validation .-> WF
    ADDR -. address eligibility and selected data .-> WF
    INV -. stock validation and movement .-> WF
    WF -. request owner-controlled Order creation .-> ORD
    ORD -. Order context / status .-> PAY
    PAY -. attempt outcome; aggregate status contract pending .-> ORD
    WF -. cancellation or expiry coordination .-> INV
    WF -. cancellation or expiry coordination .-> ORD
    WF -. expiry coordination .-> PAY
    INV -. availability information .-> UI
    PC -. catalogue information .-> UI
```

**Legend:** Solid data-ownership is expressed in the matrix above rather than by arrows in this workflow-oriented diagram. Dashed arrows show information needed or a workflow request/result, not direct access to another module's tables or implementation. Cross-module information access follows an explicit interface or query contract owned by the provider module. The Product & Category / Inventory relationship is an information composition for availability: Product does not own stock and must not directly access Inventory's internal persistence; Inventory does not own catalogue presentation. The conceptual diagram does not prescribe code dependency direction, Laravel mechanisms, or transaction mechanics.

## 5. Security and Data-access Boundaries

- Backend authorization applies to every operation; frontend visibility is only a usability aid.
- Customer Cart, Orders, Payment Attempts, and Saved Addresses require ownership checks at the backend operation boundary.
- Customer order lists/details are restricted to the authenticated Customer's own Orders.
- Viewer order access is limited to basic information and status and does not disclose additional Customer personal information or address data.
- Staff fulfilment access is scoped to a relevant Order and necessary delivery information from the immutable Order snapshot; it does not grant Saved Address browsing or Customer profile access.
- Only Admin/Manager may view Cost Price. Customer Selling Price visibility is limited to the Account Country-derived default currency record; other currency records are not exposed.
- Staff/Viewer Cost Price access is prohibited. Customer SKU access is prohibited. Staff/Viewer SKU visibility remains an open question.
- Product and Inventory operations must enforce the role-specific permissions in Requirements. System-generated inventory movements cannot be directly manipulated by employees.
- Do not infer permissions beyond the confirmed requirements. Internal Payment Simulation/Payment Attempt permissions and unspecified role combinations remain Open Questions; no additional role combinations are inferred or approved.

See [SYSTEM_ARCHITECTURE.md](./SYSTEM_ARCHITECTURE.md) for architecture principles and pending decisions, and [SYSTEM_WORKFLOW.md](./SYSTEM_WORKFLOW.md) for actor and transition details.