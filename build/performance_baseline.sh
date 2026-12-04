#!/usr/bin/env sh
set -eu

: "${BASE_URL:?Set BASE_URL to the staging application URL}"
: "${LOGIN_EMAIL:?Set LOGIN_EMAIL}"
: "${LOGIN_PASSWORD:?Set LOGIN_PASSWORD}"
REPEAT="${REPEAT:-3}"

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/ekk-performance.XXXXXX")"
COOKIE_FILE="$TMP_DIR/cookies.txt"
LOGIN_HTML="$TMP_DIR/login.html"
LOGIN_RESP="$TMP_DIR/login_response.txt"
REPORT="$TMP_DIR/report.txt"

mkdir -p "$TMP_DIR"
cleanup() {
  rm -rf "$TMP_DIR"
}
trap cleanup EXIT

fetch_login_page() {
  curl -sS --connect-timeout 5 --max-time 20 -c "$COOKIE_FILE" "$BASE_URL/login" -o "$LOGIN_HTML"
}

parse_login_csrf() {
  csrf_line=$(grep -m1 -o 'name="[A-Za-z0-9_]*" value="[A-Za-z0-9]*"' "$LOGIN_HTML" || true)
  csrf_name=$(echo "$csrf_line" | sed -E 's/name="([A-Za-z0-9_]*)" value="([A-Za-z0-9]*)"/\1/')
  csrf_val=$(echo "$csrf_line" | sed -E 's/name="([A-Za-z0-9_]*)" value="([A-Za-z0-9]*)"/\2/')

  if [ -z "${csrf_name:-}" ] || [ -z "${csrf_val:-}" ]; then
    echo "ERROR: unable to parse login CSRF token" >&2
    exit 1
  fi
}

login() {
  curl -sS -i --connect-timeout 5 --max-time 20 -b "$COOKIE_FILE" -c "$COOKIE_FILE" -X POST "$BASE_URL/login" \
    --data-urlencode "email=$LOGIN_EMAIL" \
    --data-urlencode "password=$LOGIN_PASSWORD" \
    --data-urlencode "$csrf_name=$csrf_val" > "$LOGIN_RESP"

  # Shield login actions (ScopedEmail2FA challenges admin groups by default)
  # park the session on /auth/a/show until the emailed code is verified.
  if grep -qiE '^location:.*auth/a/' "$LOGIN_RESP"; then
    complete_login_action "$LOGIN_EMAIL"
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
  curl -sS --connect-timeout 5 --max-time 20 \
    -b "$COOKIE_FILE" -c "$COOKIE_FILE" "$BASE_URL/auth/a/show" -o "$ACTION_HTML"

  # Submit the email-confirm form so handle() actually sends the code.
  sc_line=$(grep -m1 -o 'name="csrf_token" value="[A-Za-z0-9]*"' "$ACTION_HTML" || true)
  sc_name=$(printf '%s' "$sc_line" | sed -E 's/name="([^"]*)" value="([^"]*)"/\1/')
  sc_val=$(printf '%s' "$sc_line" | sed -E 's/name="([^"]*)" value="([^"]*)"/\2/')
  if [ -z "$sc_name" ] || [ -z "$sc_val" ]; then
    echo "ERROR: unable to parse auth-action CSRF token" >&2
    exit 1
  fi
  curl -sS --connect-timeout 5 --max-time 20 \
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
    exit 1
  fi

  # CSRF regenerates on POST — parse the token from the verify form
  # rendered by handle(), not the earlier show page.
  ac_line=$(grep -m1 -o 'name="csrf_token" value="[A-Za-z0-9]*"' "$VERIFY_HTML" || true)
  ac_name=$(printf '%s' "$ac_line" | sed -E 's/name="([^"]*)" value="([^"]*)"/\1/')
  ac_val=$(printf '%s' "$ac_line" | sed -E 's/name="([^"]*)" value="([^"]*)"/\2/')
  if [ -z "$ac_name" ] || [ -z "$ac_val" ]; then
    echo "ERROR: unable to parse verify-form CSRF token" >&2
    exit 1
  fi

  # Keep the live code out of process arguments (visible via ps) — pass
  # it to curl through a file inside the 0700 mktemp dir instead.
  printf '%s' "$code" > "$TMP_DIR/twofa_code"
  curl -sS -i --connect-timeout 5 --max-time 20 \
    -b "$COOKIE_FILE" -c "$COOKIE_FILE" -X POST "$BASE_URL/auth/a/verify" \
    --data-urlencode "token@$TMP_DIR/twofa_code" \
    --data-urlencode "$ac_name=$ac_val" > "$TMP_DIR/action-resp.txt"

  # Success redirects (303) to the post-login target; a wrong/expired code
  # re-renders the verify form with 200, so only 3xx counts as verified.
  if ! grep -Eq 'HTTP/[0-9.]+ 30[23]' "$TMP_DIR/action-resp.txt"; then
    echo "ERROR: auth-action verify failed (bad or expired 2FA code?)" >&2
    exit 1
  fi
}

