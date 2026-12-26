# StockFlow — Docker Operations, Backup & Disposable Restore Drill Guide

This guide documents operational commands for the four-service Docker Compose stack (`web`, `app`, `scheduler`, `db`), narrow Trusted Proxy verification, coordinated backup execution, and a safe, repeatable restore drill against a **uniquely named disposable** local Compose project.

> **Mandatory Safety Rule:** Never run destructive volume removal (`down -v`) or database restore commands against your active development database, QA accounts, production Docker volumes, or any previously created Docker project. Every restore drill MUST generate a fresh unique Compose project name, pass a pre-flight collision check, record its created resources, and verify current-drill ownership before any teardown.

---

## Part 1 — Environment Setup & Stack Operations

### 1. Copy the Environment Template

#### Local HTTP Docker Smoke Test

Do **not** use the local HTTP override in production (`SESSION_SECURE_COOKIE=false` is strictly for local HTTP testing).

**PowerShell (Windows):**

```powershell
Copy-Item docker/.env.local.example docker/.env.local
```

**Git Bash / WSL / Linux:**

```bash
cp docker/.env.local.example docker/.env.local
```

#### Production HTTPS Deployment

**PowerShell (Windows):**

```powershell
Copy-Item docker/.env.production.example docker/.env.production
```

**Git Bash / WSL / Linux:**

```bash
cp docker/.env.production.example docker/.env.production
```

Edit the copied private env file (gitignored) to set strong unique values for `DB_PASSWORD`, `MYSQL_ROOT_PASSWORD`, `APP_URL`, `SANCTUM_STATEFUL_DOMAINS`, `CORS_ALLOWED_ORIGINS`, and verified network/proxy settings (`DOCKER_INTERNAL_SUBNET`, `DOCKER_INTERNAL_GATEWAY`, `DOCKER_WEB_IP`, `TRUSTED_PROXIES`). Never use `*`, `**`, `REMOTE_ADDR`, `0.0.0.0/0`, or `::/0`.

---

### 1b. Verify Docker Network Subnet & Narrow Trusted Proxy Configuration

`docker-compose.yml` configures an explicit bridge subnet (`DOCKER_INTERNAL_SUBNET`, default `172.28.0.0/24`) with gateway `DOCKER_INTERNAL_GATEWAY` (default `172.28.0.1`) and assigns the Nginx `web` service a predictable static IPv4 (`DOCKER_WEB_IP`, default `172.28.0.250`). This allows Laravel's `TRUSTED_PROXIES` to trust only exact proxy host IP(s) rather than a broad CIDR range.

#### Pre-Flight Subnet Overlap Check (Before First `up`)

Do **not** assume `172.28.0.0/24` is unused on every host or VPS. Check existing host routes and Docker networks first:

**Linux / VPS / WSL:**

```bash
ip route
docker network ls -q | xargs -r docker network inspect --format '{{.Name}}: {{range .IPAM.Config}}{{.Subnet}} {{end}}'
```

**Windows (PowerShell):**

```powershell
route print
docker network ls -q | ForEach-Object { docker network inspect --format '{{.Name}}: {{range .IPAM.Config}}{{.Subnet}} {{end}}' $_ }
```

If `172.28.0.0/24` overlaps any host interface, VPN tunnel, cloud VPC route, or existing Docker network, choose an unused private `/24` subnet (for example `172.30.0.0/24`) and update **all four** aligned variables together in your private `.env` file:

- `DOCKER_INTERNAL_SUBNET` (e.g. `172.30.0.0/24`)
- `DOCKER_INTERNAL_GATEWAY` (e.g. `172.30.0.1`)
- `DOCKER_WEB_IP` (e.g. `172.30.0.250`)
- `TRUSTED_PROXIES`:
  - **Local HTTP (direct browser → `127.0.0.1:8080` → `web` → `app`):** set only `DOCKER_WEB_IP` (e.g. `172.30.0.250`). Only `web` connects to PHP-FPM (`app:9000`); excluding the bridge gateway prevents untrusted local clients from spoofing `X-Forwarded-For`.
  - **Production HTTPS (client → VPS TLS reverse proxy → `127.0.0.1:8080` → `web` → `app`):** set `DOCKER_WEB_IP,DOCKER_INTERNAL_GATEWAY` (e.g. `172.30.0.250,172.30.0.1`). `web` is PHP-FPM's `REMOTE_ADDR`, and `DOCKER_INTERNAL_GATEWAY` is the hop IP that `web`'s Nginx appends via `$proxy_add_x_forwarded_for` when the host TLS proxy connects to `127.0.0.1:8080`. Your VPS TLS proxy **must** strip and overwrite untrusted client-supplied `X-Forwarded-For`, `X-Forwarded-Proto`, `X-Forwarded-Host`, and `X-Forwarded-Port` headers at the edge. If your VPS proxy routes via a different hop IP (for example, an external load balancer or a separate container network), verify the exact hop IP below and list only those verified proxy IPs.

#### Post-Start Proxy Address Verification

After starting the stack (Step 5), verify the live Docker bridge subnet, gateway, and `web` container IPv4 address match your `.env` file:

```bash
# Inspect the active network subnet and gateway (replace 'stockflow' if using a custom -p project name)
docker network inspect stockflow_stockflow_internal \
  --format 'Subnet={{(index .IPAM.Config 0).Subnet}} Gateway={{(index .IPAM.Config 0).Gateway}}'

# Inspect the actual IPv4 address assigned to the web container
WEB_CONTAINER_ID="$(docker compose --env-file docker/.env.production -f docker-compose.yml ps -q web)"
docker inspect --format '{{range .NetworkSettings.Networks}}WebIP={{.IPAddress}} Gateway={{.Gateway}}{{end}}' "$WEB_CONTAINER_ID"
```

Confirm `WebIP` equals `DOCKER_WEB_IP` and `Gateway` equals `DOCKER_INTERNAL_GATEWAY`, and that `TRUSTED_PROXIES` matches only the verified proxy hop IP(s).

---

### 2. Build Docker Images

**Local HTTP stack:**

```bash
docker compose --env-file docker/.env.local -f docker-compose.yml -f docker-compose.local.yml build
```

**Production stack:**

```bash
docker compose --env-file docker/.env.production -f docker-compose.yml build
```

---

### 3. Generate `APP_KEY`

Generate a 32-byte key and paste the output into `APP_KEY=` in your private env file (never commit it):

**Local HTTP stack:**

```bash
docker compose --env-file docker/.env.local -f docker-compose.yml -f docker-compose.local.yml run --rm --no-deps app php artisan key:generate --show
```

**Production stack:**

```bash
docker compose --env-file docker/.env.production -f docker-compose.yml run --rm --no-deps app php artisan key:generate --show
```

---

### 4. Cold-Boot Database & Run Explicit Migrations / Seeders / First Admin

