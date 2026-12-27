#!/usr/bin/env sh
set -eu

: "${BASE_URL:?Set BASE_URL to the staging application URL}"
: "${PROVINCE_ADMIN_EMAIL:?Set PROVINCE_ADMIN_EMAIL}"
: "${PROVINCE_ADMIN_PASSWORD:?Set PROVINCE_ADMIN_PASSWORD}"
: "${DIOCESAN_ADMIN_EMAIL:?Set DIOCESAN_ADMIN_EMAIL}"
: "${DIOCESAN_ADMIN_PASSWORD:?Set DIOCESAN_ADMIN_PASSWORD}"

CURL_CONNECT_TIMEOUT="${CURL_CONNECT_TIMEOUT:-5}"
CURL_MAX_TIME="${CURL_MAX_TIME:-20}"
EDGE_AUTH_USER="${EDGE_AUTH_USER:-}"
EDGE_AUTH_PASSWORD="${EDGE_AUTH_PASSWORD:-}"
PARISH_SEARCH_QUERY="${PARISH_SEARCH_QUERY:-saint}"
case "$PARISH_SEARCH_QUERY" in
  ''|*[!A-Za-z0-9_-]*)
    echo "ERROR: PARISH_SEARCH_QUERY must contain only letters, numbers, underscores, or hyphens" >&2
    exit 1
    ;;
esac
TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/ekk-admin-smoke.XXXXXX")"
trap 'rm -rf "$TMP_DIR"' EXIT HUP INT TERM
COOKIE_FILE="$TMP_DIR/cookie.txt"
LOGIN_HTML="$TMP_DIR/login.html"
LOGIN_RESP="$TMP_DIR/login-response.txt"
REPORT="$TMP_DIR/report.txt"
CURL_EDGE_CONFIG=""

curl_config_escape() {
  printf '%s' "$1" | sed -e 's/\\/\\\\/g' -e 's/"/\\"/g'
}

if [ -n "$EDGE_AUTH_USER" ] || [ -n "$EDGE_AUTH_PASSWORD" ]; then
  if [ -z "$EDGE_AUTH_USER" ] || [ -z "$EDGE_AUTH_PASSWORD" ]; then
    echo "ERROR: EDGE_AUTH_USER and EDGE_AUTH_PASSWORD must be set together" >&2
    exit 1
  fi
  case "$EDGE_AUTH_USER" in
    *:*)
      echo "ERROR: EDGE_AUTH_USER must not contain a colon" >&2
      exit 1
      ;;
  esac
  edge_auth_newline='
'
  case "$EDGE_AUTH_USER$EDGE_AUTH_PASSWORD" in
    *"$edge_auth_newline"*)
      echo "ERROR: EDGE_AUTH_USER and EDGE_AUTH_PASSWORD must not contain control characters" >&2
      exit 1
      ;;
  esac
  if printf '%s%s' "$EDGE_AUTH_USER" "$EDGE_AUTH_PASSWORD" | LC_ALL=C grep -q '[[:cntrl:]]'; then
    echo "ERROR: EDGE_AUTH_USER and EDGE_AUTH_PASSWORD must not contain control characters" >&2
    exit 1
  fi
  CURL_EDGE_CONFIG="$TMP_DIR/curl-edge-auth.conf"
  printf 'user = "%s:%s"\n' \
    "$(curl_config_escape "$EDGE_AUTH_USER")" \
    "$(curl_config_escape "$EDGE_AUTH_PASSWORD")" > "$CURL_EDGE_CONFIG"
  chmod 600 "$CURL_EDGE_CONFIG"
fi

api_curl() {
  if [ -n "$CURL_EDGE_CONFIG" ]; then
    curl --config "$CURL_EDGE_CONFIG" "$@"
  else
    curl "$@"
  fi
}

