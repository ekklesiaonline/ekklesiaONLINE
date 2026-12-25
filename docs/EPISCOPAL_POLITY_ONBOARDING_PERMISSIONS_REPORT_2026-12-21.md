# Episcopal Polity Analysis: Onboarding & Registration Moderation Permissions (2026-12-21)

- **Date:** 2026-12-21
- **Source Session:** Episcopal Polity Analysis Onboarding Permissions (`cea4c9df-4c72-4209-a893-9bb821bce9e0`)
- **Implemented Canonical Policy:** [docs/REGISTRATION_MODERATION_AUTHORITY.md](REGISTRATION_MODERATION_AUTHORITY.md)

---

### Executive Summary

The statement under review gets **one architectural concern right** (separating software/IT account administration from pastoral authority), but **inverts Episcopal Church polity on two critical points**:

1. **Polity does *not* keep lay membership decisions out of clergy hands.** Under the *Constitution and Canons* (2024), maintaining the Parish Register and recording/transferring lay membership is explicitly the **canonical duty of the Rector or Priest-in-Charge**—not a lay-only preserve from which clergy are excluded.
2. **Making parish onboarding a *diocesan* opt-in delegation grant contradicts Episcopal polity for Rectors.** The Bishop does not delegate a Rector’s cure of souls or Parish Register custody; those vest *ex officio* upon election and institution. Treating parish newcomer onboarding as an opt-in diocesan delegation confuses a parish-level pastoral/operational responsibility with an episcopal prerogative.

At the same time, the *Manual of Business Methods in Church Affairs* (2023) supplies the **real** guardrail: user-account lifecycle controls (`ban`, `delete`, and especially **role assignment**) are IT/internal-control functions that must preserve **segregation of duties** and **never** let pastoral office grants spill into financial or full technical-admin (`parishadmin`/`finance`) authority.

---

### 1. Analysis Under the *Constitution and Canons* (2024)

#### A. Lay membership and the Parish Register belong canonically to the Clergy-in-Charge
The statement’s premise—that separating `pastoral.parish.manage` from `member.edit` exists *"to keep lay membership decisions out of clergy grants"*—runs counter to three national canons:

* **Canon III.9.6(a)(1) (*Of Rectors and Priests-in-Charge and Their Duties*):**
  > *"The control of the worship and the spiritual jurisdiction of the Parish are vested in the Rector, subject to the Rubrics of the Book of Common Prayer, the Canons of the Church, and the godly counsel of the Bishop. All other Clergy of the Parish, by whatever name they may be designated, are to be regarded as under the authority of the Rector."*
  
  Admission to baptism, preparation for confirmation/reception, and oversight of communicants sit squarely inside the Rector’s spiritual jurisdiction ("cure of souls").

* **Canon III.9.6(c) (*Parish Register*):**
  Mandates that the **Rector or Priest-in-Charge** record in the Parish Register all Baptisms, Confirmations, Marriages, and Burials, **and** maintain the list of all baptized members, communicants, confirmed persons, deceased persons, and persons received or removed by Letter of Transfer (designating active, inactive, and unknown-domicile persons).
  * The **Vestry** owns the register as corporate property (*"a suitable book provided by the Vestry"* that remains with the congregation at all times), and **Wardens** assume register duties **during a vacancy** when there is no Rector or Priest-in-Charge.

* **Canon I.17 (*Of Regulations Respecting the Laity*, as amended through the 81st General Convention, 2024, incl. Resolution 2024-A108):**
  * **Secs. 1–3:** Define Baptized Members (baptism recorded in this Church), Adult Members (16+ or confirmed/received), Communicants (3+ times in the preceding year), and Communicants in Good Standing.
  * **Sec. 4(a)–(c) (*Letters of Transfer*):** Explicitly names **"the Member of the Clergy in charge, or, if there be none, the Warden"** as the officer who issues, receives, and enters Letters of Transfer into the Parish Register—and under Sec. 4(c), specifically empowers **"the Member of the Clergy in charge"** to enter a member into the register on satisfactory evidence when a certificate cannot be obtained through no fault of the person.
  * **Sec. 5 (*Equal Access / Non-Discrimination*):** Guarantees that no one may be denied rights, status, or access to an equal place in the life, worship, governance, or employment of the Church on protected grounds. This limits *arbitrary gatekeeping* by **both** clergy and lay administrators.

