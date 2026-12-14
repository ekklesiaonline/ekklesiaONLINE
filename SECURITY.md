# Security Policy

**Status:** Adopted (drafted 2026-11-21 · last updated 2026-12-05)
**Scope:** `ekklesiaonline/ekklesiaONLINE` — CodeIgniter 4.7 / Shield 1.5 / PHP 8.5 multi-parish management system.
**Basis:** Completed per-module security audits (`PROVINCE_SECURITY_AUDIT.md`, `DIOCESE_SECURITY_AUDIT.md`, `PARISH_SECURITY_AUDIT.md`, `CLERGY_SECURITY_AUDIT.md`, `FINANCE_SECURITY_AUDIT.md`, `VOLUNTEER_SECURITY_AUDIT.md`, `WORSHIP_SECURITY_AUDIT.md`), platform-wide auth/session/encryption hardening in `app/` and `MemberPortal/`, and production release gates.

## 1. Supported Versions & Release Model

ekklesiaONLINE is developed and deployed continuously from the `main` branch.
There are no maintained release branches or tags; security fixes land on `main`
and reach production through the standard deployment runbook
(`docs/DEPLOYMENT_RUNBOOK.md` and `docs/HOSTGATOR_DEPLOY.md`).

| Version | Supported |
| ------- | --------- |
| Latest `main` (deployed production) | :white_check_mark: |
| Older deployments | :x: — upgrade to current `main` |

## 2. Scope, Priority Areas & Severity Taxonomy

**In scope:**

- The ekklesiaONLINE application code under `app/` and the feature modules
  (`Province/`, `Diocese/`, `Clergy/`, `Parish/`, `Worship/`, `Finance/`,
  `Volunteer/`, `MemberPortal/`).
- Authentication and session handling (CodeIgniter Shield 1.5 integration,
  magic-link login, `deviceVerification`, `ScopedEmail2FA` + `login2faSession`,
  `forcePasswordReset`, `registrationGate`, `sessionTracking`).
- Multi-tenant and ecclesiastical authorization: Shield permissions, scope
  filters (`provinceScope`, `dioceseScope`, `parishScope`, `clergyScope`),
  boundary filters (`diocesanOperationalBoundary`, `adminFinanceBoundary`),
  managed `clergy_access_grant` provenance, `AdminHierarchyGuard`, two-reviewer
  initial Diocesan Ordinary installation gate, and Coadjutor succession rules.
- Exposure of member, visitor, sacramental, or financial data across
  parish/diocese/province boundaries.
- Injection, XSS, CSRF bypass, formula injection, insecure file
  upload/download, and other web-application vulnerabilities.
- Cryptographic or secrets-handling flaws (`encryption.key`,
  `encryption.blindIndexKey`, `encryption.previousKeys`, SMTP/Gmail OAuth2
  credentials, session and trusted-device tokens).
- Dependency vulnerabilities in `composer.lock` (we run `composer audit` in
  CI; still report unpatched advisories that affect this codebase).

**Out of scope:**

- Vulnerabilities in third-party services we integrate with (SMTP providers,
  Google APIs, hosting/CDN platforms) — report those to the vendor.
- Issues requiring physical access to a server or full host/SSH/cPanel
  compromise. *(Note: On shared hosting per Gate #3 of
  `docs/ENCRYPTION_AT_REST_RELEASE_GATE.md`, `.env` is the key store protecting
  against database-only leaks such as SQL dumps, backups, or SQL injection, not
  against full host compromise where both `.env` and database access are
  obtained together.)*
- Findings from automated scanners without demonstrated impact, including
  reports solely flagging the documented transitional
  `script-src-attr 'unsafe-inline'` or `style-src-attr 'unsafe-inline'` CSP
  attribute concessions without an injectable sink.
- Social-engineering attacks against staff or congregants.

### Priority Areas

Given the sensitivity of the data this system holds, we treat the following as
highest priority:

1. **Tenant isolation failures** — any path that lets a parish-, diocese-, or
   province-scoped actor read or mutate another tenant's data.
2. **Authorization bypasses** — Shield permission checks, scope/boundary
   filters, `registrationGate` / pending-review gating, canonical standing
   checks, or `AdminHierarchyGuard` evasion.
3. **Authentication & step-up weaknesses** — credential brute force, session
   fixation, magic-link or OTP weaknesses, `ScopedEmail2FA` / remember-me
   bypass, or device-verification bypass in production.
4. **PII and financial data exposure** — member/visitor records, sacramental
   records, donation and banking data leaking via logs, exports, email, or
   API responses.

### Severity Taxonomy

| Severity | Criteria & Examples |
| -------- | ------------------- |
| **Critical** | Unauthenticated RCE, SQL injection, arbitrary file read/write, cross-tenant data exfiltration across parishes/dioceses/provinces, or authentication/2FA bypass exposing privileged accounts. |
| **High** | Same-tenant privilege escalation (`AdminHierarchyGuard` or permission bypass), stored XSS, CSRF on sensitive mutations, plaintext encryption-key/credential/PII exposure in logs or exports. |
| **Medium** | Reflected XSS requiring non-trivial interaction, scoped business-logic flaw within an authorized role, missing rate limit on a sensitive write endpoint, formula injection in a scoped export. |
| **Low** | Minor information disclosure without PII or secrets, defense-in-depth hardening opportunities with no direct exploit path. |

