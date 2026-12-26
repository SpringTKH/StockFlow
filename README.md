# StockFlow

StockFlow is a full-stack **Inventory and Order Management System** built with Laravel, MySQL, React, and TypeScript. It combines internal warehouse and catalogue operations with a customer-facing storefront, shopping cart, atomic checkout, order fulfilment, and simulated payment processing.

## Project Goals

- Build a practical, concurrency-safe inventory and order management system.
- Practice backend and full-stack software engineering with clean domain boundaries, strict validation, and automated testing.
- Apply structured AI-assisted software development workflows with human-in-the-loop review.
- Demonstrate software engineering practices suitable for Junior Backend / Software Engineer roles.

---

## Key Features

### Product and Category Management
- Public and internal product catalogue browsing with pagination and availability indicators.
- Category creation, editing, archiving, and reactivation for authorized internal roles.
- Product creation, editing, SKU validation, archiving, and reactivation, with active-category consistency checks.
- Multi-currency product pricing management (`MYR`, `SGD`, `USD`) with optimistic price versioning.
- **Product Image Management:** Authorized image upload, replacement, and deletion (`Admin`, `Manager`) with binary header/MIME validation (`finfo` + `getimagesize()`, JPEG/PNG/WebP only, SVG rejected, 2 MB limit), private UUID v4 storage, `DB::afterCommit()` cleanup, and authenticated/public retrieval with `Cache-Control: private, no-store` and `X-Content-Type-Options: nosniff`.

### Inventory Management
- Per-product stock tracking with paginated inventory listings and product stock detail views.
- Automatic inventory availability integration with the customer product catalogue and shopping cart.

### Stock In / Stock Out / Adjustment
- Transactional **Stock In** and **Stock Out** operations with row-level locking and idempotency keys (`Admin`, `Manager`, `Staff`).
- Signed **Stock Adjustment** operations with non-negative stock enforcement, mandatory audit reasons, idempotency replay protection, and confirmation for stock deductions (`Admin`, `Manager`).

### Transaction History and Reversal
- Immutable inventory transaction audit ledger with generated globally unique reference numbers.
- Filterable and paginated transaction history (`product_id`, `transaction_type`, `movement_direction`, `reference_number`, date range).
- **Manual Transaction Reversal** (`Admin`, `Manager`) for eligible original manual movements (`Stock In`, `Stock Out`, `Stock Adjustment`), creating an immutable inverse transaction while preventing reversal of system-generated `Sales Deduction` / `Cancellation Restoration` rows or already-reversed records.

### Customer Accounts and Saved Addresses
- Self-service customer registration (`POST /api/register`) with supported account countries (`MY` → `MYR`, `SG` → `SGD`, `US` → `USD`) and automatic customer role assignment.
- Atomic account country switching paired with target-country default address reassignment and automatic cart clearing when account currency changes.
- Saved shipping address management (create, update, designate default, delete) with ownership enforcement.

### Shopping Cart and Checkout
- Customer-owned active shopping cart with per-item quantity controls (`1`–`999`), live stock availability, and per-item checkout eligibility reasons (`PRODUCT_ARCHIVED`, `CATEGORY_ARCHIVED`, `PRICE_UNAVAILABLE`, `OUT_OF_STOCK`).
- Atomic checkout with MySQL row-level locking, client idempotency key replay, immediate `Sales Deduction` inventory updates, immutable order item and shipping address snapshots, and `409 PRICE_CHANGED` price-version conflict confirmation UX.

### Order Management and Fulfilment
- Role-aware order listing and detail views for internal teams and customers (customers access only their own orders).
- Forward-only order status progression (`Pending` → `Processing` → `Completed`) for `Admin` and `Manager`.
- Atomic order cancellation with inventory restoration via `Cancellation Restoration` transactions (`Admin`, `Manager`, `Staff` on `Pending`/`Processing`; `Customer` on own `Pending` orders).
- Dedicated **Staff Fulfilment** packing-slip view (`/staff/orders/:orderId/fulfilment`) exposing shipping destination and SKU quantities without financial or payment details.

