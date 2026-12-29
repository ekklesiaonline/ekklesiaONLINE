# Release Ledger

This ledger is the concise, sanitized, repository-tracked index of production releases. It records immutable release identifiers, deployment evidence, operational mutations, limitations, and rollback ownership without copying sensitive runtime artifacts into git.

Raw deployment evidence remains outside git in operator-controlled locations such as `writable/reports/` and off-host backup storage. Do not commit evidence containing credentials, email addresses beyond approved operational aliases, client IPs, SMTP transcripts, message headers, member PII, or unrestricted financial/personal data.

## Current production release

| Release | Commit | Status |
| --- | --- | --- |
| `v1.3.0` | `41a2e94d34f8671bcec18e8667fc0dbf7d0c63b5` | Evidence-backed production deployment; authenticated systemadmin `/health/ready` reports database, writable, directory, SHA, and tree readiness |

## Release entries

### `v1.0.0-launch` — initial production launch

| Field | Value |
| --- | --- |
| Commit | `37b4ee46f462132bf4d50e1740cb41ce13d3007a` |
| Commit date | `2026-12-05T16:58:44-04:00` |
| Release window | `2026-12-06 02:00–04:00 UTC` |
| Release/rollback owner | Guelmy |
| Approval | Approved 2026-12-05; see `docs/LAUNCH_READINESS.md` |
| Primary evidence | `docs/LAUNCH_READINESS.md` E2/E3; CI run `47568504520`; production SSH/HTTP smoke summarized there |
| Launch verification | CI, PHPStan, PHPUnit, production health/readiness, migration parity, strict directory readiness, backup preflight, admin-level smoke, and docroot isolation checks passed as recorded in `LAUNCH_READINESS.md` |
| Limitations | No git tag or deployed build metadata existed; granular launch-window log-watch artifacts were not preserved in a separate repository-tracked bundle |

### `v1.1.0` — clergy transfer and parish-authority rollout

| Field | Value |
| --- | --- |
| Commit | `396ee343b28ef6b5acec88547f25807e30c97ca2` |
| Tree | `474018b4750317ccca8088d490ca68734208c788` |
| Go-live completed | `2026-12-24T22:58:10Z` |
| Release/rollback owner | Guelmy |
| Evidence directory | `writable/reports/production-rollout-396ee34-20261224/` (gitignored operator-local evidence) |
| Primary closeout | `closeout_assessment.txt`, SHA256 `671cdb8e21a7127e5faed046024f05fd700f761344b600875a17bbad9560fa7a` |
| Metadata record | `metadata_final.txt`, SHA256 `615ab6934c442c6e5ac7d231626782649d7b8bd325fa7ef974d849a6b4b76209` |
| Evidence manifest | `SHA256SUMS.txt`, SHA256 `47fb1c3d51ff1ab325c7597a7af437f7d2a0a8f4ab50634e79aa9c61ed68e89e`; 90 entries verified with `sha256sum -c` |
| Supplemental manifest | `SHA256SUMS.supplemental.txt`, SHA256 `440f906dc76fd65043af642ef02508d5fa903f68e705d53cb04cdc9a9169afe1`; covers the original manifest plus three later parish-1401 diagnostic files |
| Pre-deployment backup SHA256 | `22eb68c7c947766384cb52697aadd2c70afd386753573ec842f2f4203f434b10` |
| Pre-mutation backup SHA256 | `5c43280493453cf884e08581731041f199eb868be02eb4ccdfd1fb58f57ac139` |

Operational actions completed and evidenced:

- HostGator split-layout sync completed; key remote file hashes matched.
- Guarded migration sequence completed with no pending/error migrations afterward.
- `DatabaseSeeder`, strict directory readiness, cache clear, and route compilation passed.
- Independent parish-charge office inventory found exactly one eligible office: position `8`, user `5`, parish `1406`, role `vicar`.
- Clergy grant dry-run matched that independent inventory exactly for all five target capabilities.
- Backfill was applied with actor user ID `1`; each target capability was provisioned exactly once.
- Clergy grant reconciliation reported `inspected=14`, `stale_sources=0`, `removed_sources=0`, `removed_permissions=0`.
- `PermissionRoleSyncSeeder` completed successfully.
- Post-backfill verification reported all five target permissions as `skipped_existing=1` and `would_provision=0`.
- Both backups were pulled off-host, gzip-validated, and SHA256-verified.
- Systemadmin interactive login/dashboard and authenticated `/health/ready` passed.
- Vicar read-only smoke passed for `/people`, `/reports`, `/budgets`, and `/funds`.
- Vicar denial smoke passed by redirect for donation, expense, treasurer, journal-entry, accounting-period, and donor-drilldown probes.
- One authorized live SMTP test was accepted by the provider and confirmed received by the operator.

