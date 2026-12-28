# Deployment Runbook

## Purpose

This is the canonical go/no-go, deployment, validation, and rollback procedure for ekklesiaONLINE.

## 1. Supported Production Platform

- PHP 8.5.
- MySQL 8.0+ (MariaDB is supported; the optional `idx_profile_birth_month_day` functional index is skipped there because MariaDB has no functional key parts).
- Composer 2.10.3+ with verification keys configured on the deployment host.
- PHP extensions: `intl`, `mbstring`, `mysqli`/`mysqlnd`, `gd`, `curl`, `dom`, `xml`, and `zip`.
- Nginx or Apache document root set to `public/`.
- The web-service account must own or have group write access to required `writable/` subdirectories. Do not use world-writable permissions. For `writable/backups`, keep backup archives owner-only (`0600`) and either assign directory ownership to the designated runtime account (`0700`, `EKKLESIA_BACKUP_OWNER`) or scope the directory to a dedicated, trusted service group (`0770`/`2770`, `EKKLESIA_BACKUP_GROUP`, preserved automatically by `fix-permissions.sh` across Composer runs).
- `.env` must be created from `.env.example`; never deploy the example placeholders.

Host-specific exception: when a shared-hosting control panel does not provide
Composer or does not permit a primary domain's document root to point directly
at `public/`, `docs/HOSTGATOR_DEPLOY.md` is the approved HostGator adaptation.
Under that exception, Composer runs on a clean build machine and the immutable
production `vendor/` tree is uploaded over SSH; the web document root contains
only the contents of `public/`, while the application root remains outside the
webroot. The invariant is that no project/config/vendor path is publicly
reachable. Every other requirement and release gate in this runbook still
applies.

CI runs the PHPUnit suite on PHP 8.5 with SQLite. The dedicated MySQL 8 job is authoritative for production migration compatibility.

## 2. Required Environment Contract

Validate required values without printing secret values. The deployment must configure:

- `CI_ENVIRONMENT = production`.
- HTTPS `app.baseURL`, global secure requests, and trusted reverse-proxy IPs when TLS terminates upstream.
- MySQL connection values.
- Independent `encryption.key` and `encryption.blindIndexKey` values; retain prior keys only during an intentional rotation.
- Production logger threshold.
- API and login rate-limit windows and caps.
- Request/query monitoring and audit logging toggles.
- `families.enforceSingleFamilyMembership`; enable it only after legacy duplicate memberships have been remediated.
- Session concurrency and administrative MFA controls.
- SMTP sender and credentials.
- Backup connection, retention, and output directory.

`security.disableDeviceVerificationForTesting` must remain `0` in production.

Verify the production `.env` without printing secret values:

- `CI_ENVIRONMENT = production` — this engages `Cookie.secure`, `app.forceGlobalSecureRequests`, and the Security CSRF `redirect` defaults; under any other value all three silently stay off.
- `app.baseURL` begins with `https://`.
- `security.disableDeviceVerificationForTesting` is absent or `0`/`false`.
- `app.forceGlobalSecureRequests` resolves true under the production environment.
- `database.default.*` uses environment-specific credentials — no `.env.example` `CHANGE_ME` placeholders or shared dev defaults.
- `encryption.key` is set, high-entropy, and unique per environment; `encryption.blindIndexKey` is independent.
- `Config\AuthToken::$hmacEncryptionKeys` is non-empty if the `hmac`/`chain` authenticator is enabled (it is currently disabled, so the keys are inert; a real key must be provisioned before HMAC is ever re-enabled).

Runtime tripwire: on every production boot, `App\Services\ProductionSecurityPosture` (registered on the `pre_system` event in `app/Config/Events.php`) logs a `critical` warning when `security.disableDeviceVerificationForTesting` is truthy or `app.baseURL` uses `http://`. A warning in `writable/logs/log-YYYY-MM-DD.log` after deploy is a no-go signal.

Run explicit configuration checks:

```bash
php spark config:check App
php spark config:check Logger
php spark config:check Session
php spark config:check 'CodeIgniter\Shield\Config\Auth'
```

Do not run `config:check` for `Database`, `Encryption`, or `Email` in deployment logs because the command prints resolved secret values. Validate those settings with the non-printing database preflight scripts and secret-manager presence checks.

## 3. Go/No-Go Release Gate

A release is **no-go** if any item fails:

1. The release is an immutable reviewed tag or commit.
2. The PHP 8.5 SQLite job passes.
3. The MySQL 8 migration job passes from an empty database.
4. Composer validation, production install dry-run, audit, and PHPStan pass.
5. PHPUnit has no failures, warnings, or risky tests.
6. Review the JUnit/TestDox artifacts. Any unclassified skip blocks release.
7. Migration status, backup preflight, route compilation, liveness, readiness, directory hierarchy readiness (`php spark directory:verify-readiness --strict` — populated `province`, `diocese`, and active linked `parish` rows, zero orphans, zero placeholder sample dioceses), and role smoke checks pass.
8. The rollback owner and maintenance window are confirmed.

### Approved skip classifications

The current SQLite suite has twenty-four classified skips:

