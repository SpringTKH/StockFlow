# StockFlow — Week 7 Review

## Commerce MVP, Product Images, Docker Packaging, Runtime Validation & Local Demo Closeout

- **Review date:** 2026-12-26
- **Branch / Synchronized Baseline HEAD:** `main` @ `b575620ab4774cca6d5d553141ec5bd16b86c6ce` (`feat(demo): add isolated local Docker demo scripts, acceptance report, and guides`)
- **Scope:** Consolidated record of Week 7 development, independent Human Review remediations, Docker packaging and runtime validation, zero-cost Local Docker Demo acceptance testing, and final documentation synchronization.

---

## 1. Week 7 Objectives and Final Scope

Week 7 completed StockFlow's remaining MVP business modules, connected the full React frontend to every backend workflow, added private Product Image upload/retrieval, packaged the application into a 4-service Docker Compose architecture with coordinated backup and disposable restore verification, and delivered an isolated zero-cost Local Docker Demo (`stockflow-demo`) for portfolio and interview demonstrations.

### Strategic Deployment Adjustment (Explicitly Approved)
During Week 7 closeout (following accepted WP-6.4 and WP-6.5), the deployment target was formally adjusted from paid VPS / public cloud hosting to:

> **Zero-Cost Local Docker Demo (RM0) with Optional Temporary Remote Access**

- Production VPS provisioning, public domain/TLS hosting, and paid cloud monitoring remain **deferred (out of scope)**.
- Optional Cloudflare Quick Tunnel automation (`scripts/demo-tunnel-up.ps1`) was **prepared and guard-verified** for optional remote interview sharing, and was **NOT launched live**.

---

## 2. Completed Implementation Milestones

| Milestone / Work Package | Scope | Status | Commit Reference |
|---|---|---|---|
| **Week 7 Day 1 — Requirements & Lock-Ordering Audit** | Finalized `BR-01`–`BR-22`, `API-01`–`API-08`, `CORS-01`, `DOC-01`–`DOC-06`, and reviewed InnoDB lock-ordering matrix. | **Completed & Accepted** | Planning baseline |
| **Week 7 Day 2 — Inventory Writes, Account Country, Saved Addresses & Staff Fulfilment** | `POST /api/inventory/{productId}/{stock-in,stock-out,adjustments}`, atomic `PATCH /api/me/account-country` (with target-country `default_address_id`), `/api/saved-addresses*`, and `GET /api/staff/orders/{orderId}/fulfilment`. | **Completed & Accepted** | `21509e4` |
| **Week 7 Day 3 — Cart & Atomic Checkout** | Customer Active Cart (`/api/cart*`, `1`–`999` limits, eligibility `reason`), `POST /api/orders/checkout` with ascending `products`/`inventories` locks, `Sales Deduction`, immutable snapshots, `checkout_idempotency` outcome columns (`2026_12_22_000001`), `409 PRICE_CHANGED` replay, and multi-process MySQL concurrency tests. | **Completed & Accepted** | `21509e4` |
| **Week 7 Day 4 — Payment Simulation, Two-Phase Recovery, 24-Hour Expiry & First Admin CLI** | `/api/orders/{orderId}/payments*` (`card`/`bank_transfer`/`e_wallet`, `simulate-success`/`simulate-failure`), two-phase confirmation (`200`/`202`), strict `success_confirmed_at < payment_deadline`, `stockflow:recover-payment-finalizations`, `stockflow:expire-unpaid-orders`, and `stockflow:create-first-admin`. | **Completed & Accepted** | `21509e4` |
| **Week 7 Day 5 — Full React MVP UI & README Overhaul** | React screens for Registration, Account/Saved Addresses, Cart, Checkout, Inventory Management, Transaction History/Manual Reversal, Order Management, Payment Simulation, and Staff Fulfilment, including `D5-01` password-length and `D5-02` non-default address checkout remediations, plus `README.md` rewrite. | **Completed & Accepted** | `21509e4`, `1e563cf` |
| **WP-6.1 — Readiness, Trusted Proxies & HTTP 413** | Minimal public `GET /api/ready` (`200 {"status":"ready"}` / `503 {"status":"unavailable"}`), strict `TRUSTED_PROXIES` (rejecting `*`, `0.0.0.0/0`, `::/0`), JSON `413 PAYLOAD_TOO_LARGE`, and frontend same-origin API/CSRF config. | **Completed & Accepted** | `f61030f` |
| **WP-6.2 — Product Image Backend** | `POST/DELETE/GET /api/products/{product}/image` with `finfo` + `getimagesize()` (JPEG/PNG/WebP only, SVG rejected, 2 MB, 1×1–4096×4096), private `product_images` disk with UUID v4 keys, partial-write & rollback cleanup, `DB::afterCommit()` old-file deletion, and `Cache-Control: private, no-store` + `X-Content-Type-Options: nosniff`. | **Completed & Accepted** | `f61030f` |
| **WP-6.3 — Product Image Frontend** | React Product Image upload, replace, delete, and authorized display with fallback, plus binary-header MIME-vs-declared-type verification. | **Completed & Accepted** | `f61030f` |
| **WP-6.4 — Docker Packaging & Backup/Restore** | 4-service Docker Compose (`web`, `app`, `scheduler`, `db`), `.dockerignore`, env templates (`docker/.env.{local,production}.example`), `scripts/backup.sh`, and `scripts/restore-drill.md` with CIDR overlap detection and manifest-verified fail-closed cleanup. | **Completed & Accepted** | `0707b8553c188317b09269d5f5cd0c0c9e59df64` |
| **WP-6.5 — Docker Runtime Validation** | Live local Docker build/runtime validation, `WP65-F01` fix (pinned `node:24.11.0-alpine`), live SPA/API/readiness/scheduler verification, coordinated backup, isolated disposable restore drill (`WP65-F02` `-e XDG_CONFIG_HOME=/tmp` requirement incorporated into `scripts/restore-drill.md`), and clean teardown of disposable stacks. | **Accepted (`PASS WITH MINOR FINDINGS`)** | `0707b8553c188317b09269d5f5cd0c0c9e59df64` |
| **WP-6.6 to WP-6.11 — Local Docker Demo, Tunnel Prep, Acceptance & Guides** | Isolated `stockflow-demo` stack (`http://localhost:8080`), hardened `scripts/demo-{up,down,init,tunnel-up}.ps1`, `docker/.env.demo.example`, reconciled 40/40 acceptance report ([WP_6_9_DEMO_ACCEPTANCE.md](./WP_6_9_DEMO_ACCEPTANCE.md)), [DEMO_GUIDE.md](./DEMO_GUIDE.md), [INTERVIEW_DEMO_GUIDE.md](./INTERVIEW_DEMO_GUIDE.md), and updated [README.md](../README.md). | **Completed & Accepted** (Quick Tunnel prepared, **not launched**) | `b575620ab4774cca6d5d553141ec5bd16b86c6ce` |