## 3. Reporting a Vulnerability & Coordinated Disclosure

**Do not open a public issue, pull request, or discussion for security
vulnerabilities.**

Report privately using one of the following channels (also advertised via
`/.well-known/security.txt` per RFC 9116):

1. **GitHub Private Vulnerability Reporting** — use
   *Security → Advisories → Report a vulnerability*
   (`https://github.com/ekklesiaonline/ekklesiaONLINE/security/advisories/new`).
2. **Email** — `privacy@ekklessia.online`.
   Include enough detail for us to reproduce and assess the issue.

Please include in your report:

- A description of the vulnerability and its impact.
- Affected module, route, or component (e.g., `Parish`, `Finance`,
  `MemberPortal`, a specific controller or filter).
- Steps to reproduce, proof-of-concept code or requests, and screenshots if
  applicable.
- Your assessment of severity and any suggested remediation.
- Whether the issue involves tenant/scope isolation, authentication, or
  sensitive data exposure (see *Priority Areas* above).

### What to Expect

- We aim to acknowledge reports within **5 business days**.
- We will triage, reproduce, and assign a severity; we may ask for additional
  information during this phase.
- Critical and high-severity issues are remediated on a prioritized basis and
  deployed per the release gate in `docs/DEPLOYMENT_RUNBOOK.md` and
  `docs/HOSTGATOR_DEPLOY.md`.
- Coordinated disclosure: once a fix is deployed, we will credit reporters who
  wish to be named (unless you prefer anonymity). Please give us reasonable
  time to remediate before any public disclosure.

## 4. Architecture & Merge Security Invariants

This repository enforces a defense-in-depth baseline; these invariants are
mandatory acceptance criteria on every pull request (mirrored in
`.agents/rules/security.md` and `.github/pull_request_template.md`):

- **Tenant & boundary isolation:** Every tenant query derives `parish_id`,
  `diocese_id`, or `province_id` server-side from `profile.*` (never from
  untrusted request parameters) unless the actor holds an elevated Shield
  permission. New route prefixes must be covered at creation time by
  `parishScope`, `dioceseScope`, `provinceScope`, `clergyScope`,
  `diocesanOperationalBoundary`, and `adminFinanceBoundary`, with a matching
  route/filter regression test.
- **Authorization & ecclesiastical governance:** Sensitive pastoral and
  governance actions enforce four-axis separation: verified ordained order
  (`clergy_ordination`), approved dated office/delegation
  (`leadership_position`), `AdminHierarchyGuard` rank, and explicit
  `clergy_access_grant` provenance; `suspended`/`inhibited` canonical standing
  hard-blocks ministerial and signatory functions system-wide. `*.view`
  permissions never gate writes, and legacy/alias routes match canonical
  `permission:*` filters. Initial Diocesan Ordinary installation requires a
  two-reviewer gate and Coadjutor succession follows canonical constraints
  (`docs/ORDINARY_AUTHORIZATION.md`); System Primary Admin transfers require
  password + OTP step-up (`SYSTEM_ADMIN_PRIMARY_TRANSFER_OTP_ENABLED`,
  `MFA_REQUIRED_FOR_ADMIN_OPS`).
- **Authentication, sessions & abuse controls:** Shield 1.5 native auth-action
  throttling works alongside `loginRateLimit` (auth, magic-link, set-password,
  `session/device-verify*`, `connect/*`) and `apiRateLimit` (all mutation, bulk,
  import, credential-mail, and outbound-send endpoints). Global filters enforce
  `registrationGate` (blocking inactive, banned, dismissed, and
  `pending_profile` accounts), `login2faSession` (preventing remember-me
  restoration from bypassing `ScopedEmail2FA` under
  `security.login_2fa_scope = off | admins | all`), `sessionTracking` (max 3
  concurrent sessions), `deviceVerification` (hashed revocable trusted-device
  cookie), and `forcePasswordReset` (mandatory reset including magic-link
  sessions and admin-initiated password resets, which also revoke active
  sessions and trusted devices).
- **Input, uploads & output hardening:** State changes use POST/PUT/DELETE with
  `$this->validate()` / `Validation` rules (no mutations in GET handlers) and
  CI4 Models / Query Builder (no unescaped raw SQL). CSV/export sinks
  neutralize formula injection (`=`, `+`, `-`, `@`, tab, CR prefixes). Uploads
  use allowlisted MIME/extensions and size caps, reside under
  `writable/uploads` outside the web root, and are served solely through scoped
  `media/*` endpoints (`uploads/*` returns 404). Requests enforce session-based
  CSRF (`tokenRandomize = true`, per-request regeneration, `csrfTokenHeader`
  rotation for `fetch()`), `SecureHeaders`, `ForceHTTPS` in production,
  `Honeypot`, and nonce-based CSP (`{csp-script-nonce}` / `{csp-style-nonce}`,
  `docs/CONTENT_SECURITY_POLICY.md`, with `script-src-attr 'none'` and
  `style-src-attr 'unsafe-inline'` retained only as a documented transitional
  concession for inline `style="..."` attributes). All
  rendered output uses `esc()`, and client JS uses `textContent` for
  server-derived strings.