Containers **never** run migrations, seeders, or admin creation automatically on startup.

#### Local HTTP stack:

```bash
# Start MySQL and wait until healthy
docker compose --env-file docker/.env.local -f docker-compose.yml -f docker-compose.local.yml up -d db

# Run migrations explicitly
docker compose --env-file docker/.env.local -f docker-compose.yml -f docker-compose.local.yml run --rm app php artisan migrate --force

# Seed canonical roles and currencies explicitly
docker compose --env-file docker/.env.local -f docker-compose.yml -f docker-compose.local.yml run --rm app php artisan db:seed --force

# Create the initial Admin account once (interactive)
docker compose --env-file docker/.env.local -f docker-compose.yml -f docker-compose.local.yml run --rm app php artisan stockflow:create-first-admin
```

#### Production stack:

```bash
docker compose --env-file docker/.env.production -f docker-compose.yml up -d db
docker compose --env-file docker/.env.production -f docker-compose.yml run --rm app php artisan migrate --force
docker compose --env-file docker/.env.production -f docker-compose.yml run --rm app php artisan db:seed --force
docker compose --env-file docker/.env.production -f docker-compose.yml run --rm app php artisan stockflow:create-first-admin
```

---

### 5. Start the Full Compose Stack

**Local HTTP stack:**

```bash
docker compose --env-file docker/.env.local -f docker-compose.yml -f docker-compose.local.yml up -d
```

**Production stack:**

```bash
docker compose --env-file docker/.env.production -f docker-compose.yml up -d
```

---

### 6. Check Container Health, Readiness, and Logs

**Local HTTP stack:**

```bash
docker compose --env-file docker/.env.local -f docker-compose.yml -f docker-compose.local.yml ps
docker compose --env-file docker/.env.local -f docker-compose.yml -f docker-compose.local.yml logs --tail=100 web app db
curl -i http://localhost:8080/up
curl -i http://localhost:8080/api/ready
```

**Production stack:**

```bash
docker compose --env-file docker/.env.production -f docker-compose.yml ps
docker compose --env-file docker/.env.production -f docker-compose.yml logs --tail=100 web app db
```

Expected health responses:

- `/up` → HTTP `200` (liveness)
- `/api/ready` → HTTP `200 {"status":"ready"}` when MySQL `SELECT 1` and writable private product-image storage both succeed, or HTTP `503 {"status":"unavailable"}` otherwise.

---

### 7. Inspect Scheduled Task Execution

The `scheduler` container runs `php artisan schedule:work` continuously (executing `stockflow:recover-payment-finalizations --limit=50` and `stockflow:expire-unpaid-orders --limit=50` every minute with database overlap locking).

**Local HTTP stack:**

```bash
docker compose --env-file docker/.env.local -f docker-compose.yml -f docker-compose.local.yml logs -f scheduler
```

**Production stack:**

```bash
docker compose --env-file docker/.env.production -f docker-compose.yml logs -f scheduler
```

---

## Part 2 — Coordinated Backup Procedure

MySQL dumps and private-storage archives are **not** cross-store atomic transactions. Consistency requires a coordinated image-write maintenance window:

1. **Pause Product Image writes:** Stop/pause Product Image upload, replacement, and deletion operations before starting the backup.
2. **Keep image writes paused** until both the MySQL dump and `storage_private` archive finish and pass verification.
3. **Run `scripts/backup.sh`** storing artifacts in a directory **outside** the Git repository (for example, `/var/backups/stockflow` on Linux or a dedicated host folder outside the repo):

**Local HTTP stack example (Git Bash / WSL / Linux):**

```bash
./scripts/backup.sh \
  --output-dir /tmp/stockflow-backups \
  --env-file docker/.env.local \
  -f docker-compose.yml \
  -f docker-compose.local.yml \
  --maintenance-window-confirmed
```

**Production stack example:**

```bash
./scripts/backup.sh \
  --output-dir /path/to/external-backups \
  --env-file docker/.env.production \
  -f docker-compose.yml \
  --maintenance-window-confirmed
```

4. **Verify output:** Confirm the script outputs `Backup completed and verified: <backup-dir>` containing `database.sql.gz`, `storage_private.tar.gz`, `SHA256SUMS`, and `manifest.txt`.
5. **Resume Product Image write operations** only after successful verification.

---

## Part 3 — Disposable Local Restore Drill

This procedure verifies that a backup can be restored cleanly from scratch **without reusing, overlaying, or removing any existing StockFlow development, QA, production, or previously created Docker volumes**.

Execute all steps in the **same** Bash session (Linux, WSL, or Git Bash on Windows; on Git Bash, set `export MSYS_NO_PATHCONV=1` so Docker bind-mount paths are not rewritten).

### Step 1 — Select & Verify Backup Checksums First

```bash
set -euo pipefail

export BACKUP_DIR="/path/to/stockflow-backup-YYYYMMDDTHHMMSSZ"

(
  cd "${BACKUP_DIR}"
  sha256sum -c SHA256SUMS
)
```

Every entry (`database.sql.gz` and `storage_private.tar.gz`) must report `OK`. **Stop immediately** if any checksum fails.

---

### Step 2 — Generate a Unique Drill Project Name & Run Pre-Flight Collision Check

Every drill run **must** use a freshly generated unique Compose project name containing a UTC timestamp and shell PID (never a fixed reusable name). All drill resources are derived from `DRILL_PROJECT`, validated for IPv4 CIDR/address correctness and actual CIDR overlap against every existing Docker network, checked for container/volume/network/file collisions before creation, and recorded in `DRILL_MANIFEST`.

