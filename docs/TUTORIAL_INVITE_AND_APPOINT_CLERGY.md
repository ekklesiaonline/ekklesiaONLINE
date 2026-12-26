# Tutorial: Inviting, Verifying, and Appointing Diocesan Clergy

> **Audience:** Diocesan Administrators (`dioceseadmin` with `clergy.manage`), the installed Diocesan Ordinary (`diocesan_bishop`), and Ordinary-delegated reviewers (`clergy.ordination.verify` / `clergy.appointment.manage`).
> **Applies to:** Inviting a cleric into ekklesiaONLINE, verifying their ordination and canonical standing, and appointing them to their first (or subsequent) parish, deanery, or diocesan office.
> **Prerequisite:** Canonical verification and office approvals require an **installed Diocesan Ordinary**. If your diocese does not yet have one, a System Administrator must first complete [`TUTORIAL_INSTALL_FIRST_ORDINARY.md`](TUTORIAL_INSTALL_FIRST_ORDINARY.md).

---

## Workflow Overview

```mermaid
flowchart LR
    A["1. Diocesan Admin<br/>Invite Clergy<br/>/diocese/clergy/create"] --> B["2. Cleric<br/>Accept Link, Set Password<br/>&amp; Complete Profile"]
    B --> C["3. Ordinary / Delegate<br/>Verify Ordination<br/>/diocese/clergy/{id}"]
    C --> D["4. Ordinary / Delegate<br/>Record Standing<br/>/diocese/clergy/{id}"]
    D --> E["5. Ordinary / Delegate<br/>Appoint to Office<br/>/diocese/clergy/{id}"]
    E --> F["6. Ordinary / Delegate<br/>Approve Office<br/>(grants provisioned)"]
```

---

## Who Is Needed?

| Role | Needed? | Who / What It Does |
| --- | --- | --- |
| **Diocesan Admin** (`dioceseadmin` + `clergy.manage`) | **Yes — account intake** | Creates clergy accounts (`/diocese/clergy/create`), resends invitations, edits identity fields (name), and disables/enables portal access. Can invite clergy even while the see is vacant. |
| **Installed Diocesan Ordinary** (`diocesan_bishop`) or **Ordinary-Issued Delegate** | **Yes — canonical verification & appointment** | The **only** authority allowed to verify ordinations (`clergy.ordination.verify`), record canonical standing (`clergy.ordination.verify`), and stage/approve/revoke parish, deanery, or diocesan clergy offices (`clergy.appointment.manage`). |
| **Cleric** (`clergy` group) | **Yes — onboarding** | Clicks the invitation email link, sets a strong password, and completes their profile. Until appointed and approved, the cleric sees **Awaiting Parish Appointment** and cannot self-join a parish. |
| **System Admin** (`systemadmin`) | **Only if the see is vacant** | Bootstraps the diocese's first Ordinary (`TUTORIAL_INSTALL_FIRST_ORDINARY.md`). System Admins do **not** verify ordinations or appoint parish clergy directly. |

---

## Who Can Create the First Clergy for Any Parish?

1. **Account creation (invitation):** Any **Diocesan Admin** of that parish's diocese (`clergy.manage`) creates the cleric's account at `/diocese/clergy/create`. Parish admins cannot create clergy accounts.
2. **First parish appointment (e.g., Rector, Priest-in-Charge, Vicar):** Only the **installed Diocesan Ordinary** for that diocese — or a **delegate** holding an active Ordinary-issued `clergy.appointment.manage` delegation — can appoint and approve the parish's first clergy office.
3. **If no Ordinary is installed yet:** A **System Admin** must first install the Diocesan Ordinary via `/system/diocesan-ordinaries` (`TUTORIAL_INSTALL_FIRST_ORDINARY.md`). Once installed, the Ordinary can act directly or delegate `clergy.ordination.verify` / `clergy.appointment.manage` to diocesan staff.

---

## When the See Is Vacant (No Ordinary Installed)

If a diocese has no active, verified, approved `diocesan_bishop`:

- **Diocesan Dashboard (`/diocese/dashboard`):** Displays a red **No Diocesan Ordinary is installed** alert inside the **Clergy Awaiting Action** card (even when all attention counters are zero).
- **Clergy Directory (`/diocese/clergy`) and Clergy Dossier (`/diocese/clergy/{id}`):** Displays a red **No Diocesan Ordinary is installed** alert. All Ordinary-gated work queues and canonical action buttons (**Verify**, **Record Standing**, **Appoint to Office**, **Approve**, **Revoke**, **Issue Delegation**) are hidden/unavailable until an Ordinary is installed.
- **What still works while vacant:** Diocesan Admins can still click **Invite Clergy** (`/diocese/clergy/create`), edit clergy names, resend invitations, and disable/enable portal access so accounts are ready the moment the Ordinary is installed.