- Four `ModuleCrudControllerPathsTest` cases target legacy plural-table fixtures (`parishes`) that are not part of the canonical singular-table SQLite schema. Production behavior is covered by canonical model/integration tests and the MySQL migration job.
- `ModuleDemoDataSeederTest` targets an optional development fixture that is not shipped.
- `ServicesLiturgicalDaysLocalizationTest` requires `liturgical_calendar_entries` (created by `CreateCanonicalSchema` on MySQL/MariaDB only), which is validated by the MySQL migration job rather than the reduced SQLite fixture.
- Two `VolunteerScheduleSchemaIntegrityTest` cases require `DBDriver=MySQLi`; they verify the `team_member` unique index and `volunteer_schedule` service-column inserts against the migrated MySQL 8 schema and are executed by the CI MySQL job's PHPUnit step (`database.tests.*` env overrides), not by the SQLite suite.
- Two `HierarchyAlignmentMySqlUpgradeTest` cases require `DBDriver=MySQLi` against a disposable upgrade-rehearsal database (`*upgrade_test*`); they verify `AlignHierarchySchemaAndRelationships` upgrade, `ON DELETE RESTRICT` deletion enforcement, non-destructive rollback, and pre-DDL image-conflict aborts on MySQL 8 and are executed by the CI MySQL job with `--fail-on-skipped`.
- One `SusquehannaReunionMySqlUpgradeTest` case requires `DBDriver=MySQLi` against a disposable upgrade-rehearsal database (`*upgrade_test*`); it verifies `AlignSusquehannaDioceseReunion` upgrade, `ON DELETE RESTRICT` deletion enforcement, non-destructive rollback, and bundled 117-parish `directory:sync-ueid --apply --preserve-inactive` execution on MySQL 8 and is executed by the CI MySQL job with `--fail-on-skipped`.
- Six `PrimaryAdminReassignmentConcurrencyMySqlTest` cases require `DBDriver=MySQLi` because they exercise InnoDB row-lock serialization and lock-wait behavior with separate connections across three province-scoped and three diocese-scoped variants; they are executed against the migrated MySQL 8 schema by the CI MySQL job with `--fail-on-skipped`.
- Two `CanonicalIdentityMergeConcurrencyMySqlTest` cases require `DBDriver=MySQLi` because they exercise InnoDB row-lock serialization between person merges and portal identity repair in both directions; they are executed against the migrated MySQL 8 schema by the CI MySQL job with `--fail-on-skipped`.
- Two `RegistrationModerationBackfillConcurrencyMySqlTest` cases require `DBDriver=MySQLi` because they exercise InnoDB REPEATABLE READ snapshots and row-lock serialization between concurrent office revocation and the registration-moderation backfill; they are executed against the migrated MySQL 8 schema by the CI MySQL job with `--fail-on-skipped`.
- Two `RegistrationNotificationThrottleConcurrencyMySqlTest` cases require `DBDriver=MySQLi` because they exercise cross-connection InnoDB row-lock serialization for atomic throttle acquisition and window rollover; they are executed against the migrated MySQL 8 schema by the CI MySQL job with `--fail-on-skipped`.
- One `ClergyMigrationRehearsalTest` case requires `DBDriver=MySQLi` against a disposable upgrade-rehearsal database (`*upgrade_test*`); it verifies that clergy-transfer rollback protects populated intake/delivery data and restores the required portal-user constraint on MySQL 8. The CI MySQL job executes that filtered case with `--fail-on-skipped`.

Any additional skip is unclassified and blocks release. Schema/order failures and caught controller exceptions must not be converted into skips.

## 4. Pre-Deployment

```bash
php --version
composer --version
composer validate --strict
composer audit --locked --no-interaction
composer install --no-dev --optimize-autoloader --dry-run --no-interaction
vendor/bin/phpstan analyse --no-progress
vendor/bin/phpunit --no-coverage --testdox
php spark migrate:status --all
php spark routes > /tmp/routes_before_deploy.txt
sh build/backup_database.sh --check
sh build/restore_database.sh --check
```

Verify all `.env.example` placeholders have been replaced without logging their resulting values.

Export staging/production smoke inputs through the secret manager or deployment shell. Do not put credentials in command history or repository files:

```bash
export BASE_URL='https://application.example'
export PROVINCE_ADMIN_EMAIL='...'
export PROVINCE_ADMIN_PASSWORD='...'
export DIOCESAN_ADMIN_EMAIL='...'
export DIOCESAN_ADMIN_PASSWORD='...'
```

## 5. Deployment

1. Enable application maintenance mode for migrations and authenticated smoke checks using the canonical command rather than direct database writes:

   ```bash
   php spark system:maintenance on --message "Scheduled maintenance. Please check back soon."
   php spark system:maintenance status
   ```

   Edge/load-balancer maintenance may additionally be used for the infrastructure file-sync window, but it must not remain enabled during authenticated validation: it normally blocks login and `/health/ready`. Public `/health` must remain available while the edge guard is enabled; if it returns 503 because of the edge rule, stop and treat the deployment as a no-go until the rule is corrected.

2. Confirm unauthenticated liveness remains available:

   ```bash
   curl --fail --silent --show-error "$BASE_URL/health"
   ```

3. Create and validate a fresh backup:

   ```bash
   BACKUP_OUTPUT=$(sh build/backup_database.sh)
   printf '%s\n' "$BACKUP_OUTPUT"
   # Locate the reported file, then verify it is non-empty and valid gzip.
   test -s /path/to/reported-backup.sql.gz
   gzip -t /path/to/reported-backup.sql.gz
   ```

4. Check out the approved immutable release.
5. Install production dependencies:

   ```bash
   composer install --no-dev --optimize-autoloader --no-interaction
   ```

6. Record migration state, apply migrations exactly once, and record it again:

   ```bash
   php spark migrate:status --all > /tmp/migrations_before.txt
   php spark migrate --all
   php spark migrate:status --all > /tmp/migrations_after.txt
   ```

7. Verify the ecclesiastical directory hierarchy (`province`, `diocese`, and at least one active linked `parish`) is populated, clear caches, and compile routes:

   ```bash
   php spark directory:verify-readiness --strict
   php spark cache:clear
   php spark routes > /tmp/routes_after_deploy.txt
   ```