```bash
set -euo pipefail

export DRILL_PROJECT="stockflow-restore-drill-$(date -u +%Y%m%d%H%M%S)-$$"
export DRILL_ENV_FILE="/tmp/${DRILL_PROJECT}.env"
export DRILL_MANIFEST="/tmp/${DRILL_PROJECT}-resources.txt"
export DRILL_MYSQL_VOLUME="${DRILL_PROJECT}_mysql_data"
export DRILL_STORAGE_VOLUME="${DRILL_PROJECT}_storage_private"
export DRILL_NETWORK="${DRILL_PROJECT}_stockflow_internal"

# Choose a free local host port and a non-overlapping private /24 IPv4 subnet
export DRILL_WEB_PORT="8081"
export DRILL_SUBNET="172.29.0.0/24"
export DRILL_GATEWAY="172.29.0.1"
export DRILL_WEB_IP="172.29.0.250"

# --- Portable IPv4 & CIDR validation / overlap helpers (no third-party dependencies) ---
ipv4_to_int() {
  local ip="$1"
  local a b c d octet
  if [[ ! "${ip}" =~ ^([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})$ ]]; then
    return 1
  fi
  a="${BASH_REMATCH[1]}"
  b="${BASH_REMATCH[2]}"
  c="${BASH_REMATCH[3]}"
  d="${BASH_REMATCH[4]}"
  for octet in "${a}" "${b}" "${c}" "${d}"; do
    if [[ "${octet}" =~ ^0[0-9]+$ ]] || (( 10#${octet} < 0 || 10#${octet} > 255 )); then
      return 1
    fi
  done
  printf '%u' $(( (10#${a} << 24) | (10#${b} << 16) | (10#${c} << 8) | 10#${d} ))
}

parse_ipv4_cidr_range() {
  local cidr="$1"
  local require_host_subnet="${2:-false}"
  local ip prefix ip_int mask start end
  if [[ ! "${cidr}" =~ ^([^/]+)/([0-9]{1,2})$ ]]; then
    return 1
  fi
  ip="${BASH_REMATCH[1]}"
  prefix="${BASH_REMATCH[2]}"
  if [[ "${prefix}" =~ ^0[0-9]+$ ]]; then
    return 1
  fi
  ip_int="$(ipv4_to_int "${ip}")" || return 1
  if [[ "${require_host_subnet}" == "true" ]]; then
    if (( 10#${prefix} < 1 || 10#${prefix} > 30 )); then
      return 1
    fi
  else
    if (( 10#${prefix} < 0 || 10#${prefix} > 32 )); then
      return 1
    fi
  fi
  if (( 10#${prefix} == 0 )); then
    mask=0
  else
    mask=$(( (0xFFFFFFFF << (32 - 10#${prefix})) & 0xFFFFFFFF ))
  fi
  start=$(( ip_int & mask ))
  if [[ "${require_host_subnet}" == "true" ]] && (( start != ip_int )); then
    return 1
  fi
  end=$(( start | (0xFFFFFFFF ^ mask) ))
  printf '%u %u\n' "${start}" "${end}"
}

# 1. Validate proposed DRILL_SUBNET, DRILL_GATEWAY, and DRILL_WEB_IP
if ! read -r DRILL_NET_START DRILL_NET_END < <(parse_ipv4_cidr_range "${DRILL_SUBNET}" "true"); then
  echo "ERROR: Invalid DRILL_SUBNET '${DRILL_SUBNET}'. Must be a valid canonical IPv4 CIDR (/1 to /30, zero host bits)." >&2
  exit 1
fi

if ! DRILL_GW_INT="$(ipv4_to_int "${DRILL_GATEWAY}")"; then
  echo "ERROR: Invalid DRILL_GATEWAY '${DRILL_GATEWAY}'. Must be a valid IPv4 address." >&2
  exit 1
fi

if (( DRILL_GW_INT <= DRILL_NET_START || DRILL_GW_INT >= DRILL_NET_END )); then
  echo "ERROR: DRILL_GATEWAY (${DRILL_GATEWAY}) must be a usable host IPv4 address inside DRILL_SUBNET (${DRILL_SUBNET})." >&2
  exit 1
fi

if ! DRILL_WEB_INT="$(ipv4_to_int "${DRILL_WEB_IP}")"; then
  echo "ERROR: Invalid DRILL_WEB_IP '${DRILL_WEB_IP}'. Must be a valid IPv4 address." >&2
  exit 1
fi

if (( DRILL_WEB_INT <= DRILL_NET_START || DRILL_WEB_INT >= DRILL_NET_END )); then
  echo "ERROR: DRILL_WEB_IP (${DRILL_WEB_IP}) must be a usable host IPv4 address inside DRILL_SUBNET (${DRILL_SUBNET})." >&2
  exit 1
fi

if (( DRILL_WEB_INT == DRILL_GW_INT )); then
  echo "ERROR: DRILL_WEB_IP (${DRILL_WEB_IP}) must not equal DRILL_GATEWAY (${DRILL_GATEWAY})." >&2
  exit 1
fi

# 2. Pre-flight collision checks for containers, volumes, network, and temp files
if [[ -n "$(docker ps -a --filter "label=com.docker.compose.project=${DRILL_PROJECT}" -q)" ]]; then
  echo "ERROR: Containers already exist for project ${DRILL_PROJECT}. Choose a different unique DRILL_PROJECT." >&2
  exit 1
fi

if [[ -n "$(docker volume ls --filter "label=com.docker.compose.project=${DRILL_PROJECT}" -q)" ]]; then
  echo "ERROR: Labeled volumes already exist for project ${DRILL_PROJECT}. Choose a different unique DRILL_PROJECT." >&2
  exit 1
fi

if docker volume inspect "${DRILL_MYSQL_VOLUME}" >/dev/null 2>&1; then
  echo "ERROR: Volume ${DRILL_MYSQL_VOLUME} already exists. Choose a different unique DRILL_PROJECT." >&2
  exit 1
fi

if docker volume inspect "${DRILL_STORAGE_VOLUME}" >/dev/null 2>&1; then
  echo "ERROR: Volume ${DRILL_STORAGE_VOLUME} already exists. Choose a different unique DRILL_PROJECT." >&2
  exit 1
fi

if docker network inspect "${DRILL_NETWORK}" >/dev/null 2>&1; then
  echo "ERROR: Network ${DRILL_NETWORK} already exists. Choose a different unique DRILL_PROJECT." >&2
  exit 1
fi

if [[ -e "${DRILL_ENV_FILE}" || -e "${DRILL_MANIFEST}" ]]; then
  echo "ERROR: Temporary drill file already exists (${DRILL_ENV_FILE} or ${DRILL_MANIFEST}). Choose a different unique DRILL_PROJECT." >&2
  exit 1
fi

# 3. Actual IPv4 CIDR overlap detection against all existing Docker networks (fail-closed)
if ! NETWORK_IDS="$(docker network ls -q | tr -d '\r')"; then
  echo "ERROR: Failed to list existing Docker networks. Refusing to continue." >&2
  exit 1
fi

while IFS= read -r net_id; do
  [[ -z "${net_id}" ]] && continue
  if ! net_line="$(docker network inspect --format '{{.Name}}|{{range .IPAM.Config}}{{.Subnet}} {{end}}' "${net_id}" | tr -d '\r')"; then
    echo "ERROR: Failed to inspect Docker network '${net_id}'. Refusing to continue." >&2
    exit 1
  fi
  net_name="${net_line%%|*}"
  net_subnets="${net_line#*|}"
  for existing_cidr in ${net_subnets}; do
    # Skip IPv6 CIDRs when checking IPv4 overlap
    if [[ "${existing_cidr}" == *:* ]]; then
      continue
    fi
    if ! read -r exist_start exist_end < <(parse_ipv4_cidr_range "${existing_cidr}" "false"); then
      echo "ERROR: Unable to parse subnet '${existing_cidr}' on existing Docker network '${net_name}'. Refusing to continue." >&2
      exit 1
    fi
    if (( DRILL_NET_START <= exist_end && exist_start <= DRILL_NET_END )); then
      echo "ERROR: Proposed DRILL_SUBNET (${DRILL_SUBNET}) overlaps existing Docker network '${net_name}' (${existing_cidr})." >&2
      echo "Select another unused private IPv4 subnet, gateway, and web IP (DRILL_SUBNET, DRILL_GATEWAY, DRILL_WEB_IP) and rerun Step 2." >&2
      exit 1
    fi
  done
done <<< "${NETWORK_IDS}"

# 4. Record exact planned resources exclusively owned by this drill run
umask 077
cat > "${DRILL_MANIFEST}" <<EOF
DRILL_CREATED_UTC=$(date -u +%Y-%m-%dT%H:%M:%SZ)
DRILL_PROJECT=${DRILL_PROJECT}
DRILL_MANIFEST=${DRILL_MANIFEST}
DRILL_ENV_FILE=${DRILL_ENV_FILE}
DRILL_MYSQL_VOLUME=${DRILL_MYSQL_VOLUME}
DRILL_STORAGE_VOLUME=${DRILL_STORAGE_VOLUME}
DRILL_NETWORK=${DRILL_NETWORK}
DRILL_WEB_PORT=${DRILL_WEB_PORT}
DRILL_SUBNET=${DRILL_SUBNET}
DRILL_GATEWAY=${DRILL_GATEWAY}
DRILL_WEB_IP=${DRILL_WEB_IP}
BACKUP_DIR=${BACKUP_DIR}
EOF

echo "Collision and CIDR overlap checks passed. Recorded drill manifest at: ${DRILL_MANIFEST}"
cat "${DRILL_MANIFEST}"
```

