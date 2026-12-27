# Documentation Canonical Set

This file is the single source of truth for which documentation should be retained in this repository.

## Keep These Docs

### Root-level docs

- `README.md`
  Canonical root project guide for setup, runtime, and references.
- `SECURITY.md`
  Vulnerability disclosure policy, supported versions, reporting channel, and security-control summary.

### docs/ folder

- `docs/API_AJAX_ERROR_CONTRACT.md`
  Canonical JSON response, HTTP status, frontend compatibility, and redaction rules for API/AJAX endpoints.
- `docs/CHART_OF_ACCOUNTS_GUIDELINES.md`
  Canonical accounting structure and fund-accounting guidance.
- `docs/SEEDERS.md`
  Canonical seeding strategy and entry points.
- `docs/SERVICE_MIGRATIONS.md`
  Canonical service migration lineage.
- `docs/MODULARIZATION_CUTOVER_EXECUTION_PLAN.md`
  Active execution plan for modularization work.
- `docs/MEMBERPORTAL_CUTOVER_CHECKLIST.md`
  Tactical checklist for the first modular cutover.
- `docs/FINAL_REPOSITORY_CONTROLLER_OWNERSHIP_SCAN.md`
  Latest ownership scan snapshot used to validate migration posture.
- `docs/OPTIMIZATION_SUMMARY.md`
  Implemented performance work summary (kept as implementation record).
- `docs/DEPLOYMENT_RUNBOOK.md`
  Canonical deployment, rollback, and operations runbook.
- `docs/HOSTGATOR_DEPLOY.md`
  Canonical HostGator split-layout deployment checklist and parish hierarchy cutover plan.
- `docs/MIGRATIONS_AND_SEEDERS.md`
  Canonical migration baseline, seeder responsibilities, and hierarchy schema contract.
- `docs/CRON_SCHEDULE.md`
  Approved production cron job matrix and wrapper commands.
- `docs/EVENT_VISIBILITY_SERVICE_USAGE_SCAFFOLD.md`
  Canonical service usage scaffold for MemberPortal and Diocesan Events endpoints.
- `docs/EPISCOPAL_PAROCHIAL_REPORT_FOR_REFERENCE.md`
  Canonical field contract and implementation authority for the TEC Parochial Report screen.
- `docs/UEID_REFERENCE.md`
  Canonical reference for the 8-digit Unique Episcopal Identifier (UEID), General Convention diocesan mergers/creations, CPG identifier boundaries, shipped `UEID.json`/`UEID.csv` datasets, and `directory:sync-ueid` workflows.
- `docs/CHURCH_MANAGEMENT_PERMISSIONS_2026-04-23.md`
  Canonical rules and implementation details for parish editing, Tax ID access, and staff management permission constraints across all administrative roles.
- `docs/PROFILE_PICTURE_SECURITY_AND_DELIVERY.md`
  Canonical private profile picture model (per-user folders, random names, guarded delivery, path hardening, and cache behavior).
- `docs/AUTHENTICATION_LOGIN_VIEW.md`
  Canonical contract for the application-owned Shield login view: ownership boundaries, CSRF, escaping, feature flags, password-visibility accessibility, CSP nonce use, and focused verification.
- `docs/EMAIL_DELIVERABILITY.md`
  Canonical scoped SMTP, Gmail API OAuth2, SPF, DKIM, DMARC, provider alignment, and safe diagnostic guidance.
- `docs/VISITOR_LIFECYCLE.md`
  Canonical visitor lifecycle (`visitor → regular_attender → member`), intake paths, directory scope, promotion modes, and permissions.
- `docs/FOLLOWUP_WORKFLOW_SYSTEM.md`
  Canonical visitor follow-up engine: sequences, scheduling, dispatch, call tasks, and cron.
- `docs/ROLE_MENU_PERMISSION_POLICY.md`
  Canonical role-to-menu permission policy enforced by `PermissionRoleSyncSeeder`.
- `docs/ORDINARY_AUTHORIZATION.md`
  Canonical ordinary/episcopal authorization policy: shared schema boundaries, office approval, delegation, `canon_to_ordinary`, and the migration/activation runbook.
