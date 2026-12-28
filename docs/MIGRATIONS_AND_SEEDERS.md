# ekklesiaONLINE - Migrations & Seeders Setup

**Created: May 12, 2026**

## Overview

The old multi-phase migration chain has been replaced with a canonical baseline, incremental migrations, and seeders. The migration chain — not a fixed historical table count — is the source of schema truth.

## Migrations

### 2026_05_12_000000 - CreateShieldTables

**Status:** ✅ Active

Creates the Shield authentication framework tables required for roles and permissions:

- `auth_groups` - Role/group definitions
- `auth_permissions` - Permission definitions
- `auth_groups_permissions` - Junction table for role-permission assignments

**Run:** `php spark migrate`

### 2026_05_12_000001 - CreateCanonicalSchema

**Status:** ✅ Active

Creates the remaining baseline application tables in dependency order. This migration:

- Reads from `app/Database/canonical_schema_tables.sql`
- Disables foreign key checks during creation to handle table dependencies
- Is idempotent (safe to re-run)

**Run:** `php spark migrate`

## Seeders

### DatabaseSeeder (Master)

**Command:** `php spark db:seed DatabaseSeeder`

Master seeder that orchestrates all other seeders in the correct order:

1. `PermissionsAndRolesSeeder`
2. `ProvincesAndDiocesesSeeder`
3. `ChartAccountCategorySeeder`
4. `ChartOfAccountsSeeder`

`StagingSmokeFixtureSeeder` is deliberately **not** part of this orchestration. It is an explicit, guarded staging-only fixture seeder; see `docs/SEEDERS.md` and `docs/HOSTGATOR_DEPLOY.md` §2.5.

### PermissionsAndRolesSeeder

**Command:** `php spark db:seed PermissionsAndRolesSeeder`

Seeds Shield permissions, administrative/portal groups, and baseline role-permission mappings defined by `docs/ROLE_MENU_PERMISSION_POLICY.md`. (User-level role sync after users exist is handled separately by `PermissionRoleSyncSeeder`.)

### ProvincesAndDiocesesSeeder

**Command:** `php spark db:seed ProvincesAndDiocesesSeeder`

Seeds:

- **10 provinces** - US Episcopal Church provinces I-X
- **2 sample dioceses** - Sample data in the first province

> **Go-live requirement:** `DatabaseSeeder` does **not** seed any `parish` rows. Before going live on webhosting, `province`, `diocese`, and at least one active linked `parish` must be populated (see `docs/HOSTGATOR_DEPLOY.md` §4.1 for the webhosting migration plan and `php spark directory:sync-ueid`) and verified with `php spark directory:verify-readiness --strict`.


## Follow-up workflow migrations

The default-sequence work added four migrations:

| Migration | Purpose |
| --- | --- |
| `AddFollowupSequenceDefaultFlags` | Adds `is_default` and `is_global_default` to `followup_sequence`. |
| `FixFollowupActionChannelEnum` | Adds `manual` to the MySQL `followup_action.channel` enum. |
| `SeedGlobalDefaultFollowupSequence` | Creates the system/global "6-Week First-Time Visitor Journey" sequence, its templates, and actions. |
| `BackfillFollowupSequenceDefaults` | Marks the oldest active sequence in each parish as the default. |

Run them with `php spark migrate`.

After the migrations, use `php spark followup:apply-default` to clone the
system default into parishes that still have no default sequence.

## Ecclesiastical Hierarchy Relationships (`province` → `diocese` → `parish`)

Canonical migration-backed parent-child schema and foreign-key contract:

