# Registration Moderation Authority Policy

**Status:** Canonical Policy (Implemented)  
**Scope:** Parish portal registration intake (`user_registration_requests`), dual-path moderation (`parishadmin` + `registration.moderate`), diocesan oversight, provincial exclusion, PII minimization, and internal controls.

---

## 1. Canonical & Polity Baseline

This policy aligns `ekklesiaONLINE` with the *Constitution and Canons of The Episcopal Church* (2024), the *Manual of Business Methods in Church Affairs* (2023), and the *Book of Common Prayer* (1979):

| Source | Provision | Governance & Software Implication |
| --- | --- | --- |
| **Canon I.6.1** | *Parochial Reports* | Preparing and filing the annual Parochial Report (membership and financial statistics) is the **joint duty** of the Rector or Member of the Clergy in charge and the lay leadership, requiring Vestry approval. Lay membership tracking is never a lay-only preserve from which clergy-in-charge are excluded. |
| **Canon I.7 & Manual of Business Methods in Church Affairs (2023, Ch. II & Ch. VII)** | *Business Methods & Internal Controls* | Requires **segregation of duties**, restricted IT/system access with individual credentials, audit trails, and record preservation. Separating `registration.moderate` from `parishadmin` (which bundles `finance.*`, `donation.*`, `expense.*`, and `parish.admin.*`) ensures solo or small-parish clergy are never forced into financial or technical-admin groups merely to welcome newcomers. |
| **Canon I.9.2** | *Of Provinces* | Provinces exist for interdiocesan collaboration and regional advocacy. Provinces hold **no** parish governance, membership-intake, or registration-moderation authority. |
| **Canons I.13–I.14** | *Parishes, Congregations & Vestries* | Every congregation belongs to its diocese (I.13). The Vestry serves as legal agent and representative for corporate property/temporalities and relations with clergy, with the Rector presiding (I.14.1–3). Delegating day-to-day portal/directory administration to a lay Parish Administrator is a local Rector + Vestry arrangement (`parishadmin`), not an episcopal delegation. |
| **Canon I.17 (2024, incl. Res. 2024-A108 & Sec. 5)** | *Regulations Respecting the Laity* | Defines Baptized Members, Adult Members (16+ or confirmed/received), Communicants, and Communicants in Good Standing (Secs. 1–3). **Sec. 4** explicitly designates *"the Member of the Clergy in charge, or, if there be none, the Warden"* to issue, receive, and record Letters of Transfer in the Parish Register. **Sec. 5** prohibits arbitrary exclusion from the life, worship, or governance of the Church. |
| **Canon III.9.3 & III.9.6** | *Appointment & Duties of Priests* | Spiritual jurisdiction, worship, and custody of the **Parish Register** vest inherently in the Rector or Priest-in-Charge (III.9.6(a), (c)); Wardens assume register custody during a vacancy. Assistant clergy/curates serve under the Rector (III.9.3(c), III.9.6(a)); deacons serve under the Bishop (Canon III.7); Vicars serve Missions under diocesan canon and episcopal appointment. |
| **Canon III.12.3** | *Of Bishops* | The Bishop Diocesan visits each congregation at least triennially to examine its records and registers. The Diocese exercises **oversight** over parish health and backlogs—not day-to-day parish intake mutation. |
| **Book of Common Prayer (1979)** | *Celebration of a New Ministry* (pp. 559–567) & *Holy Eucharist* rubrics (p. 409) | Wardens present the **Keys** alongside the **Canons**, symbolizing shared lay-clergy stewardship of welcome. Even under extreme pastoral discipline (p. 409), unilateral exclusion is bounded by episcopal review within 14 days; therefore, a software `ban` action is strictly a portal-account control requiring a mandatory audited reason and never substitutes for canonical discipline. |

---

## 2. Visitor vs. Canonical Membership Boundary

Approving a registration request in `RegistrationApprovalService::performApprove()` **does not confer canonical membership**:

1. **Portal Account & Group:** Approval activates the user account and assigns the request's `requested_role` (for self-registrations, the base `member` portal-user Shield group; clergy-path approvals are strictly restricted to `member`).
2. **Parish Affiliation:** Approval creates a `parish_affiliation` row with `membership_status = 'visitor'` — keeping the person out of canonical member counts until sacramental and standing facts (baptism, confirmation/reception, or Letter of Transfer) are verified and recorded via `/visitors/promote/{personId}` or the People directory.

---