If any check above fails, **do not continue**; regenerate a fresh `DRILL_PROJECT` (and/or select another unused `DRILL_SUBNET`, `DRILL_GATEWAY`, `DRILL_WEB_IP`, and `DRILL_WEB_PORT`) and rerun Step 2 until it passes cleanly.

---

### Step 3 — Create a Disposable Env File (Separate Port & Non-Overlapping Subnet)

Create `"${DRILL_ENV_FILE}"` outside the Git repository from `docker/.env.local`, replacing port, origin, subnet, and narrow `TRUSTED_PROXIES` values so there is zero conflict with any running local stack:

```bash
set -euo pipefail
umask 077

grep -Ev '^(WEB_PORT|APP_URL|SANCTUM_STATEFUL_DOMAINS|CORS_ALLOWED_ORIGINS|DOCKER_INTERNAL_SUBNET|DOCKER_INTERNAL_GATEWAY|DOCKER_WEB_IP|TRUSTED_PROXIES)=' \
  docker/.env.local > "${DRILL_ENV_FILE}"

cat >> "${DRILL_ENV_FILE}" <<EOF
WEB_PORT=${DRILL_WEB_PORT}
APP_URL=http://localhost:${DRILL_WEB_PORT}
SANCTUM_STATEFUL_DOMAINS=localhost:${DRILL_WEB_PORT}
CORS_ALLOWED_ORIGINS=http://localhost:${DRILL_WEB_PORT}
DOCKER_INTERNAL_SUBNET=${DRILL_SUBNET}
DOCKER_INTERNAL_GATEWAY=${DRILL_GATEWAY}
DOCKER_WEB_IP=${DRILL_WEB_IP}
TRUSTED_PROXIES=${DRILL_WEB_IP}
EOF
```

---

### Step 4 — Boot Only the Disposable `db` Container

```bash
docker compose -p "${DRILL_PROJECT}" \
  --env-file "${DRILL_ENV_FILE}" \
  -f docker-compose.yml \
  -f docker-compose.local.yml \
  up -d db

docker compose -p "${DRILL_PROJECT}" \
  --env-file "${DRILL_ENV_FILE}" \
  -f docker-compose.yml \
  -f docker-compose.local.yml \
  ps
```

Wait until the disposable `db` container reports `healthy`.

---

### Step 5 — Restore the MySQL Dump (Container Environment Variables Only)

This command runs under `set -euo pipefail` and reads `$MYSQL_PASSWORD`, `$MYSQL_USER`, and `$MYSQL_DATABASE` directly from the **disposable `db` container's own environment** inside single quotes:

- No host-shell database environment variables (`DB_PASSWORD`, `DB_USERNAME`, `DB_DATABASE`) are required or expanded on the host.
- Passwords are never exposed in command-line arguments or printed in logs (`MYSQL_PWD` is passed internally via environment inside `db`).
- `set -euo pipefail` preserves pipeline failure detection so a failing or truncated `gunzip -c` causes the command to fail immediately instead of being masked by `mysql`.

```bash
set -euo pipefail

gunzip -c "${BACKUP_DIR}/database.sql.gz" \
  | docker compose -p "${DRILL_PROJECT}" \
      --env-file "${DRILL_ENV_FILE}" \
      -f docker-compose.yml \
      -f docker-compose.local.yml \
      exec -T db sh -c \
      'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u "$MYSQL_USER" "$MYSQL_DATABASE"'
```

#### Verify MySQL Restore Success Immediately

Confirm the command above exited with code `0`, then inspect the restored tables and core row counts inside the disposable `db` container:

```bash
docker compose -p "${DRILL_PROJECT}" \
  --env-file "${DRILL_ENV_FILE}" \
  -f docker-compose.yml \
  -f docker-compose.local.yml \
  exec -T db sh -c '
    MYSQL_PWD="$MYSQL_PASSWORD" mysql -u "$MYSQL_USER" "$MYSQL_DATABASE" -e "
      SHOW TABLES;
      SELECT
        (SELECT COUNT(*) FROM users) AS users_count,
        (SELECT COUNT(*) FROM roles) AS roles_count,
        (SELECT COUNT(*) FROM products) AS products_count,
        (SELECT COUNT(*) FROM inventories) AS inventories_count,
        (SELECT COUNT(*) FROM inventory_transactions) AS inventory_tx_count,
        (SELECT COUNT(*) FROM orders) AS orders_count;
    "
  '
```

Verify that all expected schema tables exist and row counts match the backed-up dataset before proceeding.

---

### Step 6 — Create a Fresh Empty `storage_private` Volume & Restore Files

Create `"${DRILL_STORAGE_VOLUME}"` using the generated `${DRILL_PROJECT}` name with explicit Compose ownership labels so Docker Compose recognizes it as owned exclusively by this drill. Verify the volume does not already exist beforehand and assert `/target` is completely empty before extracting (never overlay a backup onto a non-empty volume):