login_as() {
  email="$1"
  password="$2"

  # Each role must authenticate from an anonymous client state; otherwise
  # Shield redirects /login to the already-authenticated dashboard.
  : > "$COOKIE_FILE"

  api_curl --fail --silent --show-error --connect-timeout "$CURL_CONNECT_TIMEOUT" --max-time "$CURL_MAX_TIME" \
    -c "$COOKIE_FILE" "$BASE_URL/login" -o "$LOGIN_HTML"
  csrf_line=$(grep -m1 -o 'name="[A-Za-z0-9_]*" value="[A-Za-z0-9]*"' "$LOGIN_HTML" || true)
  csrf_name=$(printf '%s' "$csrf_line" | sed -E 's/name="([A-Za-z0-9_]*)" value="([A-Za-z0-9]*)"/\1/')
  csrf_val=$(printf '%s' "$csrf_line" | sed -E 's/name="([A-Za-z0-9_]*)" value="([A-Za-z0-9]*)"/\2/')

  if [ -z "$csrf_name" ] || [ -z "$csrf_val" ]; then
    echo "ERROR: unable to parse login CSRF token" >&2
    return 1
  fi

  api_curl --silent --show-error --connect-timeout "$CURL_CONNECT_TIMEOUT" --max-time "$CURL_MAX_TIME" \
    -i -b "$COOKIE_FILE" -c "$COOKIE_FILE" -X POST "$BASE_URL/login" \
    --data-urlencode "email=$email" \
    --data-urlencode "password=$password" \
    --data-urlencode "$csrf_name=$csrf_val" > "$LOGIN_RESP"

  if ! grep -Eq 'HTTP/[0-9.]+ (200|302|303)' "$LOGIN_RESP"; then
    echo "ERROR: login failed" >&2
    return 1
  fi

  # Shield login actions (ScopedEmail2FA challenges admin groups by default)
  # park the session on /auth/a/show until the emailed code is verified.
  if grep -qiE '^location:.*auth/a/' "$LOGIN_RESP"; then
    complete_login_action "$email"
  fi

  # New-device verification is a separate challenge from email 2FA. Fail
  # clearly instead of producing misleading route-permission failures.
  DEVICE_PROBE="$TMP_DIR/device-probe.txt"
  api_curl --silent --show-error --connect-timeout "$CURL_CONNECT_TIMEOUT" --max-time "$CURL_MAX_TIME" \
    -o /dev/null -D "$DEVICE_PROBE" -b "$COOKIE_FILE" -c "$COOKIE_FILE" "$BASE_URL/dashboard" || true
  if grep -qiE '^location:.*session/device-verify' "$DEVICE_PROBE"; then
    echo "ERROR: new-device verification required for this account; sign in once interactively and verify the device, then re-run" >&2
    return 1
  fi
}

# Completes a pending Shield auth action (email-2FA code challenge).
# Requires TWO_FACTOR_CODE_CMD: any command that prints the pending code,
# e.g. HOSTGATOR_SSH=user@host bash build/e2e_fetch_login_2fa.sh
#
# Flow mirrors ScopedEmail2FA: GET show generates the pending code and
# renders the email-confirm form; POST handle submits the login email and
# triggers delivery (required for mailbox-based providers — the DB helper
# sees the code either way); POST verify redeems the 6-digit token.
complete_login_action() {
  email="$1"
  : "${TWO_FACTOR_CODE_CMD:?Set TWO_FACTOR_CODE_CMD to a command that prints the pending email-2FA code}"

  ACTION_HTML="$TMP_DIR/action.html"
  VERIFY_HTML="$TMP_DIR/verify.html"
  api_curl --fail --silent --show-error --connect-timeout "$CURL_CONNECT_TIMEOUT" --max-time "$CURL_MAX_TIME" \
    -b "$COOKIE_FILE" -c "$COOKIE_FILE" "$BASE_URL/auth/a/show" -o "$ACTION_HTML"

  # Submit the email-confirm form so handle() actually sends the code.
  sc_line=$(grep -m1 -o 'name="csrf_token" value="[A-Za-z0-9]*"' "$ACTION_HTML" || true)
  sc_name=$(printf '%s' "$sc_line" | sed -E 's/name="([^"]*)" value="([^"]*)"/\1/')
  sc_val=$(printf '%s' "$sc_line" | sed -E 's/name="([^"]*)" value="([^"]*)"/\2/')
  if [ -z "$sc_name" ] || [ -z "$sc_val" ]; then
    echo "ERROR: unable to parse auth-action CSRF token" >&2
    return 1
  fi
  api_curl --silent --show-error --connect-timeout "$CURL_CONNECT_TIMEOUT" --max-time "$CURL_MAX_TIME" \
    -b "$COOKIE_FILE" -c "$COOKIE_FILE" -X POST "$BASE_URL/auth/a/handle" \
    --data-urlencode "email=$email" \
    --data-urlencode "$sc_name=$sc_val" -o "$VERIFY_HTML"

  # Fetch the code only after handle() has triggered delivery.
  code=$(LOGIN_EMAIL="$email" sh -c "$TWO_FACTOR_CODE_CMD" 2>/dev/null | tr -d '[:space:]' || true)
  case "$code" in
    *[!A-Za-z0-9]*) code="" ;;
  esac
  if [ -z "$code" ] || [ "$(printf '%s' "$code" | wc -c | tr -d ' ')" -ne 6 ]; then
    echo "ERROR: TWO_FACTOR_CODE_CMD did not return a 6-character 2FA code" >&2
    return 1
  fi

  # CSRF regenerates on POST — parse the token from the verify form
  # rendered by handle(), not the earlier show page.
  ac_line=$(grep -m1 -o 'name="csrf_token" value="[A-Za-z0-9]*"' "$VERIFY_HTML" || true)
  ac_name=$(printf '%s' "$ac_line" | sed -E 's/name="([^"]*)" value="([^"]*)"/\1/')
  ac_val=$(printf '%s' "$ac_line" | sed -E 's/name="([^"]*)" value="([^"]*)"/\2/')
  if [ -z "$ac_name" ] || [ -z "$ac_val" ]; then
    echo "ERROR: unable to parse verify-form CSRF token" >&2
    return 1
  fi

  # Keep the live code out of process arguments (visible via ps) — pass
  # it to curl through a file inside the 0700 mktemp dir instead.
  printf '%s' "$code" > "$TMP_DIR/twofa_code"
  api_curl --silent --show-error --connect-timeout "$CURL_CONNECT_TIMEOUT" --max-time "$CURL_MAX_TIME" \
    -i -b "$COOKIE_FILE" -c "$COOKIE_FILE" -X POST "$BASE_URL/auth/a/verify" \
    --data-urlencode "token@$TMP_DIR/twofa_code" \
    --data-urlencode "$ac_name=$ac_val" > "$TMP_DIR/action-resp.txt"

  # Success redirects (303) to the post-login target; a wrong/expired code
  # re-renders the verify form with 200, so only 3xx counts as verified.
  if ! grep -Eq 'HTTP/[0-9.]+ 30[23]' "$TMP_DIR/action-resp.txt"; then
    echo "ERROR: auth-action verify failed (bad or expired 2FA code?)" >&2
    return 1
  fi
}

