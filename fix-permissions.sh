#!/bin/bash
set -eu

# Fix writable directory permissions for CodeIgniter 4
# This script ensures all writable directories have proper permissions

echo "Setting writable directory permissions..."

get_octal_mode() {
    stat -c '%a' "$1" 2>/dev/null || stat -f '%Lp' "$1" 2>/dev/null || printf ''
}

EXISTING_BACKUP_MODE=""
if [ -d writable/backups ]; then
    EXISTING_BACKUP_MODE="$(get_octal_mode writable/backups)"
fi

# Ensure directories exist
mkdir -p writable/cache
mkdir -p writable/logs
mkdir -p writable/session
mkdir -p writable/uploads
mkdir -p writable/debugbar
mkdir -p writable/backups
mkdir -p writable/reports

# Set permissions for all non-backup writable subdirectories. 775/664 (rwx for
# owner+group, none for others) instead of world-writable 777: the web
# server user and any deploy/service group can still read/write, but
# arbitrary other local users on the host cannot. Adjust the group
# ownership (chgrp) to match your web server user on the actual deploy
# target if group-write access is needed.
for dir in writable/cache writable/logs writable/session writable/uploads writable/debugbar writable/reports; do
    find "$dir" -type d -exec chmod 775 {} \;
    find "$dir" -type f -exec chmod 664 {} \;
done

# Database backups and hierarchy exports contain PII and restricted tax IDs:
# keep backup files strictly owner-only (600), while allowing either
# single-account ownership (700, optionally reassigned via
# EKKLESIA_BACKUP_OWNER) or a dedicated trusted service group (770/2770 via
# EKKLESIA_BACKUP_GROUP or an existing world-denied group-write mode).
BACKUP_DIR_MODE="700"
if [ -n "${EKKLESIA_BACKUP_OWNER:-}" ]; then
    BACKUP_DIR_MODE="700"
elif [ -n "${EKKLESIA_BACKUP_GROUP:-}" ]; then
    BACKUP_DIR_MODE="770"
else
    case "$EXISTING_BACKUP_MODE" in
        770|1770|2770|3770)
            BACKUP_DIR_MODE="$EXISTING_BACKUP_MODE"
            ;;
        *)
            BACKUP_DIR_MODE="700"
            ;;
    esac
fi

if [ "$(id -u)" -eq 0 ]; then
    find writable/backups -type d -exec chmod "$BACKUP_DIR_MODE" {} \;
    find writable/backups -type f -exec chmod 600 {} \;
else
    CURRENT_USER="$(id -un)"
    find writable/backups -type d -user "$CURRENT_USER" -exec chmod "$BACKUP_DIR_MODE" {} \;
    find writable/backups -type f -user "$CURRENT_USER" -exec chmod 600 {} \;
fi

# Create index.html files if they don't exist
for dir in writable/cache writable/logs writable/session writable/uploads writable/debugbar writable/reports writable/backups; do
    if [ ! -f "$dir/index.html" ]; then
        echo '<!DOCTYPE html><html><head><title>403 Forbidden</title></head><body><p>Directory access is forbidden.</p></body></html>' > "$dir/index.html"
    fi
done
if [ "$(id -u)" -eq 0 ] || [ -O writable/backups/index.html ]; then
    chmod 600 writable/backups/index.html
fi

if [ -n "${EKKLESIA_BACKUP_OWNER:-}" ]; then
    chown -R "$EKKLESIA_BACKUP_OWNER" writable/backups
elif [ -n "${EKKLESIA_BACKUP_GROUP:-}" ]; then
    chgrp -R "$EKKLESIA_BACKUP_GROUP" writable/backups
fi

echo "Permissions set successfully."
echo "Writable directories now have 775/664 permissions (writable/backups: ${BACKUP_DIR_MODE}/600)."