---

## Eligibility Checklist (Four-Axis Verification)

Before an office approval provisions parish/deanery/diocesan capabilities (`ClergyAuthorizationService`), all four axes must be satisfied:

1. **Active portal account:** `users.active = 1`, an `email_password` row in `auth_identities`, and `profile.portal_access = 'enabled'` (the cleric completed password setup).
2. **Verified ordination:** A `verified` row in `clergy_ordination` for the order required by the office (`priest` for `rector`, `priest_in_charge`, `interim_rector`, `vicar`, `cathedral_dean`, `regional_dean`, `deanery_dean`; `bishop` for `coadjutor_bishop`, `suffragan_bishop`, `assisting_bishop`).
3. **Current positive canonical standing:** An active `resident` or `licensed` row in `clergy_canonical_status` for this diocese, with no active system-wide `suspended`/`inhibited` status and no active diocese-local `transferred`/`retired` status.
4. **Approved, in-date office in exact scope:** An active, approved, unrevoked `leadership_position` whose `started_at`/`ended_at` window covers today and whose target parish/deanery belongs to this diocese.

---

## Step-by-Step Walkthrough

### Step 1 — Invite the Cleric (Diocesan Admin)

1. Sign in as a **Diocesan Admin** (or the installed Ordinary).
2. Open **Clergy** (`/diocese/clergy`) and click **Invite Clergy** (`/diocese/clergy/create`).
3. Enter **First Name**, **Middle Name** (optional), **Last Name**, and **Email**.
4. Choose the **Expected Order** (`deacon`, `priest`, or `bishop`) that the Ordinary is expected to verify. This only stages review work and pre-fills the verification form; it is not proof of ordination.
   - If the cleric already exists in this diocese's canonical registry without a portal login, optionally pick them in **Link to existing person**.
5. Submit the form.

ekklesiaONLINE creates the user in the `clergy` group with `profile.diocese_id` set to your diocese, `portal_access = 'invited'`, `force_reset = 1`, and sends a single-use magic-link invitation valid for at least **48 hours**. It also creates an evidence-less `pending` ordination-review row for the selected expected order, causing the cleric to appear in the **Ordinations to Verify** work queue.

---

### Step 2 — Cleric Accepts the Invitation & Completes Profile (Cleric)

1. The cleric clicks the invitation link in their email.
   - Prefetch/HEAD security scanners are ignored so email gateways do not consume the token prematurely.
2. On **Set Your Password** (`/auth/set-password`), the cleric creates a password (12+ chars, upper/lower/digit/special; show/hide toggles are available on both fields).
3. On first sign-in, the cleric completes their profile.
4. After onboarding, the cleric's portal shows **Awaiting Parish Appointment**. The **Join a Parish** action is hidden and blocked server-side until a diocesan appointment is approved.

---

### Step 3 — Verify Ordination (Ordinary or `clergy.ordination.verify` Delegate)

1. Open **Clergy** (`/diocese/clergy`) and click **Actions → View** for the cleric (`/diocese/clergy/{id}`), or click **Verify** in the **Unverified Ordinations** work queue.
2. In the **Ordination Summary** card, click **Verify**.
3. Choose the **Order** being verified (`deacon`, `priest`, or `bishop`). When the row came from the invitation workflow, the expected order is already selected.
   - **Strict sequence rules:** a `priest` ordination cannot be verified until the person already has a `verified` deacon ordination, and the priest ordination date must be later than the deacon ordination date. A `bishop` ordination cannot be verified until the person already has a `verified` priest ordination, and the bishop ordination date must be later than the priest ordination date. For a new priest, first select **Deacon** and verify the diaconate, then reopen verification and verify the priesthood.
   - **Deacon Track** appears and is required only for `deacon`; it is cleared and disabled for `priest` and `bishop`.
   - **Ordained On** and **Evidence Reference** are required. Use a retrievable citation such as a diocesan register volume/page, certificate, or file reference.
   - The **Verify** button remains disabled until the required fields for the selected order are complete.
4. Submit. The pending expectation is updated in place to `verification_status = 'verified'`; if no expectation exists, a verified row is inserted.

**Completing a legacy missing date:** If an older verified ordination has no `ordained_on` date and therefore blocks the next order, open the cleric's dossier and use **Add missing date** beside that ordination. This authorized action requires a date and evidence reference, preserves the original verification evidence/verifier, checks the strict chronological sequence, stores the completion citation separately on the ordination record, and writes an audit event referencing that record.