---

## 3. Business Modules and Integration Work

- **Backend (Laravel 13 / PHP 8.4 / MySQL 8.4, 27 migrations):**
  - All MVP API domains are registered in `backend/routes/api.php` behind Sanctum cookie/CSRF auth, fail-closed `RoleAbilityMap`/`RoleSetRules` Policies, body-only FormRequests, pure Support calculators, transactional Services, and role-filtered API Resources.
  - Scheduled maintenance in `backend/routes/console.php` runs `stockflow:recover-payment-finalizations --limit=50` and `stockflow:expire-unpaid-orders --limit=50` every minute with `withoutOverlapping()`.
  - `PaymentSimulationService` classifies recoverable MySQL/PDO errors conservatively (unconditional MySQL error `1290` removed from recoverable allow-list; missing SQLSTATE treated as non-recoverable).
  - Order cancellation fails unconfirmed Pending Payment Attempts with `order_cancelled`, preserves Paid status, rejects cancellation with `409 PAYMENT_CONFIRMATION_IN_PROGRESS` while a qualifying `success_confirmed_at < payment_deadline` awaits finalization, and lets expiry win when `success_confirmed_at >= payment_deadline`.
- **Frontend (React 19 / TypeScript / Vite 8 / React Router 7):**
  - Full route set wired in `frontend/src/app/router.tsx`: `/login`, `/register`, `/products`, `/products/:productId`, `/products/create`, `/products/:productId/edit`, `/products/:productId/prices`, `/categories`, `/inventory`, `/inventory/:productId`, `/inventory/transactions`, `/orders`, `/orders/:orderId`, `/staff/orders/:orderId/fulfilment`, `/account`, `/cart`, `/checkout`, `/unauthorized`.
  - Centralized `apiClient.ts` handles CSRF initialization, bounded single `419` refresh/retry, `Retry-After` parsing on `429`, and same-origin `/api` deployment compatibility.

