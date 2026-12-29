#!/usr/bin/env bash
set -euo pipefail

usage() {
    cat <<'EOF'
Usage:
  HOSTGATOR_SSH=user@host bash build/hostgator_sync.sh [--dry-run] [--delete-public]

Environment:
  HOSTGATOR_SSH          Required SSH target, for example cpaneluser.example.com@example.com
  HOSTGATOR_SSH_PORT     SSH port (default: 22)
  HOSTGATOR_APP_ROOT     Private app root relative to the SSH home directory (default: ekklesia)
  HOSTGATOR_PUBLIC_HTML  Web docroot relative to the SSH home directory (default: public_html)
  HOSTGATOR_PHP_HANDLER  Apache handler cPanel MultiPHP pins in .htaccess
                         (default: application/x-httpd-ea-php85___lsphp).
                         The docroot .htaccess is the ONLY mechanism that selects
                         a non-default PHP version on non-FPM cPanel/lsapi hosts:
                         if a sync ever replaced .htaccess without this block, the
                         site silently falls back to the system default PHP and
                         fails the 8.5 version gate. Set to empty only when the
                         host enforces the version another way (e.g. PHP-FPM).
  HOSTGATOR_BASIC_AUTH_FILE
                         Optional private htpasswd path relative to the SSH home
                         directory. Must be outside every web docroot and synced
                         application root, and must already exist and be non-empty
                         on the remote host before syncing. When set, the uploaded
                         .htaccess redirects plain HTTP requests (except AutoSSL
                         validation paths) to HTTPS and requires Basic Auth only
                         over HTTPS while exempting minimal /health and AutoSSL
                         certificate-validation paths. Use only for protected
                         staging; never for production.
  HOSTGATOR_PUBLIC_PRESERVE_DIRS
                         Optional comma-separated docroot-relative directory
                         paths to preserve when --delete-public is used. Use
                         only for documented hosting constraints; the preferred
                         staging docroot is outside public_html.

Run this first from the repository root:
  composer install --no-dev --optimize-autoloader --no-interaction

The private sync uses --delete while protecting .env and writable runtime data.
--delete-public removes files in the docroot that are not part of public/; use it
only when that docroot is dedicated to this domain. .well-known/security.txt is
synced while other .well-known/* paths (e.g. AutoSSL acme-challenge/ and
pki-validation/), cgi-bin/, php.ini, .ftpquota, and .maintenance.flag are preserved even
when --delete-public is used.
EOF
}

die() {
    echo "ERROR: $*" >&2
    exit 1
}

DRY_RUN=0
DELETE_PUBLIC=0
for arg in "$@"; do
    case "$arg" in
        --dry-run) DRY_RUN=1 ;;
        --delete-public) DELETE_PUBLIC=1 ;;
        -h|--help) usage; exit 0 ;;
        *) usage >&2; die "Unknown argument: $arg" ;;
    esac
done

ROOT_DIR="$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)"
cd "$ROOT_DIR"

SSH_TARGET="${HOSTGATOR_SSH:-}"
SSH_PORT="${HOSTGATOR_SSH_PORT:-22}"
APP_ROOT="${HOSTGATOR_APP_ROOT:-ekklesia}"
PUBLIC_HTML="${HOSTGATOR_PUBLIC_HTML:-public_html}"
BASIC_AUTH_FILE="${HOSTGATOR_BASIC_AUTH_FILE:-}"
APP_ROOT="${APP_ROOT%/}"
PUBLIC_HTML="${PUBLIC_HTML%/}"

[ -n "$SSH_TARGET" ] || { usage >&2; die 'Set HOSTGATOR_SSH=user@host'; }

validate_relative_path() {
    local name="$1"
    local value="$2"

    [[ "$value" =~ ^[A-Za-z0-9._/-]+$ ]] || die "$name contains unsupported characters: $value"
    [[ "$value" != /* ]] || die "$name must be relative to the SSH home directory: $value"
    [[ "$value" != *..* ]] || die "$name must not contain '..': $value"
    [[ "$value" != ./* && "$value" != */./* && "$value" != */. && "$value" != */ && "$value" != *//* ]] \
        || die "$name must be a normalized relative path: $value"
    [[ "$value" != '.' && -n "$value" ]] || die "$name must not be empty"
}

