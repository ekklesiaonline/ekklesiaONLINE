#!/usr/bin/env bash
# Prints the pending Shield email-2FA login code for an account on the
# deploy target. Used by e2e_admin_levels_smoke.sh via TWO_FACTOR_CODE_CMD
# when the target enforces ScopedEmail2FA on admin logins.
#
# The code is read from auth_identities (type='email_2fa') — the plaintext
# secret Shield emails to the user. When LOGIN_EMAIL is set (the smoke
# script exports it), the lookup is scoped to that account's
# email_password identity; otherwise the newest pending code is returned.
#
# Environment:
#   HOSTGATOR_SSH        Required SSH target, e.g. cpaneluser@example.com
#   HOSTGATOR_SSH_PORT   SSH port (default: 22)
#   HOSTGATOR_APP_ROOT   Private app root relative to the SSH home directory
#                        (default: ekklesia; use ekklesia-staging for staging)
#   LOGIN_EMAIL          Optional account email to scope the lookup
set -euo pipefail

: "${HOSTGATOR_SSH:?Set HOSTGATOR_SSH to the deploy SSH target}"
PORT="${HOSTGATOR_SSH_PORT:-22}"
APP_ROOT="${HOSTGATOR_APP_ROOT:-ekklesia}"
APP_ROOT="${APP_ROOT%/}"
EMAIL="${LOGIN_EMAIL:-}"

validate_relative_path() {
    local name="$1"
    local value="$2"

    [[ "$value" =~ ^[A-Za-z0-9._/-]+$ ]] || { echo "ERROR: $name contains unsupported characters: $value" >&2; exit 1; }
    [[ "$value" != /* ]] || { echo "ERROR: $name must be relative to the SSH home directory: $value" >&2; exit 1; }
    [[ "$value" != *..* ]] || { echo "ERROR: $name must not contain '..': $value" >&2; exit 1; }
    [[ "$value" != '.' && -n "$value" ]] || { echo "ERROR: $name must not be empty" >&2; exit 1; }
}

validate_relative_path HOSTGATOR_APP_ROOT "$APP_ROOT"

ssh -p "$PORT" -o BatchMode=yes "$HOSTGATOR_SSH" 'bash -s' "$APP_ROOT" "$EMAIL" <<'REMOTE'
set -euo pipefail

APP_ROOT="${1:-ekklesia}"
EMAIL="$(printf '%s' "${2:-}" | tr -cd 'A-Za-z0-9._%+-@')"

case "$APP_ROOT" in
    ''|.|/*|*..*|*[!A-Za-z0-9._/-]*)
        echo "ERROR: unsafe HOSTGATOR_APP_ROOT" >&2
        exit 1
        ;;
esac

cd "$HOME/$APP_ROOT"

envval() {
    grep -m1 "^$1" .env | sed -e 's/^[^=]*=[[:space:]]*//' -e "s/^[\"']//" -e "s/[\"']\$//"
}

DB_NAME="$(envval database.default.database)"
DB_USER="$(envval database.default.username)"
DB_PASS="$(envval database.default.password)"

if [ -n "$EMAIL" ]; then
    QUERY="SELECT ai2.secret FROM auth_identities ai2
        JOIN auth_identities ai1 ON ai1.user_id = ai2.user_id AND ai1.type = 'email_password'
        WHERE ai2.type = 'email_2fa' AND ai1.secret = '$EMAIL'
        ORDER BY ai2.id DESC LIMIT 1"
else
    QUERY="SELECT secret FROM auth_identities WHERE type='email_2fa' ORDER BY id DESC LIMIT 1"
fi

MYSQL_PWD="$DB_PASS" mysql -u "$DB_USER" "$DB_NAME" -N -e "$QUERY"
REMOTE
