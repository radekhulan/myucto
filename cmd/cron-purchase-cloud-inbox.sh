#!/usr/bin/env bash
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
PHP_BIN="${MYINVOICE_PHP_BIN:-php}"
ENTRYPOINT="$PROJECT_ROOT/api/bin/cron-purchase-cloud-inbox.php"

if (( $# > 0 )); then
    exec "$PHP_BIN" "$ENTRYPOINT" "$@"
fi

LOG_DIR="${MYINVOICE_DATA_DIR:-$PROJECT_ROOT}/log/cron"
mkdir -p "$LOG_DIR"
exec "$PHP_BIN" "$ENTRYPOINT" >> "$LOG_DIR/purchase-cloud-inbox-$(date +%Y-%m-%d).log" 2>&1
