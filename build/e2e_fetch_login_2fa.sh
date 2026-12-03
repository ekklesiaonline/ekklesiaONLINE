#!/usr/bin/env bash
# Prints the newest pending Shield email-2FA login code from the deploy target.
# Used by e2e_admin_levels_smoke.sh via TWO_FACTOR_CODE_CMD when the target
# enforces ScopedEmail2FA on admin logins.
#
# The code is read straight from auth_identities (type='email_2fa') — the
# plaintext secret Shield emails to the user. Smoke runs are sequential, so
# the newest identity is always the challenge just issued for the account
# being logged in.
#
# Environment:
#   HOSTGATOR_SSH        Required SSH target, e.g. cpaneluser@example.com
#   HOSTGATOR_SSH_PORT   SSH port (default: 22)
set -euo pipefail

: "${HOSTGATOR_SSH:?Set HOSTGATOR_SSH to the deploy SSH target}"
PORT="${HOSTGATOR_SSH_PORT:-22}"

ssh -p "$PORT" -o BatchMode=yes "$HOSTGATOR_SSH" 'bash -s' <<'REMOTE'
set -euo pipefail
cd ~/ekklesia

envval() {
    grep -m1 "^$1" .env | sed -e 's/^[^=]*=[[:space:]]*//' -e "s/^[\"']//" -e "s/[\"']\$//"
}

DB_NAME="$(envval database.default.database)"
DB_USER="$(envval database.default.username)"
DB_PASS="$(envval database.default.password)"

MYSQL_PWD="$DB_PASS" mysql -u "$DB_USER" "$DB_NAME" -N -e \
    "SELECT secret FROM auth_identities WHERE type='email_2fa' ORDER BY id DESC LIMIT 1"
REMOTE