### Payment Simulation and Recovery
> **Note:** Payment processing in StockFlow is **simulated** for local development and testing. No real payment gateway integration or actual money transfer is performed.

- Customer-initiated payment attempts using simulated methods (`card`, `bank_transfer`, `e_wallet`), plus explicit success and failure simulation endpoints.
- Two-phase payment success confirmation (`200` finalized / `202` pending finalization) designed for crash recovery.
- Scheduled Artisan commands for automated payment finalization recovery (`stockflow:recover-payment-finalizations`) and 24-hour unpaid order expiry with atomic inventory restoration (`stockflow:expire-unpaid-orders`).

---

## User Roles and Permissions

StockFlow enforces fail-closed role-based access control (RBAC) across backend policies and frontend route guards. Invalid or unrecognized role combinations receive no protected privileges. The only permitted multi-role combination is `Admin` + `Manager`.

| Role | Access Summary |
|---|---|
| **Visitor** (unauthenticated) | Browse public product catalogue and categories; sign in (`/login`) or register a customer account (`/register`). |
| **Customer** | Manage own account country and saved shipping addresses; add to cart, checkout, view/cancel own `Pending` orders, and run simulated payments on own orders. |
| **Viewer** | Read-only internal access to products, categories, inventory, transaction history, and orders (no write actions, no fulfilment view, no payment attempts access). |
| **Staff** | Internal read access plus Stock In / Stock Out, order cancellation (`Pending`/`Processing`), read-only payment attempt visibility, and Staff Fulfilment packing-slip view. |
| **Manager** | Full internal product, category, pricing, inventory (including Stock Adjustment and Manual Reversal), order status transition, order cancellation, and fulfilment access. |
| **Admin** | All Manager operational permissions plus user role assignment and initial administrative provisioning. |

---

## Technology Stack

- **Backend:** PHP 8.4 (`^8.3` in Composer), Laravel 13, Laravel Sanctum 4 (stateful cookie + CSRF SPA authentication)
- **Database:** MySQL 8.4 (InnoDB transactions, row-level locking, unsigned BIGINT identifiers)
- **Frontend:** React 19, TypeScript, Vite 8, React Router 7
- **Containerization & Operations:** Docker Compose (4-service same-origin Nginx + PHP 8.4-FPM + Laravel Scheduler + MySQL 8.4), PowerShell demo scripts, Bash coordinated backup & disposable restore drill
- **Testing & Code Quality:** Pest 5, Laravel Pint, Oxlint, TypeScript compiler (`tsc`), Node.js built-in test runner (`node:test`) with `jsdom`

---

## System Architecture

- **Decoupled SPA + REST API:** The React SPA communicates with the Laravel API using credentialed Sanctum session cookies and `X-XSRF-TOKEN` CSRF protection. The centralized API client (`frontend/src/services/api/apiClient.ts`) initializes CSRF protection for state-changing requests, automatically refreshes the CSRF token and retries once on HTTP `419`, and parses numeric `Retry-After` headers onto thrown `ApiError` instances without automatically retrying HTTP `429` responses (login and registration screens surface rate-limit wait messages to the user).
- **Layered Backend Design:** HTTP controllers delegate input validation to Form Requests, authorization to Laravel Policies and `RoleAbilityMap`, business calculations to pure Support calculators, and transactional persistence to Services.
- **Concurrency & Data Integrity:** Critical write paths (inventory movements, manual reversals, atomic account-country switches, checkout, order cancellation, and payment simulation) use MySQL transactions, explicit row locking, immutable audit records, and idempotency tracking.
- **Background Maintenance:** Scheduled Laravel console commands handle pending payment finalization recovery and 24-hour unpaid order expiration.

---

## Repository Structure

