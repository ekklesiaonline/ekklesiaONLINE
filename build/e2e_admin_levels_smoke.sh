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
PROVINCE_ADMIN_COOKIE_JAR="${PROVINCE_ADMIN_COOKIE_JAR:-}"
DIOCESAN_ADMIN_COOKIE_JAR="${DIOCESAN_ADMIN_COOKIE_JAR:-}"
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

validate_cookie_jar_path() {
  jar_name="$1"
  jar_val="$2"
  [ -z "$jar_val" ] && return 0
  jar_nl='
'
  case "$jar_val" in
    *"$jar_nl"*)
      echo "ERROR: $jar_name must not contain control characters" >&2
      exit 1
      ;;
  esac
  if printf '%s' "$jar_val" | LC_ALL=C grep -q '[[:cntrl:]]'; then
    echo "ERROR: $jar_name must not contain control characters" >&2
    exit 1
  fi
}

validate_cookie_jar_path "PROVINCE_ADMIN_COOKIE_JAR" "$PROVINCE_ADMIN_COOKIE_JAR"
validate_cookie_jar_path "DIOCESAN_ADMIN_COOKIE_JAR" "$DIOCESAN_ADMIN_COOKIE_JAR"
if [ -n "$PROVINCE_ADMIN_COOKIE_JAR" ] && [ "$PROVINCE_ADMIN_COOKIE_JAR" = "$DIOCESAN_ADMIN_COOKIE_JAR" ]; then
  echo "ERROR: PROVINCE_ADMIN_COOKIE_JAR and DIOCESAN_ADMIN_COOKIE_JAR must be distinct paths" >&2
  exit 1
fi

api_curl() {
  if [ -n "$CURL_EDGE_CONFIG" ]; then
    curl --config "$CURL_EDGE_CONFIG" "$@"
  else
    curl "$@"
  fi
}

extract_location_header() {
  awk 'tolower($1) == "location:" { sub(/^[^:]*:[[:space:]]*/, ""); gsub(/\r/, ""); print; exit }' "$1"
}

is_gate_or_auth_location() {
  case "$1" in
    ''|*/session/device-verify*|*/login*|*/auth/a/*|*/auth/set-password*|*/profile/complete*)
      return 0
      ;;
    *)
      return 1
      ;;
  esac
}

seed_trusted_device_cookie() {
  jar_path="$1"
  [ -n "$jar_path" ] && [ -f "$jar_path" ] || return 0
  awk -F '\t' 'NF == 7 && $6 == "ekklesia_device" { print }' "$jar_path" >> "$COOKIE_FILE"
}

persist_trusted_device_cookie() {
  jar_path="$1"
  [ -n "$jar_path" ] || return 0
  device_tmp="$TMP_DIR/persisted-device-cookie.txt"
  awk -F '\t' 'NF == 7 && $6 == "ekklesia_device" { print }' "$COOKIE_FILE" > "$device_tmp"
  if [ -s "$device_tmp" ]; then
    jar_dir=$(dirname "$jar_path")
    mkdir -p "$jar_dir"
    jar_stage=$(mktemp "$jar_dir/.ekk-device-jar.XXXXXX")
    chmod 600 "$jar_stage"
    cat "$device_tmp" > "$jar_stage"
    mv -f "$jar_stage" "$jar_path"
  fi
  rm -f "$device_tmp"
}