8. Remove the temporary edge/load-balancer maintenance guard after file synchronization and before authenticated validation, while leaving application maintenance enabled. Application maintenance only admits public allowlisted paths and `system.admin` users, so `build/e2e_admin_levels_smoke.sh` (anonymous `/register`, provinceadmin and dioceseadmin dashboards) cannot pass inside the maintenance window. Run the full scripted matrix against staging with maintenance off before the window:

   ```bash
   sh build/e2e_admin_levels_smoke.sh   # staging target, maintenance off
   ```

   In production, during maintenance, limit validation to the system-administrator readiness and release-identity checks in step 9. Run the production public and scoped-role checks in step 11 after the controlled reopen.

9. Sign in as a system administrator and request `GET /health/ready`. It must return HTTP 200 with `database`, `writable`, and `directory` marked `ready`. For releases deployed by `build/hostgator_sync.sh` after release metadata was introduced, its `release` object must be `present`, `workspace_clean` must be true, and `release.sha`/`release.tree` must exactly match the approved immutable release. Missing, invalid, dirty, or mismatched release metadata is a production no-go.
10. After explicit go approval, disable application maintenance mode if it was enabled (`php spark system:maintenance off`). Confirm no edge/load-balancer maintenance guard remains enabled.
11. Immediately after reopening, run the production public and scoped-role smoke checks (public `/register`, provinceadmin and dioceseadmin dashboards, or `sh build/e2e_admin_levels_smoke.sh` against production). Any failure triggers the rollback procedure.

## 6. Health Endpoints

### `GET /health`

- Public liveness probe for load balancers.
- Returns HTTP 200 and minimal JSON.
- Does not query the database or disclose versions, paths, hostnames, configuration, or exceptions.
- Remains available during maintenance mode.

### `GET /health/ready`

- Requires a Shield session and `system.admin` permission.
- Checks database connectivity, required writable runtime directories, and directory hierarchy readiness (populated `province`, `diocese`, and at least one active, non-deleted `parish` linked to a valid `diocese` → `province` parent chain).
- Includes a private `release` object when `writable/release-meta.json` was written by `build/hostgator_sync.sh`; the object is limited to the deployed commit/tree, optional tag, sync timestamp, source, and workspace-clean boolean.
- Returns HTTP 200 when ready or HTTP 503 with stable error code `HEALTH_READINESS_FAILED`.
- Never returns raw exception, SQL text, filesystem paths, hostnames, environment values, credentials, or secrets.

## 7. Post-Deployment Validation

- Public liveness returns 200 through the external load balancer.
- `php spark directory:verify-readiness --strict` exits 0 (`province`, `diocese`, and active linked `parish` rows populated, zero orphans, zero placeholder sample dioceses).
- Protected readiness returns 200 for a system administrator (`database`, `writable`, and `directory` all `ready`), with `release.sha` and `release.tree` matching the approved release when release metadata is required for the deployment.
- Province and diocesan administrator login and scope assertions pass.
- Critical create/update/delete AJAX flows return their documented contracts.
- Application and structured monitoring logs are written.
- `audit_logs` receives critical write events.
- SMTP delivery is verified with a non-sensitive staging message.
- Slow-request/query alerts and 5xx/429 alerts are active.
- The fresh backup exists, is non-empty, and passes `gzip -t`.

Retain the release SHA/tag/tree, CI run URL, PHP/Composer/MySQL versions, migration reports, route report, sanitized health/smoke reports, release-metadata verification, backup filename/checksum, skip review, and operator sign-off. Summarize every production release in `docs/RELEASE_LEDGER.md` and keep raw artifacts in gitignored operator-controlled evidence storage.

### First-boot account bootstrap

Run once on a freshly migrated + seeded database (`php spark migrate --all` then `php spark db:seed DatabaseSeeder` — the seeder creates the Shield groups/permissions and baseline provinces/sample dioceses, but **does not populate `parish`**).

**1. First system administrator** — `shield:user create` is the only bootstrap path (there is no admin yet to use the admin-creation UI):

```bash
php spark shield:user create -n <username> -e <admin-email> -g systemadmin
# prompts interactively for password + confirmation (must satisfy the
# configured password policy); -g assigns the group at creation
php spark shield:user activate -e <admin-email>   # users.active defaults to 0; answer y
php spark user:check <user_id>                  # verify profile + group membership
```

Register that first `systemadmin` as the singleton primary system administrator (`system_admin_primary`) and grant the five primary permissions (`BackfillSystemAdminPrimary` runs during `migrate --all` before any users exist, so `system_admin_primary` starts empty; without it, `isPrimarySystemAdmin()` returns `false` and `SystemAdminUsers` rejects creating/editing province and diocese admins with `provinceOutsideActorScope` / `dioceseOutsideActorScope`):