normalize_relative_subpath() {
    local name="$1"
    local value="$2"

    [[ "$value" =~ ^[A-Za-z0-9._/-]+$ ]] || die "$name contains unsupported characters: $value"
    [[ "$value" != /* ]] || die "$name must be relative to the web docroot: $value"
    [[ "$value" != *..* ]] || die "$name must not contain '..': $value"

    while [[ "$value" == *//* ]]; do
        value="${value//\/\///}"
    done
    while [[ "$value" == ./* ]]; do
        value="${value#./}"
    done
    while [[ "$value" == */./* ]]; do
        value="${value//\/.\///}"
    done
    while [[ "$value" == */ || "$value" == */. ]]; do
        if [[ "$value" == */. ]]; then
            value="${value%/.}"
        else
            value="${value%/}"
        fi
    done

    [[ "$value" != '.' && -n "$value" ]] || die "$name must not resolve to '.' or empty"
    validate_relative_path "$name" "$value"
    printf '%s' "$value"
}

tolower_ascii() {
    printf '%s' "$1" | tr '[:upper:]' '[:lower:]'
}

validate_relative_path HOSTGATOR_APP_ROOT "$APP_ROOT"
validate_relative_path HOSTGATOR_PUBLIC_HTML "$PUBLIC_HTML"

APP_ROOT_LOWER="$(tolower_ascii "$APP_ROOT")"
PUBLIC_HTML_LOWER="$(tolower_ascii "$PUBLIC_HTML")"

