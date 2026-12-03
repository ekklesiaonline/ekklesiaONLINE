# Ordinary Succession (Coadjutor) Implementation Plan

**Status:** Implemented
**Date:** 2026-12-05
**Companion:** [Ordinary and episcopal authorization](ORDINARY_AUTHORIZATION.md#episcopal-succession-the-coadjutor-mechanism)

## Canonical basis

TEC Constitution, Article II §1 (2022 and 2024 editions, verbatim):

> "In every Diocese the Bishop or the Bishop Coadjutor shall be chosen agreeably to rules prescribed by the Convention of that Diocese, provided that the retirement date of the Bishop Diocesan shall not be more than thirty-six months after the consecration of the Bishop Coadjutor."

Derived rules:

- **The 36-month cap binds the ordinary's remaining incumbency**, measured from the coadjutor's consecration — not a term limit on the coadjutor.
- **Canon III.9(a)(2):** before election the bishop's written consent, stating the duties assigned to the coadjutor, is read to convention and forms part of its proceedings. This document plus the election record is the `evidence_reference` for approving the coadjutor office.
- **Right of succession is automatic by canon** when the ordinary's office ends for any cause (resignation at/before the cap, death, removal, incapacity). There is no interregnum.
- **At most one coadjutor per diocese.** Suffragan and assisting bishops never succeed.
- Permanent incapacity of the coadjutor can terminate the right of succession (Canon III.12 / 2018-A084), after which a new election is permitted.

## Current state (verified against code)

| Piece | State |
|---|---|
| `LeadershipPositionService::CLERGY_OFFICES` | `coadjutor_bishop`, `suffragan_bishop`, `assisting_bishop` already registered as `['diocese','bishop']` offices — staging and order checks work today |
| `ClergyReviewService::OFFICE_PERMISSIONS` | Absent for all three → `approveOffice()` rejects them at `ClergyReviewService.php:430`. **This is the only thing blocking coadjutor approval.** |
| `hasConflictingIncumbent()` | Singles out `diocesan_bishop` only; all other roles fall through to "multiple allowed" |
| `endOrdinaryOffice()` / `revokeOffice()` | End the office and revoke its grants/delegations; leave a genuine vacancy — no successor logic |
| `installOrdinary()` | First-ordinary bootstrap only; not a succession path |
| Schema | **No migration needed** — `leadership_position`, `clergy_access_grant`, `clergy_ordination`, `clergy_canonical_status` already carry everything |

## Design

### 1. `OFFICE_PERMISSIONS` — approvable title-only offices

Add empty grant sets:

```php
'coadjutor_bishop' => [],
'suffragan_bishop' => [],
'assisting_bishop' => [],
```

`approveOffice()` then approves the position (sets `approved_at`, evidence) while the `foreach` at `ClergyReviewService.php:463` inserts zero `clergy_access_grant` rows — exactly the "approvable office that confers nothing" model. Suffragan/assistant become usable immediately; coadjutor additionally gets the invariant in §3.

### 2. `hasConflictingIncumbent()` — one coadjutor per diocese

Add a branch: `coadjutor_bishop` conflicts with existing active approved `coadjutor_bishop` positions in the same diocese (reuse the existing date-overlap logic). Suffragan/assistant remain multi-occupant.

### 3. `approveOffice()` coadjutor invariant

When `role_code === 'coadjutor_bishop'`:

- `ended_at` must be **null** — the coadjutor office has no term limit.
- `started_at` (consecration date) is required.
- The diocese's active approved `diocesan_bishop` position must satisfy:
  - `ended_at IS NOT NULL` — an open-ended incumbency cannot coexist with a consecrated coadjutor;
  - `coadjutor.started_at <= ordinary.ended_at <= coadjutor.started_at + 36 months` — the constitutional bound (calendar months via `DateTimeImmutable::modify('+36 months')`).

Failure returns `false` from `approveOffice()`; the UI surfaces the reason.

### 4. `scheduleOrdinaryRetirement()` — third system-admin bypass

The ordinary's retirement deadline is recorded through `scheduleOrdinaryRetirement()` rather than the general leadership-position edit form. That dedicated system-admin action validates the date and the coadjutor window, preserves `approved_at`/managed provenance, and bounds active office grants to the retirement date instead of revoking them. Once an active approved coadjutor exists, that coadjutor's consecration date alone fixes the cap; unapproved candidates cannot widen it. Staged-candidate compatibility is used only before any coadjutor approval. The general `LeadershipPositionService::update()` safeguard still treats an `ended_at` edit as material and re-requires approval.

### 5. `executeSuccession()` — fourth system-admin bypass

```php
public function executeSuccession(int $actorId, int $dioceseId, string $endedOn, string $evidenceReference): ?int
```

Returns the new `diocesan_bishop` position id, `null` on any failure. Mirrors `endOrdinaryOffice()` + `installOrdinary()` structure:

**Preconditions** (outside transaction):

- `isSystemAdminUser($actorId)`; `validDate($endedOn)` and `endedOn <= today`; `evidenceReference` 1–255 chars.
- Outgoing: active, approved `diocesan_bishop`/`diocese` position in `$dioceseId` with `started_at <= endedOn` (same shape as `isEndableOrdinaryPosition()`).
- Successor: **exactly one** active, approved `coadjutor_bishop`/`diocese` position in the same diocese, with `endedOn` on or after its `started_at` (consecration) and no later than that consecration + 36 months; holder's canonical standing clear (`hasDisqualifyingStanding()`), verified bishop order already enforced at approval via `officeEvidenceValid()`.

**Transaction** (MySQLi `FOR UPDATE` lock on the `diocese` row, re-verify inside):

1. End the ordinary position — same update shape as `endOrdinaryOffice()` (`active=0`, `ended_at=$endedOn`, `revoked_at=now`, notes append).
2. Revoke its office grants (`clergy_access_grant.source_position_id`, `revoked_at=null → now`), `removeManagedPermissions()`, `revokeDelegationsIssuedBy()` → populate `lastRevokedDelegationIds` for the controller flash.
3. End the coadjutor position identically (`ended_at=$endedOn`) — office fulfilled, preserved as history.
4. Insert a **new** `leadership_position`: `role_code='diocesan_bishop'`, `scope_type='diocese'`, `started_at=$endedOn`, `appointed_by_user_id`/`approved_by_user_id=$actorId`, `approval_evidence_reference=$evidenceReference` (succession documents: resignation acceptance, death certificate, incapacity declaration, or constitutional-cap date). *Do not mutate `role_code`* — a fresh row keeps the coadjutor term as distinct audit history and mirrors `installOrdinary()`.
5. Insert the three `OFFICE_PERMISSIONS['diocesan_bishop']` grants + `provisionShieldPermission()` (copy the `installOrdinary()` loop).
6. Assert `isCurrentOrdinary($coadjutorUserId, $dioceseId)`; rollback otherwise. Commit; return new position id.

Update the two "only system-admin bypasses" docblocks (`ClergyReviewService.php:40` and `:203`) to list all four supervised bootstrap/succession actions.

**Explicit, not automatic:** `endOrdinaryOffice()`/`revokeOffice()` remain pure end-actions. Canonically succession is automatic, but the app records it as an audited action citing the canonical documents — same trust model as `installOrdinary()`. The UI chains "end office → succession available" into one confirmed step. `ended_on` is the canonical effective date; audit timestamps and `revoked_at`/`created_at` record when the transition was entered, so a compliant backdated cap date remains distinguishable from the recording date.

### 6. Route, controller, UI

- Route: `POST /system/diocesan-ordinaries/succession/{dioceseId}` on `SystemDiocesanOrdinaries` (sysadmin-gated like install), fields `ended_on`, `evidence_reference`.
- Route: `POST /system/diocesan-ordinaries/retirement/{positionId}` on `SystemDiocesanOrdinaries`, fields `retirement_on`, `evidence_reference`; audited as `system.diocesan_ordinary.retirement_scheduled` without logging the freeform evidence text.
- `diocesan_ordinaries` view: badge "Right of succession" on the coadjutor row; ordinary row shows pending successor name and any scheduled retirement date; the row action menu separates retirement scheduling from the destructive end-office action. The current-authority ordinary list remains date-bounded, while the shared `successionEligibility()` lookup independently finds unreconciled outgoing ordinaries after a recorded retirement date and offers the handover for that correct position. The succession form prefills the recorded retirement date when it has already passed.
- i18n: `System.php` lang keys ×3 locales (en/es/fr).

### 7. Tests — `tests/database/ClergySuccessionTest.php`

| Case | Expect |
|---|---|
| Happy path | Ordinary ended, coadjutor position closed, new approved `diocesan_bishop` position, 3 grants issued, `isCurrentOrdinary` true for successor, old grants + delegations revoked |
| No coadjutor | `null` |
| Two active coadjutors | `null` (invariant) |
| Coadjutor suspended/inhibited | `null` |
| Coadjutor `started_at > endedOn` | `null` |
| Succession `endedOn` after consecration + 36 months | `null` with no mutation; when recording after the cap, the capped effective date remains valid while today's recording date is rejected |
| Non-sysadmin actor / bad evidence / future `endedOn` | `null`/`false` |
| Second run (idempotency) | `null` — no active ordinary remains |
| Concurrent ordinary/coadjutor revocation | The guarded close matches zero rows, the transaction rolls back, and no ordinary authority is created |
| Retirement scheduling happy path | Approval, live grants, and delegations remain effective; office grants are bounded to the retirement date; coadjutor approval succeeds; after the date elapses direct and delegated authority fails closed and succession can execute |
| Retirement scheduling actor/date/window validation | Non-sysadmin, past dates, missing evidence, pre-consecration and over-cap dates return `false` without mutation; valid rescheduling remains possible before the prior date; a staged candidate cannot extend the cap once another coadjutor is approved |
| Retirement scheduling without a coadjutor | Accepted because no constitutional 36-month cap has yet been triggered |
| General leadership end-date edit | Still clears approval and revokes office grants as a material change |
| `approveOffice` coadjutor: ordinary `ended_at` null | `false` |
| `approveOffice` coadjutor: `ended_at > started+36mo` | `false` |
| `approveOffice` coadjutor: `ended_at < started_at` | `false` |
| `approveOffice` coadjutor: valid bound | `true`, zero grant rows |
| Second active coadjutor approval | `false` |
| Suffragan/assistant approve | `true`, zero grants, no succession eligibility |

Update `ClergyOrdinaryBootstrapTest` only if it asserts the bypass list.

### 8. Rollout

- No migration, no data backfill — deploy is inert until a diocese stages its first coadjutor.
- Independent of the pending diocesan-ordinary install-review feature: review gates the *first* ordinary; succession handles *subsequent* transitions. A vacancy with no coadjutor still routes to `installOrdinary()` (and thus to the review gate once that ships).

## Edge cases

- **Ordinary ends before cap** (resignation, death): succession fires on that earlier `endedOn`; the unused coadjutor window simply closes with the office.
- **Coadjutor dies/resigns first**: revoke his position; no successor → when the ordinary later ends, diocese is vacant → `installOrdinary()` path.
- **Coadjutor term vs ordinary end ordering**: coadjutor `started_at <= endedOn` enforced; a coadjutor consecrated *after* the ordinary's end date cannot succeed (office wasn't held when needed).
- **Diocese with suffragan but no coadjutor**: suffragan never auto-succeeds — vacancy → install path.

## Open questions

- Should `revokeOffice()` on a `diocesan_bishop` position warn/block when an eligible coadjutor exists (forcing the succession path instead of a bare vacancy)? Leaning yes in UI, no in service — flag for review.
- Interim administrator for a genuinely vacant diocese (no coadjutor): not modeled anywhere; separate gap, out of scope.