Documented limitations:

- Provinceadmin and dioceseadmin interactive smoke were not performed in that window. Dioceseadmin interactive production smoke was later completed during v1.2.0 closeout, and provinceadmin interactive production smoke was later completed during the post-release security-hardening review; both are recorded below.
- No production write smoke was intentionally submitted.
- SMTP `Authentication-Results` header inspection was not captured.
- The optional edge maintenance sentinel incorrectly made `/health` return 503 and was removed immediately; the `.htaccess` correction is part of the v1.2.0 release train.
- The deployment predates release metadata, so current live-SHA equality cannot be independently verified from the application until v1.2.0 ships.

### `v1.2.0` — release traceability, protected staging, and deployment hardening

| Field | Value |
| --- | --- |
| Commit | `f41da1ee9db1d78cc99b8a9eb134c9e5fad63a59` |
| Tree | `81a5ab5a8b5b3f6d9638574fa6a51a4b02f50835` |
| Annotated tag | `v1.2.0` |
| Production sync metadata | `2026-12-28T01:51:59Z` |
| Maintenance window | `2026-12-28T01:48:58Z`–`2026-12-28T01:53:54Z` |
| Release/rollback owner | Guelmy |
| Go/no-go approver | Operator approval after protected staging sign-off |
| Evidence report | `writable/reports/production-v1.2.0-f41da1e-20261228.txt` (operator-local, gitignored), SHA256 `ac1148d056277c5c0e8e781b2e0c7fffcdb7321befb9675ee34434ed30918fd1` |
| Security-hardening evidence | `writable/reports/security-hardening-2026-12-28.txt` (operator-local, gitignored), SHA256 `7668e9b5ef0d1554873f6fc7a4726f2e5b174dbfd9e0d6fe0d49753f31e34647` |
| Staging evidence | `writable/reports/staging-smoke-366b44c-20261228.txt` (operator-local, gitignored) |

Operational actions completed and evidenced:

- PR #236 release-operations hardening, PR #237 protected staging support, PR #238 staging authorization hardening, and PR #239 `.work` deployment hardening passed required CI, CodeQL, and Devin Review before merge.
- Protected staging ran the reviewed pre-release candidate with independent secrets/data, production security posture, device verification, admin email 2FA, AutoSSL, and Basic Auth edge protection.
- Staging authorization smoke passed the public registration/parish-search and province/diocese scope matrix; authenticated systemadmin `/health/ready` matched the staging release SHA/tree.
- Production backup preflight, restore preflight, strict hierarchy readiness, and route compilation passed before mutation.
- Fresh pre-deploy code, public-docroot, and database archives were created; the database archive passed `gzip -t` and SHA256 was recorded in the evidence report.
- HostGator split-layout sync completed from a production-dependency worktree at `f41da1e`; `.env` remained outside the docroot at mode `0600`.
- The `.work` sender-side hide filter removed legacy remote diagnostic artifacts without uploading local diagnostics.
- `2026_12_26_000001 AddParishAdminAssignmentToProfile` and `2026_12_27_000001 AddParishAdminAssignmentIndex` migrated in one guarded pass.
- Cache clear, route compilation (797 routes), strict directory readiness, PHP 8.5 handler verification, and release metadata verification passed.
- Public post-release checks passed: `/health` `200`, `/` `200`, `/login` `200`, `/register` `200`, and unauthenticated `/health/ready` redirected to login.
- Authenticated systemadmin `/health/ready` returned `ready` with database, writable, and directory components ready and release SHA/tree matching `f41da1e`/`81a5ab5`.
- Application maintenance mode was disabled after post-sync checks.
- Conservative Cloudflare HSTS was enabled after DNS and HTTPS inventory: `max-age=300`, without `includeSubDomains` or preload; apex/www responses were externally verified, and login/register/health remained reachable.
- PR #240 documentation/schema-baseline hygiene passed required CI, CodeQL, and Devin Review, then merged as `d7a48c7`; this was documentation and baseline hygiene only and did not move the immutable production `v1.2.0` tag.
- Dioceseadmin interactive production smoke passed read-only checks: diocese dashboard, liturgical source, chart of accounts, clergy account search, clergy index, and scoped parish `1401` vacant-bootstrap access were reachable; province dashboard and an out-of-diocese bootstrap probe redirected away rather than exposing cross-scope data.
- Parish `1401` / registration `request_id=7` was explicitly dispositioned with read-only evidence as a genuine pending human-review registration for a vacant parish. The deployed workflow correctly surfaces count-only backlog to diocesan authority; the operator elected document-only handling and no production data mutation was performed.
- Cloudflare edge hardening was applied with explicit operator approval: `ekklesiaONLINE-write-burst-guard` was expanded to the documented high-risk write-path set using plan-compatible `starts_with` expressions, while remaining active, first in execution order, IP-keyed, `Block` action, and approximately `120 requests/minute/IP` (`20` per `10 seconds`). Minimum TLS Version was raised to TLS 1.2. `/health`, `/login`, `/register`, and a TLS 1.2 handshake were externally verified afterward; HSTS remained `max-age=300` without `includeSubDomains` or preload.
- Provinceadmin interactive production smoke passed read-only checks: the province dashboard, directory, health, events, calendar, liturgical source, and diocese-admin list loaded with only the six expected Province IX dioceses visible. Direct GET probes for `/parish_list`, `/parish_list/1401/staff`, `/diocese/dashboard`, `/chart-accounts`, and `/system/dashboard` redirected back to the province dashboard rather than exposing operational or cross-scope surfaces. No write or mutation was submitted.
- Redacted elevated-account/session posture review found one active systemadmin, one active provinceadmin, two active dioceseadmins, and no parishadmin accounts. All elevated accounts were active, portal-enabled, appropriately scoped, non-dormant, and had email/password identities; none had forced reset set, multiple elevated groups, or missing required scope. Real-client-IP attribution remained correct: zero successful logins were recorded from Cloudflare-range IPs in the prior 24 hours.
- Post-release dependency-security remediation merged to `main` but did not move production: PR #242 introduced `SafeDompdfLoader` defense-in-depth and pinned/locked `masterminds/html5` at `~2.14.0`/`2.14.0`. PR #244 had independently prepared the same dependency patch; after PR #242 merged first, its remaining net change was parser round-trip regression coverage. PR #244 passed required CI and Devin Review and merged as `7b66c6f`. Post-merge `composer audit` reports no advisories.