- **Data protection & credential mail:** Sensitive PII, donation/fund amounts,
  and encrypted settings use authenticated encryption at rest (`AES-256-CTR` +
  `HMAC-SHA512`, `enc:v1:` envelope via `DataEncryption`) paired with keyed
  `HMAC-SHA256` blind indexes (`email_hash`, `phone_hash`); encrypted columns
  must be sized `VARCHAR(512)`+ or `TEXT` to avoid silent truncation.
  Credential-bearing mail (activation, magic link, OTP, device verification,
  password reset) routes exclusively through
  `EmailScopeService::credentialMailer()` on System SMTP transport with RFC 5322
  `from_name` sanitization (`docs/EMAIL_DELIVERABILITY.md`). Gmail OAuth2 client
  credentials (`email.googleClientId` / `email.googleClientSecret`) are
  restricted to `.env` only, and SMTP passwords are encrypted at rest and never
  re-rendered into forms.
- **Auditability & observability:** `AuditService` records structured events on
  sensitive mutations with the standard redaction set (credentials, personal
  contact data, financial values, freeform notes), rate-limits authorization
  denial logs (10/hour/actor across route, scope, and hierarchy denials),
  classifies logout outcomes (`manual`, `timeout`, `forced`, `unclassified`), and
  redacts client IPs in file monitoring logs (`docs/OBSERVABILITY_POLICY.md`).

## 5. Security SDLC, CI Gates & Incident Response

- **Maintainer sign-off:** Changes to request filters, authorization or
  hierarchy guards, upload/media handling, outbound/credential mail, or
  cryptography require explicit maintainer review and sign-off.
- **Regression tests:** Security-fix pull requests must include an automated
  regression test reproducing the finding.
- **Supply chain & CI gates (`.github/workflows/ci.yml`):** `composer validate
  --strict`, `composer audit --locked`, production `composer install --no-dev
  --dry-run`, PHPStan on PHP 8.5, PHPUnit on PHP 8.5 (including Node 24 JS UI
  DOM harness tests), and a clean MySQL 8 migration job — all gating `main`.
- **Monitoring & incident response:** `DataEncryption::decrypt()` emits
  `encryption.decrypt_failure` monitor events (record identifiers only, zero
  plaintext or ciphertext), swept daily at 06:15 by `php spark encryption:audit`
  with email digest alerts to `security.alertEmail` per
  `docs/ENCRYPTION_DECRYPT_FAILURE_ALERTING.md`. Rate-limit stress testing and
  edge/WAF playbooks are documented in `build/stress_rate_limit_test.sh` and
  `docs/EDGE_RATE_LIMIT_AND_WAF_PLAYBOOK.md`. Release encryption readiness is
  governed by `docs/ENCRYPTION_AT_REST_RELEASE_GATE.md`.
- **Module-level audits:** Historical per-module security audits live at the
  repository root (`*_SECURITY_AUDIT.md`); their findings and remediation status
  are tracked there.

## 6. Secure Configuration & Encryption Operations for Deployers

- Never commit `.env`; copy `.env.example`, replace every `CHANGE_ME`, set
  permissions to `0600`, and keep `.env` outside the web document root.
- Production requires `CI_ENVIRONMENT = production`, HTTPS `app.baseURL`,
  `app.forceGlobalSecureRequests = true`, `security.login_2fa_scope = admins`
  (or `all`), `security.disableDeviceVerificationForTesting` absent or `0`,
  `security.alertEmail` set to a monitored operations mailbox, and
  `privacy@ekklessia.online` routed to an active inbox/forwarder.
- Set `app.CSPEnabled = true` (the `App` config default); `.env.example` ships
  it disabled for local development — do not carry that into production.
- **Encryption key lifecycle (`docs/ENCRYPTION_KEY_ROTATION_SOP.md`):**
  - `encryption.key` and `encryption.blindIndexKey` must be independent,
    high-entropy `hex2bin:` values.
  - When rotating `encryption.key` (Procedure A, or Procedure A-IR for key
    compromise), move the retiring key into `encryption.previousKeys` first so
    existing ciphertext continues to decrypt, then re-encrypt rows with
    `php spark encryption:rotate` (`--dry-run` supported; exits non-zero on
    decrypt failure).
  - Blind indexes have no `previousKeys` fallback: rotating
    `encryption.blindIndexKey` (or `encryption.key` when no blind-index key is
    set) invalidates every stored email/phone hash until rebuilt via Procedure B
    using `php spark encryption:rehash-indexes`, verified with
    `php spark encryption:field-check`.