```text
StockFlow/
├── backend/              # Laravel 13 API application, migrations, seeders, policies, services, and Pest tests
├── frontend/             # React 19 + TypeScript + Vite SPA, API services, role-guarded pages, and node:test suites
├── docker/               # Multi-stage Dockerfiles (PHP 8.4-FPM, pinned Node 24.11.0 + Nginx), PHP/Nginx configs, env templates
├── scripts/              # Local Docker Demo PowerShell scripts, optional Quick Tunnel script, backup.sh & restore-drill.md
├── docs/                 # Architecture, requirements, database design, API contracts, Demo/Interview guides, weekly reviews
├── docker-compose.yml    # Production-safe 4-service Docker architecture (web, app, scheduler, db)
├── docker-compose.local.yml # Local HTTP Docker override for local smoke testing and demos
├── AGENTS.md             # Working rules and engineering standards for AI coding agents
└── README.md             # Project overview and getting-started guide
```

---

## Screenshots (Placeholders)

> Screenshots are intentionally left as placeholders until captured from a live local demo session (no fabricated images).

- `[Placeholder: Product Catalogue & Private Product Images]`
- `[Placeholder: Inventory Management, Stock Adjustment & Immutable Transaction History]`
- `[Placeholder: Customer Cart, Atomic Checkout & Simulated Payment Flow]`
- `[Placeholder: Staff Fulfilment Packing-Slip View & Role-Based Navigation]`

---

## Quick Start: Local Docker Demo (Zero-Cost / RM0)

The fastest way to run the full StockFlow stack locally on **Windows + Docker Desktop** is the isolated `stockflow-demo` Docker environment (does not touch any local development MySQL database or QA accounts):

### 1. First-Time Initialization
```powershell
.\scripts\demo-up.ps1 -Init
```
This builds the Docker images, generates private local credentials in gitignored `docker/.env.demo`, runs migrations and seeders, boots all four containers (`web`, `app`, `scheduler`, `db`), and provisions six dedicated Demo accounts plus sample categories, multi-currency products with PNG images, inventory movements, and sample orders.

- **Demo URL:** `http://localhost:8080` (loopback-only binding on `127.0.0.1:8080`)
- **Demo Credentials:** Stored privately outside the repository at `%USERPROFILE%\.stockflow-demo\credentials.txt` (never hardcoded or printed to logs)

### 2. Daily Start & Non-Destructive Stop
```powershell
.\scripts\demo-up.ps1    # Start existing stockflow-demo stack (reuses volumes)
.\scripts\demo-down.ps1  # Stop stockflow-demo containers WITHOUT deleting volumes
```

For full setup details, optional temporary remote sharing via **Cloudflare Quick Tunnel** (`.\scripts\demo-tunnel-up.ps1`), and backup/restore instructions, see:
- [docs/DEMO_GUIDE.md](docs/DEMO_GUIDE.md)
- [docs/WP_6_9_DEMO_ACCEPTANCE.md](docs/WP_6_9_DEMO_ACCEPTANCE.md)
- [docs/INTERVIEW_DEMO_GUIDE.md](docs/INTERVIEW_DEMO_GUIDE.md)
- [scripts/restore-drill.md](scripts/restore-drill.md)

---

## Security Notes

- **Never commit secrets or real `.env` files** (`docker/.env.demo`, `docker/.env.local`, `docker/.env.production`, and `backend/.env` are gitignored and excluded from Docker build contexts).
- **Never share Admin credentials publicly** — especially if using the optional temporary Cloudflare Quick Tunnel (`scripts/demo-tunnel-up.ps1`).
- **Narrow Trusted Proxies:** Production and local Docker templates pin explicit proxy IPs instead of wildcards (`TRUSTED_PROXIES=*` is rejected by `TrustedProxyConfig`).
- **Private Product Image Storage:** Uploaded images are validated via `finfo` + `getimagesize()`, stored outside the public web root under UUID v4 keys, and never directly served by Nginx.
- **Internal Service Isolation:** Only Nginx (`web`) publishes a host port (`127.0.0.1:8080`); MySQL, PHP-FPM, and Scheduler stay strictly inside the internal Docker bridge network.