---

## 4. Docker Packaging and Runtime Validation (WP-6.4 & WP-6.5)

- **Four-Service Same-Origin Architecture (`docker-compose.yml` + `docker-compose.local.yml`):**
  - `web` (`nginx:1.27-alpine`, frontend built on pinned `node:24.11.0-alpine` matching host npm `11.6.1`): serves React SPA, proxies `/api/`, `/sanctum/csrf-cookie`, and `/up` to `app:9000`, enforces `3m` body limit with JSON `413 PAYLOAD_TOO_LARGE`, blocks dotfiles, and publishes **loopback-only** `127.0.0.1:8080 -> 80/tcp`.
  - `app` (`php:8.4-fpm-bookworm`, non-root `www-data`): runs Laravel API with private `storage_private` volume and `/fpm-ping` healthcheck; zero host ports published.
  - `scheduler` (shared backend image, non-root `www-data`): runs `php artisan schedule:work` with process healthcheck; zero host ports published.
  - `db` (`mysql:8.4`): runs on isolated internal bridge (`172.28.0.0/24`) with `mysql_data` volume and `mysqladmin ping` healthcheck; zero host ports published.
- **Backup & Disposable Restore Drill (`scripts/backup.sh`, `scripts/restore-drill.md`):**
  - Enforces `--maintenance-window-confirmed` before running `mysqldump --single-transaction` + `storage_private` `tar.gz` archive + integrity verification + `SHA256SUMS`.
  - Restore drill verified end-to-end into a unique isolated Compose project with CIDR overlap detection, `-e XDG_CONFIG_HOME=/tmp` (`WP65-F02` addressed in `scripts/restore-drill.md`), and manifest-verified fail-closed cleanup (verified never to delete user/existing volumes).

---

## 5. Local Demo Environment and Acceptance Results (WP-6.6 to WP-6.11)

- **Isolated Local Demo Stack (`stockflow-demo`, `http://localhost:8080`):**
  - `scripts/demo-up.ps1`: validates Docker Engine, checks project collisions on `-Init`, runs a **pre-start Docker Compose JSON port-binding preflight** (`WEB_BIND_ADDRESS=127.0.0.1`, single `80/tcp` binding on `web`, zero host ports on `app`/`scheduler`/`db`) before building or starting containers, and runs an independent **post-start `docker inspect` check** that executes non-destructive `docker compose stop web` (never `down -v` or `prune`) on failure.
  - `scripts/demo-down.ps1`: stops containers and removes only the project network while preserving `stockflow-demo_mysql_data` and `stockflow-demo_storage_private`.
  - `scripts/demo-init.ps1`: uses a **mixed provisioning workflow** (Artisan CLI for Admin/migrations/seeders, container-side PHP/Eloquent over stdin for initial Manager/Staff/Viewer user records and incomplete-init password sync, and production HTTP APIs for role assignment, customer registration, and all business data). Hardened during independent Human Review to:
    - Protect and verify `.stockflow-demo` directory and `credentials.txt` NTFS ACLs (current Windows user SID only, inheritance disabled, `icacls` `$LASTEXITCODE` checked, `Get-Acl` verified) **before** reading or writing credentials, plus post-write ACL verification.
    - Verify full Demo business state before skipping provisioning: exact single role assignment and `account_country` for all 6 accounts, 3 active categories, 6 active products with `MYR`/`SGD`/`USD` prices, valid UUID v4 private image files on `product_images`, non-negative `current_stock` + matching initial `Stock In`, usable matching-country default saved addresses for MY & SG customers, and exact sample order states (Order `#1` `Processing`/`Paid`, Order `#2` `Pending`/`Unpaid`, Order `#3` `Cancelled`/`Unpaid` with 1-to-1 `Cancellation Restoration` matching `order_id`, `restores_transaction_id`, `inventory_id`, `product_id`, and `quantity`). Refuses unsafe auto-repair on inconsistent business state.
  - `scripts/demo-tunnel-up.ps1`: strictly restricts `WEB_BIND_ADDRESS` to `127.0.0.1`, verifies internal zero-HostPort bindings, `web` single loopback binding, `/api/ready` (`200`), security warning, and explicit `YES` confirmation before invoking `cloudflared`. **Prepared and verified with mock guards only — NOT launched live.**