login_as() {
  email="$1"
  password="$2"
  role_cookie_jar="${3:-}"

  # Each role must authenticate from an anonymous client state; otherwise
  # Shield redirects /login to the already-authenticated dashboard.
  : > "$COOKIE_FILE"
  chmod 600 "$COOKIE_FILE"
  seed_trusted_device_cookie "$role_cookie_jar"

  api_curl --fail --silent --show-error --connect-timeout "$CURL_CONNECT_TIMEOUT" --max-time "$CURL_MAX_TIME" \
    -b "$COOKIE_FILE" -c "$COOKIE_FILE" "$BASE_URL/login" -o "$LOGIN_HTML"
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

  ensure_device_verified "$email"
  persist_trusted_device_cookie "$role_cookie_jar"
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
  if [ -z "${TWO_FACTOR_CODE_CMD:-}" ]; then
    echo "ERROR: Set TWO_FACTOR_CODE_CMD to a command that prints the pending email-2FA code" >&2
    return 1
  fi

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
  code=$(LOGIN_EMAIL="$email" CHALLENGE_TYPE="login_2fa" sh -c "$TWO_FACTOR_CODE_CMD" 2>/dev/null | tr -d '[:space:]' || true)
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
  chmod 600 "$TMP_DIR/twofa_code"
  api_curl --silent --show-error --connect-timeout "$CURL_CONNECT_TIMEOUT" --max-time "$CURL_MAX_TIME" \
    -i -b "$COOKIE_FILE" -c "$COOKIE_FILE" -X POST "$BASE_URL/auth/a/verify" \
    --data-urlencode "token@$TMP_DIR/twofa_code" \
    --data-urlencode "$ac_name=$ac_val" > "$TMP_DIR/action-resp.txt"
  rm -f "$TMP_DIR/twofa_code"

  # Success redirects (303) to the post-login target; a wrong/expired code
  # re-renders the verify form with 200, so only 3xx counts as verified.
  if ! grep -Eq 'HTTP/[0-9.]+ 30[23]' "$TMP_DIR/action-resp.txt"; then
    echo "ERROR: auth-action verify failed (bad or expired 2FA code?)" >&2
    return 1
  fi
}

# Completes a pending SessionTrackingFilter / DeviceVerificationFilter challenge
# via GET/POST /session/device-verify.
# Requires DEVICE_VERIFY_CODE_CMD: any command that prints the 6-digit code
# emailed to LOGIN_EMAIL (only the SHA-256 hash is stored server-side).
complete_device_verification() {
  email="$1"
  device_html="$2"
  if [ -z "${DEVICE_VERIFY_CODE_CMD:-}" ]; then
    echo "ERROR: Set DEVICE_VERIFY_CODE_CMD to a command that prints the pending device-verification code" >&2
    return 1
  fi

  dc_line=$(grep -m1 -o 'name="csrf_token" value="[A-Za-z0-9]*"' "$device_html" || true)
  if [ -z "$dc_line" ]; then
    dc_line=$(grep -m1 -o 'name="[A-Za-z0-9_]*" value="[A-Za-z0-9]*"' "$device_html" || true)
  fi
  dc_name=$(printf '%s' "$dc_line" | sed -E 's/name="([^"]*)" value="([^"]*)"/\1/')
  dc_val=$(printf '%s' "$dc_line" | sed -E 's/name="([^"]*)" value="([^"]*)"/\2/')
  if [ -z "$dc_name" ] || [ -z "$dc_val" ]; then
    echo "ERROR: unable to parse device-verify CSRF token" >&2
    return 1
  fi

  device_code=$(LOGIN_EMAIL="$email" CHALLENGE_TYPE="device_verify" sh -c "$DEVICE_VERIFY_CODE_CMD" 2>/dev/null | tr -d '[:space:]' || true)
  case "$device_code" in
    [0-9][0-9][0-9][0-9][0-9][0-9]) ;;
    *)
      echo "ERROR: DEVICE_VERIFY_CODE_CMD did not return a 6-digit device-verification code" >&2
      return 1
      ;;
  esac

  printf '%s' "$device_code" > "$TMP_DIR/device_code"
  chmod 600 "$TMP_DIR/device_code"
  api_curl --silent --show-error --connect-timeout "$CURL_CONNECT_TIMEOUT" --max-time "$CURL_MAX_TIME" \
    -i -b "$COOKIE_FILE" -c "$COOKIE_FILE" -X POST "$BASE_URL/session/device-verify" \
    --data-urlencode "code@$TMP_DIR/device_code" \
    --data-urlencode "$dc_name=$dc_val" > "$TMP_DIR/device-submit-resp.txt"
  rm -f "$TMP_DIR/device_code"

  if ! grep -Eq 'HTTP/[0-9.]+ 30[23]' "$TMP_DIR/device-submit-resp.txt"; then
    echo "ERROR: device-verify submit failed (unexpected status)" >&2
    return 1
  fi

  submit_loc=$(extract_location_header "$TMP_DIR/device-submit-resp.txt")
  if is_gate_or_auth_location "$submit_loc"; then
    echo "ERROR: device-verify submit was rejected (redirected to ${submit_loc:-empty})" >&2
    return 1
  fi

  # Re-probe GET /session/device-verify to prove device_verification_required
  # is cleared in the server session (GET is not rate-limited).
  DEVICE_CONFIRM_HDR="$TMP_DIR/device-confirm-hdr.txt"
  confirm_code=$(api_curl --silent --show-error --connect-timeout "$CURL_CONNECT_TIMEOUT" --max-time "$CURL_MAX_TIME" \
    -D "$DEVICE_CONFIRM_HDR" -o /dev/null -w '%{http_code}' -b "$COOKIE_FILE" -c "$COOKIE_FILE" "$BASE_URL/session/device-verify")
  confirm_loc=$(extract_location_header "$DEVICE_CONFIRM_HDR")
  if { [ "$confirm_code" != "302" ] && [ "$confirm_code" != "303" ]; } || is_gate_or_auth_location "$confirm_loc"; then
    echo "ERROR: device-verify confirmation failed (status=$confirm_code location=${confirm_loc:-empty})" >&2
    return 1
  fi
}