---

## Known Limitations

- **Zero-Cost Local Demo Target:** StockFlow is packaged and validated as a local Docker Demo (optional Cloudflare Quick Tunnel provides only a temporary URL with no SLA). It is not deployed to a production VPS or paid cloud hosting.
- **Simulated Payments:** Payment attempts are simulated for engineering demonstration; no real payment gateway or financial processing is integrated.
- **Local HTTP Override:** `docker-compose.local.yml` sets `SESSION_SECURE_COOKIE=false` strictly for local HTTP testing; production HTTPS deployments must keep `SESSION_SECURE_COOKIE=true` behind a TLS reverse proxy.
- **No Formal Load Test or External Security Audit:** Verification relies on automated Pest/node:test suites, multi-process MySQL concurrency tests, multi-role browser verification, and live Docker runtime acceptance testing.

---

## Prerequisites

- **PHP** 8.4 (or compatible PHP `>= 8.3` with `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`)
- **Composer** 2.x
- **MySQL** 8.4
- **Node.js** (LTS with `npm`)

---

## Getting Started

### 1. Database Configuration

Create two MySQL 8.4 databases locally:

- Application database (for example, `stockflow`)
- Dedicated test database named **`stockflow_test`** (required by the backend test suite guard in `backend/tests/TestCase.php`)

### 2. Backend Setup (`backend/`)

Install PHP dependencies:

```bash
cd backend
composer install
```

Create your local `.env` file from `.env.example`:

**PowerShell (Windows):**

```powershell
Copy-Item .env.example .env
```

**Git Bash / WSL:**

```bash
cp .env.example .env
```

Generate the application key:

```bash
php artisan key:generate
```

Update `backend/.env` with your local MySQL connection and local SPA origins (see `backend/.env.example` for all supported keys):

```ini
APP_URL=http://localhost:8000
SANCTUM_STATEFUL_DOMAINS=localhost:5173,localhost:8000
CORS_ALLOWED_ORIGINS=http://localhost:5173

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=stockflow
DB_USERNAME=<your_mysql_user>
DB_PASSWORD=<your_mysql_password>
```

Run migrations and seed canonical roles and currencies:

```bash
php artisan migrate
php artisan db:seed
```

Provision the initial Admin account (interactive command; only succeeds when no valid Admin exists):

```bash
php artisan stockflow:create-first-admin
```

Start the local Laravel server:

```bash
php artisan serve
```

*(Optional)* **Automated scheduler (dedicated terminal):** `schedule:work` is a long-running foreground process that blocks its terminal while executing scheduled payment recovery and order expiry tasks every minute. Run it in its own dedicated terminal:

```bash
php artisan schedule:work
```

*(Optional)* **Manual one-off maintenance commands (separate terminal):** To invoke recovery or expiry manually instead of waiting for the scheduler, run either command in a separate terminal:

```bash
php artisan stockflow:recover-payment-finalizations --limit=50
```

```bash
php artisan stockflow:expire-unpaid-orders --limit=50
```

### 3. Frontend Setup (`frontend/`)

Install Node.js dependencies:

```bash
cd frontend
npm install
```

Create your local `.env.local` file from `.env.example`:

**PowerShell (Windows):**

```powershell
Copy-Item .env.example .env.local
```

**Git Bash / WSL:**

```bash
cp .env.example .env.local
```

Verify `frontend/.env.local` points to your local Laravel API:

```ini
VITE_API_BASE_URL=http://localhost:8000/api
```

Start the Vite development server:

```bash
npm run dev
```

Open `http://localhost:5173` in your browser. Use `localhost` consistently for both frontend (`http://localhost:5173`) and backend (`http://localhost:8000`) so Sanctum session cookies and CSRF tokens work cleanly across ports.

---

## Testing and Quality Checks

### Backend (`backend/`)

Backend tests enforce a safety guard requiring a MySQL database named `stockflow_test` (SQLite is not used as a test fallback). Configure `backend/.env.testing` with your local MySQL `stockflow_test` credentials before running tests.

