# Release Ledger

This ledger is the concise, sanitized, repository-tracked index of production releases. It records immutable release identifiers, deployment evidence, operational mutations, limitations, and rollback ownership without copying sensitive runtime artifacts into git.

Raw deployment evidence remains outside git in operator-controlled locations such as `writable/reports/` and off-host backup storage. Do not commit evidence containing credentials, email addresses beyond approved operational aliases, client IPs, SMTP transcripts, message headers, member PII, or unrestricted financial/personal data.

## Current production release

| Release | Commit | Status |
| --- | --- | --- |
| `v1.1.0` | `396ee343b28ef6b5acec88547f25807e30c97ca2` | Evidence-backed production deployment; external route probes remain consistent with this pre-PR-#234 release, but live SHA verification is unavailable until release metadata ships in v1.2.0 |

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

- Provinceadmin and dioceseadmin interactive smoke were not performed in that window.
- No production write smoke was intentionally submitted.
- SMTP `Authentication-Results` header inspection was not captured.
- The optional edge maintenance sentinel incorrectly made `/health` return 503 and was removed immediately; the `.htaccess` correction is part of the v1.2.0 release train.
- The deployment predates release metadata, so current live-SHA equality cannot be independently verified from the application until v1.2.0 ships.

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