```bash
set -euo pipefail

if docker volume inspect "${DRILL_STORAGE_VOLUME}" >/dev/null 2>&1; then
  echo "ERROR: Target storage volume ${DRILL_STORAGE_VOLUME} already exists; refusing to overlay." >&2
  exit 1
fi

docker volume create \
  --label "com.docker.compose.project=${DRILL_PROJECT}" \
  --label "com.docker.compose.volume=storage_private" \
  "${DRILL_STORAGE_VOLUME}"

docker run --rm \
  -v "${DRILL_STORAGE_VOLUME}:/target" \
  -v "${BACKUP_DIR}:/backup:ro" \
  alpine:3.21 \
  sh -eu -c '
    if [ -n "$(ls -A /target)" ]; then
      echo "ERROR: Target volume /target is not empty; refusing to overlay backup." >&2
      exit 1
    fi
    tar -xzf /backup/storage_private.tar.gz -C /target
    mkdir -p /target/product-images
    chown -R 33:33 /target
    find /target -type d -exec chmod 775 {} +
    find /target -type f -exec chmod 640 {} +
  '
```

---

### Step 7 — Start the Restored Disposable Stack & Record Final Resources

```bash
set -euo pipefail

docker compose -p "${DRILL_PROJECT}" \
  --env-file "${DRILL_ENV_FILE}" \
  -f docker-compose.yml \
  -f docker-compose.local.yml \
  up -d

docker compose -p "${DRILL_PROJECT}" \
  --env-file "${DRILL_ENV_FILE}" \
  -f docker-compose.yml \
  -f docker-compose.local.yml \
  ps

# Append actual created container names, volume names, and network name to the drill manifest
{
  echo "# --- Actual Created Resources ---"
  echo "CREATED_CONTAINERS=$(docker ps -a --filter "label=com.docker.compose.project=${DRILL_PROJECT}" --format '{{.Names}}' | tr -d '\r' | sort | tr '\n' ',' | sed 's/,$//')"
  echo "CREATED_VOLUMES=$(docker volume ls --filter "label=com.docker.compose.project=${DRILL_PROJECT}" --format '{{.Name}}' | tr -d '\r' | sort | tr '\n' ',' | sed 's/,$//')"
  echo "CREATED_NETWORK=$(docker network ls --filter "name=^${DRILL_NETWORK}$" --format '{{.Name}}' | tr -d '\r')"
} >> "${DRILL_MANIFEST}"

# Verify web static IP matches DRILL_WEB_IP
DRILL_WEB_ID="$(docker compose -p "${DRILL_PROJECT}" --env-file "${DRILL_ENV_FILE}" -f docker-compose.yml -f docker-compose.local.yml ps -q web)"
docker inspect --format '{{range .NetworkSettings.Networks}}DrillWebIP={{.IPAddress}} Gateway={{.Gateway}}{{end}}' "${DRILL_WEB_ID}"
```

---

### Step 8 — Verify Restored Database, Files, and Application Retrieval

1. **Readiness & liveness:**

   ```bash
   curl -i "http://localhost:${DRILL_WEB_PORT}/up"
   curl -i "http://localhost:${DRILL_WEB_PORT}/api/ready"
   ```

   Expect `200` on `/up` and `200 {"status":"ready"}` on `/api/ready`.

2. **Database product records with managed images:**

   ```bash
   docker compose -p "${DRILL_PROJECT}" --env-file "${DRILL_ENV_FILE}" -f docker-compose.yml -f docker-compose.local.yml exec -T -e XDG_CONFIG_HOME=/tmp app \
    php artisan tinker --execute='dump(\App\Models\Product::query()->whereNotNull("image_reference")->get(["id", "sku", "name", "image_reference"])->toArray());'
   ```

3. **Private storage files on disk:**

   ```bash
   docker compose -p "${DRILL_PROJECT}" --env-file "${DRILL_ENV_FILE}" -f docker-compose.yml -f docker-compose.local.yml exec -T app \
     ls -la /var/www/html/storage/app/private/product-images
   ```

   Confirm every managed UUID filename in `products.image_reference` exists in `product-images/` and is owned by `www-data`.

4. **End-to-end HTTP image retrieval:**

   ```bash
   curl -i "http://localhost:${DRILL_WEB_PORT}/api/products/<ACTIVE_PRODUCT_ID>/image"
   ```

   Confirm HTTP `200`, matching `Content-Type` (`image/jpeg`, `image/png`, or `image/webp`), `X-Content-Type-Options: nosniff`, and `Cache-Control: private, no-store`.

5. **Scheduler check:**
   ```bash
   docker compose -p "${DRILL_PROJECT}" --env-file "${DRILL_ENV_FILE}" -f docker-compose.yml -f docker-compose.local.yml logs --tail=50 scheduler
   ```

---

### Step 9 — Verified Cleanup of ONLY Current-Drill Resources

**Do NOT execute `down -v` blindly.** Run the fail-closed verification gate below first. Cleanup executes **only** after every single check passes against the original drill manifest (which is never rewritten or reconstructed during cleanup):

1. `${DRILL_MANIFEST}` exists and contains exactly one non-empty entry for every required identifier, including all three mandatory Step 7 actual-resource fields: `CREATED_CONTAINERS`, `CREATED_VOLUMES`, and `CREATED_NETWORK`. Missing, duplicated, malformed, or empty entries abort cleanup.
2. The manifest's `DRILL_PROJECT` strictly matches `^stockflow-restore-drill-[0-9]{14}-[0-9]+$` (never `stockflow` or a production/dev project).
3. The current shell `DRILL_PROJECT` matches the manifest's `DRILL_PROJECT`.
4. The recorded MySQL volume is exactly `${MANIFEST_PROJECT}_mysql_data`, the recorded private storage volume is exactly `${MANIFEST_PROJECT}_storage_private`, and the recorded network is exactly `${MANIFEST_PROJECT}_stockflow_internal`.
5. The recorded environment file path is exactly `/tmp/${MANIFEST_PROJECT}.env`, the recorded manifest path is exactly `/tmp/${MANIFEST_PROJECT}-resources.txt`, every current shell variable (`DRILL_MYSQL_VOLUME`, `DRILL_STORAGE_VOLUME`, `DRILL_NETWORK`, `DRILL_ENV_FILE`, `DRILL_MANIFEST`) matches its corresponding recorded manifest value, and `${MANIFEST_ENV_FILE}` exists.
6. Recorded `CREATED_CONTAINERS`, `CREATED_VOLUMES`, and `CREATED_NETWORK` contain no duplicate or malformed names, match canonical drill resource names, and match the **complete** actual Docker resource inventories carrying `label=com.docker.compose.project=${MANIFEST_PROJECT}` after normalizing list ordering. Any missing or unexpected container, volume, or network aborts cleanup.
7. Every actual container, volume, and network also passes Compose project/service/network ownership-label verification.

If **any** check fails (including partially created or manually removed resources), cleanup is refused immediately; investigate manually rather than rewriting the manifest, running broad pruning, or running unconditional `docker volume rm` / `docker network rm`.