check_get() {
  label="$1"
  path="$2"
  expected="$3"
  code=$(api_curl --silent --show-error --connect-timeout "$CURL_CONNECT_TIMEOUT" --max-time "$CURL_MAX_TIME" \
    -o /dev/null -w '%{http_code}' -b "$COOKIE_FILE" -c "$COOKIE_FILE" "$BASE_URL$path")
  echo "${label}_HTTP=$code EXPECTED=$expected" >> "$REPORT"
  if [ "$code" != "$expected" ]; then
    echo "ERROR: $label returned $code; expected $expected" >&2
    return 1
  fi
}

# Shield's permission filter redirects (302) browser GETs it denies; it does not
# return 403. Province admins may view /liturgical-source (read-only).
REGISTER_HTML="$TMP_DIR/register.html"
register_code=$(api_curl --silent --show-error --connect-timeout "$CURL_CONNECT_TIMEOUT" --max-time "$CURL_MAX_TIME" \
  -o "$REGISTER_HTML" -w '%{http_code}' "$BASE_URL/register")
echo "PUBLIC_REGISTER_HTTP=$register_code EXPECTED=200" >> "$REPORT"
if [ "$register_code" != "200" ]; then
  echo "ERROR: PUBLIC_REGISTER returned $register_code; expected 200" >&2
  exit 1
fi
# Parish data is not inlined into /register (the directory outgrew the inline
# preload threshold); the page searches via the public JSON endpoint instead.
PARISH_SEARCH_JSON="$TMP_DIR/parish-search.json"
parish_search_code=$(api_curl --silent --show-error --connect-timeout "$CURL_CONNECT_TIMEOUT" --max-time "$CURL_MAX_TIME" \
  -o "$PARISH_SEARCH_JSON" -w '%{http_code}' "$BASE_URL/register/parishes?q=$PARISH_SEARCH_QUERY&limit=1")
echo "PUBLIC_REGISTER_PARISH_SEARCH_HTTP=$parish_search_code EXPECTED=200" >> "$REPORT"
if [ "$parish_search_code" != "200" ]; then
  echo "ERROR: PUBLIC_REGISTER_PARISH_SEARCH returned $parish_search_code; expected 200" >&2
  exit 1
fi
if ! grep -q '"parish_ueid"' "$PARISH_SEARCH_JSON"; then
  echo "ERROR: /register/parishes does not return populated parishes (parish table may be empty)" >&2
  exit 1
fi

login_as "$PROVINCE_ADMIN_EMAIL" "$PROVINCE_ADMIN_PASSWORD"
check_get "PROVINCE_ADMIN_PROVINCE_DASH" "/province/dashboard" "${PROVINCE_DASH_EXPECTED:-200}"
check_get "PROVINCE_ADMIN_DIOCESAN_CHART" "/chart-accounts" "${PROVINCE_CHART_EXPECTED:-302}"
check_get "PROVINCE_ADMIN_LITURGICAL_SOURCE" "/liturgical-source" "${PROVINCE_LITURGY_EXPECTED:-200}"

login_as "$DIOCESAN_ADMIN_EMAIL" "$DIOCESAN_ADMIN_PASSWORD"
check_get "DIOCESAN_ADMIN_PROVINCE_DASH" "/province/dashboard" "${DIOCESAN_PROVINCE_DASH_EXPECTED:-302}"
check_get "DIOCESAN_ADMIN_DIOCESAN_CHART" "/chart-accounts" "${DIOCESAN_CHART_EXPECTED:-200}"
check_get "DIOCESAN_ADMIN_LITURGICAL_SOURCE" "/liturgical-source" "${DIOCESAN_LITURGY_EXPECTED:-200}"

cat "$REPORT"
echo "ASSERTION_OK: admin-level route expectations passed."