Documented limitations:

- HostGator temporarily throttled SSH between rsync and maintenance-off steps; the first public sync attempt was retried only after SSH recovered, and no partial-release rollback was required.
- The pre-release `.htaccess` did not exempt internally rewritten `/health` from the hard edge sentinel, so application maintenance mode was used instead of retaining the sentinel during sync. The corrected edge rule shipped in this release.
- No production write smoke was intentionally submitted.
- HSTS is intentionally limited to the initial `max-age=300` observation window; any increase requires a clean monitoring window and explicit operator approval.
- The current Cloudflare plan did not expose a 10-minute mitigation-duration option for `ekklesiaONLINE-write-burst-guard`; the expanded rule remains active with the prior 10-second duration. The documented 10-minute target requires a plan/entitlement change.
- Province-level event and calendar management links are visible to the provinceadmin account as province-level capabilities. Whether provinceadmin should retain those capabilities or become strictly read-only oversight remains an explicit authorization-policy decision; no event mutation was submitted during smoke.
- Trusted-device inventory is functional but concentrated (46 active unexpired devices overall, including 8 for systemadmin, 5 for provinceadmin, and 15 for each dioceseadmin). Elevated operators should review and revoke unfamiliar devices; this is a hygiene follow-up rather than a detected access-control failure.
- At the time of the `v1.2.0` closeout, neither `SafeDompdfLoader` nor the `masterminds/html5` security upgrade was deployed to production. Production `v1.2.0` still contained `masterminds/html5` `2.13.0`; both remediations were subsequently deployed in `v1.3.0`.
- The edge burst guard covers the documented enumerated write-path set rather than every write method. Before further expansion, inventory system, finance, follow-up, and other mutation prefixes and evaluate whether a simpler all-write-methods rule would improve coverage without false positives.


### `v1.3.0` — dependency security remediation and device-verification hardening

| Field | Value |
| --- | --- |
| Commit | `41a2e94d34f8671bcec18e8667fc0dbf7d0c63b5` |
| Tree | `9f5c4d94cacef877e36f00cf347f1a1716948216` |
| Annotated tag | `v1.3.0` |
| Production sync metadata | `2026-12-29T03:02:16Z` |
| Maintenance window | `2026-12-29T03:02:03Z`–`2026-12-29T03:28:35Z` |
| Release/rollback owner | Guelmy |
| Go/no-go approver | Operator selected the full v1.3.0-candidate production release after protected-staging sign-off |
| Evidence report | `writable/reports/production-v1.3.0-candidate-41a2e94-20261229.txt` (operator-local, gitignored), SHA256 `88ac85429b8db8929fddc60603b79cf3c9f957c8c778d20a4af9814aa500d170` |
| Staging evidence | `writable/reports/staging-smoke-41a2e94-20261229.txt` (operator-local, gitignored), SHA256 `fe02e06fbadab16425c33558be4f1c2bb38c05f599cda06f123c3eb1ddc4102d` |