## 3. Pre-Change Implementation Audit (Gaps Remediated)

An audit of the pre-change codebase identified five structural gaps:

1. **Single-Path Admin Gate:** Registration moderation was gated solely on `inGroup('parishadmin') && can('member.edit')` in `Diocese/Controllers/RegistrationRequests.php`, `Clergy/Config/Routes.php`, `Clergy/Controllers/People.php`, `Parish/Controllers/Dashboard.php`, and `BaseController.php`. Installed Rectors/PICs/Vicars without `parishadmin` were locked out of newcomer intake, creating pressure to over-privilege clergy with `parishadmin` (and `finance.*`).
2. **Misleading `escalate` Semantics:** The `escalate` action left requests in `pending_review` inside the parish queue without moving them to a diocesan queue (since diocesan admins cannot moderate parish registrations) and did not notify diocesan admins.
3. **Excessive PII Exposure & Missing Clergy Alerts:** `RegistrationNotificationService::parishAdminRecipients()` sent applicant name/email PII to `dioceseadmin` and `provinceadmin` on every signup while omitting clergy-in-charge; `Diocese/Controllers/Dashboard.php` and `Diocese/Views/Dashboard/diocese.php` displayed applicant names and emails instead of aggregate parish counts.
4. **Missions & Vicars Untreated:** `vicar` was excluded from registration moderation even though Vicars serve as Member of the Clergy in charge in Mission congregations under Canon I.17.4.
5. **Unreasoned Bans & Stale Documentation:** `ban()` did not require a mandatory reason, and `docs/USER_MANUAL*.md` §6 inaccurately described a *"Diocesan Registration Moderation Workflow"*.

---

## 4. Adopted Dual-Path Authority Matrix

Parish registration moderation uses a **dual-path gate** (`BaseController::resolveRegistrationModerationPath()`):
- **Admin path (`via = 'admin'`):** Active `parishadmin` holding `registration.moderate` (excluding any account that also holds `provinceadmin`). Models Vestry/Rector lay delegation and Warden/lay-admin continuity during a parish vacancy (Canon III.9.6(c), I.17.4).
- **Office path (`via = 'office'`):** Four-axis-verified clergy-in-charge holding a live, parish-scoped `registration.moderate` grant in `clergy_access_grant` (`OFFICE_PERMISSIONS`), plus the `clergy` portal-compatibility group (`member.view` for `/members/*` and `/people/*` navigation; never ordination proof).
- **Diocesan variation:** No `clergy_access_grant` delegation path is defined for `registration.moderate` (local lay delegation uses `parishadmin`). Individual `registration.moderate` grants on `vicar` or transitional `priest_in_charge` offices remain revocable per diocesan policy, and backfill (`php spark clergy:provision-registration-moderate`) never re-grants a revoked row.
- **Rank protection & self-approval prohibition:** `AdminHierarchyGuard` prevents rank-0 clergy actors from mutating `parishadmin` (rank 1) or elevated admin accounts (ranks 2–4). Non-top-tier accounts (`parishadmin`, `clergy`, `member`) are also blocked in `RegistrationApprovalService::approve()` from approving their own `pending_review` registration request.
- **Vacant-parish triage & operator conversion:** When a parish has neither an active `parishadmin` nor an active pastoral incumbent, `/diocese/parishes/{id}/membership-bootstrap` surfaces a count-only notice of pending registration requests (zero PII) and links to the Primary Diocesan Admin's `/diocese/parish-admins` invitation/conversion flow or `/diocese/clergy/create`. Converting an existing pending applicant into a `parishadmin` or `clergy` account reconciles their open registration request under diocesan actor provenance (`actor_path=diocese_conversion`).