benchmark_endpoint() {
  label="$1"
  path="$2"
  slug=$(echo "$label" | tr '[:upper:]' '[:lower:]' | tr ' /' '__')
  result_file="$TMP_DIR/$slug.tsv"

  i=1
  while [ "$i" -le "$REPEAT" ]; do
    curl -sS -o /dev/null -w '%{http_code}\t%{time_total}\n' \
      --connect-timeout 5 --max-time 30 \
      -b "$COOKIE_FILE" -c "$COOKIE_FILE" "$BASE_URL$path" >> "$result_file"
    i=$((i + 1))
  done

  avg_ms=$(awk 'BEGIN { total = 0; count = 0 } { total += $2 * 1000; count++ } END { if (count == 0) print "0.00"; else printf "%.2f", total / count }' "$result_file")
  min_ms=$(awk 'NR == 1 { min = $2 * 1000 } { value = $2 * 1000; if (value < min) min = value } END { if (NR == 0) print "0.00"; else printf "%.2f", min }' "$result_file")
  max_ms=$(awk 'NR == 1 { max = $2 * 1000 } { value = $2 * 1000; if (value > max) max = value } END { if (NR == 0) print "0.00"; else printf "%.2f", max }' "$result_file")
  codes=$(awk '{ print $1 }' "$result_file" | sort | uniq | tr '\n' ',' | sed 's/,$//')

  echo "$label|$codes|$avg_ms|$min_ms|$max_ms" >> "$REPORT"
}

benchmark_endpoint_with_query() {
  label="$1"
  path_with_query="$2"
  slug=$(echo "$label" | tr '[:upper:]' '[:lower:]' | tr ' /' '__')
  result_file="$TMP_DIR/$slug.tsv"

  i=1
  while [ "$i" -le "$REPEAT" ]; do
    curl -sS -o /dev/null -w '%{http_code}\t%{time_total}\n' \
      --connect-timeout 5 --max-time 30 \
      -b "$COOKIE_FILE" -c "$COOKIE_FILE" "$BASE_URL$path_with_query" >> "$result_file"
    i=$((i + 1))
  done

  avg_ms=$(awk 'BEGIN { total = 0; count = 0 } { total += $2 * 1000; count++ } END { if (count == 0) print "0.00"; else printf "%.2f", total / count }' "$result_file")
  min_ms=$(awk 'NR == 1 { min = $2 * 1000 } { value = $2 * 1000; if (value < min) min = value } END { if (NR == 0) print "0.00"; else printf "%.2f", min }' "$result_file")
  max_ms=$(awk 'NR == 1 { max = $2 * 1000 } { value = $2 * 1000; if (value > max) max = value } END { if (NR == 0) print "0.00"; else printf "%.2f", max }' "$result_file")
  codes=$(awk '{ print $1 }' "$result_file" | sort | uniq | tr '\n' ',' | sed 's/,$//')

  echo "$label|$codes|$avg_ms|$min_ms|$max_ms" >> "$REPORT"
}

fetch_login_page
parse_login_csrf
login

login_http=$(grep -Eo 'HTTP/[0-9.]+ (302|303|200|401|403)' "$LOGIN_RESP" | head -n1 || true)
echo "LOGIN_HTTP=${login_http:-missing}"

start_date=$(date +%Y-01-01)
end_date=$(date +%Y-%m-%d)

: > "$REPORT"

if [ -n "${ENDPOINT_PATHS:-}" ]; then
  # Custom endpoint set: space-separated paths. Entries containing '?'
  # are benchmarked via benchmark_endpoint_with_query; labels derive
  # from the path. Use when the login account's scope only reaches a
  # subset of the default endpoints (e.g. province/diocese admins).
  for path in $ENDPOINT_PATHS; do
    label=$(printf '%s' "$path" | sed -e 's|^/||' -e 's|[?&=/]|_|g' -e 's|^|Page |')
    case "$path" in
      *\?*) benchmark_endpoint_with_query "$label" "$path" ;;
      *)    benchmark_endpoint "$label" "$path" ;;
    esac
  done
else
  benchmark_endpoint "Dashboard" "/dashboard"
  benchmark_endpoint "Clergy Dashboard" "/clergy/dashboard"
  benchmark_endpoint "Province Dashboard" "/province/dashboard"
  benchmark_endpoint_with_query "Members" "/members?status=active&per_page=50"
  benchmark_endpoint_with_query "Services" "/services?per_page=50"
  benchmark_endpoint_with_query "Volunteers" "/volunteers?per_page=50"
  benchmark_endpoint_with_query "Donations" "/donations?per_page=50"
  benchmark_endpoint_with_query "Expenses" "/expenses?per_page=50"
  benchmark_endpoint_with_query "Reports" "/reports?start_date=$start_date&end_date=$end_date"
fi

echo "ENDPOINT|HTTP_CODES|AVG_MS|MIN_MS|MAX_MS"
cat "$REPORT"