- **WP-6.9 Acceptance Testing ([WP_6_9_DEMO_ACCEPTANCE.md](./WP_6_9_DEMO_ACCEPTANCE.md)):**
  - **Reconciled Result:** **40 / 40 PASS** (`0 FAIL`, `0 NOT VERIFIED`) across Infrastructure (`7`), Auth/RBAC (`12`), Product & Inventory (`7`), Order Lifecycle (`5`), Persistence (`3`), and Security (`6`), combining `36` automated PowerShell assertions + `2` direct `curl.exe` verification checks (`E.1`, `F.3`) + `2` setup/cross-referenced observations (`A.6`, `F.5`), with all historical non-zero runs transparently preserved in the execution log.

---

## 6. Documentation and Portfolio Preparation (WP-6.10 & WP-6.11)

- Updated [README.md](../README.md) with accurate project overview, Windows/Bash setup steps, 4-service Local Docker Demo quick-start, screenshot placeholders (no fabricated images), security notes, honest known limitations, and documentation index.
- Authored [DEMO_GUIDE.md](./DEMO_GUIDE.md), [WP_6_9_DEMO_ACCEPTANCE.md](./WP_6_9_DEMO_ACCEPTANCE.md), and [INTERVIEW_DEMO_GUIDE.md](./INTERVIEW_DEMO_GUIDE.md).
- Synchronized [IMPLEMENTATION_STATUS.md](./IMPLEMENTATION_STATUS.md), [API_DOCUMENTATION.md](./API_DOCUMENTATION.md), [SYSTEM_ARCHITECTURE.md](./SYSTEM_ARCHITECTURE.md), [SYSTEM_WORKFLOW.md](./SYSTEM_WORKFLOW.md), [ERD.md](./ERD.md), and [DATABASE_DESIGN.md](./DATABASE_DESIGN.md) against actual repository code and migrations (`27` files).

---

## 7. Verification Evidence Summary

All results below reflect commands actually executed during Week 7 and accepted review passes:

- **Backend Automated Suites (Guarded MySQL `stockflow_test`, Days 2–4 & WP-6.1–WP-6.2):** Unit, Feature, multi-process MySQL concurrency tests (Checkout, Payment Simulation/Recovery/Expiry, Order Cancellation), Readiness, Trusted Proxy, HTTP `413`, and Product Image API tests (including partial-write storage failure cleanup) passed; PHP syntax checks (`php -l`) and Laravel Pint passed on modified backend files.
- **Frontend Automated Suites (Day 5 + `D5-01`/`D5-02` + WP-6.3):** `node:test` suites (including registration password character/UTF-8 byte boundaries, Checkout non-default address selection, and Product Image binary-header MIME match validation), `oxlint` (`0` warnings/`0` errors), `tsc -b` (`0` errors), and `vite build` passed.
- **WP-6.5 Docker Runtime Validation:** Multi-stage `docker compose build` passed (pinned `node:24.11.0-alpine`); all 4 services booted healthy; live same-origin SPA/API, `/up`, `/api/ready`, scheduler logs, coordinated backup, and isolated disposable restore drill passed.
- **WP-6.9 Local Demo Acceptance:** **40 / 40 PASS** reconciled in [WP_6_9_DEMO_ACCEPTANCE.md](./WP_6_9_DEMO_ACCEPTANCE.md) (Optional Quick Tunnel intentionally **NOT EXECUTED**).
- **WP-6.6–WP-6.11 Final Hardening Verification (Windows PowerShell `5.1.26100.10248`):**
  - `verify_final_remediation.ps1`: **56 / 56 PASS** (`exit 0`) — PowerShell 5.1 AST checks, directory/file ACL positive & negative tests, Compose JSON preflight & post-start `stop web` fail-safe E2E tests, mock `cloudflared` non-launch E2E tests, and initialization completeness checks.
  - `verify_final_completeness.ps1`: **37 / 37 PASS** (`exit 0`) — preserved ACL-before-read tests, exact single-role positive/negative tests, Order `#3` `Cancelled`/`Unpaid` + 1-to-1 `Cancellation Restoration` relationship/quantity tests, inventory `current_stock` non-negative & initial `Stock In` sanity tests, read-only live probe against `stockflow-demo` DB (`IsComplete = True`, `0` missing, `0` invalid), and preservation checks confirming credentials, 4 healthy containers, 2 named volumes, and `0` `cloudflared` processes.

---

