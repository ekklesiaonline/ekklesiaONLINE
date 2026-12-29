# Edge Rate Limit and WAF Playbook

## Purpose

This playbook configures reverse-proxy and CDN/WAF protections for section 2.5 of the deep analysis report.

## 1. Nginx Reverse-Proxy Controls

1. Include [build/nginx/ekklesiaONLINE-rate-limit-http.conf](../build/nginx/ekklesiaONLINE-rate-limit-http.conf) in the `http {}` block (zones and maps are only valid there), then include [build/nginx/ekklesiaONLINE-rate-limit.conf](../build/nginx/ekklesiaONLINE-rate-limit.conf) in the target `server {}` block.
   - The authenticated write quota is keyed on the `X-Authenticated-User` header. Only rely on it behind a trusted auth gateway that overwrites/strips any client-supplied value and is the only path to this listener; otherwise clients can claim the higher quota. The shipped config therefore gives every client the anonymous quota; only with such a gateway, uncomment the `"1" 1;` entry in the `$is_authenticated` map (keep the map and its `default 0;` line, since the write-key maps reference `$is_authenticated`).
   - The login limit counts only `POST /login`; `GET /login` (form and CSRF token) is not throttled at the edge.
2. Reload and validate:
   - `nginx -t`
   - `systemctl reload nginx`
3. Confirm effective limits:
   - Login: `10 requests/minute` per IP, burst `10`
   - Authenticated high-risk writes: `60 requests/minute` per IP, burst `30`
   - Anonymous high-risk writes: `20 requests/minute` per IP, burst `10`
4. Confirm request body limits:
   - `client_max_body_size 12m`
   - `client_body_timeout 15s`

## 2. Cloudflare WAF and Rate-Limit Rules

Create these rules in Cloudflare (Security -> WAF -> Custom Rules / Rate Limiting Rules).

### 2.1 Rule: Repeated 429 Offenders

- Name: `ekklesiaONLINE-429-repeat-offender`
- Expression:
  - `(http.host eq "ekklessia.online" and cf.response.1xxx_code eq 429)`
- Action: `Managed Challenge` (or `Block` if abuse persists)
- Threshold: `>= 10` matches in `5 minutes` from same source IP
- Mitigation timeout: `15 minutes`

### 2.2 Rule: Bot Traffic on Write Paths

- Name: `ekklesiaONLINE-bot-write-paths`
- Expression:
  - `(http.host eq "ekklessia.online" and http.request.method in {"POST" "PUT" "PATCH" "DELETE"} and cf.bot_management.score lt 30 and http.request.uri.path matches "^/(auth/a/|session/device-verify|province/((diocese-admins|events|calendar|event-calendars)/|(email-settings|quick-create-parish))|diocese/|parish/|parish_list/|members/|visitors/|people/|followup/|events/|services/|attendance/|donations/|expenses/|budgets/save|volunteers/|families/|pledges/|leadership/|standing/refresh|profile/|me/clergy-transfer/|vestry/|worship-planning/|parochial-report/)")`
- Action: `Managed Challenge`

### 2.3 Rule: Absolute Burst Guard

- Name: `ekklesiaONLINE-write-burst-guard`
- Expression:
  - `(http.host eq "ekklessia.online" and http.request.method in {"POST" "PUT" "PATCH" "DELETE"} and http.request.uri.path matches "^/(auth/a/|session/device-verify|members|visitors|people|followup|events|services|attendance|donations|expenses|volunteers|families|pledges|leadership|profile|diocese|parish|parish_list|me/clergy-transfer|vestry|worship-planning|parochial-report)")`
- Threshold: `120 requests/minute` per IP
- Action: `Block`
- Mitigation timeout: `10 minutes`

Implemented production state on `2026-12-28`: `ekklesiaONLINE-write-burst-guard` is active, first in execution order, uses the `Block` action, and preserves the approximately `120 requests/minute/IP` threshold as `20 requests per 10 seconds` per IP. Its coverage was expanded beyond the initial auth-focused write paths to the documented high-risk write-path set. Because the current Cloudflare plan does not entitle the `matches` operator in this rate-limiting rule, the active expression uses an explicit `starts_with(http.request.uri.path, ...)` OR chain rather than the regex form above. The same plan currently exposes only a `10 second` mitigation duration for this rule, so the `10 minute` timeout remains the target configuration pending a plan/entitlement change. The rule had zero events when inspected immediately after the change. Coverage remains an enumerated write-path set rather than every write method; before further expansion, inventory system, finance, follow-up, and other mutation prefixes and evaluate whether a simpler all-write-methods rule improves coverage without false positives.

### 2.4 HostGator + Cloudflare Integration Checklist

1. **Integration mode:**
   - **HostGator cPanel partner mode (CNAME):** Do **not** change nameservers at the registrar; enable via cPanel. Note that CNAME partner setups generally cannot proxy the bare apex (`ekklessia.online`) unless CNAME flattening / Full DNS setup is used.
   - **Full Cloudflare DNS setup (recommended for apex WAF coverage):** Point registrar nameservers to Cloudflare, keep HostGator MX/SPF/DKIM/DMARC records **DNS-only (Grey Cloud)** so email deliverability never breaks, and **Orange Cloud** `ekklessia.online` and `www`.
2. **SSL/TLS & Redirects:**
   - Keep HostGator AutoSSL/Let's Encrypt active on the origin.
   - Set Cloudflare SSL/TLS encryption mode to **Full (Strict)** (never *Flexible*, which loops with `ForceHTTPS`) and enable **Always Use HTTPS** + **Automatic HTTPS Rewrites**.
   - Minimum TLS Version was raised to **TLS 1.2** on `2026-12-28`; modern-client TLS 1.2 handshake, `/health`, `/login`, and `/register` were externally verified after the change.
