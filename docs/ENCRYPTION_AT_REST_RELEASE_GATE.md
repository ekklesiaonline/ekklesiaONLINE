# Encryption at Rest Release Gate (Canonical)

This document is the production release gate template for Section 2.2 (Data Encryption at Rest).
Use it as a required checkpoint before promoting a release to production.

## Policy

- Any `Fail` on items 1, 2, 3, 4, 5, or 9 blocks release.
- Maximum `Conditional Pass` allowed: 2 items.
- Every gate item must include linked evidence before final approval.
- Evidence must come from the target release candidate environment or an approved production-like environment.

## Release Metadata

- Release Name: ____________________
- Version/Tag: ____________________
- Environment: ____________________
- Change Window: ____________________
- Date: ____________________
- Release Manager: ____________________
- Security Reviewer: ____________________
- DevOps Reviewer: ____________________
- DBA Reviewer: ____________________

Final Decision: `Pass` / `Fail` / `Conditional Pass`

## Gate Checklist

| # | Control | Status (Pass/Fail/Conditional) | Required Evidence | Owner | Reviewer | Notes |
|---|---|---|---|---|---|---|
| 1 | Sensitive data inventory is complete and approved |  | Data classification register with encrypted fields (`profile.phone`, `profile.address`, `donations.amount`, `guests.phone`, etc.); architecture approval note; migration diff showing no unclassified sensitive fields | App Lead | Security | Agent draft: inventory verified in code — see Evidence Register #1. Approval still required. |
| 2 | Cryptography implementation is secure and authenticated |  | Crypto design note (algorithm/mode, nonce/IV handling, auth tag); framework config snapshot; tamper/failure test results | Security Eng | Security | Agent draft: AES-256-CTR + HMAC-SHA512 via CI4 OpenSSLHandler; `enc:v1:` envelope; roundtrip test exists, dedicated tamper tests absent — see #2/#8. |
| 3 | Key material is externalized and access-controlled |  | KMS/secret manager policy export; proof keys are not in repo or DB rows; IAM least-privilege policy; key-access audit logs | DevOps | Security | **Accepted 2026-12-04 — `.env`-as-KMS with compensating controls (Security sign-off: Operator).** No KMS exists on HostGator shared hosting; `.env` is the secrets store. Evidence: keys only in prod `.env` (`hex2bin:` values, mode `0600`, owner `zhvdeqte`, outside `public_html` docroot, gitignored); zero key material in repo or SQL dump; decrypt requires live `.env` (proven in #9 drill). Compensating controls: file perms `0600`, SSH-key-only access (2 `authorized_keys` incl. dedicated `EkklesiaDeployment` key), access audit via `last`/cPanel logs (Nov 25→Dec 3 reviewed — operator IPs only). **Documented limitation:** `.env` protects against DB-only leaks (dumps/backups/SQLi), not full host compromise — cPanel/SSH access yields keys+DB together. **Revisit trigger:** hosting migration to VPS/dedicated, or onboarding payment-data fields. |
| 4 | Key versioning/envelope strategy is implemented |  | Schema/metadata showing `key_version`; sample records across versions; tests proving version-aware decrypt path | App Lead | Security | Partial agent evidence: `enc:v1:` prefix is the version marker; `encryption.previousKeys` gives decrypt fallback. Operator to confirm rotation/version strategy. |
| 5 | Key rotation runbook is tested end-to-end |  | Rotation SOP; drill report (new key, write switch, re-encrypt/lazy re-encrypt, validation, rollback); post-rotation read/write validation | DevOps | Security + QA | **SOP drafted 2026-12-04** — `docs/ENCRYPTION_KEY_ROTATION_SOP.md`: Procedure A (`encryption.key` via `previousKeys`, zero-downtime + lazy re-encrypt), Procedure B (`blindIndexKey` rehash — prerequisite `encryption:rehash-indexes` command flagged), validation checklist, rollback, drill-report template, schedule. **Remaining:** operator approval of SOP, build rehash/rotate tooling, execute + file drill report. |
| 6 | Query/search strategy does not leak plaintext |  | Blind index/hash design; query examples using index fields only; log inspection report (app/db/debug logs) proving no plaintext leakage | Backend Lead | Security | Agent draft: HMAC-SHA256 blind indexes (`phone_hash`, `email_hash`) verified; exact-match search only — see #6. **Prod log inspection done 2026-12-04 — zero plaintext leakage; prod keys confirmed set.** See Evidence #6. |
| 7 | Decryption access boundaries are enforced |  | RBAC matrix for decrypt-capable paths; authorization test results (allow/deny); audit samples for decrypt operations | Backend Lead | Security | Agent draft: decryption is model-layer (`afterFind`), gated by existing scope filters; no per-decrypt audit event — gap noted, see #7. |
| 8 | Performance and error-path behavior is validated |  | Load/perf report with encryption enabled and SLO comparison; tests for missing key/corrupt ciphertext/invalid tag; safe user-facing error samples | QA | QA Lead | Agent draft: fail-closed error paths verified in code; dedicated corrupt-ciphertext/tamper tests absent — see #8. **Staging cancelled by operator 2026-12-04** — perf evidence path changed to: (a) tamper/missing-key/corrupt-ciphertext tests in suite, (b) local crypto microbenchmark (encrypt/decrypt/blindIndex ops + latency), (c) prod off-peak baseline via `build/performance_baseline.sh` (read-only page timings), (d) written SLO comparison in perf report. Load-test-on-RC evidence waived by operator decision; report will state the limitation. |
| 9 | Backup and restore are verified with encryption |  | Backup job logs; restore rehearsal report; proof restored data decrypts correctly; environment key separation proof; RTO/RPO measurements | DBA + DevOps | Security + Ops | **Prod restore rehearsal done 2026-12-04:** 5 s restore / 170 tables, 4/5 ciphertexts decrypt (1 pre-existing corrupt `person.phone` fails closed — see Evidence #9), key separation proven, RTO ≈ 5 s / RPO ≤ 24 h. B2 local drill (2026-11-23) also on file. |
| 10 | Monitoring, alerting, and compliance evidence are complete |  | Alerts for key access/decrypt failures; dashboard screenshots; incident playbook; evidence bundle (SOPs, approvals, test artifacts) | Security + Ops | Release Manager | **Spec drafted 2026-12-04** — `docs/ENCRYPTION_DECRYPT_FAILURE_ALERTING.md`: signal inventory (S1–S5), implementation tickets T1–T5 (MONITOR event hook, `encryption:audit` cron command, ops alias, optional health page), incident playbook with triage tree, evidence-bundle mapping, sign-off checklist. **Remaining:** build T1–T4, install cron, tabletop walkthrough, sign-off. |

## Evidence Register

| Item # | Evidence Link/Path | Collected On | Verified By | Notes |
|---|---|---|---|---|
| 1 | `app/Libraries/DataEncryption.php`; `app/Models/ProfileModel.php` (`encryptSensitiveFields`/`decryptSensitiveFields`, fields `phone`, `address`, `address_line_2`); `app/Models/PersonModel.php` (`email`, `phone`); `app/Models/DonationModel.php` (`amount`); `app/Models/FamilyModel.php` (`phone`); `app/Models/MemberParishAffiliationModel.php` (`phone`, `address`); `app/Models/ParishModel.php` (`phone`); `app/Models/FundModel.php` (`amount`); `app/Models/{Diocese,Province,Parish,Organisation,System}SettingModel.php` (`value` gated by `is_encrypted=1`, incl. SMTP credentials via `app/Services/EmailSettingsService.php`); `tests/database/DataEncryptionAtRestTest.php` | 2026-11-24 | Agent (code inspection + test) | Fields verified via model encrypt/decrypt hooks; `person.email_hash`/`phone_hash` and `profile.phone_hash` blind-index columns confirmed by test assertions on stored rows. Guest table dropped — canonical `person`/`parish_affiliation` now hold contact data. Architecture approval + classification sign-off still required from App Lead/Security. |
| 2 | `app/Config/Encryption.php` (OpenSSL driver, `AES-256-CTR`, `digest=SHA512`, `rawData=true`); `app/Libraries/DataEncryption.php` (`enc:v1:` prefix + base64 envelope, delegates to `service('encrypter')`); CI4 `OpenSSLHandler` = AES-CTR encryption + HMAC-SHA512 authentication tag; `tests/database/DataEncryptionAtRestTest.php::testProtectedFieldsAreStoredAsCiphertextAndReadAsPlaintext` | 2026-11-24 | Agent (code inspection + test) | CI4 OpenSSLHandler provides encrypt-then-MAC; decrypt failures throw and are caught in `DataEncryption::decrypt` → logged + null. **Gap:** no dedicated tamper/corrupt-ciphertext/invalid-tag test in suite — candidate for Conditional Pass or a follow-up test ticket. |
| 3 | Prod `.env` inspection 2026-12-04: `encryption.key` + `encryption.blindIndexKey` present as `hex2bin:` values (72 chars each), file mode `-rw-------` owner `zhvdeqte`; `.env` gitignored (`.gitignore:6`), `.env.example` carries `CHANGE_ME` placeholders only; `git ls-files` shows no `.env`; SQL dump grep for `hex2bin`/`encryption.key`/`blindIndexKey` = 0 hits; scratch-DB decrypt in #9 required the live `.env` key. **Access-control evidence added 2026-12-04:** `.env` confirmed outside `public_html` docroot; `~/.ssh/authorized_keys` = 2 keys (incl. dedicated `EkklesiaDeployment`); `last -i` login audit Nov 25→Dec 3 shows only operator IPs | 2026-12-04 | Agent + Operator (prod inspection + Security sign-off) | **Accepted — `.env`-as-KMS with compensating controls.** Keys externalized to `.env` and absent from repo/DB/dump; file perms `0600` + SSH-key-only access + login audit provide least-privilege on shared hosting; functional separation proven in #9. Documented limitation: no protection against full host compromise; revisit on hosting migration or payment-data onboarding. |
| 4 | `app/Libraries/DataEncryption.php` (`PREFIX = 'enc:v1:'` — version marker in every ciphertext); `app/Config/Encryption.php` (`$previousKeys` array, env `encryption.previousKeys` comma-separated `hex2bin:` entries; decrypt tries current key then previous) | 2026-11-24 | Agent (code inspection) | Version-aware decrypt path exists via `previousKeys` fallback. Operator to confirm key-versioning strategy + sample records across versions. |
| 5 | | | | OPERATOR — rotation SOP + drill required. |
| 6 | `app/Libraries/DataEncryption.php::blindIndex/phoneIndex/emailIndex` (HMAC-SHA256 over normalized value, keyed by `encryption.blindIndexKey` ?: `encryption.key`, fail-closed `RuntimeException` when unset); search paths use `phone_hash`/`email_hash` columns only (`ProfileModel` keyword search line ~224, `PersonModel`, `PeopleDirectoryService`, `VisitorIntakeService`); `tests/database/DataEncryptionAtRestTest.php::testExactPhoneAndEmailSearchStillResolveThroughBlindIndexes`; `tests/unit/TenantScopeAndContactHashTest.php` (keyed-HMAC, phone-digit-strip, typed-index usage assertions) | 2026-12-04 | Agent + Operator (prod log inspection) | Exact-match lookups only — no `LIKE` on ciphertext fields. **Prod log inspection complete (2026-12-04):** `writable/logs/` = 452 KB across ~10 days; only CRITICAL(19)/ERROR(13) levels (no DEBUG); zero `enc:v1` ciphertext, zero SQL fragments, zero decrypt failures in app logs; exactly one email token in all logs = system Gmail OAuth account (operational, not user PII); zero phone-number patterns; audit/monitoring logs carry `[REDACTED]` IPs and action names only; ERROR/CRITICAL content = Nov-26 bootstrap noise, rejected `.env`/disallowed-char probes, CLI broken-pipe noise. **Fallback risk resolved:** prod `.env` sets `encryption.key` and `encryption.blindIndexKey` (both `hex2bin:` 72-char values), so `PersonContactService::hash()` always takes the keyed-HMAC path — the unsalted SHA-256 fallback is unreachable. |
| 7 | Decryption occurs in model layer (`afterFind` hooks + explicit `decrypt*Row` methods) — there is no separate decrypt-capable role; access = whatever scope filters already gate the row (`parishScope`, `dioceseScope`, `permission:*`). Admin display paths decrypt under admin auth (`app/Controllers/SystemAdminUsers.php` lines ~667/744/790, `ProvinceDioceseAdmins.php`, `DioceseParishAdmins.php`, `DioceseAdminUsers.php`). `audit()->log()` convention exists for critical writes | 2026-11-24 | Agent (code inspection) | **Gap:** no per-decrypt audit event — decryption is transparent to authorized readers. If the gate requires decrypt-operation audit samples, this is a Conditional Pass candidate needing either an audit hook or documented risk acceptance. |
| 8 | `app/Libraries/DataEncryption.php::decrypt` — `try/catch (Throwable)` → `log_message('error', 'Failed to decrypt protected field')` → returns `null` (no plaintext leak, no exception to caller); malformed `enc:v1:` envelopes (empty payload or invalid Base64) also log an error and return `null`, so every decrypt-failure path is visible to log-based monitoring; `encrypt` idempotent + null/empty passthrough; `blindIndex` fail-closed on missing key | 2026-11-24 | Agent (code inspection) | Error paths verified by inspection; user-facing surfaces show empty field, not stack traces (generic 500 contract per API rules). **Gap:** no dedicated corrupt-ciphertext/invalid-tag/missing-key test, no load/perf report on RC env. |
| 9 | `build/backup_database.sh` + `build/restore_database.sh`; B2 isolated restore drill evidence in `docs/LAUNCH_READINESS.md` (2026-11-23, 189 objects, row-count parity) | 2026-12-04 | Agent + Operator (prod restore rehearsal) | **Prod restore rehearsal complete (2026-12-04):** nightly cron backup `zhvdeqte_ekklesiaonline_20261203_020002.sql.gz` (374 KB gz) restored into UAPI-created scratch DB `zhvdeqte_drill` in **5 s / 170 tables**; row-count parity on directory tables (parish 6,751=6,751, person 2=2, leadership_position 1=1; transactional drift expected — backup is point-in-time). **Decrypt-on-restored-data verified:** temporary spark command sampled all `enc:v1:` ciphertext in `profile`/`person` → 4/5 decrypt OK under the live `.env` key (phone len=12, address len=15, address_line_2 len=11, email len=28). **Finding:** `person.id=225.phone` fails auth-tag verification ("authentication failed") — a 32-byte `enc:v1:` payload that is not valid OpenSSLHandler format; identical ciphertext exists in prod, so the defect is pre-existing, not restore-induced, and decrypt fails **closed** (null, no plaintext exposure). Recommend re-entering the value + a bug ticket for the write path. **Resolved 2026-12-04** — root cause was `person.phone VARCHAR(50)` truncation; see Exception Log. **Key separation proven:** `.env` is gitignored (`-rw-------`), `.env.example` holds placeholders only, the dump contains zero key material, and decryption required the live `.env` key — data and key material are fully separated. **RTO ≈ 5 s** (data restore at current DB size); **RPO ≤ 24 h** (nightly cron, `backup-cron.log` shows uninterrupted Nov 26→Dec 3 runs) plus manual pre-deploy backups same-day. Drill DB/user and temp command removed post-rehearsal; `/health` 200 throughout. |
| 10 | `DataEncryption::decrypt` failure logging (`log_message('error', …)`) is the only decrypt-failure signal found; no dedicated alert/dashboard/playbook located | 2026-11-24 | Agent (code inspection) | OPERATOR — monitoring/alerting + incident playbook to be defined for prod. |

## Conditional Pass Exception Log

| Item # | Gap Description | Risk Level | Mitigation Plan | Owner | Due Date | Approved By |
|---|---|---|---|---|---|---|
| 9 | `person.id=225.phone` held a truncated `enc:v1:` value failing OpenSSLHandler auth-tag verification. **RESOLVED 2026-12-04:** root cause was schema, not a bad write — `person.phone` was `VARCHAR(50)` and silently truncated every ~131-char ciphertext on write (non-strict sql_mode); `person.email` `VARCHAR(255)` had the same latent bug for >~170-char emails. Fixed by migration `2026_12_04_000001_WidenPersonContactColumns` (PR #124, deployed + migrated on prod) widening both to `VARCHAR(512)`, plus `canonical_schema_tables.sql` baseline update. Row repaired via `PersonProfileSyncService::syncFromProfile(225)`; `encryption:field-check` on prod confirms `person.phone`/`email` `DECRYPT_OK` with `phone_hash`/`email_hash` blind-index `MATCH`. | Low | Closed — no further action. Residual: any future `enc:v1:` column must be sized ≥ ~512 chars or TEXT; `encryption:field-check` command now exists for spot audits. | Backend Lead | Closed 2026-12-04 |  |

## Approval Matrix

- Security Approval: `Pass` / `Fail`
- QA Approval: `Pass` / `Fail`
- Operations Approval: `Pass` / `Fail`
- Release Manager Approval: `Pass` / `Fail`

- Approved Release Window: ____________________
- Blocking Issues (if any): ____________________
- Go-Live Decision: `Approved` / `Not Approved`

## Minimum Test Pack (Recommended)

1. Encrypt/decrypt unit tests for all protected model fields.
2. Integrity-failure tests (modified ciphertext/auth tag).
3. Key-version compatibility tests (old + new keys).
4. Rotation simulation test (pre/post-rotation reads and writes).
5. Backup/restore rehearsal with decrypt validation on restored dataset.
6. Authorization tests for decrypt-protected endpoints.

## Usage Notes

- Store all referenced evidence in your release artifacts location and link it in the Evidence Register.
- If any blocking gate item fails, open a release-blocker ticket and rerun this gate after remediation.
- Reuse this file for every release by copying this template into release-specific records.