```bash
set -euo pipefail

if [[ -z "${DRILL_MANIFEST:-}" || ! -f "${DRILL_MANIFEST}" ]]; then
  echo "ERROR: Refusing cleanup — drill manifest not found: ${DRILL_MANIFEST:-<unset>}. Investigate manually." >&2
  exit 1
fi

read_manifest_value() {
  local key="$1"
  local matches count val
  matches="$(grep -E "^${key}=" "${DRILL_MANIFEST}" || true)"
  count="$(printf '%s\n' "${matches}" | sed '/^$/d' | wc -l | tr -d ' ')"
  if [[ "${count}" -ne 1 ]]; then
    echo "ERROR: Refusing cleanup — manifest must contain exactly one '${key}=' entry (found ${count}). Investigate manually." >&2
    exit 1
  fi
  val="${matches#*=}"
  val="${val%$'\r'}"
  if [[ -z "${val}" ]]; then
    echo "ERROR: Refusing cleanup — manifest entry '${key}' is empty. Investigate manually." >&2
    exit 1
  fi
  printf '%s' "${val}"
}

parse_and_normalize_csv_list() {
  local key="$1"
  local raw="$2"
  local item sorted unique total_count unique_count
  local items=()

  if [[ -z "${raw}" || "${raw}" == ,* || "${raw}" == *, || "${raw}" == *,,* ]]; then
    echo "ERROR: Refusing cleanup — malformed resource list in manifest '${key}': '${raw}'. Investigate manually." >&2
    exit 1
  fi

  IFS=',' read -r -a items <<< "${raw}"
  if (( ${#items[@]} == 0 )); then
    echo "ERROR: Refusing cleanup — empty resource list in manifest '${key}'. Investigate manually." >&2
    exit 1
  fi

  for item in "${items[@]}"; do
    if [[ ! "${item}" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]]; then
      echo "ERROR: Refusing cleanup — malformed resource name '${item}' in manifest '${key}'. Investigate manually." >&2
      exit 1
    fi
  done

  sorted="$(printf '%s\n' "${items[@]}" | LC_ALL=C sort)"
  unique="$(printf '%s\n' "${sorted}" | LC_ALL=C sort -u)"
  total_count="$(printf '%s\n' "${sorted}" | wc -l | tr -d ' ')"
  unique_count="$(printf '%s\n' "${unique}" | wc -l | tr -d ' ')"

  if [[ "${total_count}" -ne "${unique_count}" ]]; then
    echo "ERROR: Refusing cleanup — duplicate resource names detected in manifest '${key}'. Investigate manually." >&2
    exit 1
  fi

  printf '%s\n' "${sorted}"
}

# 1. Read and validate all mandatory resource identifiers from the original manifest
MANIFEST_PROJECT="$(read_manifest_value DRILL_PROJECT)"
MANIFEST_PATH="$(read_manifest_value DRILL_MANIFEST)"
MANIFEST_ENV_FILE="$(read_manifest_value DRILL_ENV_FILE)"
MANIFEST_MYSQL_VOLUME="$(read_manifest_value DRILL_MYSQL_VOLUME)"
MANIFEST_STORAGE_VOLUME="$(read_manifest_value DRILL_STORAGE_VOLUME)"
MANIFEST_NETWORK="$(read_manifest_value DRILL_NETWORK)"
MANIFEST_CREATED_CONTAINERS_RAW="$(read_manifest_value CREATED_CONTAINERS)"
MANIFEST_CREATED_VOLUMES_RAW="$(read_manifest_value CREATED_VOLUMES)"
MANIFEST_CREATED_NETWORK_RAW="$(read_manifest_value CREATED_NETWORK)"

# 2. Verify manifest project name format
if [[ ! "${MANIFEST_PROJECT}" =~ ^stockflow-restore-drill-[0-9]{14}-[0-9]+$ ]]; then
  echo "ERROR: Refusing cleanup — manifest DRILL_PROJECT (${MANIFEST_PROJECT}) does not match generated drill project format. Investigate manually." >&2
  exit 1
fi

# 3. Verify current shell DRILL_PROJECT matches manifest
if [[ -z "${DRILL_PROJECT:-}" || "${DRILL_PROJECT}" != "${MANIFEST_PROJECT}" ]]; then
  echo "ERROR: Refusing cleanup — shell DRILL_PROJECT (${DRILL_PROJECT:-<unset>}) does not match manifest (${MANIFEST_PROJECT}). Investigate manually." >&2
  exit 1
fi

# 4–6. Verify recorded volume, network, env file, and manifest paths match canonical drill-derived names
EXPECTED_MYSQL_VOLUME="${MANIFEST_PROJECT}_mysql_data"
EXPECTED_STORAGE_VOLUME="${MANIFEST_PROJECT}_storage_private"
EXPECTED_NETWORK="${MANIFEST_PROJECT}_stockflow_internal"
EXPECTED_ENV_FILE="/tmp/${MANIFEST_PROJECT}.env"
EXPECTED_MANIFEST="/tmp/${MANIFEST_PROJECT}-resources.txt"

if [[ "${MANIFEST_MYSQL_VOLUME}" != "${EXPECTED_MYSQL_VOLUME}" ]]; then
  echo "ERROR: Refusing cleanup — manifest MySQL volume (${MANIFEST_MYSQL_VOLUME}) does not equal ${EXPECTED_MYSQL_VOLUME}. Investigate manually." >&2
  exit 1
fi

if [[ "${MANIFEST_STORAGE_VOLUME}" != "${EXPECTED_STORAGE_VOLUME}" ]]; then
  echo "ERROR: Refusing cleanup — manifest storage volume (${MANIFEST_STORAGE_VOLUME}) does not equal ${EXPECTED_STORAGE_VOLUME}. Investigate manually." >&2
  exit 1
fi

if [[ "${MANIFEST_NETWORK}" != "${EXPECTED_NETWORK}" ]]; then
  echo "ERROR: Refusing cleanup — manifest network (${MANIFEST_NETWORK}) does not equal ${EXPECTED_NETWORK}. Investigate manually." >&2
  exit 1
fi

[[ "${MANIFEST_ENV_FILE}" == "${EXPECTED_ENV_FILE}" ]] || {
  echo "ERROR: Refusing cleanup — unexpected env file path." >&2
  exit 1
}

[[ "${MANIFEST_PATH}" == "${EXPECTED_MANIFEST}" ]] || {
  echo "ERROR: Refusing cleanup — unexpected manifest path." >&2
  exit 1
}

# 7–8. Verify current shell variables and file paths match recorded manifest values
if [[ "${DRILL_MYSQL_VOLUME:-}" != "${MANIFEST_MYSQL_VOLUME}" ]]; then
  echo "ERROR: Refusing cleanup — shell DRILL_MYSQL_VOLUME (${DRILL_MYSQL_VOLUME:-<unset>}) does not match manifest (${MANIFEST_MYSQL_VOLUME}). Investigate manually." >&2
  exit 1
fi

if [[ "${DRILL_STORAGE_VOLUME:-}" != "${MANIFEST_STORAGE_VOLUME}" ]]; then
  echo "ERROR: Refusing cleanup — shell DRILL_STORAGE_VOLUME (${DRILL_STORAGE_VOLUME:-<unset>}) does not match manifest (${MANIFEST_STORAGE_VOLUME}). Investigate manually." >&2
  exit 1
fi

if [[ "${DRILL_NETWORK:-}" != "${MANIFEST_NETWORK}" ]]; then
  echo "ERROR: Refusing cleanup — shell DRILL_NETWORK (${DRILL_NETWORK:-<unset>}) does not match manifest (${MANIFEST_NETWORK}). Investigate manually." >&2
  exit 1
fi

if [[ "${DRILL_MANIFEST}" != "${MANIFEST_PATH}" ]]; then
  echo "ERROR: Refusing cleanup — shell DRILL_MANIFEST (${DRILL_MANIFEST}) does not match manifest (${MANIFEST_PATH}). Investigate manually." >&2
  exit 1
fi

if [[ -z "${DRILL_ENV_FILE:-}" || "${DRILL_ENV_FILE}" != "${MANIFEST_ENV_FILE}" || ! -f "${MANIFEST_ENV_FILE}" ]]; then
  echo "ERROR: Refusing cleanup — shell DRILL_ENV_FILE (${DRILL_ENV_FILE:-<unset>}) does not match existing manifest file (${MANIFEST_ENV_FILE}). Investigate manually." >&2
  exit 1
fi

# 9. Parse, deduplicate-check, normalize, and validate recorded CREATED_* manifest fields
MANIFEST_CONTAINERS_SORTED="$(parse_and_normalize_csv_list CREATED_CONTAINERS "${MANIFEST_CREATED_CONTAINERS_RAW}")"
while IFS= read -r rec_c; do
  [[ -z "${rec_c}" ]] && continue
  if [[ ! "${rec_c}" =~ ^${MANIFEST_PROJECT}-(web|app|scheduler|db)-[0-9]+$ ]]; then
    echo "ERROR: Refusing cleanup — recorded container '${rec_c}' in manifest CREATED_CONTAINERS is not a valid drill container. Investigate manually." >&2
    exit 1
  fi
done <<< "${MANIFEST_CONTAINERS_SORTED}"

MANIFEST_VOLUMES_SORTED="$(parse_and_normalize_csv_list CREATED_VOLUMES "${MANIFEST_CREATED_VOLUMES_RAW}")"
EXPECTED_VOLUMES_SORTED="$(printf '%s\n%s\n' "${MANIFEST_MYSQL_VOLUME}" "${MANIFEST_STORAGE_VOLUME}" | LC_ALL=C sort)"
if [[ "${MANIFEST_VOLUMES_SORTED}" != "${EXPECTED_VOLUMES_SORTED}" ]]; then
  echo "ERROR: Refusing cleanup — manifest CREATED_VOLUMES does not match expected drill volumes (${MANIFEST_MYSQL_VOLUME}, ${MANIFEST_STORAGE_VOLUME}). Investigate manually." >&2
  exit 1
fi

MANIFEST_NETWORK_SORTED="$(parse_and_normalize_csv_list CREATED_NETWORK "${MANIFEST_CREATED_NETWORK_RAW}")"
if [[ "${MANIFEST_NETWORK_SORTED}" != "${MANIFEST_NETWORK}" ]]; then
  echo "ERROR: Refusing cleanup — manifest CREATED_NETWORK (${MANIFEST_CREATED_NETWORK_RAW}) does not equal expected drill network (${MANIFEST_NETWORK}). Investigate manually." >&2
  exit 1
fi

# 10. Compare recorded CREATED_CONTAINERS against complete actual container inventory and labels
LABELED_CONTAINERS_RAW="$(docker ps -a --filter "label=com.docker.compose.project=${MANIFEST_PROJECT}" --format '{{.Names}}|{{.Label "com.docker.compose.project"}}|{{.Label "com.docker.compose.service"}}' | tr -d '\r')"
VERIFIED_CONTAINERS=()
while IFS= read -r entry; do
  [[ -z "${entry}" ]] && continue
  IFS='|' read -r c_name c_proj c_svc <<< "${entry}"
  if [[ "${c_proj}" != "${MANIFEST_PROJECT}" ]]; then
    echo "ERROR: Refusing cleanup — container '${c_name}' has mismatched project label '${c_proj}'. Investigate manually." >&2
    exit 1
  fi
  if [[ ! "${c_svc}" =~ ^(web|app|scheduler|db)$ ]]; then
    echo "ERROR: Refusing cleanup — unexpected service '${c_svc}' on container '${c_name}'. Investigate manually." >&2
    exit 1
  fi
  if [[ ! "${c_name}" =~ ^${MANIFEST_PROJECT}-(web|app|scheduler|db)-[0-9]+$ ]]; then
    echo "ERROR: Refusing cleanup — unexpected container name '${c_name}' for project '${MANIFEST_PROJECT}'. Investigate manually." >&2
    exit 1
  fi
  VERIFIED_CONTAINERS+=("${c_name}")
done <<< "${LABELED_CONTAINERS_RAW}"

ACTUAL_CONTAINERS_SORTED=""
if (( ${#VERIFIED_CONTAINERS[@]} > 0 )); then
  ACTUAL_CONTAINERS_SORTED="$(printf '%s\n' "${VERIFIED_CONTAINERS[@]}" | LC_ALL=C sort)"
fi
if [[ "${ACTUAL_CONTAINERS_SORTED}" != "${MANIFEST_CONTAINERS_SORTED}" ]]; then
  echo "ERROR: Refusing cleanup — actual labeled containers do not match manifest CREATED_CONTAINERS. Investigate manually." >&2
  echo "  Manifest: $(printf '%s\n' "${MANIFEST_CONTAINERS_SORTED}" | tr '\n' ',' | sed 's/,$//')" >&2
  echo "  Actual:   $(printf '%s\n' "${ACTUAL_CONTAINERS_SORTED}" | tr '\n' ',' | sed 's/,$//')" >&2
  exit 1
fi

# 11. Compare recorded CREATED_VOLUMES against complete actual volume inventory and labels
LABELED_VOLUMES="$(docker volume ls --filter "label=com.docker.compose.project=${MANIFEST_PROJECT}" --format '{{.Name}}' | tr -d '\r')"
VERIFIED_VOLUMES=()
while IFS= read -r vol; do
  [[ -z "${vol}" ]] && continue
  if [[ "${vol}" != "${MANIFEST_MYSQL_VOLUME}" && "${vol}" != "${MANIFEST_STORAGE_VOLUME}" ]]; then
    echo "ERROR: Refusing cleanup — unexpected labeled volume '${vol}' attached to project '${MANIFEST_PROJECT}'. Investigate manually." >&2
    exit 1
  fi
  vol_proj="$(docker volume inspect --format '{{index .Labels "com.docker.compose.project"}}' "${vol}" | tr -d '\r')"
  if [[ "${vol_proj}" != "${MANIFEST_PROJECT}" ]]; then
    echo "ERROR: Refusing cleanup — volume '${vol}' has unexpected project label '${vol_proj}'. Investigate manually." >&2
    exit 1
  fi
  VERIFIED_VOLUMES+=("${vol}")
done <<< "${LABELED_VOLUMES}"

ACTUAL_VOLUMES_SORTED=""
if (( ${#VERIFIED_VOLUMES[@]} > 0 )); then
  ACTUAL_VOLUMES_SORTED="$(printf '%s\n' "${VERIFIED_VOLUMES[@]}" | LC_ALL=C sort)"
fi
if [[ "${ACTUAL_VOLUMES_SORTED}" != "${MANIFEST_VOLUMES_SORTED}" ]]; then
  echo "ERROR: Refusing cleanup — actual labeled volumes do not match manifest CREATED_VOLUMES. Investigate manually." >&2
  echo "  Manifest: $(printf '%s\n' "${MANIFEST_VOLUMES_SORTED}" | tr '\n' ',' | sed 's/,$//')" >&2
  echo "  Actual:   $(printf '%s\n' "${ACTUAL_VOLUMES_SORTED}" | tr '\n' ',' | sed 's/,$//')" >&2
  exit 1
fi

for expected_vol in "${MANIFEST_MYSQL_VOLUME}" "${MANIFEST_STORAGE_VOLUME}"; do
  expected_vol_proj="$(docker volume inspect --format '{{index .Labels "com.docker.compose.project"}}' "${expected_vol}" | tr -d '\r')"
  if [[ "${expected_vol_proj}" != "${MANIFEST_PROJECT}" ]]; then
    echo "ERROR: Refusing cleanup — volume '${expected_vol}' is not owned by project '${MANIFEST_PROJECT}' (label='${expected_vol_proj}'). Investigate manually." >&2
    exit 1
  fi
done

# 12. Compare recorded CREATED_NETWORK against complete actual network inventory and labels
LABELED_NETWORKS="$(docker network ls --filter "label=com.docker.compose.project=${MANIFEST_PROJECT}" --format '{{.Name}}' | tr -d '\r')"
VERIFIED_NETWORKS=()
while IFS= read -r net; do
  [[ -z "${net}" ]] && continue
  if [[ "${net}" != "${MANIFEST_NETWORK}" ]]; then
    echo "ERROR: Refusing cleanup — unexpected labeled network '${net}' attached to project '${MANIFEST_PROJECT}'. Investigate manually." >&2
    exit 1
  fi
  VERIFIED_NETWORKS+=("${net}")
done <<< "${LABELED_NETWORKS}"

ACTUAL_NETWORKS_SORTED=""
if (( ${#VERIFIED_NETWORKS[@]} > 0 )); then
  ACTUAL_NETWORKS_SORTED="$(printf '%s\n' "${VERIFIED_NETWORKS[@]}" | LC_ALL=C sort)"
fi
if [[ "${ACTUAL_NETWORKS_SORTED}" != "${MANIFEST_NETWORK_SORTED}" ]]; then
  echo "ERROR: Refusing cleanup — actual labeled networks do not match manifest CREATED_NETWORK. Investigate manually." >&2
  echo "  Manifest: ${MANIFEST_NETWORK_SORTED}" >&2
  echo "  Actual:   $(printf '%s\n' "${ACTUAL_NETWORKS_SORTED}" | tr '\n' ',' | sed 's/,$//')" >&2
  exit 1
fi

net_proj="$(docker network inspect --format '{{index .Labels "com.docker.compose.project"}}' "${MANIFEST_NETWORK}" | tr -d '\r')"
net_key="$(docker network inspect --format '{{index .Labels "com.docker.compose.network"}}' "${MANIFEST_NETWORK}" | tr -d '\r')"
if [[ "${net_proj}" != "${MANIFEST_PROJECT}" || "${net_key}" != "stockflow_internal" ]]; then
  echo "ERROR: Refusing cleanup — network '${MANIFEST_NETWORK}' ownership mismatch (project='${net_proj}', network='${net_key}'). Investigate manually." >&2
  exit 1
fi

# 13. All inventory and ownership checks passed — print exact targets and remove ONLY current-drill resources
echo "Verified current-drill resources to remove:"
echo "  Project:    ${MANIFEST_PROJECT}"
echo "  Containers: $(printf '%s\n' "${ACTUAL_CONTAINERS_SORTED}" | tr '\n' ',' | sed 's/,$//')"
echo "  Volumes:    $(printf '%s\n' "${ACTUAL_VOLUMES_SORTED}" | tr '\n' ',' | sed 's/,$//')"
echo "  Network:    ${MANIFEST_NETWORK}"
echo "  Temp files: ${MANIFEST_ENV_FILE}, ${MANIFEST_PATH}"

docker compose -p "${MANIFEST_PROJECT}" \
  --env-file "${MANIFEST_ENV_FILE}" \
  -f docker-compose.yml \
  -f docker-compose.local.yml \
  down -v

rm -f "${MANIFEST_ENV_FILE}" "${MANIFEST_PATH}"

echo "Current-drill cleanup complete. Existing non-drill volumes remain untouched:"
docker volume ls
```

