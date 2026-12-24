# Parish Register & Finance Oversight Polity

Canonical policy for who may mutate the parish register (canonical membership
status), who may maintain sacramental records, and who may read aggregate
parish finance data — and how those rules are enforced in code.

Status: **normative**. Changes to the routes, permissions, or services named
here must update this document in the same commit.

## 1. Canonical basis (summary)

- **Canon I.6.1** — parochial report preparation is a joint duty of the
  Member of Clergy in charge and lay leadership (wardens/vestry).
- **Canon I.17.4** — membership transfer and register functions belong to the
  Member of Clergy in charge or, in a vacancy, the Warden.
- **Canon I.7 / Manual of Business Methods** — auditability, dual signatures,
  and segregation of financial duties.
- **Canon III.9.6(a)(2)** — the Rector/Priest-in-Charge is entitled to access
  all records and registers maintained by or for the congregation.

Design consequence: clergy-in-charge receive *canonical register write
authority* and *read-only aggregate finance oversight*; they never receive
financial write authority (donations, expenses, banking, journal entries).
Donor-level giving visibility is a local pastoral privacy policy decision —
not a universal canonical prohibition — and remains closed by default.

## 2. Capability model

| Permission | Meaning | Granted to |
|---|---|---|
| `parish.register.edit` | Canonical membership-status transitions on the parish register (entering/leaving `member`, `inactive`, `transferred`, `deceased`; visitor/attender → member conversion and its reversal) | parishadmin matrix; five parish-charge offices via office grant |
| `parish.sacrament.edit` | Sacramental record + participant CRUD | parishadmin matrix; five parish-charge offices via office grant |
| `finance.report.view` | Aggregate financial statements (`/reports/*`): summary, trial balance, balance sheet, statement of activities, parochial finance lines, exports | parishadmin + finance matrix; five parish-charge offices via office grant |
| `budget.view` | Budget list and budget CSV/PDF exports, read-only | parishadmin + finance matrix; five parish-charge offices via office grant |
| `fund.view` | Fund names/types/restriction categories/balances (`/funds` index + aggregate CSV export), read-only | parishadmin + finance matrix; five parish-charge offices via office grant |

The five parish-charge offices are: `rector`, `priest_in_charge`, `vicar`,
`interim_rector`, and `cathedral_dean` **only when `pastoral_in_charge = 1`**.

Explicitly **never** office-granted: `finance.manage`, `donation.*`,
`expense.*`, banking, journal entries, accounting periods, chart of accounts,
`annual_pledge.manage`, donor-row drilldown (`/funds/{id}`).

## 3. Enforcement architecture

Every surface above uses the **dual-path** authorization pattern cloned from
`registration.moderate`:

1. **Route filter (coarse)**: `permission:<capability>` — passes any holder
   of the Shield permission row, however provisioned.
2. **Controller enforcement (fine)**: `resolve*Path()` in `BaseController`:
   - `admin`/`finance` path — operational-parish-scoped role holder
     (parishadmin, treasurer) acting in their own operational parish;
   - `office` path — `ClergyAuthorizationService::allows()` four-axis check
     (verified ordination + approved dated office + live canonical standing +
     active account) against a live scoped `clergy_access_grant`;
   - province/diocese admins are hard-blocked in every path, including
     dual-role accounts.
3. `AdminHierarchyGuard` runs whenever the subject person is linked to a
   user account.
4. Audit metadata records `actor_path` and `source_position_id` (office
   provenance), never freeform pastoral content. `notes`/`location_notes`
   keys are centrally redacted by `MonitoringService::sanitizeKeyBasedContext`.

Key files:

- `app/Services/ClergyAuthorizationService.php` — `POLICY`, `allows()`,
  `authorizedParishIdsForPermission()`, `CHARGE_ONLY_OFFICE_PERMISSIONS`.
- `app/Services/ClergyReviewService.php` — `OFFICE_PERMISSIONS` (provisioning
  matrix), charge-only exclusion at office approval.
- `app/Controllers/BaseController.php` — `resolveParishRegisterEditAuthority()`,
  `resolveParishSacramentEditAuthority()`, `resolveFinanceOversightPath()`,
  `requireFinanceOversight()`, `authorizedOperationalParishes()`.