**Dismissing a wrong expectation:** If intake selected the wrong expected order (for example `priest` for a vocational deacon), first verify the correct order, then click **Dismiss** beside the wrong expectation in the **Ordinations to Verify** queue. Dismissal is explicit and requires an allowlisted reason code; it permanently removes only the evidence-less pending expectation — verified ordinations are never touched — and the reviewer, reason, order, and person are preserved in the audit log. The order itself is not blocked: a genuine later verification of the same order simply creates a fresh record once its prerequisites are satisfied.

---

### Step 4 — Record Canonical Standing (Ordinary or `clergy.ordination.verify` Delegate)

1. On `/diocese/clergy/{id}`, in the **Canonical Standing** card, click **Record Standing**.
2. Select **Status** (`resident` or `licensed` for active ministry in this diocese), **Effective From**, optional **Effective To**, and **Evidence Reference** (e.g., Letters Dimissory or License number).
3. Submit.

---

### Step 5 — Stage the Office Appointment (Ordinary or `clergy.appointment.manage` Delegate)

1. On `/diocese/clergy/{id}`, in the **Office History** card, click **Appoint to Office**.
   - This button's submit action is enabled once the cleric has both a verified ordination and active positive standing.
2. Select **Scope** (`parish`, `deanery`, or `diocese`):
   - Selecting a scope automatically filters **Role Code** to valid approvable offices for that scope (`rector`, `priest_in_charge`, `interim_rector`, `vicar`, `cathedral_dean` for parish; `regional_dean`, `deanery_dean` for deanery; `coadjutor_bishop`, `suffragan_bishop`, `assisting_bishop` for diocese) and marks the Parish or Deanery selector required.
3. Choose the target **Parish** (or **Deanery**), **Role Code**, **Title**, and **Start Date**, then click **Save Position**.

The position is created in `leadership_position` in **Pending** state (not yet granting permissions).

---

### Step 6 — Approve the Office Appointment (Ordinary or `clergy.appointment.manage` Delegate)

1. On `/diocese/clergy/{id}` (under **Office History**) or on `/diocese/clergy` (under **Pending Offices**), click **Approve** next to the pending office.
2. Enter the **Evidence Reference** (e.g., Letter of Institution or Appointment Decree) and confirm.

---

## What Happens Under the Hood on Approval

Inside a single database transaction (`ClergyReviewService::approveOffice()`):

1. Checks that no conflicting incumbent holds the same exclusive office in the overlapping date range.
2. Stamps `approved_by_user_id`, `approved_at`, and `approval_evidence_reference` on `leadership_position`.
3. Inserts managed `clergy_access_grant` rows for the office's exact permission set (e.g., `pastoral.parish.view`, `pastoral.parish.manage`, `governance.report.finalize_clergy` for a Rector).
4. Provisions the matching Shield permissions with managed provenance (`permission_role_sync_managed`) so revoking or ending the office removes only those managed permissions.
5. On the cleric's next request, `ClergyAuthorizationService::resolveAppointedParishId()` resolves their operational parish request-locally (without needing a manual `parish_affiliation` or cached session state), giving immediate access to parish workflows while ensuring any future revocation or canonical suspension takes effect immediately.

---

## Managing Portal Access (Disable / Enable Portal Access)

In `/diocese/clergy` (**Actions** menu) and `/diocese/clergy/{id}` (**Account Actions**):

- **Why Disable Portal Access exists:** It is a technical **account-access kill switch** (`users.active = 0`) for operational and security situations — such as a compromised email account, an invitation sent to the wrong address, a cleric departing the diocese, or temporary IT lockout.
- **What it does immediately:**
  - Sets `users.active = 0`, which causes `RegistrationGateFilter` to force-logout any active session on the next request.
  - Deletes any pending magic-link invitation tokens so an unredeemed link cannot be used.
  - Causes `ClergyAuthorizationService::activeAccount()` to return `false`, immediately suspending all office-backed grants without destroying historical records.
  - Writes an audit log entry (`clergy.account.portal_disabled`).
  - If the cleric holds an office, the confirmation prompt warns that office permissions will be suspended until re-enabled.