if [ -n "$BASIC_AUTH_FILE" ]; then
    validate_relative_path HOSTGATOR_BASIC_AUTH_FILE "$BASIC_AUTH_FILE"
    BASIC_AUTH_LOWER="$(tolower_ascii "$BASIC_AUTH_FILE")"
    if [[ "$BASIC_AUTH_LOWER" == "$PUBLIC_HTML_LOWER" || "$BASIC_AUTH_LOWER" == "$PUBLIC_HTML_LOWER"/* \
        || "$BASIC_AUTH_LOWER" == 'public_html' || "$BASIC_AUTH_LOWER" == public_html/* \
        || "$BASIC_AUTH_LOWER" == 'www' || "$BASIC_AUTH_LOWER" == www/* ]]; then
        die 'HOSTGATOR_BASIC_AUTH_FILE must be outside every web docroot'
    fi
    if [[ "$BASIC_AUTH_LOWER" == "$APP_ROOT_LOWER" || "$BASIC_AUTH_LOWER" == "$APP_ROOT_LOWER"/* \
        || "$BASIC_AUTH_LOWER" == 'ekklesia' || "$BASIC_AUTH_LOWER" == ekklesia/* ]]; then
        die 'HOSTGATOR_BASIC_AUTH_FILE must be outside every synced application root'
    fi
fi
if [[ "$APP_ROOT_LOWER" == "$PUBLIC_HTML_LOWER" || "$APP_ROOT_LOWER" == "$PUBLIC_HTML_LOWER"/* \
    || "$PUBLIC_HTML_LOWER" == "$APP_ROOT_LOWER"/* \
    || "$APP_ROOT_LOWER" == 'public_html' || "$APP_ROOT_LOWER" == public_html/* \
    || "$APP_ROOT_LOWER" == 'www' || "$APP_ROOT_LOWER" == www/* ]]; then
    die 'HOSTGATOR_APP_ROOT and HOSTGATOR_PUBLIC_HTML must be separate, non-nested paths'
fi
[[ "$SSH_PORT" =~ ^[0-9]+$ ]] || die 'HOSTGATOR_SSH_PORT must be numeric'

release_metadata_json() {
    local sha tree tag synced_at workspace_clean tag_json

    sha=$(git rev-parse --verify HEAD 2>/dev/null) || die 'Unable to determine the git commit SHA for release metadata'
    tree=$(git rev-parse --verify 'HEAD^{tree}' 2>/dev/null) || die 'Unable to determine the git tree SHA for release metadata'
    [[ "$sha" =~ ^[0-9a-f]{40}$ ]] || die "Unsafe or invalid git commit SHA for release metadata: $sha"
    [[ "$tree" =~ ^[0-9a-f]{40}$ ]] || die "Unsafe or invalid git tree SHA for release metadata: $tree"

    tag=$(git tag --points-at HEAD --format='%(refname:short)' 2>/dev/null | sed -n '1p')
    if [[ "$tag" =~ ^[A-Za-z0-9][A-Za-z0-9._/-]*$ ]]; then
        tag_json="\"$tag\""
    else
        tag_json='null'
    fi

    if [ -z "$(git status --porcelain 2>/dev/null)" ]; then
        workspace_clean='true'
    else
        workspace_clean='false'
    fi
    synced_at=$(date -u '+%Y-%m-%dT%H:%M:%SZ')

    printf '{"sha":"%s","tree":"%s","tag":%s,"synced_at_utc":"%s","source":"hostgator_sync.sh","workspace_clean":%s}' \
        "$sha" "$tree" "$tag_json" "$synced_at" "$workspace_clean"
}

write_remote_release_metadata() {
    local json metadata_path temp_path

    json=$(release_metadata_json)
    metadata_path="$APP_ROOT/writable/release-meta.json"
    temp_path="$APP_ROOT/writable/.release-meta.json.tmp.$$"

    if [ "$DRY_RUN" -eq 1 ]; then
        echo "DRY RUN: would write private release metadata to $APP_ROOT/writable/release-meta.json"
        return 0
    fi

    ssh -p "$SSH_PORT" "$SSH_TARGET" "umask 077; mkdir -p -- '$APP_ROOT/writable'; printf '%s\n' '$json' > '$temp_path' && mv -f -- '$temp_path' '$metadata_path'" \
        || die 'Failed to write remote release metadata'
}

command -v rsync >/dev/null 2>&1 || die 'rsync is required on the local machine'
command -v ssh >/dev/null 2>&1 || die 'ssh is required on the local machine'
command -v git >/dev/null 2>&1 || die 'git is required on the local machine'
[ -f vendor/autoload.php ] || die 'vendor/autoload.php is missing; run composer install --no-dev --optimize-autoloader first'

if [ -d vendor/phpunit ] || [ -d vendor/phpstan ]; then
    die 'vendor/ contains development packages; run composer install --no-dev --optimize-autoloader before syncing production'
fi

RSYNC_BASE=(rsync -az --human-readable --itemize-changes -e "ssh -p $SSH_PORT")
if [ "$DRY_RUN" -eq 1 ]; then
    RSYNC_BASE+=(--dry-run)
fi

PRIVATE_EXCLUDES=(
    --include='.env.example'
    --exclude='.env'
    --exclude='.env.*'
    --exclude='.git'
    --exclude='.git/'
    --exclude='.github/'
    --exclude='.zap/'
    --filter='H .work/'
    --exclude='.devin/'
    --exclude='.agents/'
    --exclude='node_modules/'
    --exclude='tests/'
    --exclude='writable/cache/*'
    --exclude='writable/logs/*'
    --exclude='writable/session/*'
    --exclude='writable/uploads/*'
    --exclude='writable/debugbar/*'
    --exclude='writable/backups/*'
    --exclude='writable/restore_points/*'
    --exclude='writable/reports/*'
    --exclude='writable/release-meta.json'
    --exclude='writable/parochial-report/*'
    --exclude='writable/mail_queue/*'
    --exclude='writable/*.db'
    --exclude='writable/*.sqlite'
    --exclude='writable/*.sqlite3'
    --exclude='error_log'
    --exclude='build/logs/'
    --exclude='build/.phpunit.cache/'
)

PUBLIC_PRESERVE_ARGS=()
PUBLIC_PRESERVE_DIRS="${HOSTGATOR_PUBLIC_PRESERVE_DIRS:-}"
if [ -n "$PUBLIC_PRESERVE_DIRS" ]; then
    IFS=',' read -r -a PUBLIC_PRESERVE_ENTRIES <<< "$PUBLIC_PRESERVE_DIRS"
    for preserve_entry in "${PUBLIC_PRESERVE_ENTRIES[@]}"; do
        [ -n "$preserve_entry" ] || continue
        preserve_entry="$(normalize_relative_subpath HOSTGATOR_PUBLIC_PRESERVE_DIRS "$preserve_entry")" || exit $?
        PUBLIC_PRESERVE_ARGS+=(--exclude="/$preserve_entry/")
    done
    [ "${#PUBLIC_PRESERVE_ARGS[@]}" -gt 0 ] \
        || die 'HOSTGATOR_PUBLIC_PRESERVE_DIRS must contain at least one directory path'
fi

PUBLIC_ARGS=(
    --include='.well-known/'
    --include='.well-known/security.txt'
    --exclude='.well-known/*'
    --exclude='cgi-bin/'
    --exclude='php.ini'
    --exclude='.ftpquota'
    --exclude='.maintenance.flag'
    ${PUBLIC_PRESERVE_ARGS[@]+"${PUBLIC_PRESERVE_ARGS[@]}"}
)
if [ "$DELETE_PUBLIC" -eq 1 ]; then
    PUBLIC_ARGS=(--delete "${PUBLIC_ARGS[@]}")
fi

PHP_HANDLER="${HOSTGATOR_PHP_HANDLER-application/x-httpd-ea-php85___lsphp}"
if [ -n "$PHP_HANDLER" ]; then
    [[ "$PHP_HANDLER" =~ ^[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)?$ ]] || die "HOSTGATOR_PHP_HANDLER contains unsupported characters: $PHP_HANDLER"
fi

verify_remote_basic_auth_file() {
    local rc=0
    local remote_cmd

    [ -n "$BASIC_AUTH_FILE" ] || return 0

    remote_cmd="test -f \"\$HOME/$BASIC_AUTH_FILE\" && test -r \"\$HOME/$BASIC_AUTH_FILE\" && test -s \"\$HOME/$BASIC_AUTH_FILE\" || exit 1; "
    remote_cmd+='home_real="$(cd -P -- "$HOME" 2>/dev/null && pwd -P)" || exit 4; '
    remote_cmd+="t=\"\$HOME/$BASIC_AUTH_FILE\"; i=0; "
    remote_cmd+='while [ -L "$t" ]; do i=$((i + 1)); [ "$i" -le 40 ] || exit 4; l="$(readlink "$t")" || exit 4; case "$l" in /*) t="$l" ;; *) t="$(dirname -- "$t")/$l" ;; esac; done; '
    remote_cmd+='d="$(cd -P -- "$(dirname -- "$t")" 2>/dev/null && pwd -P)" || exit 4; '
    remote_cmd+='auth_real="$d/$(basename -- "$t")"; '
    remote_cmd+='case "$auth_real" in "$home_real"/*) ;; *) exit 4 ;; esac; '
    remote_cmd+="for cand in \"\$HOME/$PUBLIC_HTML\" \"\$HOME/public_html\" \"\$HOME/www\"; do "
    remote_cmd+='[ -e "$cand" ] || continue; cand_real="$(cd -P -- "$cand" 2>/dev/null && pwd -P || true)"; '
    remote_cmd+='[ -n "$cand_real" ] && case "$auth_real" in "$cand_real"/*) exit 2 ;; esac; done; '
    remote_cmd+="for cand in \"\$HOME/$APP_ROOT\" \"\$HOME/ekklesia\"; do "
    remote_cmd+='[ -e "$cand" ] || continue; cand_real="$(cd -P -- "$cand" 2>/dev/null && pwd -P || true)"; '
    remote_cmd+='[ -n "$cand_real" ] && case "$auth_real" in "$cand_real"/*) exit 3 ;; esac; done'

    ssh -p "$SSH_PORT" "$SSH_TARGET" "$remote_cmd" >/dev/null || rc=$?
    case "$rc" in
        0) return 0 ;;
        2) die 'HOSTGATOR_BASIC_AUTH_FILE must be outside every web docroot' ;;
        3) die 'HOSTGATOR_BASIC_AUTH_FILE must be outside every synced application root' ;;
        4) die 'Remote HOSTGATOR_BASIC_AUTH_FILE must resolve inside $HOME' ;;
        *) die "Remote HOSTGATOR_BASIC_AUTH_FILE is missing, unreadable, or empty: \$HOME/$BASIC_AUTH_FILE" ;;
    esac
}

REMOTE_HOME="$(ssh -p "$SSH_PORT" "$SSH_TARGET" 'printf %s "$HOME"')"
[[ "$REMOTE_HOME" =~ ^/[A-Za-z0-9._/-]+$ ]] || die 'Unable to determine a safe remote HOME path'
REMOTE_APP_ROOT="$REMOTE_HOME/$APP_ROOT"
verify_remote_basic_auth_file

PUBLIC_STAGE="$(mktemp -d "${TMPDIR:-/tmp}/ekk-hostgator-public.XXXXXX")"
trap 'rm -rf "$PUBLIC_STAGE"' EXIT HUP INT TERM
cp -a public/. "$PUBLIC_STAGE/"

if [ -n "$BASIC_AUTH_FILE" ]; then
    # HostGator can put its nginx cache in front of Apache with TLS terminated
    # at nginx. Trust X-Forwarded-Proto only when the direct peer is loopback
    # or RFC1918 space; a public client can never use that header to make an
    # unencrypted direct request look secure.
    EDGE_SECURE_EXPR="%{HTTPS} == 'on' || ( tolower(%{HTTP:X-Forwarded-Proto}) == 'https' && ( -R '::1/128' || -R '127.0.0.0/8' || -R '10.0.0.0/8' || -R '172.16.0.0/12' || -R '192.168.0.0/16' ) )"

    mv "$PUBLIC_STAGE/.htaccess" "$PUBLIC_STAGE/.htaccess.base"
    cat > "$PUBLIC_STAGE/.htaccess" <<EOF
# Protected staging redirects plain HTTP before any application rewrite. Basic
# authentication is configured only for requests that are secure at the edge,
# so Apache never prompts for or accepts edge credentials on an unencrypted
# public request. When nginx terminates TLS, X-Forwarded-Proto is trusted only
# from loopback/RFC1918 proxy peers. The minimal health endpoint and
# certificate-validation paths remain reachable for monitoring and AutoSSL.
<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteCond expr "!( $EDGE_SECURE_EXPR )"
    RewriteCond %{REQUEST_URI} !^/(index[.]php/)?health/?\$
    RewriteCond %{REQUEST_URI} !^/[.]well-known/(acme-challenge|pki-validation)/
    RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=308,L]
</IfModule>

# Fail closed if the host ever runs this docroot without mod_rewrite.
<IfModule !mod_rewrite.c>
<If "!( $EDGE_SECURE_EXPR )">
    <RequireAny>
        Require expr "%{REQUEST_URI} =~ m#^/(index[.]php/)?health/?\$#"
        Require expr "%{REQUEST_URI} =~ m#^/[.]well-known/(acme-challenge|pki-validation)/#"
        Require all denied
    </RequireAny>
</If>
</IfModule>
EOF
    cat "$PUBLIC_STAGE/.htaccess.base" >> "$PUBLIC_STAGE/.htaccess"
    rm "$PUBLIC_STAGE/.htaccess.base"
fi

cat >> "$PUBLIC_STAGE/.htaccess" <<EOF

<IfModule mod_env.c>
    SetEnv EKKLESIA_APP_ROOT $REMOTE_APP_ROOT
</IfModule>
EOF

# Pin the cPanel MultiPHP lsapi handler byte-identically to the block cPanel
# itself writes (same begin/end markers), so a sync never strips the PHP 8.5
# selection and cPanel still manages the block cleanly when the operator
# re-selects the version in cPanel.
if [ -n "$PHP_HANDLER" ]; then
    cat >> "$PUBLIC_STAGE/.htaccess" <<EOF

# php -- BEGIN cPanel-generated handler, do not edit
# Set the "ea-php85" package as the default "PHP" programming language.
<IfModule mime_module>
  AddHandler $PHP_HANDLER .php .php8 .phtml
</IfModule>
# php -- END cPanel-generated handler, do not edit
EOF
fi

if [ -n "$BASIC_AUTH_FILE" ]; then
    cat >> "$PUBLIC_STAGE/.htaccess" <<EOF

# BEGIN ekklesia protected staging authentication
# Keep the htpasswd file outside the web docroot. Authentication is configured
# only when the edge request is secure; plain-HTTP application requests are
# redirected by the first block in this file before they can receive a Basic
# Auth challenge. The minimal health endpoint and certificate-validation paths
# remain public.
<If "$EDGE_SECURE_EXPR">
    <IfModule mod_headers.c>
        Header always set Strict-Transport-Security "max-age=31536000"
    </IfModule>
    AuthMerging And
    AuthType Basic
    AuthName "ekklesiaONLINE protected staging"
    AuthUserFile "$REMOTE_HOME/$BASIC_AUTH_FILE"
    <RequireAny>
        Require expr "%{REQUEST_URI} =~ m#^/(index[.]php/)?health/?\$#"
        Require expr "%{REQUEST_URI} =~ m#^/[.]well-known/(acme-challenge|pki-validation)/#"
        Require valid-user
    </RequireAny>
</If>
# END ekklesia protected staging authentication
EOF
fi

if [ "$DRY_RUN" -eq 0 ]; then
    ssh -p "$SSH_PORT" "$SSH_TARGET" "mkdir -p -- $APP_ROOT $PUBLIC_HTML"
else
    echo "DRY RUN: would ensure remote directories $APP_ROOT/ and $PUBLIC_HTML/"
fi

echo "Syncing private app root to $SSH_TARGET:$APP_ROOT/"
"${RSYNC_BASE[@]}" --delete "${PRIVATE_EXCLUDES[@]}" ./ "$SSH_TARGET:$APP_ROOT/"

verify_remote_basic_auth_file

echo "Syncing public docroot to $SSH_TARGET:$PUBLIC_HTML/"
"${RSYNC_BASE[@]}" "${PUBLIC_ARGS[@]}" \
    "$PUBLIC_STAGE/" "$SSH_TARGET:$PUBLIC_HTML/"

if [ "$DRY_RUN" -eq 0 ]; then
    ssh -p "$SSH_PORT" "$SSH_TARGET" "test -f $APP_ROOT/app/Config/Paths.php && test -f $PUBLIC_HTML/index.php"
    write_remote_release_metadata
    echo 'Split-layout sync complete. Next: create/review the private .env, then run the guarded database release block from docs/HOSTGATOR_DEPLOY.md.'
else
    write_remote_release_metadata
    echo 'Dry run complete; no files were changed.'
fi