* **Canon I.6.1 (*Parochial Reports*):**
  Preparing and filing the annual Parochial Report (membership + financial statistics) is a **joint duty** of the Rector/Member of the Clergy in charge and the lay leadership, requiring Vestry approval—not an exclusively lay domain.

* **Canon I.14.1–3 (*Of Parish Vestries*):**
  Defines the Vestry as *"agents and legal representatives of the Parish in all matters concerning its corporate property and the relations of the Parish to its Clergy"* (Sec. 2), with the Rector presiding over Vestry meetings (Sec. 3). Corporate voter eligibility (Sec. 1) is set by State and Diocesan law—typically combining the Rector’s Parish Register with financial giving of record (tracked by the Treasurer/Vestry)—not by excluding clergy from membership records.

#### B. Office-by-office differences under Canon III.9.3 & Diocesan Canons
The statement groups `rector/PIC/vicar` together. Polity treats them similarly on day-to-day pastoral/register duties, but their **source of authority** differs:

| Office in `OFFICE_PERMISSIONS` | Canonical Basis | Authority Over Onboarding / Register |
| --- | --- | --- |
| **Rector** | Canon III.9.3(a), III.9.6 | **Inherent by office** upon election and institution. Requiring a *diocesan* opt-in delegation for parish onboarding contradicts Canon III.9.6(a) & (c). |
| **Priest-in-Charge / Interim Rector** | Canon III.9.3(b), III.9.6 | Appointed by the Bishop after Vestry consultation during a vacancy; exercises the functional duties of a Rector (including Canon III.9.6(c) & I.17.4) unless limited by their Letter of Agreement. |
| **Vicar** (Mission) | Diocesan Canons + Canon I.17.4 | Serves a *Mission* where the **Bishop** is typically canonical Rector and a **Bishop’s Committee** governs with the Diocese. As "Member of the Clergy in charge," a Vicar handles routine register/newcomer onboarding in almost all dioceses, though exact scope is subject to diocesan canon and Bishop’s appointment. |
| **Cathedral Dean** | Diocesan Canons + Cathedral Bylaws | Chief pastoral officer of the cathedral congregation (Rector-equivalent for the cathedral cure). |
| **Assistants / Curates / Deacons / Regional Deans** | Canons III.9.3(c), III.9.6(a), III.7, Diocesan Canons | **Not** clergy-in-charge of a congregation. Assistants serve under the Rector; Deacons serve under the Bishop; Regional Deans have no parish-level onboarding authority over member parishes. Should **not** receive `registration.moderate` as an office grant. |

---

### 2. Analysis Under the *Manual of Business Methods in Church Affairs* (2023)

Grounded in **Title I, Canon 7** (*Of Business Methods in Church Affairs*), the 2023 Manual focuses on fiduciary stewardship, internal controls, and record-keeping—and clarifies what **should** actually stay separated:

1. **Chapter II (*Internal Controls — Segregation of Duties & Information Technology*):**
   * Requires that access to church computers, software, and sensitive databases be restricted to authorized users with individual credentials and audit trails.
   * Mandates **segregation of duties** across authorization, custody, record-keeping, and reconciliation so no single actor—including a Rector—has unchecked control over financial transactions, donor/pledge records, or administrative overrides.
   * **Implication for `registration.moderate`:** Giving clergy-in-charge onboarding moderation is compatible with the Manual **only if** it is strictly isolated from financial permissions (`finance.*`, `donation.*`, `expense.*`) and from technical role/privilege escalation (cannot assign `parishadmin`, `finance`, or admin groups during approval).
