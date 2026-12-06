# Tutorial: Installing a Diocese's First Ordinary (Diocesan Bishop)

> **Audience:** System Administrators (`systemadmin` group with the `system.admin` permission)
> **Applies to:** Bootstrapping a diocese's **first** Ordinary (`diocesan_bishop`), or installing a new Ordinary in a **vacant** diocese that has no eligible Coadjutor Bishop.

---

## Workflow Overview

![Ordinary Installation Workflow](images/ordinary-tutorial/00-workflow-overview.png)

```mermaid
flowchart LR
    A["1. System Admin<br/>Create Diocese Admin<br/>/system/diocese-admins"] --> B["2. Candidate Bishop<br/>Accept Invitation &amp; Set Password<br/>/auth/set-password"]
    B --> C["3. System Admin<br/>Start Install Review<br/>/system/diocesan-ordinaries/review/{id}"]
    C --> D["4. Two Named Reviewers<br/>Confirm 5 Canonical Items<br/>(recorded by System Admin)"]
    D --> E["5. System Admin<br/>Install Ordinary<br/>/system/diocesan-ordinaries"]
```

---

## Who Is Needed? (Are Diocesan Admins Needed?)

Installing a diocese's first Ordinary involves **three distinct roles**. Understanding who does what explains why you may see a disabled **Install Ordinary** button on `/system/diocesan-ordinaries`.

| Role | Needed? | Who / What It Does |
| --- | --- | --- |
| **System Admin** (`systemadmin` + `system.admin`) | **Yes — required operator** | The **only** role allowed to create Diocesan Admin accounts, start/confirm/reject/cancel the install review, and click **Install Ordinary**. Must be a **different user** from the candidate bishop (self-installation is blocked). |
| **Diocesan Admin account** (`dioceseadmin`) | **Yes — required as the Bishop's candidate account** | The bishop **must** already have an active `dioceseadmin` account assigned to that exact diocese (`profile.diocese_id`), and **must have accepted their invitation email** (`profile.portal_access = 'enabled'`). Diocesan Admins themselves **cannot** install an ordinary or approve the review. |
| **Two Independent Reviewers** | **Yes — named individuals (no app login required)** | Two distinct people (e.g., Diocesan Chancellor, Standing Committee President) who examine the documentary evidence outside or alongside the system and verify the 5 canonical items. They do **not** need ekklesiaONLINE accounts; the System Admin records each reviewer's confirmation on the review screen. |

> [!IMPORTANT]
> If a diocese has **zero** active `dioceseadmin` accounts with `portal_access = 'enabled'`, the **Install Ordinary** button stays **disabled** for that diocese. Creating a Diocese Admin account for the bishop—and having them set their password—is what unlocks **Start review**.

---

## Candidate Eligibility Checklist

Before a candidate appears on `/system/diocesan-ordinaries/review/{dioceseId}` and passes `DiocesanOrdinaryReviewService::createReview()` / `ClergyReviewService::installOrdinary()`, all of the following must hold:

1. **Active user** (`users.active = 1`) with an `email_password` row in `auth_identities`.
2. **Member of the `dioceseadmin` Shield group** (`auth_groups_users.group = 'dioceseadmin'`).
3. **Portal access enabled** (`profile.portal_access = 'enabled'`, meaning `force_reset = 0` after the bishop completes `/auth/set-password`).
4. **Matching diocese** (`profile.diocese_id` equals the target diocese's ID).
5. **Not the acting System Admin** (`actorId !== candidateUserId`).
6. **No disqualifying canonical standing** (no active system-wide `suspended` or `inhibited` status, and no active diocese-local `transferred` or `retired` status in `clergy_canonical_status`).
7. **No overlapping incumbent Ordinary** in that diocese (no active, approved, unrevoked `diocesan_bishop` whose term overlaps `office_started_on`).

---

## Step-by-Step Walkthrough

### Step 1 — Create a Diocesan Admin Account for the Bishop (System Admin)

If the bishop does not yet have a `dioceseadmin` account in the target diocese, create one first:

1. Sign in as a **System Admin**.
2. In the left sidebar, go to **Diocese Admins** (`/system/diocese-admins`).
3. Click **+ Add New** to open the **Create Admin User – Diocese Admin** modal.
4. Fill in:
   - **Province Name \*** and **Diocese Name \*** (must match the diocese where the bishop will serve as Ordinary).
   - **First name \*** and **Last name \***.
   - **Email \*** (where the invitation will be sent).
   - **Phone** (optional).
   - Optionally check **Set as primary diocesan admin (only if none exists)** if the bishop should also serve as the diocese's primary technical admin.
5. Click **Create Admin User**.

![Create Admin User – Diocese Admin modal](images/ordinary-tutorial/01-create-diocese-admin.png)

At this point, ekklesiaONLINE creates the account in `dioceseadmin` with `force_reset = 1` and `portal_access = 'invited'` (or pending password setup) and sends the invitation email.

---

### Step 2 — Wait for the Bishop to Accept the Invitation (Candidate Bishop)

Until the bishop accepts the invitation and sets a password, their account is **not yet eligible** to be installed as Ordinary:

1. The bishop opens the invitation link sent to their email and lands on **Set Your Password** (`/auth/set-password`).
2. They enter and confirm a password that satisfies all active password policy rules (minimum length, uppercase, lowercase, digit, special character).
3. They click **Set Password & Continue**.

![Bishop Set Your Password screen](images/ordinary-tutorial/02-bishop-set-password.png)

Completing this step clears `force_reset` and transitions `profile.portal_access` to `'enabled'`.

#### What you see on Diocesan Ordinaries BEFORE the bishop accepts

If you visit **Diocesan Ordinaries** (`/system/diocesan-ordinaries`) before any `dioceseadmin` in that diocese has accepted their invitation, the row remains **Vacant**, the **Install Ordinary** button is **disabled**, and the UI shows:

> *"Create a diocesan admin account for the bishop first; they must accept the invitation."*

![Disabled Install Ordinary button when no eligible account exists](images/ordinary-tutorial/03-ordinaries-disabled.png)

---

### Step 3 — Open the Ordinary Install Review (System Admin)

Once the bishop completes Step 2, return to **Diocesan Ordinaries** (`/system/diocesan-ordinaries`).

- On the target diocese row (e.g., *Diocese of the Dominican Republic*), the disabled button is automatically replaced by an enabled **Start review** button.
- Other vacant dioceses that still have no eligible `dioceseadmin` (e.g., *Diocese of Puerto Rico*) keep their disabled **Install Ordinary** button—eligibility is evaluated **per diocese**.

![Start review button enabled for target diocese](images/ordinary-tutorial/04-ordinaries-start-review.png)

Click **Start review** to open `/system/diocesan-ordinaries/review/{dioceseId}`.

---

### Step 4 — Create the Two-Reviewer Record (System Admin)

On the **Ordinary Install Review** page, fill out **Start ordinary install review**:

| Field | Guidance |
| --- | --- |
| **Diocesan admin account** | Select the bishop's eligible `dioceseadmin` account for this diocese. |
| **Office start date** | Date the bishop began serving as Diocesan Bishop (`YYYY-MM-DD`, cannot be in the future). |
| **Ordination date (optional)** | Date of episcopal consecration/ordination (`YYYY-MM-DD`), if known. |
| **Documentary evidence reference** | Canonical/official reference (e.g., convention journal citation, House of Bishops consent number, consecration certificate ref; max 255 chars). |
| **Reviewer one (full name)** | Full name of the first independent reviewer (max 191 chars). |
| **Reviewer two (full name)** | Full name of the second independent reviewer (must differ case-insensitively from Reviewer one). |
| **Review notes (optional)** | Optional examination notes (max 2,000 chars). |

Click **Create review**. This creates a `Pending` row in `diocesan_ordinary_review` and logs `diocesan_ordinary_review.created`.

![Start ordinary install review form](images/ordinary-tutorial/05-start-review-form.png)

> [!NOTE]
> The **Office start date** and **Ordination date** you enter here are **pinned** by the review. When you install the Ordinary in Step 6, the system installs the exact candidate and dates that were reviewed.

---

### Step 5 — Record Both Reviewers' Independent Confirmations (System Admin)

After creating the review, the page displays the pinned review summary (`Pending`) and two side-by-side reviewer cards (**Reviewer 1** and **Reviewer 2**).

For each reviewer, after they have independently examined the documentary records:

1. Check **all five** canonical confirmation items on that reviewer's card:
   - **Identity verified** (`identity`)
   - **Ordination documents examined** (`ordination_documents`)
   - **Canonical standing confirmed** (`canonical_standing`)
   - **Current ordinary confirmed** (`current_ordinary`)
   - **Appointment confirmed** (`appointment`)
2. Click **Record confirmation**.

Once a reviewer's confirmation is recorded, their card locks with a green **Confirmed** badge and timestamp (as shown on Canon Roberto Méndez's card below). After the second reviewer's card is also confirmed, the review status automatically transitions from `Pending` to **Approved**.

![Two-reviewer confirmation screen](images/ordinary-tutorial/06-two-reviewer-confirmations.png)

#### Rejecting, Cancelling, or Superseding a Review