ensure_device_verified() {
  email="$1"
  DEVICE_HDR="$TMP_DIR/device-hdr.txt"
  DEVICE_HTML="$TMP_DIR/device.html"

  device_code=$(api_curl --silent --show-error --connect-timeout "$CURL_CONNECT_TIMEOUT" --max-time "$CURL_MAX_TIME" \
    -D "$DEVICE_HDR" -o "$DEVICE_HTML" -w '%{http_code}' -b "$COOKIE_FILE" -c "$COOKIE_FILE" "$BASE_URL/session/device-verify")

  case "$device_code" in
    302|303)
      device_loc=$(extract_location_header "$DEVICE_HDR")
      if is_gate_or_auth_location "$device_loc"; then
        echo "ERROR: device verification check redirected unexpectedly to ${device_loc:-empty}" >&2
        return 1
      fi
      ;;
    200)
      if ! grep -q 'session/device-verify' "$DEVICE_HTML"; then
        echo "ERROR: unexpected 200 response from /session/device-verify" >&2
        return 1
      fi
      complete_device_verification "$email" "$DEVICE_HTML"
      ;;
    *)
      echo "ERROR: /session/device-verify returned unexpected HTTP $device_code" >&2
      return 1
      ;;
  esac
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

login_as "$PROVINCE_ADMIN_EMAIL" "$PROVINCE_ADMIN_PASSWORD" "$PROVINCE_ADMIN_COOKIE_JAR"
check_get "PROVINCE_ADMIN_PROVINCE_DASH" "/province/dashboard" "${PROVINCE_DASH_EXPECTED:-200}"
check_get "PROVINCE_ADMIN_DIOCESAN_CHART" "/chart-accounts" "${PROVINCE_CHART_EXPECTED:-302}"
check_get "PROVINCE_ADMIN_LITURGICAL_SOURCE" "/liturgical-source" "${PROVINCE_LITURGY_EXPECTED:-200}"

login_as "$DIOCESAN_ADMIN_EMAIL" "$DIOCESAN_ADMIN_PASSWORD" "$DIOCESAN_ADMIN_COOKIE_JAR"
check_get "DIOCESAN_ADMIN_PROVINCE_DASH" "/province/dashboard" "${DIOCESAN_PROVINCE_DASH_EXPECTED:-302}"
check_get "DIOCESAN_ADMIN_DIOCESAN_CHART" "/chart-accounts" "${DIOCESAN_CHART_EXPECTED:-200}"
check_get "DIOCESAN_ADMIN_LITURGICAL_SOURCE" "/liturgical-source" "${DIOCESAN_LITURGY_EXPECTED:-200}"

cat "$REPORT"
echo "ASSERTION_OK: admin-level route expectations passed."