- `app/Commands/ProvisionParishClergyGrants.php` —
  `php spark clergy:provision-parish-clergy-grants` backfill (dry-run by default).

## 4. Endpoint inventory (register authority)

| Surface | Gate |
|---|---|
| `POST /people/transition-status/{profileId}` | `permission:parish.register.edit` + dual path |
| `POST /visitors/promote/{personId}` + `revert-conversion` | `permission:parish.register.edit` + dual path |
| `POST /visitors/promote-attender`, `demote` | unchanged `visitor.edit` — pastoral visitor care, never crosses the register boundary |
| `POST /people/sacrament*` (6 routes) | `permission:parish.sacrament.edit` + dual path |
| `Members::update()` lifecycle block | legacy `member.edit` parishadmin path — full members module, not office-opened |
| `MembershipBootstrap` (vacant parish) | unchanged — diocesan bootstrap closes when an incumbent is installed |
| `POST /people/toggle-member-tag*` | unchanged `member.edit` — legacy; not exposed to office clergy |

## 5. Finance oversight inventory

| Surface | Gate |
|---|---|
| `GET /reports*` (statements, exports, parochial finance lines) | `permission:finance.report.view,finance.view` + `requireFinanceOversight('finance.report.view')` |
| `GET /budgets`, `export-csv`, `export-pdf` | `permission:finance.view,budget.view` + `requireFinanceOversight('budget.view')` |
| `POST /budgets/save`, `clone` | unchanged `finance.manage` |
| `GET /funds`, `funds/export` | `permission:finance.view,fund.view` + `requireFinanceOversight('fund.view')` |
| `GET /funds/{id}` donor drilldown | **strictly `finance.view`** — donor names + decrypted amounts |
| `/parish/finance` dashboard | unchanged `finance.view` |
| Worship `/parochial-report` workflow | unchanged mixed gate: reads/print/PDF export use `report.view`; save/email additionally route through `report.parochial` — governance artifact; its own four-axis review is future work |

The `adminFinanceBoundary` filter independently hard-blocks province/diocese
admins from all finance routes.

## 6. Multi-parish operational context

`POST /context/set-operational-parish` stores a deliberate session selection
for users authorized in multiple parishes (multi-cure clergy). The posted id
is validated server-side against `authorizedOperationalParishes()` — home
parish plus every parish with a live verified office grant — on **every
request**; a revoked or expired office silently drops the selection. Request
input never confers scope by itself. The selector renders in the top header
when the user has more than one authorized parish.

## 7. Deployment ordering (two-step within one release)

Shield's `can()` consults the `AuthGroups` matrix **live at runtime**, so
matrix-assigned groups (parishadmin, finance) keep access to re-gated
surfaces immediately on deploy with no seeding window. Office clergy, by
contrast, rely on directly-provisioned `auth_permissions_users` rows and
`clergy_access_grant` provenance — both produced by the backfill:

1. Deploy the code (parishadmin/finance users unaffected — matrix is live).
2. Run `php spark clergy:provision-parish-clergy-grants` and review all five
   permission summaries against an independent inventory of approved in-charge
   offices. Dry-run is the default; there is no `--dry-run` option.
3. Take a fresh verified backup; then run `php spark clergy:provision-parish-clergy-grants --apply --actor <systemadmin-user-id>`
   (provisions office-grant Shield rows + `clergy_access_grant` provenance for
   all five new permissions of every verified in-charge office holder).
4. Run `php spark clergy:reconcile-grants`. Continue only when
   `stale_sources = 0`; otherwise stop and inspect the reported rows. After
   confirming they are genuinely stale and the backup requirement is satisfied,
   prune them with `php spark clergy:reconcile-grants --apply`.
5. Run `php spark db:seed PermissionRoleSyncSeeder` after reconciliation as
   part of the rollout (matrix → Shield rows are used for permission-based
   user queries; runtime checks do not depend on them). This seeder does not
   provision office clergy: the backfill in step 3 is what creates office-grant
   provenance.

The provisioning command is atomic **per permission**, not atomically across
all five permissions. If it fails partway through, earlier permission batches
may already be committed. Correct the cause and rerun the same command; it is
idempotent and skips existing rows. Until step 3 completes, office clergy are
denied or redirected on the re-gated surfaces. This mirrors the original
`registration.moderate` rollout.

## 8. Production rollout checklist and evidence template

