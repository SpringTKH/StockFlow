# StockFlow — Interview Demo Preparation Guide

A practical demonstration guide for **Junior Backend / Software Engineer / Full-Stack Developer** interviews using the zero-cost Local Docker Demo (`http://localhost:8080`).

> **Honesty Principle:** Always present StockFlow accurately as a personal full-stack engineering project running locally in Docker with simulated payments — never claim production deployment, SLA hosting, or real-world customers.

---

## 1. Pre-Interview 60-Second Checklist

1. Confirm Docker Desktop shows **Engine Running**.
2. Start the isolated demo stack (or verify it is already running):
   ```powershell
   .\scripts\demo-up.ps1
   ```
3. Open `http://localhost:8080` in a clean browser window.
4. Keep `%USERPROFILE%\.stockflow-demo\credentials.txt` open on a **private/off-screen window** (never screen-share passwords).
5. Verify `/api/ready` returns `200 {"status":"ready"}`.

---

## 2. 3–5 Minute Demo Script (Time-Boxed Interview)

| Time | Focus | What to Show & Say |
|---|---|---|
| **0:00–0:45** | **Problem & Architecture** | "StockFlow is an Inventory & Order Management System built with Laravel 13, MySQL 8.4, React 19, and TypeScript, running in a 4-container Docker stack (`web`, `app`, `scheduler`, `db`) behind same-origin Nginx. It solves overselling, auditability, and role separation between warehouse staff, managers, and customers." |
| **0:45–1:45** | **Catalogue, Private Images & RBAC** | Browse public catalogue as **Visitor** (products load with private UUID PNG images served through `GET /api/products/{id}/image`, while internal SKU/cost fields stay hidden). Sign in as **Manager** (`demo.manager@demo.stockflow.local`), show Products, multi-currency prices (`MYR`/`SGD`/`USD`), and Product Image upload validation (`finfo` + `getimagesize()`, private storage disk). |
| **1:45–2:45** | **Concurrency-Safe Inventory & Ledger** | Open **Inventory**, perform a signed **Stock Adjustment** with a mandatory audit reason (explain MySQL `FOR UPDATE` row locking + idempotency key replay protection). Open **Transaction History** to show the immutable ledger (`Stock In`, `Stock Adjustment`, `Sales Deduction`, `Cancellation Restoration`) and explain why manual reversal is restricted to manual movements only. |
| **2:45–4:00** | **Customer Checkout, Payment Sim & Fulfilment** | Sign in as **Customer** (`demo.customer.my@demo.stockflow.local`), show **Order #2** (`Pending`/`Unpaid`), trigger simulated payment success, or place a quick order from Cart (explaining atomic checkout, price-version conflict `409 PRICE_CHANGED`, and immediate `Sales Deduction`). Briefly show **Staff** (`demo.staff@demo.stockflow.local`) opening **Staff Fulfilment** for Order #1 (packing slip with shipping address & SKU quantities, zero financial/payment data). |
| **4:00–5:00** | **Docker, Scheduler & Backup/Restore** | Summarize the 4-service Docker architecture: only Nginx publishes `127.0.0.1:8080`, `app`/`scheduler` run as non-root `www-data`, `scheduler` runs payment recovery & 24-hour unpaid order expiry every minute with DB overlap locks, and `scripts/backup.sh` + `scripts/restore-drill.md` verify coordinated backup and isolated restore drills. |

---

## 3. 10-Minute Extended Demo Script

1. **Business Problem (1 min):** Explain inventory drift, race conditions during concurrent checkout/stock movements, role over-exposure, and missing audit trails in naive CRUD stores.
2. **Architecture & Tech Stack (1 min):** Walk through the layered backend (`FormRequest` → `Policy` / `RoleAbilityMap` → pure `Support` Calculators → transactional `Services` → `Resources`) and same-origin React SPA + Laravel Sanctum cookie/CSRF flow.
3. **Login & Fail-Closed RBAC (1 min):** Show Visitor → Viewer (read-only internal) → Staff → Manager → Admin. Explain fail-closed RBAC (invalid role sets get zero access; only `Admin + Manager` is a valid multi-role combination).
4. **Product & Category Management (1 min):** Show active-category integrity rules, immutable SKU on edit, and multi-currency pricing (`MYR`/`SGD`/`USD`) with optimistic `price_version`.
5. **Product Image Upload (1 min):** Upload a PNG as Manager, explain dual validation (`finfo` + `getimagesize()`), SVG rejection, 2 MB limit (and Nginx `413` JSON above 3 MB), UUID v4 filenames on a private disk, and `DB::afterCommit()` old-file cleanup.
6. **Inventory & Stock Adjustment (1 min):** Show `Stock In`/`Stock Out` (Staff) vs signed `Stock Adjustment` (Manager), non-negative stock enforcement, and idempotency key replay.
7. **Order Processing & Stock Deduction (1.5 min):** Show Customer cart eligibility (`OUT_OF_STOCK`, `PRICE_UNAVAILABLE`), atomic checkout deducting stock immediately via `Sales Deduction`, immutable address/item snapshots, simulated payment attempt, and Manager status progression (`Pending` → `Processing` → `Completed`).
8. **Transaction History & Cancellation Restoration (1 min):** Show Order #3's `Cancellation Restoration` ledger entry and Manual Reversal rules (manual movements reversible once; system-generated `Sales Deduction`/`Cancellation Restoration` blocked from manual reversal).
9. **Laravel API Design & Security (0.5 min):** Highlight Sanctum stateful cookies + `X-XSRF-TOKEN`, rate-limited login/register, strict unknown-field rejection in Form Requests, and structured JSON `ApiErrorResponse`.
10. **Docker Architecture & Backup/Restore (1 min):** Highlight 4 containers, internal bridge IPAM + narrow `TRUSTED_PROXIES`, healthchecks (`/up`, `/api/ready`), non-root runtime, coordinated maintenance-window backup (`SHA256SUMS`), and fail-closed disposable restore drill.