- **What it does NOT do:** It **never** alters canonical standing (`clergy_canonical_status`) or revokes offices. Canonical discipline (`suspended` / `inhibited`) and office revocation remain separate Ordinary-controlled canonical acts.
- **Re-enabling access:** When an account is disabled (`Status: Disabled`), the Actions menu and dossier show **Enable Portal Access** (`POST /diocese/clergy/{id}/reactivate`), which restores `users.active = 1` and logs `clergy.account.portal_enabled`. Offices work again only if they are still approved, unrevoked, and in-date.
- **Admin protection:** Accounts that also hold an administrative Shield group (`parishadmin`, `dioceseadmin`, `provinceadmin`, `systemadmin`) cannot be disabled or re-enabled from `/diocese/clergy` — they must be managed through the dedicated admin screens.

---

## Converting an Existing Registered Account to Clergy

If a person in your diocese already self-registered as a lay user (or is an approved parish member) and is entering diocesan clergy review:

1. Open **Clergy → Invite Clergy** (`/diocese/clergy/create`) and scroll to **Convert Existing Registered Account to Clergy**.
2. Search for the existing account by name, username, or email.
3. Choose the **Expected Order** (`deacon`, `priest`, or `bishop`) and select how to dispose of any active lay parish affiliation(s):
   - **Close as Transferred (Recommended):** Closes active lay affiliations with `end_date = today` and records a `person_status_history` entry with the required reason.
   - **Retain as personal/historical only:** Preserves the affiliation for personal `/me` history while keeping `profile.parish_id = NULL` and conferring **zero** clergy operational access in that parish.
4. Submit to enroll the account into `clergy` and stage an unverified `pending` ordination expectation, then proceed with **Step 3 (Verify Ordination)**, **Step 4 (Record Standing)**, and **Steps 5–6 (Appoint & Approve Office)**.

> **Operational Scope Precedence:** Once appointed to a parish office (e.g., Rector or Vicar of Parish B), the appointed cure (`Parish B`) is always the cleric's default operational parish—never a prior registration parish (`Parish A`).

---

## Troubleshooting

| Symptom | Cause | Resolution |
| --- | --- | --- |
| Red banner **No Diocesan Ordinary is installed** on `/diocese/dashboard` or `/diocese/clergy` | No verified, approved `diocesan_bishop` exists in this diocese. | Have a System Admin install the Ordinary following [`TUTORIAL_INSTALL_FIRST_ORDINARY.md`](TUTORIAL_INSTALL_FIRST_ORDINARY.md). |
| Info banner says Ordinary or delegation is required, even though an Ordinary is installed | Your Diocesan Admin account has `clergy.manage` but no Ordinary-issued delegation (`clergy.ordination.verify` / `clergy.appointment.manage`). | Sign in as the installed Ordinary, or ask the Ordinary to issue a time-bounded delegation from `/diocese/clergy` → **Delegations**. |
| Cleric sees **Unable to verify the link** after clicking the invite email | The invitation token expired (48h) or was already used/invalidated. | From `/diocese/clergy` or `/diocese/clergy/{id}`, click **Resend Invitation** (available while `Status: Active` and `Portal Access` is not yet `enabled`, subject to a 60-second cooldown). |
| **Save Position** is disabled in **Appoint to Office** | The cleric lacks either a verified ordination or an active positive standing (`resident`/`licensed`) in this diocese. | Complete Step 3 (Verify Ordination) and Step 4 (Record Standing) first. |
| Cleric sees **Awaiting Parish Appointment** after login | Their account is active, but no parish clergy office has been approved yet. | Complete Steps 5 and 6 to stage and approve their parish office. |
| **Approve** button does not appear on a pending office | The office is a title-only clergy role (e.g., `canon_to_ordinary`, `curate`, `associate_priest`, `parish_deacon`, `archdeacon`) that does not carry `OFFICE_PERMISSIONS`. | Title-only roles are recorded for directory/history and can be **Revoked**, but do not go through permission-provisioning approval. |

---

## Security Notes

- Every route under `/diocese/clergy/*` is protected by `permission:clergy.manage`, CSRF, rate limiting (`loginRateLimit` on `store`, `edit`, `deactivate`, `reactivate`, `resend-invitation`, and `diocese/clergy-review/*`), and `AdminHierarchyGuard`.
- The acting admin's diocese is always resolved server-side (`authorizedDiocese()` / `clergyInScope()`); cross-diocese reads and mutations are rejected.
- Invitation resends enforce a 60-second cooldown and reject disabled accounts (`users.active = 0`).
- Work queues on `/diocese/clergy` and canonical actions on `/diocese/clergy/{id}` are gated by both Shield permission **and** `ClergyAuthorizationService::allows()` so no button is shown unless the viewer holds a live office or Ordinary-issued delegation.

*(Note: Screenshots are omitted from this version because the guide was authored offline without a live browser session.)*