3. **Real Client IP Preservation (Mandatory before enforcing rate limits):**
   - `Config\App::$proxyIPs` stays empty (`[]`) by default so unproxied origins never trust `CF-Connecting-IP` from arbitrary Cloudflare peers or external Workers hitting the origin directly (which would otherwise let an attacker spoof `LoginRateLimitFilter` buckets).
   - Once Cloudflare Orange Cloud is active, set `app.trustCloudflareProxy = true` and `security.cloudflareOriginSecret = '<32-byte-random-hex>'` in production `.env`, and create a Cloudflare Transform Rule (**Rules → Transform Rules → Modify Request Header**) on `ekklessia.online` that sets the static request header `X-Origin-Verify` to that exact secret (Cloudflare overwrites any client-supplied value). `Config\App::__construct()` then enables `Config\App::CLOUDFLARE_PROXY_IPS` (`'CF-Connecting-IP'`) only when `X-Origin-Verify` matches via `hash_equals()`.
   - Log in once and confirm `auth_logins.ip_address` and `audit_log.ip_address` record the real client IP, not a proxy IP.
4. **Dynamic HTML Cache Bypass:**
   - Add a Cloudflare Cache Rule bypassing cache for dynamic/authenticated routes (`*ekklessia.online/*` bypass cache except `/assets/*`), so per-request CSP nonces and CSRF tokens are never cached at the edge.

## 3. Staged Cloudflare HSTS Rollout

HSTS is configured at the Cloudflare edge, not in the production Apache `.htaccess`, because production traffic is proxied by Cloudflare. Do not enable `includeSubDomains` or preload during the initial rollout.

Current production state after the v1.2.0 post-release rollout: HSTS is enabled with `max-age=300`, `includeSubDomains` off, preload off, and Cloudflare-managed `nosniff` off because the application already emits `X-Content-Type-Options: nosniff` at the origin. This initial state was externally verified on `2026-12-28`; do not increase `max-age` until the observation window is reviewed and the operator explicitly approves.

### Initial conservative rollout

1. Inventory every DNS record and active hostname in the `ekklessia.online` Cloudflare zone. Confirm mail records (`MX`, `SPF`, `DKIM`, `DMARC`, `mail`, `autoconfig`, `autodiscover`) remain DNS-only.
2. Confirm valid HTTPS for both `https://ekklessia.online/` and `https://www.ekklessia.online/` before changing HSTS.
3. In Cloudflare, open **SSL/TLS → Edge Certificates → HTTP Strict Transport Security (HSTS)** and enable:
   - `max-age=300` (five minutes);
   - `includeSubDomains` **off**;
   - `preload` **off**.
4. Verify externally:

   ```bash
   curl -sSI https://ekklessia.online/ | grep -i strict-transport-security
   curl -sSI https://www.ekklessia.online/ | grep -i strict-transport-security
   ```

   Expected initial value: `max-age=300` with no `includeSubDomains` and no `preload`.

5. Monitor HTTPS redirects, login, registration, `/health`, and error logs during the short max-age window.
6. Increase only after a clean observation window and explicit operator approval. Suggested later step: `max-age=86400`, still without `includeSubDomains` or preload until every active subdomain is inventoried and valid over HTTPS.

### Rollback

Set Cloudflare HSTS back to disabled or reduce `max-age` to `0`/`300` in the same **Edge Certificates** screen. Because initial `max-age=300` expires quickly, rollback impact is limited. Never use preload unless the domain owner explicitly accepts the long-term browser commitment after a complete subdomain audit.

## 4. Staging Stress Test Procedure

Run from repository root. `BASE_URL` must reach the application without the Nginx edge limits above (e.g. a staging-only origin listener): the probe reloads the login form before every failed login, and edge `login_per_ip`/anonymous write throttling would answer with 503 before the application limiter returns 429 + `Retry-After`. Validate the edge quotas separately.

```bash
chmod +x build/stress_rate_limit_test.sh
BASE_URL=https://staging.ekklessia.online \
REQUESTS=50 \
LOGIN_EMAIL=your-staging-admin@example.org \
LOGIN_PASSWORD='your-staging-password' \
TARGET_PATH='province/quick-create-parish' \
sh build/stress_rate_limit_test.sh
```

Expected assertions:

- At least one `429`
- `Retry-After` header present on throttled responses

## 5. Tuning Profile

Use this table after each run:

- If `TOTAL_429 = 0`: decrease burst or base rate in Nginx and app filter.
- If `TOTAL_429 > 70%` for normal admin workflow tests: increase burst by `+5` or rate by `+10 r/m`.
- If 429 appears immediately on first few valid writes: check shared NAT/proxy source IP concentration and move identity to user+IP where possible.
- If bots still pass with low scores: tighten bot score threshold from `< 30` to `< 40` and switch action to `Block` for non-interactive endpoints.

Recommended starting profile:

- Login: `10 r/m`, burst `10`
- Authenticated writes: `60 r/m`, burst `30`
- Anonymous writes: `20 r/m`, burst `10`

## 6. Validation Checklist

- `nginx -t` passes
- Nginx reload succeeds
- App logs include `rate_limit.exceeded`
- Cloudflare dashboard shows triggered rules for synthetic burst tests
- Staging stress test ends with `ASSERTION_OK`