This template nests the feature-specific rollout in §7 inside the canonical
`docs/DEPLOYMENT_RUNBOOK.md` release gate. It is an operator checklist, not
authorization to access production. Copy these tables into the release record
and fill them with sanitized artifact links. Any failed no-go item stops the
rollout.

Evidence must not contain passwords, tokens, cookies, donor names or amounts,
personal contact data, or freeform pastoral notes. Capture command output,
status codes, internal IDs, checksums, and redacted audit/log excerpts rather
than response bodies containing finance or membership data.

### 8.1 Release metadata

| Field | Value |
|---|---|
| Release SHA/tag | `CHANGE_ME` |
| Release/CI URL | `CHANGE_ME` |
| SQLite PHPUnit job URL | `CHANGE_ME` |
| MySQL 8 migration job URL | `CHANGE_ME` |
| PHP / Composer / MySQL versions | `CHANGE_ME` |
| Maintenance window | `CHANGE_ME` |
| Release manager | `CHANGE_ME` |
| Rollback owner | `CHANGE_ME` |
| Production operator | `CHANGE_ME` |
| Backfill actor user ID (no credentials) | `CHANGE_ME` |
| Evidence artifact location | `CHANGE_ME` |

### 8.2 Pre-window go/no-go gate

| # | Gate | Required result | Status / evidence |
|---|---|---|---|
| 1 | Immutable release | Reviewed tag or commit SHA recorded; no uncommitted deployment hotfixes | `CHANGE_ME` |
| 2 | Regression coverage | Authorization regression tests for the backfill, budget boundaries, bootstrap handoff, and vicar finance/member exclusions are merged on the release commit | `CHANGE_ME` |
| 3 | Composer/static analysis | `composer validate --strict`, audit, production install dry-run, and PHPStan pass | `CHANGE_ME` |
| 4 | PHPUnit | SQLite suite passes with zero failures/warnings/risky results; every skip matches the runbook classification or the CI MySQL-only classification | `CHANGE_ME` |
| 5 | Migration compatibility | MySQL 8 empty-database migration job passes; production `migrate:status --all` output is ready to compare after deploy | `CHANGE_ME` |
| 6 | Route/backup preflight | Route compilation succeeds; `backup_database.sh --check` and `restore_database.sh --check` pass | `CHANGE_ME` |
| 7 | Production environment | Production environment contract verified without printing secrets: HTTPS base URL, production mode, device verification enabled, login email-2FA scope `admins` or `all`, SMTP ready, independent encryption keys | `CHANGE_ME` |
| 8 | Independent office inventory | A reviewer has a current inventory of active approved unrevoked parish-charge offices and expected exclusions, keyed by internal position/user/parish IDs only | `CHANGE_ME` |
| 9 | Backfill actor | Intended actor is an active `systemadmin` account; user ID recorded without credentials or contact data | `CHANGE_ME` |
| 10 | Rollback readiness | Rollback owner, maintenance window, prior immutable release, and backup location confirmed | `CHANGE_ME` |

### 8.3 Production execution log

Perform these steps in order during the approved window. Steps 1–5 and 12–14
are the canonical release sequence; steps 6–11 are the feature-specific
backfill and matrix-sync work nested inside it.