## 8. Accepted Minor Findings and Known Limitations

### Accepted WP-6.5 Minor Findings (Verdict: `PASS WITH MINOR FINDINGS`)
1. **`WP65-F03` — Windows Git Bash Host-Path Conversion:** Executing `scripts/backup.sh` or `scripts/restore-drill.md` from Windows Git Bash requires `cygpath -w` when `/tmp/...` host paths are combined with `MSYS_NO_PATHCONV=1` (Linux hosts are unaffected).
2. **`WP65-F04` — Duplicate `X-Content-Type-Options: nosniff` Header on Product Images:** Both Laravel and Nginx emit `X-Content-Type-Options: nosniff` on Product Image responses; harmless and documented.
3. **Pre-Existing Frontend npm Lockfile Issue:** `@emnapi/wasi-threads@2.2.0` is marked extraneous in `frontend/package-lock.json`, alongside two pre-existing `npm audit` advisories (lockfile preserved unmodified during `WP65-F01` after pinning `node:24.11.0-alpine`).

*Notes on addressed/preserved WP-6.5 items:* `WP65-F02` (the `-e XDG_CONFIG_HOME=/tmp` requirement/workaround for container-side `mysql`/`mysqldump`) was addressed and incorporated directly into `scripts/restore-drill.md` rather than remaining unresolved. The local WP-6.5 backup directory outside the Git repository is simply a preserved local artifact, not a WP-6.5 minor finding or defect.

### Known Project & Verification Limitations
- **Pre-Existing MySQL Test-User Privilege Limitation (`ProductApiTest.php`):** Five test declarations (9 dataset cases) running `CREATE TEMPORARY TABLE` SKU migration/rollback-preflight probes fail with MySQL error `1044` under `stockflow_test_user`. Database grants and `TestCase.php` MySQL safeguards were never weakened, and SQLite is never used. Accordingly, the complete unfiltered backend suite is not claimed green while this environment grant limitation remains.
- **Simulated Payments Only:** Payment attempts (`card`, `bank_transfer`, `e_wallet`) are simulated; no real payment gateway or monetary transfer exists.
- **Cloudflare Quick Tunnel Not Launched Live:** `scripts/demo-tunnel-up.ps1` was validated statically and with mock binaries; no live public tunnel URL was created.
- **No Live Mutating Partial-Recovery Test on `stockflow-demo`:** Partial-recovery and unrepairable-state fail-closed branches in `scripts/demo-init.ps1` were verified via synthetic unit/state tests plus read-only probing of the live `stockflow-demo` DB so existing Demo data and credentials remained intact.
- **Single-Run Monolithic WP-6.9 Re-Execution Not Performed:** The 40/40 WP-6.9 matrix reconciles Runs #3, #8, #10, and #11 rather than re-running mutating tests against the preserved Demo DB.
- **Screenshots Pending:** `README.md` intentionally uses honest placeholder markers until screenshots are captured from a live local Demo session.

---

## 9. Deferred Items and Explicit Non-Goals

- Production VPS provisioning, public domain setup, and public TLS reverse-proxy deployment.
- Real payment gateway integration (Stripe/FPX), real refunds, or financial ledger reconciliation.
- Third-party courier APIs, shipping-rate configuration engines, or automatic FX conversion.
- Reporting/analytics dashboards, password recovery / email verification flows, Redis/external queue workers, and formal load or external penetration testing.

---

## 10. Final Project Status and Git Commit References

- **Local MVP & Docker Demo Implementation:** **Completed & Accepted** across all Week 7 business modules, Product Images, Docker packaging/validation, and Local Docker Demo deliverables.
- **Synchronized Week 7 Git Commits on `main` (`origin/main`):**
  1. `21509e4` — `feat: complete Week 7 inventory and commerce MVP` (`138 files`)
  2. `1e563cf` — `docs: update README with project overview and setup guide` (`1 file`)
  3. `f61030f` — `feat: complete Docker readiness and product image integration` (`26 files`)
  4. `0707b8553c188317b09269d5f5cd0c0c9e59df64` — `feat(docker): add 4-service Docker packaging and backup/restore workflow` (`14 files`)
  5. `b575620ab4774cca6d5d553141ec5bd16b86c6ce` — `feat(demo): add isolated local Docker demo scripts, acceptance report, and guides` (`9 files`)
- **Closeout Documentation Sync:** Pending independent Human Review and explicit commit/push authorization.