2. **Record Integrity & Retention (Manual Ch. II & Ch. VII / Archival Standards):**
   * Destructive actions (hard-deleting user records or stripping historical register entries) undermine permanent audit trails and canonical record preservation. Approving/welcoming a user is pastoral/administrative; **hard-deleting or permanently banning** accounts carries audit, data-retention, and canonical-discipline implications.

---

### 3. Additional Episcopal Polity Sources

* **Book of Common Prayer (1979):**
  * *A Celebration of a New Ministry* (pp. 559–567): Wardens present the **keys** to the new Rector/Vicar (*"receive these keys, and let the doors of this place be open to all people"*), symbolizing joint lay-clergy stewardship of welcome and access, alongside presentation of the Canons.
  * *Rubrics of the Holy Eucharist* (p. 409): Even in extreme pastoral discipline (repelling a notorious offender from Communion), a priest must report the action to the Bishop within **14 days** and follow episcopal direction. A software `ban` button must never function as an unaudited unilateral ecclesiastical exclusion.
* **White & Dykman (*Annotated Constitution and Canons*):**
  * Longstanding canonical commentary distinguishes **spiritual jurisdiction and Parish Register custody** (Rector) from **temporalities and corporate property** (Vestry). Neither body holds unilateral absolute control; Episcopal polity is explicitly **shared governance** (*Rector + Vestry*), with Wardens stepping into register duties during vacancies.
* **Episcopal Church Foundation (*Vestry Resource Guide*):**
  * Treats parish office administration (including who handles day-to-day directory/database updates—the Rector directly in a small parish vs. a Parish Administrator/Secretary supervised by the Rector in a larger parish) as a **local parish operational arrangement between Rector and Vestry**, not a diocesan-level delegation from the Bishop.

---

### 4. What `ekklesiaONLINE` Actually Does Today (Critical Context)

Inspecting the actual codebase reveals a major mismatch between what the statement assumes `registration.moderate` does and what the code actually does:

1. **Registration approval does *not* confer canonical membership.**
   In [RegistrationApprovalService.php](../app/Services/RegistrationApprovalService.php#L254-L280), `performApprove()` explicitly comments:
   > *"Approval affiliates the person but does not confer canonical membership: the parish promotes visitor -> member once sacramental/standing requirements are verified."*
   
   Approval activates the user’s portal login (pinned to `requested_role`, i.e., `member` portal user in [RegistrationRequests.php](../Diocese/Controllers/RegistrationRequests.php#L34-L38)) and creates a `parish_affiliation` with `membership_status = 'visitor'`.
2. **Clergy *already* hold canonical visitor-to-member promotion, yet are locked out of initial newcomer approval.**
   * In [AuthGroups.php](../app/Config/AuthGroups.php#L448-L483) and [Clergy/Config/Routes.php](../Clergy/Config/Routes.php#L132-L135), the `clergy` group already holds `visitor.create`, `visitor.edit` (which gates `POST /visitors/promote/{id}`—actual visitor-to-member promotion), `standing.refresh`, and `governance.report.finalize_clergy`.
   * Meanwhile, [RegistrationRequests.php](../Diocese/Controllers/RegistrationRequests.php#L206-L239) hard-gates all registration moderation on `$user->inGroup('parishadmin')` (and `permission:member.edit`), and [Clergy/Config/Routes.php](../Clergy/Config/Routes.php#L71-L76) even gates `people/sacrament/*` on `permission:member.edit`.
   * Result: An installed Rector/PIC/Vicar who is *not* also given the `parishadmin` technical/financial-admin group cannot approve a newcomer’s self-registration into `visitor` status—forcing small parishes (where the Rector *is* the only staff member) to grant `parishadmin`, which **breaks** the *Manual of Business Methods* segregation of duties by also giving them `finance.*` and `parish.admin.*`!
3. **Why the codebase actually splits `pastoral.parish.manage` from `parishadmin`:**
   Per [ROLE_MENU_PERMISSION_POLICY.md](ROLE_MENU_PERMISSION_POLICY.md#L48-L65) and [ClergyReviewService.php](../app/Services/ClergyReviewService.php#L23-L35), the split is the **Four-Axis Authorization Model**—separating *ecclesial office* from *technical admin tier* (`parishadmin` = `finance.*`, `settings.manage`, `parish.admin.*`, `AdminHierarchyGuard` rank 1), **not** separating clergy from lay membership/welcome.

---

### 5. Polity Verdict & Architectural Recommendation

| Option | Polity Alignment | Operational & Internal-Control Fit |
| --- | --- | --- |
| **1. Keep restricted to `parishadmin` only** | **Weak.** Forces solo/small-parish Rectors/PICs/Vicars to take `parishadmin` (bundling `finance.*` and IT admin) just to welcome newcomers—violating *Manual of Business Methods* Ch. II segregation of duties. | Poor for small parishes and missions. |
| **2. Opt-in *diocesan* delegation grant (`grant_type='delegation'`)** | **Misaligned for Rectors.** Treats a Rector’s canonical parish welcome/register duty (Canon III.9.6, I.17.4) as an episcopal prerogative the Bishop must selectively grant. Creates unnecessary diocesan bureaucracy over parish operations. | Only makes polity sense as a *restriction* mechanism for special Mission/Vicar or transitional PIC Letters of Agreement. |
| **3. Include scoped `registration.moderate` in the *pastor-in-charge* `OFFICE_PERMISSIONS` set — with guardrails (Recommended)** | **Strongest.** Matches Canon III.9.6(a)/(c), Canon I.17.4, and BCP shared ministry while keeping `parishadmin` active for lay administrators and vacancies. | Eliminates pressure to over-privilege clergy with `parishadmin` while preserving `Manual of Business Methods` financial/IT boundaries. |

#### Recommended Design & Guardrails
If you add `registration.moderate` to `ClergyReviewService::OFFICE_PERMISSIONS` for the five pastor-in-charge offices (`rector`, `priest_in_charge`, `interim_rector`, `vicar`, `cathedral_dean`):

1. **Dual-path authorization (never clergy-exclusive):** Allow **either** an active `parishadmin` (non-`provinceadmin`) for that parish **or** a four-axis-verified clergy-in-charge holding an active parish-scoped `registration.moderate` grant. This satisfies Canon III.9.6(c) / I.17.4 during vacancies (Wardens/lay admins) and honors Rector + Vestry delegation to a lay Parish Administrator.
2. **Enforce strict role-pinning on approval (*Manual of Business Methods* Ch. II):** Clergy moderating a registration must only be able to approve self-registrations into the base `member` portal-user Shield group (which sets `parish_affiliation.membership_status = 'visitor'`). They must **never** be able to assign `parishadmin`, `finance`, or elevated groups through onboarding.
3. **Separate non-destructive onboarding from destructive account actions:**
   * **Safe in `registration.moderate` (office grant):** `approve` (creates `visitor` affiliation + base portal access), `dismiss` (rejects un-onboarded/spam signup), and `escalate` (flags for diocesan review).
   * **Keep gated more strictly (or require reason + audit + `parishadmin`):** `delete` (hard account deletion—keep `member.delete` / `parishadmin`) and `ban` (account lockout—log mandatory reason and ensure it cannot be mistaken for canonical discipline under Canon I.17.5 / BCP p. 409).
4. **Do not extend to non-in-charge clergy:** Keep `regional_dean`, `deanery_dean`, assistant clergy, and deacons excluded from `registration.moderate`.
5. **Respect diocesan variation for Missions/PICs without inverting Rector polity:** Because `clergy_access_grant` rows are already individually revocable per office/grant, a diocese whose local canons restrict a particular Mission Vicar or transitional PIC can revoke that specific grant—rather than making every Rector in the Church beg the Bishop for an opt-in delegation to welcome newcomers.
