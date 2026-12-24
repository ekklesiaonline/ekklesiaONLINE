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

## 8. Deferred / out of scope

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
