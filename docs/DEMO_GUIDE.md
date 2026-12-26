# StockFlow — Local Docker Demo & Optional Tunnel Guide

This guide explains how to run StockFlow locally at **zero cost (RM0)** on Windows + Docker Desktop for portfolio demonstrations, technical interviews, and end-to-end feature walkthroughs.

---

## 1. Architecture Overview

The local Docker Demo runs the complete four-service StockFlow stack under a dedicated, isolated Compose project name (`stockflow-demo`):

- **`web`** (`nginx:1.27-alpine`, built with pinned `node:24.11.0-alpine`): Serves the React SPA and reverse-proxies `/api/*`, `/sanctum/csrf-cookie`, and `/up` to PHP-FPM. Binds **loopback only** (`127.0.0.1:8080`).
- **`app`** (`php:8.4-fpm-bookworm`, non-root `www-data`): Runs the Laravel 13 API. No host port published.
- **`scheduler`** (shared backend image, non-root `www-data`): Runs `php artisan schedule:work` for payment recovery and 24-hour unpaid order expiration. No host port published.
- **`db`** (`mysql:8.4`): Dedicated demo MySQL database (`stockflow_demo`) on persistent volume `stockflow-demo_mysql_data`. No host port published.

Because it uses `-p stockflow-demo` and dedicated named volumes (`stockflow-demo_mysql_data` and `stockflow-demo_storage_private`), it is completely isolated from any local MySQL development database, QA accounts, or other Docker projects.

---

## 2. Prerequisites

- **Windows 10/11** with **Docker Desktop** running (green **Engine Running** status, Linux containers mode).
- Host port `8080` available on `127.0.0.1` (configurable in `docker/.env.demo` if already in use).

---

## 3. First-Time Demo Initialization

Run the initialization script once from the repository root in PowerShell:

```powershell
.\scripts\demo-up.ps1 -Init
```

What `-Init` does automatically:
1. Checks Docker Engine health, checks that `stockflow-demo` has no pre-existing resource collision, and checks that port `8080` is free.
2. Copies [docker/.env.demo.example](../docker/.env.demo.example) to private, gitignored `docker/.env.demo` and generates random local `DB_PASSWORD`, `MYSQL_ROOT_PASSWORD`, and Laravel `APP_KEY` without printing them.
3. Builds the Docker images (`stockflow-backend:latest` and `stockflow-web:latest`).
4. Boots the isolated MySQL 8.4 container and runs explicit `php artisan migrate --force` and `php artisan db:seed --force`.
5. Runs a pre-start Docker Compose port-binding preflight (`WEB_BIND_ADDRESS=127.0.0.1`, single `80/tcp` binding on `web`, zero host ports on `app`, `scheduler`, and `db`), starts all four services (`web`, `app`, `scheduler`, `db`), waits until every container is `healthy`, and runs an independent post-start `docker inspect` verification (stopping `web` non-destructively while preserving volumes if verification fails).
6. Calls [scripts/demo-init.ps1](../scripts/demo-init.ps1) to provision isolated Demo accounts and realistic Demo business data using a mixed provisioning workflow (official Artisan CLI for Admin, container-side PHP/Eloquent over stdin for initial internal user creation and partial-recovery password sync, and production HTTP APIs for role assignment, customer registration, catalogue, images, inventory, addresses, cart, checkout, payment simulation, and order operations).

Open the application at: **http://localhost:8080**

---

## 4. Daily Start & Stop (Preserving Demo Data)

### Start the existing Demo stack
```powershell
.\scripts\demo-up.ps1
```
Reuses existing `stockflow-demo_mysql_data` and `stockflow-demo_storage_private` volumes without re-seeding or overwriting data. Pass `-Rebuild` if you have updated code and want to rebuild images.

### Stop the Demo stack (non-destructive)
```powershell
.\scripts\demo-down.ps1
```
Stops and removes only `stockflow-demo` containers and its internal network. **Never runs `down -v`** — database records and uploaded private Product Images persist across restarts.

---

## 5. Demo Accounts & Credentials Provisioning

Demo accounts are completely separate from QA accounts and use the `@demo.stockflow.local` domain. Passwords are **never hardcoded** in the repository, seeders, Docker images, or README.

During `.\scripts\demo-up.ps1 -Init`, [scripts/demo-init.ps1](../scripts/demo-init.ps1) creates and locks `%USERPROFILE%\.stockflow-demo` and `%USERPROFILE%\.stockflow-demo\credentials.txt` with current-user-SID-only NTFS ACLs (`icacls /inheritance:r`) and verifies both ACLs via `Get-Acl` **before** writing unique cryptographic random passwords for the six accounts (failing closed and stopping initialization if ACL enforcement or verification fails):

```text
%USERPROFILE%\.stockflow-demo\credentials.txt
```

