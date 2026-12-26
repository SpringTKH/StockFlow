#!/usr/bin/env bash
set -euo pipefail
umask 077

# StockFlow Coordinated Backup Script
#
# Backs up:
#   1. MySQL database (mysqldump --single-transaction --routines --triggers --quick --no-tablespaces)
#   2. Entire storage_private Docker volume (tar.gz)
#
# Consistency Model:
#   MySQL and filesystem archives are NOT transactionally atomic across stores.
#   Before running this script, pause all Product Image upload, replacement,
#   and deletion operations (coordinated maintenance window) and keep them
#   paused until this script reports successful verification.

usage() {
    cat <<'EOF'
Usage:
  scripts/backup.sh --output-dir <dir> --env-file <env-file> --maintenance-window-confirmed [options]

Required:
  --output-dir <dir>               Destination directory OUTSIDE the Git repository (or BACKUP_DIR env var)
  --env-file <file>                Docker Compose env file containing DB_DATABASE, DB_USERNAME, DB_PASSWORD
  --maintenance-window-confirmed   Confirms Product Image writes (upload/replace/delete) are paused

Options:
  -f, --compose-file <file>        Compose file (repeatable; defaults to docker-compose.yml)
  -p, --project-name <name>        Explicit Docker Compose project name
  -h, --help                       Show this help message
EOF
}

OUTPUT_DIR="${BACKUP_DIR:-}"
ENV_FILE=""
PROJECT_NAME=""
MAINTENANCE_CONFIRMED="false"
COMPOSE_FILES=()

while [[ $# -gt 0 ]]; do
    case "$1" in
        --output-dir)
            OUTPUT_DIR="${2:-}"
            shift 2
            ;;
        --env-file)
            ENV_FILE="${2:-}"
            shift 2
            ;;
        -f|--compose-file)
            COMPOSE_FILES+=("${2:-}")
            shift 2
            ;;
        -p|--project-name)
            PROJECT_NAME="${2:-}"
            shift 2
            ;;
        --maintenance-window-confirmed)
            MAINTENANCE_CONFIRMED="true"
            shift
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            echo "Error: Unknown argument: $1" >&2
            usage >&2
            exit 1
            ;;
    esac
done

if [[ "$MAINTENANCE_CONFIRMED" != "true" ]]; then
    echo "Error: Product Image writes must be paused during backup." >&2
    echo "Pause image uploads/replacements/deletions first, then re-run with --maintenance-window-confirmed." >&2
    exit 1
fi

if [[ -z "$OUTPUT_DIR" ]]; then
    echo "Error: --output-dir (or BACKUP_DIR) is required." >&2
    exit 1
fi

if [[ -z "$ENV_FILE" || ! -f "$ENV_FILE" ]]; then
    echo "Error: --env-file must point to an existing environment file." >&2
    exit 1
fi