| Actor / Office | Authority Source (Four-Axis) | Approve | Dismiss | Request Diocesan Consultation | Ban (Reason Required) | Hard Delete | Notifications & Dashboard |
| --- | --- | --- | --- | --- | --- | --- | --- |
| **Rector** (`rector`) | `OFFICE_PERMISSIONS` + verified `priest` + standing + parish scope | `member` role only (`visitor` affiliation) | Yes | Yes | Yes (mandatory reason) | **No** | Parish pending alerts + `/people` + `/clergy/dashboard` + sidebar badge |
| **Priest-in-Charge** (`priest_in_charge`) | `OFFICE_PERMISSIONS` + verified `priest` + standing + parish scope | `member` role only (`visitor` affiliation) | Yes | Yes | Yes (mandatory reason) | **No** | Parish pending alerts + `/people` + `/clergy/dashboard` + sidebar badge |
| **Interim Rector** (`interim_rector`) | `OFFICE_PERMISSIONS` + verified `priest` + standing + parish scope | `member` role only (`visitor` affiliation) | Yes | Yes | Yes (mandatory reason) | **No** | Parish pending alerts + `/people` + `/clergy/dashboard` + sidebar badge |
| **Vicar** (`vicar`, Mission) | `OFFICE_PERMISSIONS` + verified `priest` + standing + parish scope (individually revocable) | `member` role only (`visitor` affiliation) | Yes | Yes | Yes (mandatory reason) | **No** | Parish pending alerts + `/people` + `/clergy/dashboard` + sidebar badge |
| **Cathedral Dean** (`cathedral_dean`, `pastoral_in_charge = 1`) | `OFFICE_PERMISSIONS` + `congregation_type = 'cathedral'` + `pastoral_in_charge = 1` + verified `priest` + standing | `member` role only (`visitor` affiliation) | Yes | Yes | Yes (mandatory reason) | **No** | Parish pending alerts + `/people` + `/clergy/dashboard` + sidebar badge |
| **Cathedral Dean** (`pastoral_in_charge = 0`) | Denied by `ClergyAuthorizationService::verifiedOffice()` | **No** | **No** | **No** | **No** | **No** | None |
| **Assistant Clergy / Curate / Deacon** | Not in `OFFICE_PERMISSIONS` / `POLICY` | **No** | **No** | **No** | **No** | **No** | None |
| **Regional / Deanery Dean** (`regional_dean`, `deanery_dean`) | Deanery coordination only (`deanery.view`, `deanery.coordinate`, `pastoral.parish.view`) | **No** | **No** | **No** | **No** | **No** | None |
| **Parish Admin** (`parishadmin`, non-`provinceadmin`) | Shield `parishadmin` + `registration.moderate` (`member.delete` for hard delete) | Yes (`requested_role` in `ALLOWED_ROLES` → `visitor`) | Yes | Yes | Yes (mandatory reason) | **Yes** (`member.delete`) | Parish pending alerts + `/people` + `/parish/dashboard` + sidebar badge |
| **Diocesan Admin** (`dioceseadmin`) | Diocese oversight only (unless separately holding parish `parishadmin` or verified office) | **No** | **No** | Receives advisory consults | **No** | **No** | Count-only backlog table on `/diocese/dashboard`; count-only alert if parish has 0 moderators |
| **Province Admin** (`provinceadmin`, incl. dual `parishadmin + provinceadmin`) | Hard read-only block | **No** | **No** | **No** | **No** | **No** | **None** (no PII, no counts, no emails) |
| **System Admin** (`systemadmin`) | Platform administration (no parish queue moderation unless also holding parish scope) | **No** | **No** | **No** | **No** | **No** | None |

---

## 5. PII Minimization & Notification Rules

1. **Parish Pending-Review Notifications (`RegistrationNotificationService::parishAdminRecipients()`):**
   - Dispatched only to active (`users.active = 1`) parish-scoped `parishadmin` users (excluding `provinceadmin`) **and** active clergy holding a live, verified `registration.moderate` office grant for that parish (`ClergyAuthorizationService::officeEligible()`).
   - Never sent to `dioceseadmin` or `provinceadmin`.
2. **Diocesan Oversight (`diocesanOversightRecipients()` + `notifyDiocesanOversight()`):**
   - **Dashboard (`Diocese/Controllers/Dashboard.php` + `Diocese/Views/Dashboard/diocese.php`):** Displays only `parish_name`, `pending_count`, and `oldest_submitted_at` via `UserRegistrationRequestModel::countPendingByParishGrouped()` — zero applicant names, emails, or phone numbers.
   - **Email Trigger:** Sent to active `dioceseadmin` users **only when a parish has zero local moderators** (`parishAdminRecipients()` returns `[]`, e.g., vacant parish with no active `parishadmin`), containing parish name and pending count with **zero applicant PII**.
   - **Anti-Flood Throttle:** Oversight alerts are signup-triggered (untrusted input), so delivery is capped at **one email batch per parish per 6-hour window** (`RegistrationNotificationService::OVERSIGHT_THROTTLE_SECONDS`); suppressed batches are logged at debug level. A scripted registration wave cannot flood diocesan inboxes, while the first alert in each window always goes out. Slots are claimed through `RegistrationNotificationThrottle`, an atomic database counter (single-statement InnoDB upsert) — cache-layer read-modify-write cannot serialize concurrent signups, and the stable per-parish row is overwritten each window so no expired state accumulates. Acquisition is fail-open: a throttle-store failure never blocks legitimate delivery.