```bash
php -r '
$uid = (int) $argv[1];
$env = [];
foreach (file(".env") as $l) {
    $l = trim($l);
    if ($l === "" || $l[0] === "#" || !str_contains($l, "=")) continue;
    [$k, $v] = explode("=", $l, 2);
    $env[trim($k)] = trim(trim($v), "\"'\''");
}
$db = new mysqli(
    $env["database.default.hostname"] ?? "localhost",
    $env["database.default.username"] ?? "",
    $env["database.default.password"] ?? "",
    $env["database.default.database"] ?? "",
    (int) ($env["database.default.port"] ?? 3306)
);
$db->set_charset("utf8mb4");
$now = gmdate("Y-m-d H:i:s");
$chk = $db->prepare("SELECT COUNT(*) AS c FROM users u JOIN auth_groups_users agu ON agu.user_id = u.id WHERE u.id = ? AND u.active = 1 AND agu.`group` = \"systemadmin\"");
$chk->bind_param("i", $uid);
$chk->execute();
if ((int) $chk->get_result()->fetch_assoc()["c"] !== 1) { fwrite(STDERR, "User {$uid} is not an active systemadmin\n"); exit(1); }
if ((int) $db->query("SELECT COUNT(*) AS c FROM system_admin_primary WHERE id = 1")->fetch_assoc()["c"] === 0) {
    $ins = $db->prepare("INSERT INTO system_admin_primary (id, user_id, created_at, updated_at) VALUES (1, ?, ?, ?)");
    $ins->bind_param("iss", $uid, $now, $now);
    $ins->execute();
}
foreach (["system.primary", "system.admin.create", "system.admin.update", "system.admin.delete", "system.admin.reset_password"] as $perm) {
    $p = $db->prepare("SELECT COUNT(*) AS c FROM auth_permissions_users WHERE user_id = ? AND permission = ?");
    $p->bind_param("is", $uid, $perm);
    $p->execute();
    if ((int) $p->get_result()->fetch_assoc()["c"] === 0) {
        $g = $db->prepare("INSERT INTO auth_permissions_users (user_id, permission, created_at) VALUES (?, ?, ?)");
        $g->bind_param("iss", $uid, $perm, $now);
        $g->execute();
    }
}
print_r($db->query("SELECT * FROM system_admin_primary")->fetch_assoc());
' -- <user_id>
```

Then sign in at `/login` and confirm the system dashboard loads.

`App\Services\AdminCreationService::createAdmin()` is **not** a bootstrap path — it generates a random password and is used by existing admins creating further admin accounts through the UI (credential-email flow). Do not use it for the first account.

**2. Populate the `parish` hierarchy (`province` → `diocese` → `parish`) — REQUIRED before go-live**