```bash
cd backend
php artisan test
# or directly with Pest:
./vendor/bin/pest

# Code formatting check (Laravel Pint):
./vendor/bin/pint --test
```

### Frontend (`frontend/`)

```bash
cd frontend
npm test         # Runs node --test --test-concurrency=1 tests/*.test.mjs
npm run lint     # Runs oxlint
npm run typecheck # Runs tsc -b --pretty false
npm run build    # Runs tsc -b && vite build
```

---

## Project Context & Documentation

Before starting a development task, consult the relevant project documentation rather than guessing requirements or implementation details.

Start with:

- [docs/IMPLEMENTATION_STATUS.md](docs/IMPLEMENTATION_STATUS.md)
- [docs/WEEK_7_REVIEW.md](docs/WEEK_7_REVIEW.md)
- [docs/DEMO_GUIDE.md](docs/DEMO_GUIDE.md)
- [docs/WP_6_9_DEMO_ACCEPTANCE.md](docs/WP_6_9_DEMO_ACCEPTANCE.md)
- [docs/INTERVIEW_DEMO_GUIDE.md](docs/INTERVIEW_DEMO_GUIDE.md)
- [docs/WEEK_6_REVIEW.md](docs/WEEK_6_REVIEW.md)

For detailed requirements, workflows, and design decisions, refer to:

- [docs/REQUIREMENTS.md](docs/REQUIREMENTS.md)
- [docs/SYSTEM_ARCHITECTURE.md](docs/SYSTEM_ARCHITECTURE.md)
- [docs/SYSTEM_DESIGN.md](docs/SYSTEM_DESIGN.md)
- [docs/SYSTEM_WORKFLOW.md](docs/SYSTEM_WORKFLOW.md)
- [docs/DATABASE_DESIGN.md](docs/DATABASE_DESIGN.md)
- [docs/ERD.md](docs/ERD.md)
- [docs/ENTITY_CATALOG.md](docs/ENTITY_CATALOG.md)
- [docs/MODULE_BREAKDOWN.md](docs/MODULE_BREAKDOWN.md)
- [docs/API_DOCUMENTATION.md](docs/API_DOCUMENTATION.md)
- [docs/AI_WORKFLOW.md](docs/AI_WORKFLOW.md)

Historical development reviews:

- [docs/WEEK_2_REVIEW.md](docs/WEEK_2_REVIEW.md)
- [docs/WEEK_3_REVIEW.md](docs/WEEK_3_REVIEW.md)
- [docs/WEEK_4_REVIEW.md](docs/WEEK_4_REVIEW.md)
- [docs/WEEK_5_REVIEW.md](docs/WEEK_5_REVIEW.md)
- [docs/WEEK_6_REVIEW.md](docs/WEEK_6_REVIEW.md)
- [docs/WEEK_7_REVIEW.md](docs/WEEK_7_REVIEW.md)

Do not read every historical review by default. Read only the documents relevant to the current task, and always verify implementation status against the current source code and tests.

---

## Current Project Status

- **Implemented & Verified Locally (Backend, Frontend, Docker Demo):** Authentication & fail-closed RBAC, Product & Category management, multi-currency pricing, private Product Image upload/retrieval, Inventory reads/writes (Stock In, Stock Out, Stock Adjustment), immutable Transaction History & Manual Reversal, Customer registration, atomic Account Country switching & Saved Addresses, Cart & atomic Checkout with idempotency and price-version checks, Order lifecycle & Staff Fulfilment, simulated Payment Attempts with recovery and 24-hour expiry commands, 4-service Docker Compose packaging, coordinated backup & disposable restore drill, and one-command Local Docker Demo (`stockflow-demo`).
- **Deployment Scope:** StockFlow is currently positioned as a **Zero-Cost Local Docker Demo** (with optional temporary Cloudflare Quick Tunnel scripts prepared for remote interview demos). Production VPS hosting and real payment-gateway integration are intentionally out of scope.
