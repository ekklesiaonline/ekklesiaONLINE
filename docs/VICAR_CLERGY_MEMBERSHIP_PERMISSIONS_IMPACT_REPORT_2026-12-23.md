# Vicar-Clergy Membership Permissions & Finance Oversight Impact Report (2026-12-23)

- **Date:** 2026-12-23
- **Source Session:** Vicar Clergy Membership Permissions Impact (`bd2859b9-74f2-4c23-b5b4-02bfda36b3cb`)
- **Implemented Canonical Policy:** [docs/PARISH_REGISTER_AND_FINANCE_POLITY.md](PARISH_REGISTER_AND_FINANCE_POLITY.md)

---

## Part I — Parish Register & Membership Status Permissions Impact Analysis

### Executive Verdict

The external report’s **canonical diagnosis is accurate**, and it confirms a real, high-priority functional deadlock in the current codebase: an installed Vicar (and any Rector, Priest-in-Charge, Interim Rector, or pastoral-in-charge Cathedral Dean without `parishadmin`) can approve new portal registrations and promote visitors under `/visitors/*`, yet is locked out of parish-register status transitions (`inactive`, `transferred`, `deceased`) and sacramental register writes on `/people/view/{id}`.

However, the report’s **prescribed implementation (Recommendations #1 and #2a)** contains **four major architectural flaws** against `ekklesiaONLINE`’s security and four-axis authorization design. Implementing it *literally* would weaken least privilege and miswire unrelated features; implementing its *canonical intent* using the **dual-path pattern already built for `registration.moderate`** has **low-to-medium codebase impact, requires zero database schema migrations**, and is straightforward to ship.

---

### 1. Fact-Check of the External Report Against the Codebase

#### What the Report Gets Right
1. **Canonical duty (Canons I.17 & III.9.6):** Maintaining the Parish Register (active/inactive designations, Letters of Transfer, deaths/burials, and sacraments) is inherently a duty of the Member of the Clergy in charge—including a Mission Vicar—not a lay-only administrative preserve.
2. **Actual Vicar lockout:** Verified in [AuthGroups.php](../app/Config/AuthGroups.php#L473-L509) and [ClergyReviewService.php](../app/Services/ClergyReviewService.php#L23-L36). Neither the `clergy` Shield group nor `OFFICE_PERMISSIONS['vicar']` grants `member.edit`.
3. **Diocesan vacant-parish bootstrap restriction:** Verified in [ParishOperatorVacancyService.php](../app/Services/ParishOperatorVacancyService.php#L27-L60) and [MembershipBootstrap.php](../Diocese/Controllers/MembershipBootstrap.php#L155-L170). An approved `vicar` closes the vacant-parish fallback, so that diocesan endpoint should remain restricted to `dioceseadmin + member.edit` for genuinely unstaffed parishes.

#### What the Report Gets Wrong or Misses (Critical Architecture Gaps)

| Report Claim / Suggestion | Codebase Reality & Architectural Problem |
| --- | --- |
| **“Assign `member.edit` to the `vicar` role”** | **Violates the four-axis architecture.** There is no `vicar` Shield group (and `AGENTS.md` / `hierarchy-authz.md` forbid creating Shield groups for offices/orders). `vicar` is an approved `leadership_position` backed by verified ordination, canonical standing, and `clergy_access_grant`. |
| **“Grant Vicar-Clergy `member.edit` on `/members/edit`, `/members/update`, etc.”** | **`member.edit` is an overly broad legacy permission.** Across the repo it gates far more than membership status: full PII/profile edits ([Members.php](../Clergy/Controllers/Members.php#L505-L702)), portal-account enable/revoke ([People.php](../Clergy/Controllers/People.php#L60), [Routes.php](../Clergy/Config/Routes.php#L32)), multi-parish affiliation mutations ([MembersAffiliation.php](../Clergy/Controllers/MembersAffiliation.php#L18-L211)), Good Standing summary & sidebar ([Standing.php](../MemberPortal/Controllers/Standing.php#L9-L95), [sidebar.php](../app/Views/partials/sidebar.php#L442-L447)), and membership detail flags including `has_pledge` / `good_standing_override` ([_overview.php](../Clergy/Views/People/_overview.php#L20-L95)). None of these controllers currently run `ClergyAuthorizationService` four-axis verification. |
| **Maps Letters of Transfer to `MembersAffiliation.php` (`attach-parish`, `detach-parish`, `set-home-parish`)** | **Factually wrong mapping.** [MembersAffiliation.php](../Clergy/Controllers/MembersAffiliation.php#L104-L107) manages multi-parish links, *forbids* detaching a person’s last parish (`MEMBER_LAST_PARISH_CONSTRAINT`), and sets detached rows to `visitor`, not `transferred`. Canonical `transferred` / `deceased` / `inactive` transitions run exclusively through [MembershipPathwayService.php](../app/Services/MembershipPathwayService.php#L23-L45) (currently wired only to `/members/update/{id}` and the diocesan bootstrap endpoint). |
| **Misses the UI gap on `/people/view/{id}`** | Even with `member.edit`, [view.php](../Clergy/Views/People/view.php#L61-L65) and [_overview.php](../Clergy/Views/People/_overview.php#L136) have **no inline membership-status control**—users must click **Edit**, load the full `/members/edit/{id}` profile form, and get redirected back to `/members`. |
| **Misses Sacramental Records** | The report invokes Canon III.9.6 (Baptisms, Confirmations, Marriages, Burials), yet misses that **all 6 sacramental endpoints** ([PeopleSacraments.php](../Clergy/Controllers/PeopleSacraments.php#L31-L118), [Routes.php](../Clergy/Config/Routes.php#L74-L79)) and even **loading `$sacraments`** in [People.php](../Clergy/Controllers/People.php#L562) are also locked behind `member.edit`. |
| **Mentions only “Rectors and Vicars”** | The codebase’s canonical parish clergy-in-charge set in [ClergyAuthorizationService.php](../app/Services/ClergyAuthorizationService.php#L50-L61) is **all five**: `rector`, `priest_in_charge`, `interim_rector`, `vicar`, and `cathedral_dean` (`pastoral_in_charge = 1`). |

---

### 2. Comparison With the Three Referenced Conversations

| Conversation | What It Established | How the External Report Compares |
| --- | --- | --- |
| **Codebase Analysis Membership Status Permissions** (`bb9da4bd-dbbc-4f02-84db-3f947a0f2df5`, *Dec 22; 60 steps, read-only*) | Produced the exact table the external report analyzed. Identified **both** root causes (missing `member.edit` + missing inline UI on `/people/view/{id}`) and recommended a **scoped dual-path authorization + inline control** for all 5 parish clergy-in-charge offices rather than granting `parishadmin` or coarse `member.edit`. | The external report echoed the table’s findings but **regressed on the solution**: it recommended granting `member.edit` and opening `/members/edit` + `MembersAffiliation`, while dropping the inline `/people/view/{id}` UI insight. |
| **[Episcopal Polity Analysis Onboarding Permissions](EPISCOPAL_POLITY_ONBOARDING_PERMISSIONS_REPORT_2026-12-21.md)** (`cea4c9df-4c72-4209-a893-9bb821bce9e0`, *Dec 21–22; 1,549 steps; PRs #217 & #218*) | Solved the exact sibling problem for registration onboarding and authored [REGISTRATION_MODERATION_AUTHORITY.md](REGISTRATION_MODERATION_AUTHORITY.md). Created a dedicated least-privilege capability (`registration.moderate`), four-axis `OFFICE_PERMISSIONS` + `POLICY`, a dual-path controller gate ([BaseController.php](../app/Controllers/BaseController.php#L588-L670)), `provinceadmin` read-only exclusion, `AdminHierarchyGuard` rank protection, provenance audit suffixes (`actor_path=office`, `source_position_id`), and a revocation-safe atomic CLI backfill ([ProvisionRegistrationModerate.php](../app/Commands/ProvisionRegistrationModerate.php#L1-L82)). | The external report’s **second half of Recommendation #2** (a dedicated canonical permission such as `parish.register.edit`) aligns **100%** with `cea4c9df`. Its **Recommendation #1 / #2a** (granting coarse `member.edit` to a `vicar` role) directly contradicts `cea4c9df`’s segregation-of-duties design. |
| **Ordinary Account Behavior Bug** (`9b48822c-4958-47f6-b676-3e142da17d30`, *Dec 19–21; 563 steps; PRs #207, #208, #210, #211, #213, #214*) | Three direct touchpoints: (1) **PR #210** added the diocesan vacant-parish bootstrap where an installed `vicar` closes the diocesan fallback; (2) **PRs #207/#208/#211** hardened `LeadershipPositionService::update()` so metadata edits do not revoke `clergy_access_grant` rows; (3) the top-down/bottom-up audit mapped standalone parish autonomy. | Exposes an **operational deadlock created by PR #210**: in a solo-clergy mission (approved Vicar, no `parishadmin`), PR #210 closes diocesan bootstrap because a pastoral incumbent exists—yet the Vicar cannot mark members `inactive`, `transferred`, or `deceased`. Any new office grant will automatically inherit PR #207/#208’s metadata-edit protection. |

---

### 3. Impact on Current System Design & Codebase

#### Three Implementation Options Compared

| Dimension | Option A: Scoped `parish.register.edit` for Membership Status + Inline UI *(Recommended Minimum)* | Option B: Full Canonical Parish Register *(Option A + Sacramental Records)* | Option C: Literal External Report *(Grant `member.edit` + open `/members/edit` & `MembersAffiliation`)* |
| --- | --- | --- | --- |
| **Alignment with 4-Axis Polity (`cea4c9df`)** | **Full** — exact clone of `registration.moderate` dual-path pattern | **Full** — satisfies all of Canon III.9.6 (status + sacraments) cleanly | **Broken** — blurs pastoral register with technical/PII/standing/portal admin |
| **Database Schema Migrations** | **0** (reuses `clergy_access_grant`, `auth_permissions`, `permission_role_sync_managed`, `person_status_history`) | **0** (same tables + existing `sacramental_record`) | **0**, but high security-audit debt |
| **Files Touched** | **~14–18 files** (~700–1,100 LOC incl. tests & EN/ES/FR i18n) | **~20–24 files** (~1,100–1,600 LOC incl. tests & EN/ES/FR i18n) | **~18–25+ files** if hardened safely (or ~5 files if done unsafely, introducing regressions) |
| **Blast Radius / Regression Risk** | **Low** — `member.edit`, `Standing`, `MembersAffiliation`, portal revocation, and `MembershipBootstrap` stay untouched | **Low–Medium** — cleanly splits sacraments + status from `member.edit` without touching finance or portal admin | **High** — exposes portal revocation, `Standing`, cross-parish affiliation endpoints, and PII profile edits unless every `member.edit` route is refactored |
| **Resolves PR #210 Solo-Vicar Deadlock?** | **Yes** | **Yes** (including Baptism/Confirmation/Burial entries) | Partially (still lacks inline `/people/view/{id}` UX and misroutes transfers) |

#### Concrete Codebase Footprint (Option A vs. Option B)

**Option A (Membership Status & Register Transitions)** touches:
1. **AuthZ & Office Provisioning (~5 files):**
   - [AuthGroups.php](../app/Config/AuthGroups.php): add `parish.register.edit` to `$permissions` and `parishadmin` matrix (auto-synced by `PermissionRoleSyncSeeder`).
   - [ClergyReviewService.php](../app/Services/ClergyReviewService.php#L23-L36): add `parish.register.edit` to `OFFICE_PERMISSIONS` for all 5 parish-charge offices + a revocation-safe atomic backfill method (reusing the `backfillRegistrationModerate` pattern).
   - [ClergyAuthorizationService.php](../app/Services/ClergyAuthorizationService.php#L50-L61): add `parish.register.edit` to `POLICY` (parish target, 5 offices, verified `priest`).
   - [BaseController.php](../app/Controllers/BaseController.php#L588-L670): add `resolveParishRegisterEditPath(?int $parishId)` returning `'admin' | 'office' | null` (blocking `provinceadmin` and enforcing 4-axis verification on `'office'`).
   - New CLI command `app/Commands/ProvisionParishRegisterEdit.php` (mirroring [ProvisionRegistrationModerate.php](../app/Commands/ProvisionRegistrationModerate.php#L1-L82)).
2. **Routes, Controller & UI (~5–6 files):**
   - [Routes.php](../Clergy/Config/Routes.php#L56-L65): add `POST /people/transition-status/(:num)` gated on `permission:parish.register.edit` (or dual-path checked in controller) and align `toggle-member-tag` / `bulk-toggle-member-tag` to the same dual-path helper.
   - [People.php](../Clergy/Controllers/People.php): add `transitionStatus(int $profileId)` calling `MembershipPathwayService::transitionForPerson()` with `AdminHierarchyGuard`, `status_reason` enforcement for `transferred`/`deceased`, and provenance audit logging (`actor_path` + `source_position_id`); pass `$can_edit_register` to the view.
   - [view.php](../Clergy/Views/People/view.php), [_overview.php](../Clergy/Views/People/_overview.php), and a small modal/script partial: add an inline **Change Membership Status** modal on `/people/view/{id}` (canonical statuses + required reason when entering/leaving `transferred`/`deceased`).
3. **Localization, Docs & Tests (~5–7 files):**
   - EN/ES/FR keys (`app/Language/{en,es,fr}/People.php` or `Members.php`).
   - [ROLE_MENU_PERMISSION_POLICY.md](ROLE_MENU_PERMISSION_POLICY.md) & [VISITOR_LIFECYCLE.md](VISITOR_LIFECYCLE.md).
   - Unit + HTTP feature tests (`FeatureTestTrait` with real CSRF/session/filters, verifying Vicar/Rector allowed in own parish, cross-parish denied, curate/deacon/regional-dean/suspended/revoked/provinceadmin denied, `AdminHierarchyGuard` enforced, diocesan bootstrap still closed when Vicar is active).

**Option B (+ Sacramental Register)** adds ~6 files on top of Option A:
- [PeopleSacraments.php](../Clergy/Controllers/PeopleSacraments.php) (all 6 endpoints switched to `resolveParishRegisterEditPath()`),
- [Routes.php](../Clergy/Config/Routes.php#L74-L79),
- [People.php](../Clergy/Controllers/People.php#L562) (load `$sacraments` & `$parish_affiliated_people` when `$can_edit_register`),
- [_sacraments_card.php](../Clergy/Views/People/_sacraments_card.php) & [_modals_sacraments.php](../Clergy/Views/People/_modals_sacraments.php),
- Sacramental dual-path route tests.

*(Note: `Members::edit`/`update` can remain `member.edit` for full demographic/PII editing, while `People::saveMembershipDetails()` can optionally be included in Option B if you also want clergy-in-charge to toggle `is_communicant`/`good_standing_override`—though `has_pledge` should be considered carefully for segregation of financial duties.)*

---

### 4. Estimated Cost in Time & Antigravity AI Credits

#### How Antigravity Quotas & AI Credits Apply
Per Antigravity’s billing model:
- On **Google AI Pro / Ultra** (personal) or **Team Standard / Team Premium** (Google Workspace), work consumes your **included baseline quota first**—**AI credits are only spent if you exceed baseline quota and have overages enabled** (or if you are on **Workspace PAYG / Google Cloud PAYG**, where all tokens bill directly at API pricing).
- Using **Orchestrator** (flagship planner such as Gemini 4 Neon + fast executor such as Gemini 4 Hydrogen, as used in `cea4c9df`) keeps token cost substantially lower than running a flagship model on every edit/test step.

#### Empirical Benchmarks From Your Own Repo
To avoid guesswork, estimates below are calibrated against three real sessions on `ekklesiaONLINE`:
- **[Episcopal Polity Analysis Onboarding Permissions](EPISCOPAL_POLITY_ONBOARDING_PERMISSIONS_REPORT_2026-12-21.md)** (`cea4c9df-4c72-4209-a893-9bb821bce9e0`, PRs #217 + #218): **70 files changed across 2 PRs (~5,830 insertions)**, **1,549 steps** across ~25h wall-clock (included a brand-new policy design, DB migration, InnoDB/SQLite concurrency throttle, email/MIME wrapping overhaul, and multiple automated PR review rounds).
- **PR #210 (`b139125`)** inside **Ordinary Account Behavior Bug** (`9b48822c-4958-47f6-b676-3e142da17d30`): **14 files changed (+1,740/-2 lines)**—very close to Option A’s scope.
- **Codebase Analysis Membership Status Permissions** (`bb9da4bd-dbbc-4f02-84db-3f947a0f2df5`): **60 steps, ~1.2 min**, read-only analysis.

#### Implementation Cost Estimates

| Option | Active Time (With Antigravity Orchestrator + CI/Review) | Equivalent Manual Dev Time | Est. Agent Workload (vs. `cea4c9df`) | Quota & AI Credits Cost Estimate |
| --- | --- | --- | --- | --- |
| **Option A** *(Scoped `parish.register.edit` for membership status + inline UI + backfill CLI + tests)* | **1.5 – 3 hours** *(~45–90 min coding/tests + 1–2 PR review rounds)* | 1 – 2 dev days | **~150 – 300 steps** *(~20–30% of `cea4c9df`)* | **Included-quota plans (Pro / Ultra / Team):** **0 AI credits** (fits within **1 rolling 5-hour Pro/Ultra window** or routine Team quota).<br>**PAYG / Overage rough API-equivalent:** **~\$4 – \$12** *(assuming Orchestrator with ~85–90% prompt cache hit rate; roughly 0.6M–1.5M uncached input, 5M–15M cached input, 80K–180K output tokens).* |
| **Option B** *(Option A + Sacramental Records CRUD & View under `parish.register.edit`)* | **2.5 – 4.5 hours** *(~1.5–2.5h coding/tests + 1–2 PR review rounds)* | 2 – 3 dev days | **~250 – 450 steps** *(~35–45% of `cea4c9df`)* | **Included-quota plans:** **0 AI credits** (fits in **1–2 rolling 5-hour Pro windows**, or `< 1` Ultra/Team window).<br>**PAYG / Overage rough API-equivalent:** **~\$7 – \$20** *(~1.5× Option A).* |
| **Option C** *(Literal report: opening `member.edit` + retrofitting guards on all `member.edit` & `MembersAffiliation` endpoints)* | **4 – 7 hours** *(high risk of PR review rework / security findings)* | 3 – 4 dev days | **~450 – 800 steps** *(~55–70% of `cea4c9df`)* | **Included-quota plans:** **0 AI credits** if paced across 2–3 Pro windows (risk of hitting 5h cap on Pro in one sitting).<br>**PAYG / Overage rough API-equivalent:** **~\$12 – \$30+**. |

> **Cost disclaimer:** Dollar/credit figures above are rough planning estimates based on token ratios observed in your prior sessions on this codebase—not an official billing quote. Actual consumption varies with prompt cache hit rates, model selection (e.g., Orchestrator vs. flagship-only vs. third-party models), and how many PR review/re-test loops (e.g., Devin review comments) occur.

---

### 5. Recommendation

1. **Adopt Option B** (or **Option A** first, followed by sacraments in a quick follow-up PR) using a dedicated `parish.register.edit` capability modeled directly on `registration.moderate` from [Episcopal Polity Analysis Onboarding Permissions](EPISCOPAL_POLITY_ONBOARDING_PERMISSIONS_REPORT_2026-12-21.md).
2. **Do not** grant coarse `member.edit` to `clergy` or create a `vicar` Shield group, and **do not** open `MembersAffiliation.php` (`attach-parish`/`detach-parish`) as a substitute for canonical `transferred` status transitions.
3. **Keep** the diocesan vacant-parish bootstrap path (`Diocese/Controllers/MembershipBootstrap.php`) exactly as-is; once Option A/B ships, installing a Vicar closes the diocesan fallback *and* immediately hands Parish Register stewardship to the Vicar—eliminating the solo-mission deadlock cleanly.

---

## Part II — Episcopal Church Finance Polity & Clergy Capability Mapping

In The Episcopal Church, the governing rule for clergy and money is a deliberate separation between **spiritual jurisdiction** (vested in the Rector / Priest-in-Charge / Vicar) and **temporalities & fiduciary controls** (vested in the Vestry and Treasurer)—reinforced by strict **segregation of duties** that protects both the parish *and* the clergy from conflicts of interest or financial liability.

---

### 1. What Episcopal Polity Actually Grants to Clergy in Finance

| Source | Canonical Rule | Practical Meaning for Software |
| --- | --- | --- |
| **Canon I.14.2–3** *(Parish Vestries)* | The **Vestry** is the legal agent for corporate property and temporalities; the **Rector presides** at Vestry meetings. | Clergy-in-charge participate in financial **oversight and governance** (reading reports, participating in budget discussions), but do **not** unilaterally own or alter the parish books. |
| **Canon I.6.1** *(Parochial Reports)* | Preparing and filing the annual Parochial Report (membership **and** financial statistics) is a **joint duty** of the Clergy-in-Charge and Vestry. | Clergy-in-charge need **read-only access** to aggregate financial statements and Parochial Report financial lines before signing. |
| **Canon I.7 & Manual of Business Methods (2023, Ch. II)** *(Internal Controls)* | Mandates **segregation of duties**: the person authorizing disbursements must not be the person counting cash, posting the ledger, or reconciling bank accounts. | Clergy should **not** record/edit/delete donations, post/modify operating expenses, edit the general ledger, close/reopen accounting periods, or reconcile bank statements. |
| **Canon III.9.6(b)(6) & Manual of Business Methods (Ch. V)** *(Alms / Clergy Discretionary Fund)* | **The one explicit canonical financial authority vested in clergy-in-charge:** loose Holy Communion offerings one Sunday a month (and offerings for the poor) are distributed for pious/charitable uses at the Rector/PIC/Vicar’s **sole pastoral discretion**. | Even here, the fund is **parish-owned under the parish EIN** and must be audited. Under the Manual’s recommended **Operating Ledger Method**, the **Treasurer** receives/deposits funds and cuts checks upon the **Rector’s written disbursement request**, keeping recipient identities confidential while maintaining a full audit trail. |

---

### 2. What Clergy Should (and Should Not) Be Granted in `ekklesiaONLINE`

Mapping that polity directly onto your existing `Finance/` routes ([Finance/Config/Routes.php](../Finance/Config/Routes.php)) and permissions ([AuthGroups.php](../app/Config/AuthGroups.php#L194-L206)):

#### A. Safe & Canonically Right to Grant to Clergy-in-Charge (Read-Only Oversight)
1. **Aggregate Financial Reports & Parochial Report Finance Lines (`/reports/*`) — *Already granted!***
   - `clergy` already holds `report.view`, `report.export`, and `report.parochial` ([AuthGroups.php](../app/Config/AuthGroups.php#L502-L505)), which already unlocks [Reports.php](../Finance/Controllers/Reports.php#L18-L60) (KPIs, Fund Breakdown, Trial Balance, Balance Sheet, Statement of Activities, and Parochial Report financial lines).
2. **Budget Read-Only (`budget.view`) — *Recommended small addition***
   - `budget.view` is already defined in [AuthGroups.php](../app/Config/AuthGroups.php#L204), though `/budgets` is currently gated on `finance.view` ([Routes.php](../Finance/Config/Routes.php#L31-L36)). Letting verified clergy-in-charge **view and export** budget-vs-actuals (`/budgets`, `/budgets/export-pdf`, `/budgets/export-csv`)—without `finance.manage` (`save`/`clone`)—directly supports Vestry leadership without exposing banking or ledger administration.
3. **Fund Balances Read-Only (especially Discretionary Fund balance) — *Optional / Safe***
   - Viewing parish fund names, restriction types, and current balances (read-only, no create/edit/lock/deactivate) lets a Rector/Vicar know what funds—especially their Discretionary Fund—are available before making pastoral commitments.

#### B. Canonically Special / Future Opt-In Workflows (Design Separately, Not via `finance.manage`)
1. **Clergy Discretionary Fund Disbursement Requests (Canon III.9.6(b)(6)):**
   - Your Chart of Accounts already includes `Clergy Discretionary Fund Offerings` and `Clergy Discretionary Benevolence Outlay` ([ChartOfAccountsSeeder.php](../app/Database/Seeds/ChartOfAccountsSeeder.php#L616), [L861](../app/Database/Seeds/ChartOfAccountsSeeder.php#L861)).
   - The cleanest canonical workflow is a dedicated **Discretionary Request** flow where the verified Rector/Vicar/PIC submits a disbursement request (amount, charitable category, sealed pastoral memo), and the **Treasurer (`finance`)** issues payment and posts the journal entry—preserving both **unconstrained pastoral discretion** and **segregation of duties**.
2. **Expense Pre-Approval (`expense.approve`) — *Opt-in Vestry Policy***
   - `expense.approve` already exists in [AuthGroups.php](../app/Config/AuthGroups.php#L203) (aligned with your Roadmap Priority 6 multi-step expense approval). In parishes that adopt dual approval, a Rector/Vicar may **approve** budgeted ministry/program invoices before the Treasurer pays them—while remaining blocked from creating/editing/deleting ledger entries or reconciling bank accounts. Because local parish bylaws differ, this works best as a **Vestry/parish opt-in delegation**, not an automatic office grant.
3. **Individual Donations & Pledges (`donation.view`, `annual_pledge.manage`) — *Keep OFF by Default***
   - In Episcopal pastoral practice, individual giving amounts are deliberately sensitive: many rectors explicitly choose **not** to see who gives what dollar amount so pastoral care stays completely impartial, while still needing to know aggregate stewardship totals and the boolean **“pledge on record”** (`has_pledge` / Communicant in Good Standing under Canon I.17.3).
   - **Recommendation:** Keep `donation.view` and `annual_pledge.manage` **off** for clergy by default (exposing only aggregate giving in `/reports` and the boolean standing/pledge indicator on member standing). If a specific parish wants its Rector to view individual pledges for stewardship follow-up, make read-only access an explicit local opt-in—never write access.

#### C. Must NEVER Be Granted to Clergy via Pastoral Office Grants
These belong strictly to the **Treasurer / `finance` role** (and Vestry-delegated financial officers) under Canon I.7 and the *Manual of Business Methods*:
- **Donations CRUD & Tax Receipts:** `donation.create`, `donation.edit`, `donation.delete` (and issuing/modifying IRS 501(c)(3) giving statements).
- **Expenses Ledger CRUD:** `expense.create`, `expense.edit`, `expense.delete`.
- **Full Financial Administration (`finance.manage`):**
  - Bank account management, statement imports, and **bank reconciliations** (`/banking/*`)
  - **Accounting period** closing/reopening (`/accounting-periods/*`)
  - **Fund** creation, locking, and deactivation (`/funds/*`)
  - **Budget** creation/editing/cloning (`/budgets/save`, `/budgets/clone`)
  - **Chart of Accounts** modifications (`/finance/chart-of-accounts/*`)
  - **General Ledger** manipulation (read-only `/journal-entries` isn’t needed by clergy either when `/reports/*` already gives financial statements)

---

### 3. Summary Recommendation for `ekklesiaONLINE`

| Capability | Grant to Verified Clergy-in-Charge? | Why |
| --- | --- | --- |
| **Parish Register** (`parish.register.edit`: membership status + sacraments) | **Yes — Office Grant** | Explicit canonical duty of Rector/PIC/Vicar (Canons I.17, III.9.6). |
| **Registration Moderation** (`registration.moderate`) | **Yes — Already Implemented** | Joint clergy/lay welcome without exposing `finance.*` or `parishadmin`. |
| **Financial Reports & Parochial Report** (`report.view`, `report.parochial`) | **Yes — Already Implemented** | Required for Canon I.6.1 certification and Vestry oversight (Canon I.14.3). |
| **Budget Read-Only** (`budget.view`) | **Yes — Recommended (Read-Only)** | Supports Vestry budget leadership without violating segregation of duties. |
| **Discretionary Fund Requests** *(future)* | **Yes — Request-Only (Operating Ledger Method)** | Honors Canon III.9.6(b)(6) while keeping Treasurer in charge of disbursement/reconciliation. |
| **Expense Approval** (`expense.approve`, *future*) | **Opt-In Only** | Useful in multi-step approval if parish bylaws designate the Rector as a co-approver. |
| **Individual Donations / Pledges** (`donation.view`, `annual_pledge.*`) | **No by Default** | Preserves pastoral impartiality; expose aggregates + `has_pledge` boolean instead. |
| **Accounting / Bookkeeping / Banking** (`donation.*`, `expense.*`, `finance.manage`) | **Never as a Clergy Office Grant** | Violates Canon I.7 and *Manual of Business Methods* segregation of duties. |

Keeping **Parish Register** (`parish.register.edit`) completely decoupled from **Finance** (`finance.*`, `donation.*`, `expense.*`) and **Technical Admin** (`parishadmin`) is therefore not just good software engineering—it is the exact shape of Episcopal Church polity.
