#!/usr/bin/env bash
set -euo pipefail

DRY_RUN=0
for arg in "$@"; do
    case "$arg" in
        --dry-run) DRY_RUN=1 ;;
        -h|--help)
            cat <<'EOF'
Usage:
  HOSTGATOR_SSH=user@host OFFHOST_BACKUP_DIR=/path/to/backups bash build/offhost_backup_pull.sh [--dry-run]

Environment:
  HOSTGATOR_SSH          Required SSH target (e.g. zhvdeqte@sh00162.hostgator.com)
  OFFHOST_BACKUP_DIR     Required local off-host destination directory (outside repo and /tmp)
  HOSTGATOR_SSH_PORT     SSH port (default: 22)
  HOSTGATOR_APP_ROOT     Remote private app root relative to $HOME (default: ekklesia)
  OFFHOST_RETENTION_DAYS Local retention days for pulled .sql.gz and .env.* snapshots (default: 60)
EOF
            exit 0
            ;;
        *)
            echo "ERROR: Unknown argument: $arg" >&2
            exit 1
            ;;
    esac
done

die() {
    echo "ERROR: $*" >&2
    exit 1
}

ROOT_DIR="$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)"
SSH_TARGET="${HOSTGATOR_SSH:-}"
DEST_DIR="${OFFHOST_BACKUP_DIR:-}"
SSH_PORT="${HOSTGATOR_SSH_PORT:-22}"
APP_ROOT="${HOSTGATOR_APP_ROOT:-ekklesia}"
APP_ROOT="${APP_ROOT%/}"
RETENTION_DAYS="${OFFHOST_RETENTION_DAYS:-60}"

[ -n "$SSH_TARGET" ] || die 'Set HOSTGATOR_SSH=user@host'
[ -n "$DEST_DIR" ] || die 'Set OFFHOST_BACKUP_DIR=/absolute/path/outside/repo'
DEST_DIR="${DEST_DIR%/}"
[ -n "$DEST_DIR" ] || die 'OFFHOST_BACKUP_DIR cannot be /'
[[ "$SSH_PORT" =~ ^[0-9]+$ ]] || die 'HOSTGATOR_SSH_PORT must be numeric'
[[ "$RETENTION_DAYS" =~ ^[0-9]+$ ]] || die 'OFFHOST_RETENTION_DAYS must be numeric'

case "$DEST_DIR" in
    /tmp|/tmp/*|/private/tmp|/private/tmp/*)
        die 'OFFHOST_BACKUP_DIR must not reside in /tmp'
        ;;
esac

if [ "$DEST_DIR" = "$ROOT_DIR" ] || [[ "$DEST_DIR" == "$ROOT_DIR"/* ]]; then
    die 'OFFHOST_BACKUP_DIR must be outside the repository working tree'
fi

command -v rsync >/dev/null 2>&1 || die 'rsync is required'
command -v ssh >/dev/null 2>&1 || die 'ssh is required'
command -v gzip >/dev/null 2>&1 || die 'gzip is required'

mkdir -p "$DEST_DIR/db" "$DEST_DIR/env" "$DEST_DIR/uploads"
chmod 700 "$DEST_DIR" "$DEST_DIR/db" "$DEST_DIR/env" "$DEST_DIR/uploads"

RSYNC_OPTS=(-az --human-readable --itemize-changes -e "ssh -o BatchMode=yes -p $SSH_PORT")
if [ "$DRY_RUN" -eq 1 ]; then
    RSYNC_OPTS+=(--dry-run)
fi

echo "Pulling DB backups from $SSH_TARGET:$APP_ROOT/writable/backups/ -> $DEST_DIR/db/"
rsync "${RSYNC_OPTS[@]}" --include='*.sql.gz' --exclude='*' "$SSH_TARGET:$APP_ROOT/writable/backups/" "$DEST_DIR/db/"

ENV_SNAP="$DEST_DIR/env/.env.$(date +%Y%m%d)"
echo "Pulling .env snapshot -> $ENV_SNAP"
rsync "${RSYNC_OPTS[@]}" "$SSH_TARGET:$APP_ROOT/.env" "$ENV_SNAP"

echo "Pulling uploads -> $DEST_DIR/uploads/"
rsync "${RSYNC_OPTS[@]}" "$SSH_TARGET:$APP_ROOT/writable/uploads/" "$DEST_DIR/uploads/"

if [ "$DRY_RUN" -eq 1 ]; then
    echo "Dry run complete; no off-host files were modified."
    exit 0
fi

chmod 600 "$ENV_SNAP" 2>/dev/null || true
# Stamp local capture time so rsync -a preserving an old remote mtime never ages out today's snapshot.
touch "$ENV_SNAP" 2>/dev/null || true
find "$DEST_DIR/db" -maxdepth 1 -type f -name '*.sql.gz' -exec chmod 600 {} +

LATEST_GZ="$(ls -t "$DEST_DIR/db/"*.sql.gz 2>/dev/null | head -n 1 || true)"
if [ -z "$LATEST_GZ" ]; then
    die 'No database backup archives (*.sql.gz) found in off-host directory after transfer; verify build/backup_database.sh has produced at least one dump on the host.'
fi

gzip -t "$LATEST_GZ"
[ "$(gzip -dc "$LATEST_GZ" | head -c 1 | wc -c)" -gt 0 ] || die "Latest database backup archive is empty: $LATEST_GZ"
echo "Verified gzip integrity: $LATEST_GZ"

LATEST_BASE="$(basename -- "$LATEST_GZ")"
find "$DEST_DIR/db" -maxdepth 1 -type f -name '*.sql.gz' -mtime +"$RETENTION_DAYS" -print0 | \
    while IFS= read -r -d '' old_gz; do
        [ "$(basename -- "$old_gz")" = "$LATEST_BASE" ] && continue
        rm -f -- "$old_gz"
    done
[ -f "$LATEST_GZ" ] || die 'No verified database backup archive remains after retention pruning.'

if command -v shasum >/dev/null 2>&1; then
    (cd "$DEST_DIR/db" && shasum -a 256 *.sql.gz > SHA256SUMS)
elif command -v sha256sum >/dev/null 2>&1; then
    (cd "$DEST_DIR/db" && sha256sum *.sql.gz > SHA256SUMS)
fi

cutoff_date="$(date -v-"${RETENTION_DAYS}"d +%Y%m%d 2>/dev/null || date -d "-${RETENTION_DAYS} days" +%Y%m%d)"
shopt -s nullglob
for env_file in "$DEST_DIR/env"/.env.[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]; do
    [ -f "$env_file" ] || continue
    [ "$env_file" = "$ENV_SNAP" ] && continue
    snap_date="${env_file##*.env.}"
    if [ "$snap_date" -lt "$cutoff_date" ]; then
        rm -f "$env_file"
    fi
done
shopt -u nullglob

echo "Off-host backup pull complete."