| # | Action | Required result | Artifact / status |
|---|---|---|---|
| 1 | Enable edge maintenance; enable application maintenance with `php spark system:maintenance on` only when required | Maintenance state recorded | `CHANGE_ME` |
| 2 | Confirm unauthenticated `GET /health` | HTTP 200 minimal payload | `CHANGE_ME` |
| 3 | Create pre-deployment backup with `sh build/backup_database.sh`; verify non-empty and `gzip -t` | Filename, checksum, size, and validation result recorded | `CHANGE_ME` |
| 4 | Check out the immutable release and run `composer install --no-dev --optimize-autoloader --no-interaction` | Intended SHA and dependency install recorded | `CHANGE_ME` |
| 5 | Record `php spark migrate:status --all`, run `php spark migrate --all` exactly once, then record status again | Before/after reports retained; zero unexpected pending migrations | `CHANGE_ME` |
| 6 | Run `php spark clergy:provision-parish-clergy-grants` | Five `DRY-RUN` JSON summaries retained for `parish.register.edit`, `parish.sacrament.edit`, `finance.report.view`, `budget.view`, and `fund.view` | `CHANGE_ME` |
| 7 | Compare dry-run summaries with the independent office inventory | `inspected`, `eligible`, `would_provision`, `skipped_existing`, `skipped_revoked`, and `skipped_ineligible` counts explained; reviewer approval recorded | `CHANGE_ME` |
| 8 | Create or verify a fresh backup immediately before mutation; verify non-empty and `gzip -t` | Second filename, checksum, size, and validation result recorded | `CHANGE_ME` |
| 9 | Run `php spark clergy:provision-parish-clergy-grants --apply --actor <systemadmin-user-id>` | Five `APPLIED` summaries retained; actor ID matches the approved operator; no unexplained failures | `CHANGE_ME` |
| 10 | Run `php spark clergy:reconcile-grants` | `stale_sources = 0`; otherwise stop and use the nonzero-output procedure below | `CHANGE_ME` |
| 11 | Run `php spark db:seed PermissionRoleSyncSeeder` | Completion output retained; not treated as a substitute for the office backfill | `CHANGE_ME` |
| 12 | Run `php spark directory:verify-readiness --strict`, clear cache, and compile routes | Readiness exit 0; route report retained | `CHANGE_ME` |
| 13 | Execute the smoke matrix in §8.4 and run the canonical admin-level smoke script where applicable, with smoke credentials supplied only through the environment | Required allow/deny results pass; sanitized outputs retained | `CHANGE_ME` |
| 14 | Verify `GET /health/ready` as system administrator, review logs/audit/monitoring, then disable application and edge maintenance | `database`, `writable`, and `directory` ready; no security tripwire or unexpected critical errors; maintenance-off time recorded | `CHANGE_ME` |

If step 9 fails, stop immediately. Preserve the command output and application
logs, identify which permission batch failed, and remember that earlier
permission batches may already be committed. Do not delete or revoke rows to
“clean up.” Correct the cause, then rerun the same command; it is idempotent
and skips existing rows.

If step 10 reports nonzero `stale_sources`, stop and inspect the dry-run
output. Do not automatically prune. After confirming that the rows are
genuinely expired or revoked managed grants, that the backup requirement is
satisfied, and that the operator approves the pruning, run
`php spark clergy:reconcile-grants --apply` and retain both outputs plus the
approval record.

### 8.4 Feature smoke matrix

Use staging for mutating end-to-end smoke tests wherever possible. In
production, prefer non-mutating checks and never transition real member
records merely for smoke testing. For denial checks, “denied” means a redirect
or a 4xx response consistent with Shield behavior; do not require an exact
`403`. Record status codes only when a response body could expose finance or
membership data.

| Check | Environment | Required result | Evidence |
|---|---|---|---|
| Verified in-charge clergy opens `/reports`, `/budgets`, and `/funds` | Production read-only or staging | HTTP 200/read-only aggregate surfaces; editable budget controls remain hidden | `CHANGE_ME` |
| Verified in-charge clergy attempts `POST /budgets/save` and `POST /budgets/clone` | Staging preferred | Denied; no budget rows created/changed; no success audit event | `CHANGE_ME` |
| Verified in-charge clergy attempts representative donation, expense, banking, journal-entry, accounting-period, and pledge writes | Staging preferred | Denied; no mutation or success audit event | `CHANGE_ME` |
| Verified in-charge clergy opens `/funds/{id}` donor drilldown | Production status-only or staging | Denied; response body is not retained as evidence | `CHANGE_ME` |
| Curate or other non-incumbent clergy opens finance oversight surfaces | Production status-only or staging | Denied | `CHANGE_ME` |
| Parishadmin and finance users open their existing register/finance surfaces | Production read-only or staging | Positive controls still pass | `CHANGE_ME` |
| Vacant-parish bootstrap closes after an incumbent is installed | Staging only | Bootstrap mutation returns the documented conflict once an approved incumbent exists; newly approved incumbent can use canonical register authority without a manual backfill | `CHANGE_ME` |

### 8.5 Evidence register