---

## 4. Technical Talking Points

- **Why pure Calculators + transactional Services?** Separates deterministic business rules (unit-testable in milliseconds) from MySQL transaction/locking orchestration (verified with real multi-process MySQL concurrency tests on `stockflow_test`).
- **How do you prevent overselling under concurrent checkouts?** Checkout sorts product IDs in deterministic ascending order before `SELECT ... FOR UPDATE` on `products`/`inventories` to prevent deadlocks, validates `price_version`, deducts stock atomically, and persists an immutable `Sales Deduction` row in the same transaction.
- **How do you handle duplicate clicks / retries?** Client-generated `idempotency_key`s are stored with unique constraints and payload-matching checks (`409 IDEMPOTENCY_CONFLICT` on mismatched reuse; safe replay on identical retry).
- **Why private disk storage for Product Images?** Prevents unauthenticated direct web-server access, eliminates path traversal via UUID v4 keys, avoids executing uploaded files (SVG blocked, MIME verified via `finfo` + `getimagesize()`), and serves via `Cache-Control: private, no-store` and `X-Content-Type-Options: nosniff`.
- **Why MySQL-only testing instead of SQLite?** InnoDB row locking (`FOR UPDATE`), unsigned BIGINT boundaries, strict unique constraints, and generated columns behave differently in SQLite; `backend/tests/TestCase.php` enforces a hard guard requiring `stockflow_test` on MySQL 8.4.

---

## 5. Likely Interviewer Questions & Honest Answers

1. **Q: Why did you choose Sanctum cookie auth instead of JWTs in `localStorage`?**  
   *A:* For a same-origin SPA, `HttpOnly` encrypted session cookies with `SameSite=Lax` and `X-XSRF-TOKEN` prevent XSS scripts from reading auth tokens out of `localStorage`, while server-side database sessions allow immediate logout/revocation.
2. **Q: What happens if a payment succeeds right as the 24-hour payment deadline expires?**  
   *A:* We defined explicit boundary rules: `success_confirmed_at < payment_deadline` lets payment win; `>= payment_deadline` lets expiry win. Two-phase confirmation records `success_confirmed_at` first so `stockflow:recover-payment-finalizations` can finish interrupted finalizations without double-charging or prematurely cancelling.
3. **Q: What happens if a database write fails after uploading a Product Image?**  
   *A:* `ProductImageService` cleans up the newly written file if `put()` throws or the DB transaction rolls back, and deletes the previous replaced image only inside `DB::afterCommit()` so a failed update never orphans or destroys the old image.
4. **Q: Why didn't you use Redis or a separate queue worker?**  
   *A:* For an MVP and zero-cost local Docker deployment, MySQL-backed `sessions`, `cache`, `cache_locks`, and `schedule:work` keep the operational footprint minimal (4 containers) without sacrificing overlap locking or session encryption. Redis is a clean future swap via `.env` drivers if horizontal scaling is needed.
5. **Q: How are backups kept consistent between MySQL and uploaded image files?**  
   *A:* MySQL and the filesystem aren't cross-store atomic, so `scripts/backup.sh` enforces a coordinated maintenance window (`--maintenance-window-confirmed`) with image writes paused, dumps MySQL with `--single-transaction`, archives `storage_private`, verifies `gzip`/`tar` integrity + `SHA256SUMS`, and is validated via a disposable restore drill (`scripts/restore-drill.md`).
6. **Q: Why did you run into a Docker build issue with `npm ci` and how did you debug it?**  
   *A:* We reproduced the `EUSAGE` lockfile error across Node 22 (`npm 10.9.9`) and floating `node:24-alpine` (`npm 11.21.3`), then tested against the exact host toolchain (`node:24.11.0-alpine`, `npm 11.6.1`), where `npm ci` succeeded cleanly. Pinning the exact `node:24.11.0-alpine` image fixed reproducibility without churning `package-lock.json`.

---

## 6. Known Limitations (State Honestly If Asked)

- **Not deployed to production:** StockFlow runs as a zero-cost local Docker Demo (optional Cloudflare Quick Tunnel is temporary and has no SLA).
- **Simulated payments:** No real Stripe/FPX integration — designed to demonstrate idempotency, state machines, and crash-recovery patterns safely without money movement.
- **Single-node architecture:** Designed for single-host Docker Compose; horizontal scaling would introduce shared object storage (S3-compatible) and Redis for cache/sessions/queues.
- **No external load test or formal third-party penetration test:** Verified via automated Pest/Vitest-style `node:test` suites, multi-process MySQL concurrency tests, live multi-role browser QA, and live Docker runtime acceptance checks.