- `docs/CLERGY_TRANSFER_WORKFLOW.md`
  Canonical inter-diocese clergy transfer (Letters Dimissory, Canons III.9.4 / III.7.6.b) workflow, Standing Committee vacant-see collegial authority (Constitution Art. IV, Canons I.12 / III.5.2.a), completion cascade, and expiry sweep.
- `docs/TUTORIAL_INSTALL_FIRST_ORDINARY.md`
  Illustrated step-by-step System Admin tutorial for bootstrapping a diocese's first Ordinary (including Diocesan Admin prerequisites, the two-reviewer gate, screenshots, and troubleshooting).
- `docs/TUTORIAL_INVITE_AND_APPOINT_CLERGY.md`
  Step-by-step Diocesan Admin and Ordinary tutorial for inviting clergy, verifying ordinations and canonical standing, appointing and approving parish/deanery/diocesan offices, handling Ordinary vacancy, and managing portal access.
- `docs/DEANERY_AUTHORIZATION.md`
  Canonical deanery scoping policy: deanery creation/membership, regional-dean office scope, and deanery routes.
- `docs/REGISTRATION_MODERATION_AUTHORITY.md`
  Canonical registration moderation authority policy: TEC polity baseline, dual-path parishadmin and clergy-in-charge (`registration.moderate`) model, consultation semantics, PII minimization, and visitor-vs-member boundary.
- `docs/PARISH_REGISTER_AND_FINANCE_POLITY.md`
  Canonical parish-register and finance-oversight polity: `parish.register.edit` / `parish.sacrament.edit` dual-path authority, charge-only office matrix, read-only finance oversight capabilities (`finance.report.view`, `budget.view`, `fund.view`), multi-parish operational context, and deployment ordering.
- `docs/CONTENT_SECURITY_POLICY.md`
  Canonical CSP directive set, approved external origins, and the `{csp-script-nonce}`/`{csp-style-nonce}` view convention.
- `docs/LAUNCH_READINESS.md`
  Active launch-readiness execution plan: findings summary, phased implementation steps with prompts, verification gates, and evidence register. Operationalizes `docs/DEPLOYMENT_RUNBOOK.md` §12.
- `docs/RELEASE_LEDGER.md`
  Canonical sanitized production release ledger: immutable commit/tree identifiers, deployment evidence hashes, operational mutations, rollback ownership, smoke limitations, and required evidence for future releases.

## Removed as Redundant or Historical

The following were removed because they were superseded, iterative pass artifacts, point-in-time status snapshots, or duplicated by canonical docs above:

- `CHART_OF_ACCOUNTS_IMPLEMENTATION.md`
- `CHURCH_PERMISSIONS_IMPLEMENTATION.md`
- `CODE_REVIEW_FIXES.md`
- `FAMILIES_MODULE_IMPLEMENTATION.md`
- `PERFORMANCE_OPTIMIZATIONS.md`
- `PROJECT_COMPLETE.md`
- `PROJECT_STATUS.md`
- `QUICKSTART.md`
- `REDIRECT_LOOP_FIX.md`
- `SUPERADMIN_TESTING.md`
- `docs/LEGACY_MODULARIZATION_CLEANUP_MATRIX.md`
- `docs/LOGIN_DASHBOARD_ONE_PAGE_MAP.md`
- `docs/LOGIN_TO_DASHBOARD_FLOW_REPORT.md`
- `docs/LOGIN_TO_PROVINCE_DASHBOARD_FLOW_REPORT_THIRD_PASS.md`
- `docs/role_based_mudule_strtucture_report.md`
- `README_EKKLESIAHELP.md`
- `docs/EPISCOPAL_PAROCHIAL_REPORT_REFERENCE.md`
- `MEMBERPORTAL_SECURITY_AUDIT.md` (invariants live in `.devin/skills/member-portal-security/SKILL.md` and `docs/SYSTEM_ADMINS_PAGE_WORKFLOW_2026-07-14.md`)

## Rule for Future Docs

- Keep canonical references and active operational runbooks.
- Avoid storing iterative pass reports once a final/canonical doc exists.
- Prefer updating existing canonical docs over adding new status snapshot docs.