| Demo Account | Role | Country / Currency | Provisioning Path |
|---|---|---|---|
| `demo.admin@demo.stockflow.local` | Admin | — | Official CLI `php artisan stockflow:create-first-admin --password-stdin` (container-side Eloquent password sync only when resuming an incomplete init) |
| `demo.manager@demo.stockflow.local` | Manager | — | Container-side PHP/Eloquent user record creation (stdin JSON) + Admin HTTP API `PUT /api/users/{id}/roles` |
| `demo.staff@demo.stockflow.local` | Staff | — | Container-side PHP/Eloquent user record creation (stdin JSON) + Admin HTTP API `PUT /api/users/{id}/roles` |
| `demo.viewer@demo.stockflow.local` | Viewer | — | Container-side PHP/Eloquent user record creation (stdin JSON) + Admin HTTP API `PUT /api/users/{id}/roles` |
| `demo.customer.my@demo.stockflow.local` | Customer | `MY` (`MYR`) | Production HTTP API `POST /api/register` (container-side password sync only when resuming an incomplete init) |
| `demo.customer.sg@demo.stockflow.local` | Customer | `SG` (`SGD`) | Production HTTP API `POST /api/register` (container-side password sync only when resuming an incomplete init) |

All business data (Categories, Products, Multi-Currency Prices, Private PNG Product Images, Stock In, Stock Adjustment, Saved Addresses + default designation, Cart, Atomic Checkout, Payment Simulation, Order Status progression, and Order Cancellation) is provisioned through StockFlow's production HTTP APIs.

### Pre-Seeded Demo Dataset
- **3 Categories:** `Smart Electronics`, `Workspace Essentials`, `Storage & Networking`
- **6 Products:** `DEMO-KB-001` through `DEMO-RTR-006`, each with `MYR`/`SGD`/`USD` pricing, private UUID PNG Product Images, and initial `Stock In` inventory
- **Sample Stock Adjustment:** `-2` cycle-count write-off on `DEMO-HUB-004`
- **3 Sample Orders:**
  - **Order #1** (`demo.customer.my`, `MYR`): Paid via simulated card payment and advanced to `Processing` (ready for Staff Fulfilment view)
  - **Order #2** (`demo.customer.my`, `MYR`): Left `Pending` / `Unpaid` (ready for live Payment Simulation or Cancellation demo)
  - **Order #3** (`demo.customer.sg`, `SGD`): Cancelled after checkout (demonstrating `Sales Deduction` + `Cancellation Restoration` in Transaction History)

---

## 6. Optional External Demo Access (Cloudflare Quick Tunnel — RM0)

> **Not required for local demos or WP-6.x acceptance.** Use only when you explicitly want to share a temporary live demo link during a remote interview.

Official Cloudflare Quick Tunnel documentation:  
https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/do-more-with-tunnels/trycloudflare/

### Install `cloudflared` on Windows (Free, No Account or Domain Required)
```powershell
winget install --id Cloudflare.cloudflared
```

### Start a Temporary Tunnel
With the local `stockflow-demo` stack already running:
```powershell
.\scripts\demo-tunnel-up.ps1
```

### Operational & Security Rules
- **Forwards strictly to `http://127.0.0.1:8080`** (Nginx `web` only). MySQL, PHP-FPM, Scheduler, and Docker APIs remain completely unexposed.
- **No Cloudflare credentials saved** and **no paid domain required**.
- **Temporary URL with no SLA:** The generated `https://<random>.trycloudflare.com` URL exists only while your machine, Docker Desktop, and the terminal window remain running. Press `Ctrl+C` to close it immediately after your demo.
- **Never expose real personal/customer data** and **never share Admin demo credentials publicly**.
- **Do not weaken security:** Never set `TRUSTED_PROXIES=*`, never open internal host ports, and never disable Laravel authentication or RBAC.
- **Proxy Chain & Stateful Login Note:**
  - `cloudflared` connects from the host to `127.0.0.1:8080` → Docker `web` (`172.28.0.250`) → `app`. Because `TRUSTED_PROXIES` remains pinned to `172.28.0.250` (not `*`), Laravel rejects spoofed forwarding headers and sees `172.28.0.1` as the peer address (meaning login/register rate limits are shared across Quick Tunnel visitors unless Cloudflare's published IP ranges are explicitly configured).
  - Public catalogue browsing works immediately over a Quick Tunnel URL. Because `SANCTUM_STATEFUL_DOMAINS` and `CORS_ALLOWED_ORIGINS` default to `localhost:8080` / `http://localhost:8080`, authenticated SPA cookie login over a `trycloudflare.com` hostname requires temporarily adding that exact temporary hostname/origin to `docker/.env.demo` (and restarting `app`), then reverting it after the demo.

---

## 7. Backup & Restore

Coordinated backup and isolated disposable restore procedures are documented in:
- [scripts/backup.sh](../scripts/backup.sh)
- [scripts/restore-drill.md](../scripts/restore-drill.md)

---

## 8. Known Limitations

- **Local Demo Scope:** Designed for local Docker Desktop demonstrations at RM0 — not a 24/7 production hosting environment.
- **Simulated Payments Only:** Payment attempts (`card`, `bank_transfer`, `e_wallet`) are simulated; no real payment gateway or financial transaction occurs.
- **Local HTTP Cookies:** `docker-compose.local.yml` sets `SESSION_SECURE_COOKIE=false` strictly for local HTTP testing; production HTTPS deployments must use [docker-compose.yml](../docker-compose.yml) alone with `SESSION_SECURE_COOKIE=true` behind a TLS reverse proxy.
- **Windows Git Bash Path Note:** Running `scripts/backup.sh` or `scripts/restore-drill.md` from Windows Git Bash requires `cygpath -w` for host-side paths when combined with `MSYS_NO_PATHCONV=1` (Linux hosts are unaffected).
