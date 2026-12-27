# Seeders (Canonical Set)

This document defines the active seeder strategy for ekklesiaONLINE.

## Policy

- Use one entry-point seeder for application bootstrap.
- Keep idempotent behavior for liturgical seed data.
- Keep role/user/parish sample bootstrap in one place.

## Canonical Seeder

- `app/Database/Seeds/DatabaseSeeder.php`

Responsibilities (idempotent; safe to re-run):

1. `PermissionsAndRolesSeeder` — Shield permissions and role grants.
2. `ProvincesAndDiocesesSeeder` — baseline provinces and dioceses.
3. `ChartAccountCategorySeeder` / `ChartOfAccountsSeeder` — baseline chart of accounts.

Run command:

```bash
php spark db:seed DatabaseSeeder
```

## Parish Table Requirement Before Go-Live

`DatabaseSeeder` intentionally does **not** populate `parish` rows (`ProvincesAndDiocesesSeeder` inserts provinces and sample dioceses only). Going live on webhosting with an empty `parish` table (or missing `province` / `diocese` parents) is a **release no-go** enforced by `php spark directory:verify-readiness` and `GET /health/ready` (`components.directory`). `ProvincesAndDiocesesSeeder` only inserts the sample dioceses when `diocese` is completely empty, so routine re-seeding never recreates them after real dioceses exist; leftover `Sample Diocese One/Two` rows are reported as a warning and fail `directory:verify-readiness --strict` — remove them before go-live.

Before going live, populate `province`, `diocese`, and `parish` via one of the approved paths in `docs/HOSTGATOR_DEPLOY.md` §4.1 (source-DB hierarchy export/import in FK order `province` → `diocese` → `parish`, `php spark directory:sync-ueid --apply`, or manual System Admin UI creation), then verify:

```bash
php spark directory:verify-readiness --strict
```

## Guarded Staging Smoke Fixture Seeder

`app/Database/Seeds/StagingSmokeFixtureSeeder.php` is a **staging-only** fixture seeder. It is never called by `DatabaseSeeder` and must be invoked explicitly only after the staging database has been migrated and seeded:

```bash
php spark db:seed StagingSmokeFixtureSeeder
```

The seeder aborts before mutation unless every guard is present:

- CLI execution;
- `STAGING_FIXTURES_ENABLED=1` in the process environment;
- `app.baseURL` on a `staging.*` host;
- distinct operator-supplied `STAGING_SYSTEMADMIN_*`, `STAGING_PROVINCEADMIN_*`, and `STAGING_DIOCESANADMIN_*` email/password pairs;
- passwords of at least 20 characters with at least 10 distinct characters.

It creates only synthetic staging data: a dedicated staging test province, a primary staging diocese with one vacant test parish (`9999-9901`), a separate reference diocese and parish (`9999-9902`) for negative cross-scope smoke, scoped system/province/diocese smoke accounts, and canonical `person` / `profile` / `user_person` links with portal access enabled. It emits IDs and the test UEIDs only — never credentials. It is transactional and idempotent, and it refuses to remove placeholder `Sample Diocese One/Two` rows when any operational data references them.

Do not persist `STAGING_FIXTURES_ENABLED`, fixture emails, or fixture passwords in `.env`; the seeder inspects active `.env` keys and refuses persisted fixture configuration. Export them only in the operator shell while seeding and preparing the smoke environment, then unset them after use.

## Removed Superseded Seeders

- `app/Database/Seeds/UnifiedAppSeeder.php`
- `app/Database/Seeds/InitialDataSeeder.php`
- `app/Database/Seeds/LiturgicalCalendarSeeder.php`

## Role-to-Menu Policy

- Canonical policy table: `docs/ROLE_MENU_PERMISSION_POLICY.md`
- Enforced by: `app/Database/Seeds/PermissionRoleSyncSeeder.php`