Before installing an ordinary or enabling public traffic, populate `province`, `diocese`, and `parish` using one of the approved paths in [`docs/HOSTGATOR_DEPLOY.md` §4.1](HOSTGATOR_DEPLOY.md#41-parish-hierarchy-population--webhosting-migration-plan-no-go-gate) (**Path A** source-DB cutover via `bash build/parish_hierarchy_transfer.sh export|import|verify` must run **before step 1** while `users`/`profile`/`parish` are empty; **Path B** `directory:sync-ueid --apply --preserve-inactive` may run before or after step 1; **Path C** manual UI creation runs here after the first `systemadmin` exists), then verify:

```bash
php spark directory:verify-readiness --strict
```

Do not go live while `directory:verify-readiness` fails or `GET /health/ready` reports `directory: unavailable`.

**3. First diocesan ordinary (bishop)** — after the system admin can log in and the target diocese exists:

- Ensure the bishop has a `users` account (create via `shield:user create` or the people/clergy intake flow, with portal access enabled) and the target diocese exists.
- **The two-person diocesan record review is enforced in the app** ([`docs/ORDINARY_AUTHORIZATION.md` § Controlled rollout](ORDINARY_AUTHORIZATION.md#controlled-rollout), spec: [`docs/ORDINARY_INSTALL_REVIEW_PLAN.md`](ORDINARY_INSTALL_REVIEW_PLAN.md)). In the UI: **System → Diocesan Ordinaries → Start review** on the vacant diocese row. Record the candidate, office start date, ordination date, documentary evidence reference (convention act / ordination register), and the two reviewers' names; each reviewer then independently confirms the five items (identity, ordination documents, canonical standing, current ordinary, appointment) on the review page. When both confirm, the review becomes `approved`.
- Only then does the row offer **Install Ordinary**: the modal shows the pinned review details and posts `review_id`. `ClergyReviewService::installOrdinary()` refuses to run without an approved, unconsumed review for that diocese/candidate whose office dates match — the reviewed dates are what get installed, and the review is linked to the resulting `leadership_position`. The canonical-ordination invariant still applies (verified order in `clergy_ordination` for sacramental functions).

**4. Role-permission sync** — after users and groups exist:

```bash
php spark db:seed PermissionRoleSyncSeeder
```

`PermissionRoleSyncSeeder` reconciles `auth_groups_users` memberships into user-level `auth_permissions_users` grants, tracking provenance in `permission_role_sync_managed` so it can also revoke stale role-synced grants when membership changes. It is intentionally **not** in `DatabaseSeeder` (which runs before any users exist). Run it once after bootstrap provisioning; re-run it after bulk group/role changes or role-definition updates. It is idempotent and safe to repeat.

## 8. Backups and Restore Drills

Manual backup and non-destructive checks:

```bash
sh build/backup_database.sh --check
sh build/backup_database.sh
sh build/restore_database.sh --check
```

Schedule backups only after the command succeeds under the service account. Example:

```cron
0 2 * * * cd /path/to/ekklesiaONLINE && sh build/backup_database.sh >> writable/logs/backup-cron.log 2>&1
```

At a scheduled interval, restore the latest backup into an isolated database, verify expected tables and `php spark migrate:status --all`, then destroy the isolated environment through the approved infrastructure process. Never use a production database as a restore-drill target.

`build/restore_database.sh` restores into `backup.db.name` (falling back to `database.default.database`) from `.env`; it has no separate target option. For a drill, take the backup first, then point `backup.db.*` at the empty isolated database before restoring, and point `database.default.*` at it only while running `migrate:status --all` against the restored copy. Restore back to the original `.env` afterwards.

A real restore is destructive and requires explicit approval for the selected target:

```bash
sh build/restore_database.sh /path/to/backup.sql.gz
```

## 9. Rollback

1. Enable edge maintenance mode. If application maintenance mode is required for migration or smoke validation during rollback, enable it first with `php spark system:maintenance on`.
2. Determine whether rollback is code-only or requires data/schema restoration.
3. For code-only rollback, check out the previous known-good immutable release, reinstall production dependencies, clear caches, and compile routes.
4. Do not run down-migrations or restore a database automatically. A restore can discard writes accepted after deployment and requires explicit operator approval.
5. If approved, restore the selected verified backup into the confirmed target.
6. Re-run liveness, protected readiness, migration status, login, and admin-level smoke checks. If the rollback touched `encryption.key`, `encryption.previousKeys`, or `encryption.blindIndexKey`, also confirm that every blind index matches the restored key (rebuilt with it, or restored from backup) and that email and phone lookups pass from an operator-only path.
7. Disable application maintenance mode if it was enabled (`php spark system:maintenance off`), then disable edge maintenance mode only after all checks pass.
8. Record the incident, selected backup, data-loss window assessment, and operator approvals.

## 10. Staging Rate-Limit Smoke Check

Rate-limit enforcement can be verified against a non-production `staging` environment using `build/stress_rate_limit_test.sh` (see `docs/EDGE_RATE_LIMIT_AND_WAF_PLAYBOOK.md`).

The script requires these environment variables:

- `BASE_URL`
- `LOGIN_EMAIL`
- `LOGIN_PASSWORD`

The probe executes three checks:

- `PHASE=auth` — authenticated burst on a rate-limited write path; requires at least one HTTP 429 with a `Retry-After` header.
- `PHASE=login` — failed-login burst on `POST /login`; requires at least one HTTP 429 with `Retry-After`.
- `PHASE=anon` — unauthenticated burst; fails if any response is a success status.

Custom parameters (`REQUESTS`, `TARGET_PATH`, `LOGIN_REQUESTS`, `ANON_REQUESTS`, `DIOCESE_ID`) can be passed via environment variables to tune burst size and target. The output report contains status codes only — no cookies, headers, CSRF tokens, or response bodies. It must never target production.

## 10A. Protected Staging Environment

Staging is the preferred target for mutating release smoke and must remain production-like without containing production data. Use the HostGator topology in `docs/HOSTGATOR_DEPLOY.md` §2.5:

- private app root `~/ekklesia-staging` and preferred docroot `~/staging.ekklessia.online` outside `~/public_html`;
- `https://staging.ekklessia.online/` as `app.baseURL` with `CI_ENVIRONMENT = production`;
- a separate MySQL database/user, independent encryption and blind-index keys, and staging-specific mail credentials (CI4 Email has no log-only protocol) plus log-only SMS where appropriate;
- Cloudflare Access preferred, or the `HOSTGATOR_BASIC_AUTH_FILE` Apache Basic Auth fallback injected by `build/hostgator_sync.sh`;
- no production `.env`, backups, uploads, encrypted contact data, users, people, sacraments, donations, pledges, tax IDs, or other PII copied to staging.

After migrations and `DatabaseSeeder`, synthetic smoke users, the vacant test parish, and the separate reference diocese/parish used for negative cross-scope smoke may be created only with the guarded `StagingSmokeFixtureSeeder`; see `docs/SEEDERS.md`. `STAGING_FIXTURES_ENABLED` and fixture passwords are shell-only inputs and must never be persisted in `.env`, committed, or printed in evidence.

For headless admin smoke against Basic-Auth-protected staging, use `EDGE_AUTH_USER` / `EDGE_AUTH_PASSWORD` for the edge credential and the fixture application credentials for `PROVINCE_ADMIN_*` and `DIOCESAN_ADMIN_*`. Set `PARISH_SEARCH_QUERY=staging` for the synthetic directory and use `HOSTGATOR_APP_ROOT=ekklesia-staging` in `TWO_FACTOR_CODE_CMD` so `build/e2e_fetch_login_2fa.sh` reads the staging database. Because freshly seeded fixture accounts have no session history or trusted devices, also set `DEVICE_VERIFY_CODE_CMD` to supply the emailed 6-digit `/session/device-verify` code for `LOGIN_EMAIL`, or optionally set distinct mode-`0600` `PROVINCE_ADMIN_COOKIE_JAR` and `DIOCESAN_ADMIN_COOKIE_JAR` files to persist each role's `ekklesia_device` trusted-device cookie across repeat runs. Edge credentials, application credentials, cookies, trusted-device cookie jars, CSRF tokens, 2FA codes, and device-verification codes must not appear in retained evidence.

## 11. Edge Protection and Monitoring

- Reverse-proxy rate limits and body controls: `build/nginx/ekklesiaONLINE-rate-limit.conf`.
- CDN/WAF procedure: `docs/EDGE_RATE_LIMIT_AND_WAF_PLAYBOOK.md`.
- Application logs: `writable/logs/log-YYYY-MM-DD.log`.
- Structured monitoring logs: `writable/logs/monitoring-YYYY-MM-DD.log`.
- Recommended alerts: 5xx spikes, sustained latency above 800 ms, slow-query spikes, repeated 429s, and spikes in `permission.denied` or `scope.denied` audit events.

## 12. Deployment Readiness Completion Checklist

Complete these sessions in order. Mark an item complete only when its evidence has been reviewed. The current release status is **conditional no-go** until every session completion criterion is checked.

### Session 1 — Rotate the exposed SMTP credential

- [x] Revoke the exposed SMTP/app password at the configured email provider. *(Operator-attested 2026-11-21)*
- [x] Generate a replacement SMTP credential. *(Operator-attested 2026-11-21)*
- [x] Update the untracked local `.env` values for `email.SMTPUser`, `email.SMTPPass`, `email.SMTPHost`, `email.SMTPPort`, and `email.SMTPCrypto`. *(Updated / tracked in `LAUNCH_READINESS.md` A1)*
- [x] Update the staging and production secret managers where applicable. *(Operator-attested 2026-11-21; staging later cancelled 2026-12-04)*
- [x] Confirm the revoked credential no longer authenticates. *(Operator-attested 2026-11-21)*
- [x] Send a non-sensitive test email with the replacement credential. *(Operator-attested 2026-11-21)*
- [x] Verify application logs contain no SMTP password. *(Re-verified clean 2026-12-04 / 2026-12-05)*
- [x] Confirm no credential was committed. *(Verified 2026-12-05: `.env` untracked)*

Do not run `php spark config:check Email`; it prints resolved secrets.

**Completion:** [x] Old password revoked; [x] replacement stored only in untracked environment files or secret managers; [x] test email succeeds; [x] no credential committed.

### Session 2 — Review deployment-readiness changes

- [x] Review `app/Controllers/Health.php` and confirm public liveness is minimal and does not query the database.
- [x] Confirm protected readiness requires `system.admin`, returns HTTP 503 on component failure, and does not expose SQL, paths, versions, or exceptions.
- [x] Review health routes and filters: `/health` bypasses maintenance/authentication while secure headers and request monitoring remain; `/health/ready` retains session and permission filters.
- [x] Review the PHP 8.5 CI job, Composer pin, audit, production-install dry-run, MySQL migration job, and test artifacts.
- [x] Review backup, restore, role smoke, and rate-limit scripts; database passwords are not command arguments and smoke credentials come from the environment.
- [x] Review the then-current seventeen classified skips (as of 2026-12-05) and confirm broad exceptions are not converted into skips.
- [x] Review `.env.example`, this runbook, and README credential removal.
- [x] Confirm no secrets or reusable passwords are present in tracked files.
- [x] Record reviewer approval that no unintended business-flow changes were found and the health, operations, and CI designs are accepted. *(Approved 2026-12-05 — Guelmy.)*

**Completion:** [x] Review approval is recorded.

### Session 3 — Reconcile environment configuration

- [x] Compare local `.env` with `.env.example` without printing secret values. *(Verified 2026-11-21 and re-checked 2026-12-05; `build/env-templates/` drafted with full key parity)*
- [x] Replace `family.enforceSingleFamilyMembership` with `families.enforceSingleFamilyMembership` and record the local policy decision. *(Legacy `family.*` key absent; decision recorded 2026-11-22: enable `families.enforceSingleFamilyMembership = 1` after target-DB duplicate audit)*
- [x] Confirm local development environment, base URL, database, independent encryption keys, monitoring, and rate limits. *(Local dev `.env` verified 2026-12-05; note `encryption.blindIndexKey` is unset locally and must be distinct on prod — confirmed set on prod 2026-12-04)*
- [~] Configure staging with `CI_ENVIRONMENT = production`, HTTPS URL, trusted proxies, MySQL, independent encryption keys, SMTP, monitoring, audit, and backup values. *(Re-provisioning authorized 2026-12-27 for the v1.2.0 release program; pending execution under §10A and `docs/HOSTGATOR_DEPLOY.md` §2.5)*
- [x] Confirm production keeps `security.disableDeviceVerificationForTesting` absent or `0`/`false`, `CI_ENVIRONMENT = production`, and `app.baseURL` on `https://` (with HTTPS enforced); confirm the production log contains no critical `ProductionSecurityPosture` warning after boot. *(Verified 2026-12-06T01:57Z on `sh00162.hostgator.com`: `CI_ENVIRONMENT=production`, `app.baseURL=https://ekklessia.online/`, `app.forceGlobalSecureRequests=true`, `security.disableDeviceVerificationForTesting=0`, `http://` → `307 https://`, zero `ProductionSecurityPosture` warnings in `writable/logs/log-*.log`. Staging N/A — deferred 2026-12-04.)*
- [x] Repeat the environment review with production-specific secrets and confirm no `CHANGE_ME` values remain. *(Verified 2026-12-06T01:57Z: `CHANGE_ME_keys=none`, independent 72-char `encryption.key` and `encryption.blindIndexKey` set.)*
- [x] Confirm production `.env` is untracked, writable directories have service-account ownership/group access without world-writable permissions, and `GET /health/ready` succeeds under the web-service identity (`writable.status = ready`). *(Verified 2026-12-06T01:57Z: `.env` `-rw------- zhvdeqte`, `writable/backups` `drwx------`, zero world-writable dirs under `writable/`, `GET /health/ready` `writable: ready`.)*
- [x] Audit and remediate multiple family memberships on the production DB (`SELECT user_id, COUNT(DISTINCT family_id) AS family_count FROM family_member GROUP BY user_id HAVING family_count > 1;`). *(Verified 2026-12-06T01:57Z: `family_member total rows: 0`, `users in >1 family: 0`, and `families.enforceSingleFamilyMembership=1` active in prod `.env`.)*
- [x] Decide and document whether `families.enforceSingleFamilyMembership = 1`. *(Decision recorded 2026-11-22 and verified active `=1` on prod 2026-12-06T01:57Z.)*

**Known blockers:** Protected staging re-provisioning is authorized but pending for the v1.2.0 release program; production Session 3 evidence remains complete.

**Completion:** [x] Local works; [~] staging re-provisioning pending; [x] production complete; [x] no deployment placeholders confirmed on prod; [x] family policy documented.

### Session 4 — Configure protected GitHub staging

*(Old staging decommissioned 2026-11-23; replacement staging was cancelled on 2026-12-04 but re-provisioning was authorized on 2026-12-27 for the v1.2.0 release program.)*

No workflow consumes the GitHub `staging` environment any more; the probe runs manually with shell variables. If a GitHub `staging` environment is recreated, keep its branch policy restricted to `main` and store only shell-consumed secret names there. The HostGator protected staging topology and synthetic fixture requirements in §10A are prerequisites for the v1.2.0 authorization smoke.

- [ ] Store the staging test credentials (`BASE_URL`, `LOGIN_EMAIL`, `LOGIN_PASSWORD`) in the operator secret manager, with modification restricted to maintainers.
- [ ] Point `BASE_URL` at a staging origin that bypasses Nginx edge rate limits, so the probe exercises the application limiter (see the edge playbook, section 3).
- [ ] Confirm the test account (`LOGIN_EMAIL`/`LOGIN_PASSWORD`) is non-production and has only required permissions.
- [ ] Manually run `sh build/stress_rate_limit_test.sh` against staging (see §10).
- [ ] Confirm validation and login succeed, at least one HTTP 429 and a `Retry-After` header are observed on the authenticated and login probes, and the anonymous probe records no success statuses.
- [ ] If the output is archived, confirm it is sanitized and excludes cookies, credentials, headers, CSRF tokens, and temporary response bodies.

**Completion:** [ ] Test credentials stored and access-restricted; [ ] manual run succeeds; [ ] sanitized output reviewed; [ ] production not targeted.

### Session 5 — Run the complete CI release gate

- [x] Local `composer validate --strict` passes.
- [x] Local dependency install and production `--no-dev` dry-run pass.
- [x] Local `composer audit --locked --no-interaction` reports no advisories.
- [x] Local PHPStan reports no errors.
- [x] Local PHPUnit passes with zero failures and exactly seventeen classified skips in the 2026-12-05 suite *(verified 2026-12-05: 1,505 tests, 27,787 assertions, 0 failures/warnings/risky, 17/17 skips via `--display-skipped`)*.
- [x] Upgrade/confirm Composer 2.10.3 or newer *(confirmed `2.10.3` locally and in CI on 2026-12-05)*.
- [x] Confirm the CI PHP 8.5 job passes without failures, warnings, or risky tests *(CI run `47568504520` on `main @ 37b4ee4`, 2026-12-05: `Composer & PHPStan (PHP 8.5)` `145825698548` & `PHPUnit (PHP 8.5, SQLite)` `145825698772` both `success`)*.
- [x] Download and review TestDox and JUnit artifacts; block on any skip beyond the seventeen classified skips documented for the 2026-12-05 suite (four legacy plural-table, one optional development-seeder, one liturgical-calendar fixture, two MySQL-only volunteer schema, two MySQL-only hierarchy alignment upgrade, one MySQL-only Susquehanna reunion upgrade, and six MySQL-only primary-admin concurrency skips executed by the MySQL job's PHPUnit steps). *(Local `--display-skipped` verified 17/17 match on 2026-12-05; reviewed and approved 2026-12-05 — Guelmy.)*
- [x] Confirm the MySQL 8 service is healthy, migrations apply to an empty database, route compilation succeeds, and MySQL-fixture PHPUnit steps pass *(CI run `47568504520`, job `Migrations on empty MySQL 8` `145825698816` `success` 2026-12-05)*.

**Completion:** [x] Quality job passes; [x] PHP job passes; [x] MySQL job passes (incl. PHPUnit fixture steps); [x] exactly seventeen skips at the 2026-12-05 review; [x] all CI artifacts reviewed (Guelmy, 2026-12-05).

### Session 6 — Validate production application flows

*(Initial-launch validation executed against production `ekklessia.online` because staging was unavailable in 2026-12. For v1.2.0 and later authorization- or data-mutating releases, execute the mutating smoke matrix on protected staging first per §10A; production receives only the controlled rollout and narrowly scoped validation.)*

- [x] Confirm unauthenticated `GET /health` returns minimal HTTP 200 JSON without versions, paths, or configuration values. *(Verified 2026-12-06T01:57:35+00:00: HTTP 200 `{"success":true,"status":"healthy","message":"Application is healthy.",...}`; `http://` → `307 https://`; docroot isolation `/.env` → `406`, `/composer.json` → `404`.)*
- [ ] Enable maintenance mode, confirm `/health` still returns HTTP 200, and disable maintenance mode afterward.
- [x] Confirm `/health/ready` rejects anonymous, normal-member, and non-`system.admin` parish-admin requests. *(Verified: non-`system.admin` browser request bounced back to dashboard on 2026-12-05; anonymous `GET /health/ready` returns `302 -> https://ekklessia.online/login` on 2026-12-06T01:57Z.)*
- [x] Confirm `php spark directory:verify-readiness` exits 0 (`province`, `diocese`, and active linked `parish` rows populated). *(Verified 2026-12-06T01:57Z on `sh00162.hostgator.com` with `--strict`: 9 provinces, 106 linked dioceses, 6,751 active linked parishes, 0 orphans/placeholders.)*
- [x] Confirm system-admin readiness returns HTTP 200 with `database`, `writable`, and `directory` marked `ready`. *(Verified 2026-12-06T01:26:57+00:00 on `https://ekklessia.online/health/ready`: HTTP 200, `components: {database: ready, writable: ready, directory: ready}`, minimal payload.)*
- [x] Export smoke credentials securely and run `sh build/e2e_admin_levels_smoke.sh`. *(Executed 2026-12-05 against `https://ekklessia.online` with `TWO_FACTOR_CODE_CMD` via `build/e2e_fetch_login_2fa.sh`; sanitized output: `PUBLIC_REGISTER=200`, `PUBLIC_REGISTER_PARISH_SEARCH=200`, `PROVINCE_ADMIN_PROVINCE_DASH=200`, `PROVINCE_ADMIN_DIOCESAN_CHART=302`, `PROVINCE_ADMIN_LITURGICAL_SOURCE=200`, `DIOCESAN_ADMIN_PROVINCE_DASH=302`, `DIOCESAN_ADMIN_DIOCESAN_CHART=200`, `DIOCESAN_ADMIN_LITURGICAL_SOURCE=200`, `ASSERTION_OK`.)*
- [x] Confirm province- and diocesan-admin assertions pass and investigate unexpected 200, 302, 403, 404, or 500 responses. *(All 8 HTTP assertions matched expected status codes on 2026-12-05.)*
- [ ] Confirm application and structured monitoring logs are written and critical writes create redacted audit records.
- [ ] Confirm credentials do not appear in logs and 5xx, latency, and 429 monitoring is active.

**Completion:** [x] Liveness passes; [x] readiness authorization passes; [x] components ready; [x] role smoke passes; [ ] logging and monitoring operational.

### Session 7 — Validate backups and isolated restoration

- [x] Run `sh build/backup_database.sh --check` under the scheduled backup service identity and confirm connectivity and writable output (`writable/backups` or `backup.outputDir`). *(Local preflights re-verified 2026-12-05; prod nightly cron verified Nov 26→Dec 3 in `ENCRYPTION_AT_REST_RELEASE_GATE.md` #9)*
- [x] Run `sh build/restore_database.sh --check` and confirm prerequisites. *(Re-verified 2026-12-05)*
- [x] Create a backup and record its reported filename. *(Local drill `ekklesiaRD_20261123_204350.sql.gz`; prod cron backup `zhvdeqte_ekklesiaonline_20261203_020002.sql.gz`, 374 KB)*
- [x] Confirm the backup is non-empty, passes `gzip -t`, has a recorded checksum, and uses the intended retention settings.
- [x] Create a separate empty MySQL database and confirm it is neither staging nor production. *(Local `ekklesiaRD_restore_drill` 2026-11-24; prod rehearsal `zhvdeqte_drill` 2026-12-04)*
- [x] Configure isolated restore credentials.
- [x] Obtain explicit confirmation for the selected isolated target before running the restore.
- [x] Restore and verify core tables, migration status, representative row counts, authentication, and encrypted-data expectations where practical. *(Prod rehearsal 2026-12-04: 5 s / 170 tables, key separation proven, decrypt verified after `WidenPersonContactColumns` fix)*
- [x] Record results and remove the isolated environment through the approved infrastructure process.

**Completion:** [x] Both preflights pass; [x] backup integrity passes; [x] isolated restore succeeds; [x] schema/migrations verified; [x] production untouched.

### Session 8 — Final review and commit

- [ ] Confirm Sessions 1–7 are complete *(Sessions 1, 5, 7 verified; Session 2 reviewer approval, Session 3 prod checks, Session 6 prod validation remain; Session 4 staging deferred)*.
- [x] Run `git status`, review every modified/new file, run `git diff --check`, and search tracked changes for credentials. *(Verified 2026-12-05 on `37b4ee4`)*
- [x] Confirm `.env`, runtime files, backup artifacts, vendor-generated cache files, and unrelated changes are not tracked. *(Verified 2026-12-05)*
- [x] Resolve the dirty dompdf generated font-cache files by using a clean lockfile-based Composer install for release evidence. *(Verified 2026-12-05: no dompdf font-cache files tracked)*
- [x] Re-run Composer validation/audit, PHPStan, PHPUnit without coverage, route compilation, shell syntax checks, and workflow YAML validation. *(Verified 2026-12-05: PHPStan 0 errors, PHPUnit 1,505/27,787/17 skips at that time, `spark routes` OK, `sh -n build/*.sh` OK, `ci.yml` valid)*
- [x] Confirm CI and code-quality checks remain green. *(CI run `47568504520` + CodeQL `success` on `37b4ee4`)*
- [x] Confirm `php spark migrate:status --all` / `php spark migrate --all` parity on production after a verified backup in the approved release window (`CodeIgniter\Settings\ConvertSqlsrvValueColumn` already applied locally at batch 80; 0 pending migrations locally). *(Verified 2026-12-06T01:57Z on `sh00162.hostgator.com`: `Pending migrations: ZERO`, with verified nightly `backup-cron.log` backups.)*
- [x] Confirm rollback owner and maintenance window. *(Rollback owner: Guelmy; maintenance window: `2026-12-06 02:00–04:00 UTC`; release `v1.0.0-launch`.)*
- [x] Record final release-readiness commit SHA once documentation updates are reviewed. *(Close-out commit created on `main` 2026-12-05 following operator approval.)*
- [x] Stage only intended files, create the commit, verify it contains no secrets, and record its SHA.
- [x] Do not push or deploy without explicit approval. *(Explicit operator approval recorded 2026-12-05 to commit & push close-out to `main`; HostGator sync executed by operator afterward.)*

**Completion:** [x] Preceding sessions complete (staging deferred 2026-12-04); [x] repository contains only intended changes; [x] verification passes; [x] commit created; [x] approved push executed.

### Current decision

- [x] Application-level local automated checks and CI (`main @ 37b4ee4`, run `47568504520`) passed during the readiness assessment.
- [x] No deployment, migration, destructive restore, push, or production change was performed during the assessment.
- [x] Production release approved. *(Approved 2026-12-05 — Guelmy; release `v1.0.0-launch`, maintenance window `2026-12-06 02:00–04:00 UTC`, rollback owner `Guelmy`.)*

**Approved for production release (`v1.0.0-launch`)** as of `2026-12-05` (`Guelmy` — Security, QA, Operations, Release Manager, Rollback Owner; `ENCRYPTION_AT_REST_RELEASE_GATE.md` approved with `Conditional Pass` on item #7, 1 of 2 allowed). Post-push operator cutover: run `build/hostgator_sync.sh` to sync the release (including `public/.well-known/security.txt`) to HostGator, verify `GET https://ekklessia.online/.well-known/security.txt` returns `200`, and continue monitoring 5xx/latency/429 logs during the `2026-12-06 02:00–04:00 UTC` release window.