| Artifact | Required content | Sanitized path/link | Collected by/date | Verified by |
|---|---|---|---|---|
| Release identity | SHA/tag, reviewed PR/CI URLs, runtime versions | `CHANGE_ME` | `CHANGE_ME` | `CHANGE_ME` |
| Automated verification | PHPUnit, PHPStan, Composer, MySQL migration, skip-classification review | `CHANGE_ME` | `CHANGE_ME` | `CHANGE_ME` |
| Migration reports | Before/after `migrate:status --all` | `CHANGE_ME` | `CHANGE_ME` | `CHANGE_ME` |
| Route report | Compiled route output or retained artifact path | `CHANGE_ME` | `CHANGE_ME` | `CHANGE_ME` |
| Pre-deployment backup | Filename, checksum, size, `gzip -t` result | `CHANGE_ME` | `CHANGE_ME` | `CHANGE_ME` |
| Office inventory | Independent inventory summary and reviewer sign-off | `CHANGE_ME` | `CHANGE_ME` | `CHANGE_ME` |
| Backfill dry-run | Five permission summaries | `CHANGE_ME` | `CHANGE_ME` | `CHANGE_ME` |
| Pre-mutation backup | Filename, checksum, size, `gzip -t` result | `CHANGE_ME` | `CHANGE_ME` | `CHANGE_ME` |
| Backfill apply | Five permission summaries and actor ID | `CHANGE_ME` | `CHANGE_ME` | `CHANGE_ME` |
| Reconciliation | Dry-run result; remediation output and approval only if needed | `CHANGE_ME` | `CHANGE_ME` | `CHANGE_ME` |
| Matrix sync | `PermissionRoleSyncSeeder` completion evidence | `CHANGE_ME` | `CHANGE_ME` | `CHANGE_ME` |
| Smoke validation | Feature matrix plus canonical admin smoke results | `CHANGE_ME` | `CHANGE_ME` | `CHANGE_ME` |
| Health/readiness | `/health`, `/health/ready`, directory readiness evidence | `CHANGE_ME` | `CHANGE_ME` | `CHANGE_ME` |
| Log/audit review | Redacted application, monitoring, and audit review notes | `CHANGE_ME` | `CHANGE_ME` | `CHANGE_ME` |
| Rollback decision | Owner, window, decision, and any rollback/forward-fix record | `CHANGE_ME` | `CHANGE_ME` | `CHANGE_ME` |

### 8.6 Final release decision

| Field | Value |
|---|---|
| Go/no-go decision | `CHANGE_ME` |
| Decision timestamp | `CHANGE_ME` |
| Release manager approval | `CHANGE_ME` |
| Security approval | `CHANGE_ME` |
| Operations approval | `CHANGE_ME` |
| Rollback owner confirmation | `CHANGE_ME` |
| Blocking issues / exceptions | `CHANGE_ME` |

A code-only rollback may restore the prior immutable release, but it does not
remove already-created grant/provenance rows. Those rows are normally inert
under older code that does not consume the new permission keys. Never delete
or revoke backfilled rows as an automatic rollback action; cleanup of
`clergy_access_grant`, `auth_permissions_users`, or
`permission_role_sync_managed` requires a separately reviewed data-integrity
operation. A database restore is destructive, is not part of the default
rollback, and requires explicit operator approval for the confirmed target.

## 9. Deferred / out of scope

- Discretionary-fund request workflow (needs schema, payer mechanics, real
  control design — the "treasurer pays without knowing the payee" assumption
  is operationally unsound and must not be implemented naively).
- `expense.approve` pre-approval workflow (permission exists dormant in
  `AuthGroups`; implement the workflow before assigning it).
- Donor/pledge visibility opt-in for clergy — an explicit parish/diocesan
  policy decision given the Canon III.9.6(a)(2) tension; write access stays
  permanently separated from clerical office.
- `saveMembershipDetails` — deliberately *not* part of register authority:
  it mixes sacrament-derived flags, attendance-based communicant state,
  pledge state, and good-standing override.
- Member-tag toggle retirement — toggles still rewrite lifecycle state with
  a hardcoded reason; route them through `MembershipPathwayService` or remove
  the UI in a follow-up release.
- `Members::update()` lifecycle removal — the legacy PII edit form still
  accepts `membership_status` changes (already converged on
  `MembershipPathwayService` + the same validation). Over one release,
  lifecycle mutation should leave the PII form entirely so `/members/edit`
  handles demographic data only; the form is intentionally *not* office-opened.
- Full four-axis review of `report.parochial` (Worship module) for office
  clergy — currently unchanged.
