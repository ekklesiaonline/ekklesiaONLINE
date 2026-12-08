#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT_DIR"

# Voids unpresented Letters Dimissory past their 6-month canonical validity
# deadline (Canons III.9.4.c / III.7.6.b.3) and dispatches canonical notices.
# Recommended cron: daily, e.g.
#   20 3 * * * PHP_BIN=/opt/cpanel/ea-php85/root/usr/bin/php bash /path/to/ekklesiaONLINE/build/clergy_expire_transfers_cron.sh
PHP_BIN="${PHP_BIN:-php}"
"$PHP_BIN" spark clergy:expire-transfers --apply >> writable/logs/clergy_expire_transfers_cron.log 2>&1