if [[ ${#COMPOSE_FILES[@]} -eq 0 ]]; then
    COMPOSE_FILES=("docker-compose.yml")
fi

for cmd in docker gzip tar; do
    if ! command -v "$cmd" >/dev/null 2>&1; then
        echo "Error: Required command not found: $cmd" >&2
        exit 1
    fi
done

if command -v sha256sum >/dev/null 2>&1; then
    HASH_CMD=(sha256sum)
    HASH_CHECK_CMD=(sha256sum -c)
elif command -v shasum >/dev/null 2>&1; then
    HASH_CMD=(shasum -a 256)
    HASH_CHECK_CMD=(shasum -a 256 -c)
else
    echo "Error: Neither sha256sum nor shasum is available." >&2
    exit 1
fi

# Prevent writing backups inside the Git repository tree.
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/.." && pwd)"
mkdir -p "$OUTPUT_DIR"
RESOLVED_OUTPUT_DIR="$(cd "$OUTPUT_DIR" && pwd)"

case "$RESOLVED_OUTPUT_DIR" in
    "$REPO_ROOT"|"$REPO_ROOT"/*)
        echo "Error: Backup output directory must be outside the Git repository ($REPO_ROOT)." >&2
        exit 1
        ;;
esac

# Read specific DB settings from the env file without executing it as shell code.
read_env_value() {
    local key="$1"
    local line
    line="$(grep -E "^[[:space:]]*${key}=" "$ENV_FILE" | tail -n 1 || true)"
    line="${line#*=}"
    line="${line%$'\r'}"
    line="${line#\"}"
    line="${line%\"}"
    line="${line#\'}"
    line="${line%\'}"
    printf '%s' "$line"
}

DB_DATABASE="$(read_env_value DB_DATABASE)"
DB_USERNAME="$(read_env_value DB_USERNAME)"
DB_PASSWORD="$(read_env_value DB_PASSWORD)"

DB_DATABASE="${DB_DATABASE:-stockflow}"

if [[ -z "$DB_USERNAME" || -z "$DB_PASSWORD" ]]; then
    echo "Error: DB_USERNAME and DB_PASSWORD must be defined in $ENV_FILE." >&2
    exit 1
fi

COMPOSE_CMD=(docker compose --env-file "$ENV_FILE")
if [[ -n "$PROJECT_NAME" ]]; then
    COMPOSE_CMD+=(-p "$PROJECT_NAME")
fi
for file in "${COMPOSE_FILES[@]}"; do
    COMPOSE_CMD+=(-f "$file")
done

# Resolve actual storage_private Docker volume name from the running app container mount.
APP_CONTAINER_ID="$("${COMPOSE_CMD[@]}" ps -q app)"
DB_CONTAINER_ID="$("${COMPOSE_CMD[@]}" ps -q db)"

if [[ -z "$APP_CONTAINER_ID" || -z "$DB_CONTAINER_ID" ]]; then
    echo "Error: Both 'app' and 'db' containers must be running before taking a backup." >&2
    exit 1
fi

STORAGE_VOLUME="$(docker inspect --format '{{range .Mounts}}{{if eq .Destination "/var/www/html/storage/app/private"}}{{.Name}}{{end}}{{end}}' "$APP_CONTAINER_ID")"
if [[ -z "$STORAGE_VOLUME" ]]; then
    echo "Error: Could not resolve named Docker volume mounted at /var/www/html/storage/app/private." >&2
    exit 1
fi

TIMESTAMP="$(date -u +%Y%m%dT%H%M%SZ)"
FINAL_DIR="${RESOLVED_OUTPUT_DIR}/stockflow-backup-${TIMESTAMP}"
STAGING_DIR="${RESOLVED_OUTPUT_DIR}/.stockflow-backup-${TIMESTAMP}.tmp.$$"

if [[ -e "$FINAL_DIR" ]]; then
    echo "Error: Backup destination already exists (refusing to overwrite): $FINAL_DIR" >&2
    exit 1
fi

cleanup() {
    local exit_code=$?
    if [[ $exit_code -ne 0 && -d "$STAGING_DIR" ]]; then
        rm -rf "$STAGING_DIR"
        echo "Backup failed; removed incomplete temporary directory." >&2
    fi
}
trap cleanup EXIT

mkdir -p "$STAGING_DIR"

DB_ARCHIVE="${STAGING_DIR}/database.sql.gz"
STORAGE_ARCHIVE="${STAGING_DIR}/storage_private.tar.gz"
CHECKSUM_FILE="${STAGING_DIR}/SHA256SUMS"
MANIFEST_FILE="${STAGING_DIR}/manifest.txt"

echo "[1/4] Creating MySQL logical dump..."
"${COMPOSE_CMD[@]}" exec -T \
    -e "MYSQL_PWD=${DB_PASSWORD}" \
    db \
    mysqldump \
        --single-transaction \
        --routines \
        --triggers \
        --quick \
        --no-tablespaces \
        --default-character-set=utf8mb4 \
        -u "$DB_USERNAME" \
        "$DB_DATABASE" \
    | gzip -c > "$DB_ARCHIVE"

if [[ ! -s "$DB_ARCHIVE" ]]; then
    echo "Error: Database dump archive is empty." >&2
    exit 1
fi
gzip -t "$DB_ARCHIVE"

echo "[2/4] Archiving storage_private volume (${STORAGE_VOLUME})..."
docker run --rm \
    -v "${STORAGE_VOLUME}:/source:ro" \
    -v "${STAGING_DIR}:/backup" \
    alpine:3.21 \
    tar -czf /backup/storage_private.tar.gz -C /source .

if [[ ! -s "$STORAGE_ARCHIVE" ]]; then
    echo "Error: Private storage archive is empty." >&2
    exit 1
fi
tar -tzf "$STORAGE_ARCHIVE" >/dev/null

echo "[3/4] Generating and verifying SHA-256 checksums..."
(
    cd "$STAGING_DIR"
    "${HASH_CMD[@]}" database.sql.gz storage_private.tar.gz > SHA256SUMS
    "${HASH_CHECK_CMD[@]}" SHA256SUMS
)

cat > "$MANIFEST_FILE" <<EOF
timestamp_utc=${TIMESTAMP}
database_name=${DB_DATABASE}
storage_volume=${STORAGE_VOLUME}
artifacts=database.sql.gz,storage_private.tar.gz,SHA256SUMS
consistency_mode=coordinated-maintenance-window
EOF

echo "[4/4] Finalizing backup artifacts..."
mv "$STAGING_DIR" "$FINAL_DIR"

echo "Backup completed and verified: ${FINAL_DIR}"
echo "You may now resume Product Image write operations."