Operational actions completed and evidenced:

- PR #242 dashboard/layout work and `SafeDompdfLoader` defense-in-depth, PR #244 `masterminds/html5` `2.14.0` remediation and parser-security regression coverage, and PR #245 device-verification hardening passed required CI, CodeQL, and Devin Review before merge.
- Post-merge release-candidate `composer validate --strict` passed and `composer audit` reported no advisories.
- Protected staging validation at `41a2e94` passed: fresh-browser login 2FA and first-time device verification for systemadmin, provinceadmin, and dioceseadmin fixtures; strict directory readiness; route compilation; protected-edge behavior; release SHA/tree readiness; authorization smoke; and clean post-sync logs.
- Production preflight passed with HTTPS `/health` `200`, PHP 8.5.14, production posture, independent encryption/blind-index keys, device verification enabled, backup/restore preflight success, strict directory readiness, and 797 compiled route-output lines.
- Fresh pre-deploy database, application, and public-docroot backups were created, copied to operator-controlled off-host storage, and SHA256-recorded. Off-host archive digests matched the remote digests exactly. Database archive `zhvdeqte_ekklesiaonline_20261228_204531.sql.gz` passed `gzip -t`; SHA256 `42d98fae33b663b04fbd4d0cd0f7690eaa36830b2c6f9e2a33080099e68fa169`.
- Application maintenance mode and the short-lived edge maintenance sentinel were enabled for the file-sync window; `/health` remained externally available at HTTP `200` and non-exempt public traffic returned maintenance status.
- HostGator split-layout sync completed from a production-dependency worktree at `41a2e94`; deployed release metadata matched commit `41a2e94` and tree `9f5c4d9`; `.env` remained mode `0600`; remote `.work` remained absent.
- The cPanel `.ftpquota` runtime file was copied aside before public-docroot replacement and restored afterward; this was a hosting runtime artifact, not application data.
- `php spark migrate --all` completed successfully. Strict directory readiness passed afterward with 9 provinces, 106 linked dioceses, 6,751 active linked parishes, and no orphaned, placeholder, or unlinked directory rows. Cache clear and route compilation passed.
- Deployed dependency verification confirmed `masterminds/html5` `2.14.0`; deployed source verification confirmed the verified-fingerprint device check.
- Authenticated systemadmin `/health/ready` returned `ready` with database, writable, and directory components ready and release SHA/tree matching `41a2e94`/`9f5c4d9`. Systemadmin dashboard and system health pages rendered successfully.
- Post-sync audit evidence showed one successful completed systemadmin login, one device-verification challenge, one verification email sent, one verified device, and one trusted device issued. There were zero mail failures, zero lockouts, zero application CRITICAL/ERROR lines, zero production-posture warnings, zero decrypt/encryption errors, zero HTTP 429 lines, and zero HTTP 5xx lines in the post-sync scan window.
- Application maintenance mode was disabled after validation. Public `/`, `/login`, `/register`, and `/health` returned HTTP `200`; unauthenticated `/health/ready` redirected to login; TLS verification remained successful.
- The immutable annotated `v1.3.0` tag was created after production validation and points to commit `41a2e94`.

Documented limitations:

- No production write smoke was intentionally submitted; production write-path assurance remains through local, CI, and protected-staging coverage rather than synthetic production mutation.
- Parish `1401` and registration request `7` were not modified as part of this release.
- The origin-verification secret was not rotated, per explicit operator decision.
- HSTS remains intentionally conservative at `max-age=300` without `includeSubDomains` or preload; any increase requires a clean monitoring window and explicit operator approval.
- Deployed release metadata was generated before the post-validation tag was created, so its `tag` field remains null even though repository tag `v1.3.0` now points at the deployed commit.
- Health verification used `GET /health`; operators should use GET rather than HEAD for uptime checks.

## Required fields for future entries

Every future production release entry must record:

- release name/tag and exact commit/tree;
- maintenance window, rollback owner, and go/no-go approver;
- CI and security-gate references;
- pre-deployment backup filename digest and off-host verification digest;
- migration/backfill actions and reconciliation results;
- deployed release metadata SHA/tree observed in systemadmin `/health/ready`;
- sanitized smoke matrix, including explicitly deferred roles or writes;
- maintenance-disable timestamp;
- evidence directory and manifest hashes;
- limitations and follow-up actions.