- **Reject review** (while `Pending`): records a mandatory rejection reason (`<= 500` chars), closes the review as `Rejected`, and allows starting a new review.
- **Cancel review** (while `Pending` or `Approved` before install): marks an unconsumed review `Cancelled` (retaining history) so you can start a fresh review with corrected dates, candidate, or reviewers.

---

### Step 6 — Install the Ordinary (System Admin)

Once the review is **Approved**, click **← Back to Diocesan Ordinaries** (or navigate to `/system/diocesan-ordinaries`).

1. The target diocese row now shows an enabled **Install Ordinary** button.
2. Click **Install Ordinary** to open the **Install Diocesan Bishop** confirmation modal, which displays the approved review ID, candidate account, pinned dates, documentary reference, and both reviewers.
3. Verify the summary and click **Install Ordinary** inside the modal.

![Install Diocesan Bishop confirmation modal](images/ordinary-tutorial/07-review-approved-install-modal.png)

#### Result After Installation

The diocese row updates to show the bishop's name with a green **Installed** badge, the office start date under **Since**, and a `⋮` actions menu (**Schedule retirement**, **End office**).

![Diocesan Ordinaries table after installing the Ordinary](images/ordinary-tutorial/08-ordinary-installed.png)

---

## What Happens Under the Hood on Install

`ClergyReviewService::installOrdinary()` runs inside a single database transaction (locking the `diocese` row) and atomically performs:

1. **Canonical person link:** Resolves or creates the bishop's `person` record and links `user_person` (`is_primary = 1`) and `profile.person_id`.
2. **Verified ordination:** Inserts a `verified` `bishop` row into `clergy_ordination` (if not already present) citing `ordinary-review:{reviewId}`.
3. **Canonical standing:** Inserts a `licensed` row into `clergy_canonical_status` for that diocese starting on `office_started_on` (if no current positive standing exists).
4. **Approved office:** Inserts an active, approved `diocesan_bishop` row into `leadership_position` (`scope_type = 'diocese'`, `role_category = 'clergy'`, `clergy_order = 'bishop'`).
5. **Diocesan governance grants & Shield permissions:** Issues `clergy_access_grant` (`grant_type = 'office'`) rows and synced managed Shield permissions for:
   - `governance.diocese.approve`
   - `clergy.appointment.manage`
   - `clergy.ordination.verify`
6. **Review consumption & audit:** Links `diocesan_ordinary_review.position_id` to the new office so the review cannot be reused, and records `system.diocesan_ordinary.installed` in the audit log.

---

## Troubleshooting

| Symptom | Cause | Fix |
| --- | --- | --- |
| **Install Ordinary** button is disabled on a vacant diocese | No active `dioceseadmin` user in that diocese has `portal_access = 'enabled'`. | Create a `dioceseadmin` user on `/system/diocese-admins` for that exact diocese and have them complete `/auth/set-password`. |
| Bishop has a `dioceseadmin` account, but is missing from the candidate dropdown | `profile.portal_access` is still `'invited'` (or `'none'`), `profile.diocese_id` points to another diocese, `users.active != 1`, or the person has a system-wide suspension/inhibition. | Check that the bishop completed password setup, verify their `Diocese` on `/system/diocese-admins`, and verify canonical standing. |
| System Admin cannot install themselves as Ordinary | Self-installation is blocked (`actorId !== candidateUserId`). | Have a **different** System Admin perform the review and installation. |
| `Unable to create the review` error | Duplicate reviewer names (case-insensitive), future `office_started_on`, invalid dates, an existing `Pending` review for the pair, or an overlapping incumbent Ordinary. | Use two distinct reviewer names, a start date `<= today`, or cancel/resolve the existing pending review. |
| Need to change the candidate, dates, or reviewers after approval | Approved reviews pin the candidate and dates. | Open `/system/diocesan-ordinaries/review/{dioceseId}`, click **Cancel review** to supersede it, and start a new review. |

---

## Next Steps After Installing the First Ordinary

Once installed, the new Ordinary (and any delegates they authorize) manages diocesan ecclesial governance—you do **not** use the system-admin bootstrap flow for day-to-day appointments or normal succession:

- **Approve parish, cathedral, and deanery clergy offices** and verify ordinations via `/diocese/clergy-review/*`.
- **Issue bishop delegations** (e.g., to a Canon, Suffragan, or vacancy priest) and enable the diocese's parochial report signatory policy.
- **Schedule retirement & Coadjutor succession:** Future Ordinary transitions with a consecrated `coadjutor_bishop` use **Schedule retirement** and **Succession** from the `⋮` menu on `/system/diocesan-ordinaries` rather than the two-reviewer first-ordinary flow.

For full policy and architecture details, see [docs/ORDINARY_AUTHORIZATION.md](ORDINARY_AUTHORIZATION.md).