---

## Part 4 — Production Recovery Summary

When recovering a failed host from a verified backup:

1. Ensure application traffic and Product Image writes are paused (maintenance mode or reverse proxy returning `503`).
2. Verify `sha256sum -c SHA256SUMS` on the target backup directory.
3. Verify the target MySQL database and `storage_private` volume are freshly provisioned (do not blindly overlay onto corrupted/existing storage files without isolating or moving them aside first).
4. Start `db` (`docker compose --env-file docker/.env.production -f docker-compose.yml up -d db`), wait until `healthy`, and restore `database.sql.gz` under `set -euo pipefail` using the container's own environment variables:
   ```bash
   set -euo pipefail
   gunzip -c /path/to/stockflow-backup-YYYYMMDDTHHMMSSZ/database.sql.gz \
     | docker compose --env-file docker/.env.production -f docker-compose.yml exec -T db sh -c \
       'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u "$MYSQL_USER" "$MYSQL_DATABASE"'
   ```
5. Restore `storage_private.tar.gz` into a fresh empty `storage_private` volume with `chown -R 33:33`, directory mode `775`, and file mode `640`.
6. Start `app`, `scheduler`, and `web` (`docker compose --env-file docker/.env.production -f docker-compose.yml up -d`).
7. Verify `GET /up` (`200`), `GET /api/ready` (`200 {"status":"ready"}`), `docker network inspect` / `TRUSTED_PROXIES` alignment, product record counts, image retrieval, and scheduler logs before reopening public traffic.
