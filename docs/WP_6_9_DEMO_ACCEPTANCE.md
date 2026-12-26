# StockFlow — WP-6.9 Demo Acceptance Testing Report

**Date:** 2026-12-25  
**Target Environment:** Isolated Local Docker Demo (`Compose project: stockflow-demo`, `http://localhost:8080`)  
**Git Baseline:** Branch `main` @ `f61030f65e3b8fffa5049d4902cc8721e1cf682a`  
**Status:** **PASS** (40 of 40 matrix checks reconciled with evidence; Optional Cloudflare Quick Tunnel intentionally **NOT EXECUTED** per WP-6.8 authorization boundary)

---

## 1. Environment & Isolation Summary

- **Compose Project:** `stockflow-demo` (completely isolated from local development MySQL and QA accounts)
- **Containers:** `stockflow-demo-web-1`, `stockflow-demo-app-1`, `stockflow-demo-scheduler-1`, `stockflow-demo-db-1`
- **Volumes:** `stockflow-demo_mysql_data`, `stockflow-demo_storage_private`
- **Network:** `stockflow-demo_stockflow_internal` (`172.28.0.0/24`, gw `172.28.0.1`, `web` IP `172.28.0.250`, `TRUSTED_PROXIES=172.28.0.250`)
- **Demo Accounts Used (dedicated demo emails only; credentials generated locally and never logged or committed):**
  - `demo.admin@demo.stockflow.local` (`Admin`)
  - `demo.manager@demo.stockflow.local` (`Manager`)
  - `demo.staff@demo.stockflow.local` (`Staff`)
  - `demo.viewer@demo.stockflow.local` (`Viewer`)
  - `demo.customer.my@demo.stockflow.local` (`Customer`, `MY`)
  - `demo.customer.sg@demo.stockflow.local` (`Customer`, `SG`)

---

## 2. Reconciled Check Count & Discrepancy Explanation (36 vs. 40)

The previous summary stated "36 acceptance checks passed" while the matrix contained **40 individual rows** (`7 + 12 + 7 + 5 + 3 + 6 = 40`). The exact reconciliation is:

- **36 Automated PowerShell Assertions Passed Directly:**
  - `30` passed automated assertions in `scratch/wp69_demo_acceptance.ps1` (Run #2, `task-4074`: Infrastructure 6, Auth/RBAC 12, Product & Inventory 7, Order Lifecycle 5).
  - `6` passed automated assertions in `scratch/wp69_part2_checks.ps1` (Run #2: Persistence 2, Security 4).
- **2 Direct `curl.exe` Verification Checks (`exit 0`) Superseding 2 Script Assertion Failures:**
  - Persistence row E.1 (`GET http://localhost:8080/api/products/1` after restart) and Security row F.3 (`POST http://localhost:8080/api/products/1/image` 3.5 MB → `413 JSON PAYLOAD_TOO_LARGE`).
- **2 Cross-Referenced / Setup-Phase Observations (not standalone assertions inside the acceptance scripts):**
  - Infrastructure row A.6 (`Database connectivity & migrations/seeders`): directly verified during `.\scripts\demo-up.ps1 -Init` (`task-4005`, 27 migrations + 2 seeders `DONE`) and indirectly verified by `/api/ready` (`SELECT 1`) and DB-backed API reads/writes.
  - Security row F.5 (`No database host port exposed`): directly verified inside the automated `Only web publishes loopback port 8080` assertion in `scratch/wp69_demo_acceptance.ps1`, which inspected `db`, `app`, and `scheduler` `NetworkSettings.Ports`.

**Total Matrix Rows Accounted For:** `36 automated script assertions + 2 direct curl.exe checks + 2 setup/cross-referenced observations = 40 / 40 PASS` (`0 FAIL`, `0 NOT VERIFIED`).

---

## 3. Complete Chronological Execution Log (Historical Failures Preserved)

All runs — including earlier non-zero runs and the exact final runs that superseded them — are preserved below:

| # | Script / Command | Actual Exit Code | Outcome & Explanation |
|---|---|---|---|
| 1 | PowerShell AST syntax check across `demo-up.ps1`, `demo-down.ps1`, `demo-init.ps1`, `demo-tunnel-up.ps1` + `git check-ignore` | `0` | All 4 scripts parsed with `0` errors; `docker/.env.demo` ignored, `docker/.env.demo.example` tracked |
| 2 | `docker compose -p stockflow-demo --env-file docker/.env.demo.example -f docker-compose.yml -f docker-compose.local.yml config --quiet` | `0` | Valid Compose configuration |
| 3 | `.\scripts\demo-up.ps1 -Init` (initial run, `task-4005`) | `1` | Steps `[1/5]`–`[4/5]` succeeded (images built, `APP_KEY` generated, 27 migrations + `RoleSeeder` + `CurrencySeeder` `DONE`, all 4 containers `healthy`). Step `[5/5]` (`demo-init.ps1`) failed on SQL quoting; superseded by runs #4–#5 |
| 4 | `.\scripts\demo-init.ps1` (intermediate fixes for PS 5.1 UTF-8 BOM, `cost_price`, `New-SolidPngBytes` Int64 CRC, and `PATCH /saved-addresses/{id}/default`) | `1` (historical retries) | Each script defect was diagnosed and fixed without changing backend logic |
| 5 | `.\scripts\demo-init.ps1` (final provisioning run, `task-4058`) | `0` | Provisioned 6 demo accounts, 3 categories, 6 multi-currency products with PNG images, stock movements, 2 saved addresses, and 3 sample orders |
| 6 | `.\scripts\demo-init.ps1` (idempotency re-run) + `.\scripts\demo-down.ps1` + daily `.\scripts\demo-up.ps1` (`task-4063`) | `0` / `0` / `0` | Idempotent skip passed; `demo-down.ps1` preserved both volumes; daily `demo-up.ps1` booted all 4 containers `healthy` with `/up -> 200`, `/api/ready -> 200` |
| 7 | `scratch/wp69_demo_acceptance.ps1` (Run #1 — historical failure) | `1` | Failed on 3 test-script contract mismatches (`PUT /api/products/{id}` rejects immutable `sku`; `POST /adjustments` returns `201`, not `200`; `InventoryResource` field is `current_stock`, not `quantity`); fixed in script |
| 8 | `scratch/wp69_demo_acceptance.ps1` (Run #2 — `task-4074`, **final run for Categories A–D**) | `1` | **30 / 30 automated assertions PASSED** (Infrastructure 6, Auth/RBAC 12, Product & Inventory 7, Order Lifecycle 5), then aborted at line 239 when PowerShell 5.1 `$ErrorActionPreference='Stop'` treated `docker compose restart`'s stderr progress line as a `NativeCommandError` (restart still completed) |
| 9 | `scratch/wp69_part2_checks.ps1` (Run #1 — historical failure) | `1` | Failed at line 58 under `Set-StrictMode` (`@()` wrapper missing on `Where-Object` result); fixed in script |
| 10 | `scratch/wp69_part2_checks.ps1` (Run #2 — **final run for Categories E–F automated assertions**) | `1` | **6 / 8 automated assertions PASSED** (E.2, E.3, F.1, F.2, F.4, F.6); 2 assertions failed due to test-script expectations (E.1 searched for `DEMO-KB-001` in Visitor `GET /api/products/1`, which intentionally hides internal `sku`, despite `HTTP 200`; F.3 `.NET HttpWebRequest` dropped the response body on Nginx `Connection: close` despite `HTTP 413`). Superseded by Run #11 |
| 11 | Direct `curl.exe` verification (`curl.exe -sS http://localhost:8080/api/products/1` + `curl.exe -sS -i -X POST -F "image=@wp69_35mb.bin" http://localhost:8080/api/products/1/image`) | `0` | **Superseded E.1 & F.3:** confirmed `GET /api/products/1` returned `HTTP 200` with `"name":"Mechanical Keyboard TKL"` and `"image_reference":"f1a358db-1f45-481c-b3ed-22e4eafe9411.png"`, and 3.5 MB upload returned `HTTP/1.1 413 Request Entity Too Large` with `Content-Type: application/json`, `Cache-Control: no-store`, and `{"error":{"code":"PAYLOAD_TOO_LARGE","message":"The request payload is too large."}}` |

---

## 4. Per-Check Evidence Matrix (All 40 Rows)

### A. Infrastructure (7 rows)

| ID | Check | Evidence Type | Source Run | Expected | Actual Result | Status |
|---|---|---|---|---|---|---|
| A.1 | All 4 containers healthy (`web`, `app`, `scheduler`, `db`) | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `healthy` | All 4 `healthy` | **PASS** |
| A.2 | Host port exposure (only `web` on `127.0.0.1:8080`) | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | Only `web` on `127.0.0.1:8080` | `web=127.0.0.1:8080->80/tcp`; `app`/`scheduler`/`db` `null` | **PASS** |
| A.3 | `GET /` serves React SPA | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `200` React SPA HTML | `HTTP 200`, `<!doctype html>` | **PASS** |
| A.4 | `GET /up` liveness | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `200` | `HTTP 200` | **PASS** |
| A.5 | `GET /api/ready` readiness | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `200 {"status":"ready"}` | `HTTP 200 {"status":"ready"}` | **PASS** |
| A.6 | Database connectivity & migrations/seeders | Setup-phase CLI observation + `/api/ready` | Run #3 (`demo-up.ps1 -Init`) + Run #8 | 27 migrations, 5 roles, 3 currencies | All 27 migrations + `RoleSeeder` + `CurrencySeeder` `DONE`; live DB queries succeeded | **PASS** |
| A.7 | Scheduler executes both scheduled commands | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | Both commands in logs | `stockflow:recover-payment-finalizations` & `stockflow:expire-unpaid-orders` observed | **PASS** |

### B. Authentication & Authorization (12 rows)

| ID | Check | Evidence Type | Source Run | Expected | Actual Result | Status |
|---|---|---|---|---|---|---|
| B.1 | Admin login (`demo.admin@demo.stockflow.local`) | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `200`, role `Admin` | `HTTP 200`, `Admin` | **PASS** |
| B.2 | Manager login (`demo.manager@demo.stockflow.local`) | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `200`, role `Manager` | `HTTP 200`, `Manager` | **PASS** |
| B.3 | Staff login (`demo.staff@demo.stockflow.local`) | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `200`, role `Staff` | `HTTP 200`, `Staff` | **PASS** |
| B.4 | Viewer login (`demo.viewer@demo.stockflow.local`) | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `200`, role `Viewer` | `HTTP 200`, `Viewer` | **PASS** |
| B.5 | Customer logins (`MY` & `SG`) | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `200`, role `Customer` | Both `HTTP 200` | **PASS** |
| B.6 | Unauthenticated `GET /api/inventory` | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `401 UNAUTHENTICATED` | `HTTP 401` | **PASS** |
| B.7 | Viewer `POST /api/categories` | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `403 FORBIDDEN` | `HTTP 403` | **PASS** |
| B.8 | Staff `POST /api/inventory/1/adjustments` | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `403 FORBIDDEN` | `HTTP 403` | **PASS** |
| B.9 | Customer `GET /api/inventory` | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `403 FORBIDDEN` | `HTTP 403` | **PASS** |
| B.10 | Viewer `GET /api/staff/orders/1/fulfilment` | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `403 FORBIDDEN` | `HTTP 403` | **PASS** |
| B.11 | Cross-customer order access (`Customer SG` → Order `#1`) | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `403` or `404` | `HTTP 404` | **PASS** |
| B.12 | Missing `X-XSRF-TOKEN` on `POST /api/categories` | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `419` CSRF mismatch | `HTTP 419` | **PASS** |

### C. Product & Inventory (7 rows)

| ID | Check | Evidence Type | Source Run | Expected | Actual Result | Status |
|---|---|---|---|---|---|---|
| C.1 | Category listing (`GET /api/categories`) | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `200`, ≥ 3 categories | `HTTP 200`, `count=3` | **PASS** |
| C.2 | Product listing (`GET /api/products`) | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `200`, ≥ 6 products | `HTTP 200`, `count=7` (incl. temp item) | **PASS** |
| C.3 | Manager create & edit product (`POST` / `PUT`) | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `201` / `200` | `create=201`, `edit=200` (archived afterward) | **PASS** |
| C.4 | Product Image upload & retrieval (`POST` / `GET /image`) | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `200`, `image/png`, exact bytes | `HTTP 200`, `image/png`, `68` bytes matched | **PASS** |
| C.5 | Inventory listing (`GET /api/inventory`) | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `200` | `HTTP 200`, `items=8` | **PASS** |
| C.6 | Manager Stock Adjustment (`POST /api/inventory/{id}/adjustments`) | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `201` | `HTTP 201` | **PASS** |
| C.7 | Transaction History (`GET /api/inventory/transactions`) | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `200`, all 4 movement types | `Stock In`, `Stock Adjustment`, `Sales Deduction`, `Cancellation Restoration` | **PASS** |

### D. Order Lifecycle (5 rows)

| ID | Check | Evidence Type | Source Run | Expected | Actual Result | Status |
|---|---|---|---|---|---|---|
| D.1 | Customer order listing scoped to own orders | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `200`, own orders only | `HTTP 200`, `cust_my_orders=2` | **PASS** |
| D.2 | Internal Manager order listing | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `200`, all orders | `HTTP 200`, `all_orders=3` | **PASS** |
| D.3 | Staff Fulfilment packing slip (`GET /api/staff/orders/1/fulfilment`) | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `200`, no financial totals | `HTTP 200`, `total_amount` absent | **PASS** |
| D.4 | Live Checkout + atomic Stock Deduction | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `201`, stock decremented by 1 | `order=4`, `stock=18->17` | **PASS** |
| D.5 | Live Order Cancellation + atomic Inventory Restoration | Automated assertion | Run #8 (`wp69_demo_acceptance.ps1`) | `200`, stock restored by 1 | `stock=17->18` | **PASS** |

### E. Persistence (3 rows, after `docker compose restart db app web`)

| ID | Check | Evidence Type | Source Run | Expected | Actual Result | Status |
|---|---|---|---|---|---|---|
| E.1 | Database product record persists (`GET /api/products/1`) | Direct `curl.exe` verification | Run #11 (superseding Run #10 script check) | `200`, product & `image_reference` intact | `HTTP 200`, `"name":"Mechanical Keyboard TKL"`, `"image_reference":"f1a358db-..."` (Visitor privacy hides `sku`) | **PASS** |
| E.2 | Private Product Image persists (`GET /api/products/1/image`) | Automated assertion | Run #10 (`wp69_part2_checks.ps1`) | `200`, `image/png` | `HTTP 200`, `179` bytes `image/png` | **PASS** |
| E.3 | Scheduler remains healthy after restart | Automated assertion | Run #10 (`wp69_part2_checks.ps1`) | `healthy` | `healthy` | **PASS** |

### F. Security (6 rows)

| ID | Check | Evidence Type | Source Run | Expected | Actual Result | Status |
|---|---|---|---|---|---|---|
| F.1 | Dotfiles blocked (`GET /.env`, `GET /.git/HEAD`) | Automated assertion | Run #10 (`wp69_part2_checks.ps1`) | `403` | Both `HTTP 403` | **PASS** |
| F.2 | Unsupported MIME upload (SVG) rejected | Automated assertion | Run #10 (`wp69_part2_checks.ps1`) | `422` | `HTTP 422` | **PASS** |
| F.3 | Oversized upload (> 3 MB) rejected by Nginx | Direct `curl.exe` verification | Run #11 (superseding Run #10 `HttpWebRequest` body read) | `413` JSON `PAYLOAD_TOO_LARGE` | `HTTP 413`, `Content-Type: application/json`, `Cache-Control: no-store`, `PAYLOAD_TOO_LARGE` | **PASS** |
| F.4 | Direct private storage URL blocked from serving files | Automated assertion | Run #10 (`wp69_part2_checks.ps1`) | No PNG binary returned | `Content-Type: text/html` SPA fallback | **PASS** |
| F.5 | No database host port exposed | Automated assertion (cross-ref A.2) | Run #8 (`wp69_demo_acceptance.ps1`) | `db` has no `HostPort` | Verified `null` | **PASS** |
| F.6 | Debug mode disabled inside container | Automated assertion | Run #10 (`wp69_part2_checks.ps1`) | `config('app.debug')=false` | `false` | **PASS** |

---

## 5. Skipped / Not Executed Tests

- **Optional Cloudflare Quick Tunnel (`scripts/demo-tunnel-up.ps1`):** **NOT EXECUTED** (script created and PowerShell syntax-validated only; opening a public URL requires separate explicit user authorization per WP-6.8).
- **Production HTTPS / VPS Deployment:** **NOT APPLICABLE** (out of scope for the Zero-Cost Local Docker Demo target).