3. **Diocesan Consultation (`escalate` → "Request diocesan consultation"):**
   - Explicit moderator-initiated action; the request **remains in `pending_review` in the parish queue**.
   - Dispatches an advisory consultation email to active `dioceseadmin` users containing the parish name, requester name(s), and the moderator's consultation note.
   - **Hourly Safety Cap:** Although consultations are moderator-initiated, delivery is capped at **10 email batches per parish per hour** (`RegistrationNotificationService::CONSULTATION_CAP_PER_HOUR`) as a guard against scripted abuse or accidental resend loops. A suppressed batch returns zero deliveries, so the moderator sees the accurate "consultation recorded but email not delivered" warning rather than a false success.
4. **Provincial Exclusion:** `provinceadmin` receives zero registration notifications, zero backlog counts, and zero applicant PII.

---

## 6. Audit & Redaction Contract

- **No Freeform PII/Notes in Audit Details:** Freeform `ban_reason` and consultation notes are stored on `user_registration_requests.review_notes` (max 1,000 characters) and **never** written into `parish_role_audit_log.details`.
- **Actor-Authority Provenance:** Every moderation audit row carries a fixed-vocabulary suffix recording *how* the actor was authorized: `actor_path=admin` (parishadmin path) or `actor_path=office` plus `source_position_id=<id>` (the verified office backing the grant). This preserves the canonical accountability chain — which office, not just which user, performed the act — without any freeform content.
- **Consultation Delivery Evidence:** Single-request consultations write `registration_consultation_notification_sent` inside the service; bulk consultations mirror that granularity with one audit row per consulted request when at least one diocesan recipient was delivered.
- **Canonical Audit Actions (`parish_role_audit_log.action`):**
  - `registration_approved`
  - `registration_dismissed`
  - `registration_banned`
  - `registration_consultation_requested` (historical `registration_escalated` rows remain valid)
  - `registration_deleted`

### Rollout & Verification Commands

Run in this order during deployment or environment setup:

1. `php spark db:seed PermissionRoleSyncSeeder` — syncs `registration.moderate` to `parishadmin` (`auth_permissions_users` + `permission_role_sync_managed`).
2. `php spark clergy:provision-registration-moderate` — dry-run inspection of eligible existing approved parish clergy offices.
3. `php spark clergy:provision-registration-moderate --apply [--actor <user-id>]` — provisions missing `registration.moderate` office grants in a **single atomic batch transaction** (retaining original office dates/provenance; never revives revoked grants). On any failure, the entire batch rolls back so zero partial grants are committed and the command exits with `EXIT_ERROR`. After commit, `AuditService` records one `clergy.access_grant.backfill` event per provisioned grant (capturing `office_approved_by_id` separately from the backfill operator `--actor` / `user_id` and `provisioning_source`) plus one `clergy.registration_moderate.backfill` batch summary; dry-runs, no-ops, and rolled-back runs emit zero audit records.
4. `php spark clergy:reconcile-grants` — dry-run parity check confirming `stale_sources = 0` for newly provisioned grants.

---

## 7. Canonical References

- [docs/ROLE_MENU_PERMISSION_POLICY.md](ROLE_MENU_PERMISSION_POLICY.md)
- [docs/ORDINARY_AUTHORIZATION.md](ORDINARY_AUTHORIZATION.md)
- [docs/DEANERY_AUTHORIZATION.md](DEANERY_AUTHORIZATION.md)
- [docs/VISITOR_LIFECYCLE.md](VISITOR_LIFECYCLE.md)
- [docs/API_AJAX_ERROR_CONTRACT.md](API_AJAX_ERROR_CONTRACT.md)
- [docs/DOCUMENTATION_CANONICAL.md](DOCUMENTATION_CANONICAL.md)
- *Constitution and Canons of The Episcopal Church* (2024) — Canons I.6.1, I.7, I.9.2, I.13, I.14, I.17, III.7, III.9.3, III.9.6, III.12.3
- *Manual of Business Methods in Church Affairs* (2023) — Chapters II & VII
- *Book of Common Prayer* (1979) — pp. 409, 559–567