- **`province`**: `id`, `province_number` (`VARCHAR(10)` `UNIQUE NOT NULL`), `name`, `sort_order`.
- **`diocese`**: `province_id` (`NOT NULL` FK → `province.id` `ON DELETE RESTRICT ON UPDATE CASCADE`), `UNIQUE(province_id, name)`, `alias_norm` (normalized name used for UEID directory matching).
- **`parish`**: `diocese_id` (FK → `diocese.id` `ON DELETE RESTRICT ON UPDATE CASCADE`), `parish_ueid` (`UNIQUE`), `banner`, `public_token` (`VARCHAR(64)` `UNIQUE NULL`), `congregation_type`, `is_active`, `deleted_at`.
- **`deanery` & `deanery_parish_membership`**: `deanery.diocese_id` → `diocese.id` (`ON DELETE RESTRICT`), `deanery_parish_membership.deanery_id` → `deanery.id` (`ON DELETE RESTRICT`), and `deanery_parish_membership.parish_id` → `parish.id` (`ON DELETE RESTRICT`).

## Usage

### Fresh Setup

```bash
# Run all migrations (creates tables)
php spark migrate

# Seed initial data
php spark db:seed DatabaseSeeder
```

### Adding New Features

1. Create a new migration for schema changes:

    ```bash
    php spark make:migration AddNewFeatureTable
    ```

2. Create new seeders for initial data:

    ```bash
    php spark make:seeder NewFeatureSeeder
    ```

3. Add seeder to DatabaseSeeder::run() if needed

### Rollback (use with caution in production)

```bash
# Rollback all migrations
php spark migrate:rollback

# Rollback specific batch
php spark migrate:rollback --batch=1
```

## Current Database State

Do not rely on fixed table, permission, role, or hierarchy counts copied into documentation. Verify the live migration chain and seeded hierarchy with:

```bash
php spark migrate:status --all
php spark directory:verify-readiness --strict
```

The baseline intentionally does not recreate `user_scope_assignment`; that deprecated authority table was permanently dropped by migration and must not be reintroduced.

## Migration Files

- `app/Database/Migrations/2026_05_12_000000_CreateShieldTables.php`
- `app/Database/Migrations/2026_05_12_000001_CreateCanonicalSchema.php`
- `app/Database/canonical_schema_tables.sql` (schema source file for the baseline migration)

**Schema truth policy:** migrations are the only source of schema truth.
`canonical_schema_tables.sql` is not a snapshot — it is the input file the
baseline migration executes on fresh installs, kept in step with the
migration chain. Do not commit `mysqldump` exports or other `*.sql`
snapshots under `app/Database/`; they drift from the migration truth.
(The former `canonical_schema.sql`, `canonical_schema_tables_ordered.sql`,
and `localhost.sql` dumps were retired for exactly that reason.)

## Seeder Files

- `app/Database/Seeds/DatabaseSeeder.php` (master orchestrator)
- `app/Database/Seeds/PermissionsAndRolesSeeder.php`
- `app/Database/Seeds/ProvincesAndDiocesesSeeder.php`
- `app/Database/Seeds/StagingSmokeFixtureSeeder.php` (guarded staging-only fixtures; never called by the master seeder)

## Notes

- All migrations use idempotent patterns (`IF NOT EXISTS`, error suppression)
- Foreign key checks are disabled during baseline schema creation to handle dependency order
- Seeders check for existing data before inserting (safe for re-running)
- The canonical schema file contains the current fresh-install baseline tables with proper indexing and constraints; later migrations intentionally change that end state
- Future migrations should add incrementally to the baseline, not replace it

## Deployment Checklist

- [ ] Run migrations: `php spark migrate --all`
- [ ] Seed data: `php spark db:seed DatabaseSeeder`
- [ ] Populate `province`, `diocese`, and `parish` per `docs/HOSTGATOR_DEPLOY.md` §4.1 and verify: `php spark directory:verify-readiness --strict`
- [ ] Verify table count: `php spark db:table --metadata | wc -l`
- [ ] Test authentication: Create a test user and verify role assignment
- [ ] Verify permissions: Check that roles have expected permissions
- [ ] Check environment: `.env` SMTP, encryption key, app URL configured
- [ ] Test backup/restore: Run `sh build/backup_database.sh` and verify restore works
