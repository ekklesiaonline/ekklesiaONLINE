# Diocesan Ordinary Install Review Implementation Plan

**Status:** Implemented (branch `feature/ordinary-install-review`)
**Date:** 2026-12-05
**Companion:** [Ordinary and episcopal authorization](ORDINARY_AUTHORIZATION.md#controlled-rollout), [Deployment runbook §7](DEPLOYMENT_RUNBOOK.md)

## Problem

`docs/ORDINARY_AUTHORIZATION.md` §Controlled rollout step 4 requires an **audited two-person diocesan record review** before a diocese's first ordinary is installed: two reviewers independently confirm identity, ordination documents, canonical standing, current ordinary, and appointment; the review record's identifier becomes the install's `evidenceReference`.

Today this control is **purely procedural**. `ClergyReviewService::installOrdinary()` (`app/Services/ClergyReviewService.php:41`) accepts any non-empty `evidenceReference` ≤255 chars — nothing proves a review happened, who the reviewers were, or what they confirmed. The audit log records `system.diocesan_ordinary.installed` with whatever string the operator typed. For 106 dioceses each needing a first ordinary, the control must become technical, not remembered.

## Canonical basis

- The first ordinary cannot digitally self-verify or self-approve — there is no incumbent ordinary to run `approveOffice()`'s distinct-reviewer check (`canReview()` requires `clergy.appointment.manage` over the diocese, which no one holds yet).
- The bootstrap bypass exists precisely for this gap; the review record is the human evidence that stands in for the missing second reviewer.
- Reviewers need **no app accounts** — they are church officers (canonical archivist, standing committee chair, another bishop, senior clergy) examining physical/documentary records. The system records *who attested* and *what they confirmed*; it cannot prove the review occurred — same trust model as `evidenceReference` today, but structured and unskippable.

## Design decisions

| Decision | Choice | Rationale |
|---|---|---|
| Reviewer identity | **Recorded names, no accounts** (v1) | Reviewers are external canonical officers. Optional `reviewer_user_id` can be added later for in-app reviewers without schema churn. |
| Gate placement | **Inside `installOrdinary()`** | Defense in depth — same trust model as `approveOffice()`'s distinct-reviewer rule. A procedural gate at the controller would leave every future caller unguarded. |
| Review pins office dates | Yes | The review covers "appointment … and its start date" — `office_started_on`/`ordained_on` live on the review row; install must match them, preventing date drift between what was reviewed and what was installed. |
| Install form `evidence_reference` | **Removed** | Replaced by review linkage: controller composes `ordinary-review:{id}` (+ documents ref); the free-text field is what allowed skipping the control. |
| Confirmation granularity | **Atomic per reviewer** | Each reviewer confirms all five items in one submission; partial confirmations are not stored. Prevents "half-reviewed" ambiguity. |

## 1. Migration — `CreateDiocesanOrdinaryReview`

Preflight `tableExists` on `diocese`, `users`, `leadership_position`; throw if table exists (partial-install guard). FK `RESTRICT`/`RESTRICT`, InnoDB on MySQLi — copy `2026-10-05-044500_CreateClergyAppointmentRequest.php` conventions. `down()` refuses when rows exist.

```php
'id'                    => INT UNSIGNED AI PK,
'diocese_id'            => INT UNSIGNED  FK → diocese,
'candidate_user_id'     => INT UNSIGNED  FK → users,
'office_started_on'     => DATE,
'ordained_on'           => DATE NULL,
'documents_reference'   => VARCHAR(255),   // pointer to the documentary record
'reviewer_one_name'     => VARCHAR(191),
'reviewer_two_name'     => VARCHAR(191),
'reviewer_one_items'    => TEXT NULL,      // JSON array of confirmed item keys
'reviewer_two_items'    => TEXT NULL,
'reviewer_one_confirmed_at' => DATETIME NULL,
'reviewer_two_confirmed_at' => DATETIME NULL,
'review_notes'          => TEXT NULL,
'status'                => VARCHAR(16) DEFAULT 'pending',  // pending|approved|rejected|cancelled
'created_by_user_id'    => INT UNSIGNED  FK → users,
'position_id'           => INT UNSIGNED NULL FK → leadership_position,  // linked on install
'approved_at'           => DATETIME NULL,
'created_at', 'updated_at' => DATETIME NULL,
```

Keys: `(diocese_id, status)`, `(candidate_user_id)`. Use `TEXT` not `JSON` for item lists — portable to the SQLite test database.

## 2. Service — `app/Services/DiocesanOrdinaryReviewService.php`

```php
public const REVIEW_ITEMS = [
    'identity', 'ordination_documents', 'canonical_standing',
    'current_ordinary', 'appointment',
];
```

- **`createReview(actorId, dioceseId, candidateUserId, officeStartedOn, ordainedOn, documentsReference, reviewerOneName, reviewerTwoName, reviewNotes): ?int`** — sysadmin only (`isSystemAdminUser` pattern). Validates: diocese exists; candidate active + `dioceseadmin` group + `portal_access=enabled` + `profile.diocese_id` match + portal access + no disqualifying standing + no conflicting incumbent (same rules as `installOrdinary()` — extract shared private helper if practical); `officeStartedOn` valid, non-future; `ordainedOn` optional valid; `documentsReference` 1–255; both reviewer names distinct, non-empty, ≤191; no existing `pending` review for the same `(diocese_id, candidate_user_id)`.
- **`recordConfirmation(reviewId, slot, actorId, items): bool`** — sysadmin only; review `pending`; slot ∈ {1,2} not already confirmed; `items` must contain **exactly** the five `REVIEW_ITEMS` keys, all truthy. Writes the JSON item list + `confirmed_at`. When both slots confirmed → `status='approved'`, `approved_at=now`.
- **`rejectReview(reviewId, actorId, reason)`** / **`cancelReview(reviewId, actorId)`** — pending → terminal states; reason appended to `review_notes`.
- **`approvedReviewFor(dioceseId, userId): ?array`** — the gate query: latest `approved` review for the pair with `position_id IS NULL`.
- **`linkPosition(reviewId, positionId)`** — called inside `installOrdinary()`'s transaction.
- Audit events emitted by the **controller** (existing convention — services don't audit): `diocesan_ordinary_review.created`, `.confirmed`, `.approved`, `.rejected`, `.cancelled`.

## 3. Gate in `installOrdinary()`

Inside the existing guard block (`ClergyReviewService.php:58-72`), add:

```php
$review = $this->ordinaryReviews->approvedReviewFor($dioceseId, $userId);
// require $review !== null
// require $officeStartedOn === $review['office_started_on']
// require ($ordainedOn ?? null) === $review['ordained_on']  (null-safe compare)
```

After the `leadership_position` insert succeeds, inside the same transaction: `linkPosition($review['id'], $positionId)`. Update the class docblocks if they enumerate bypass preconditions.

**Test impact:** `tests/ClergyOrdinaryBootstrapTest.php` calls `installOrdinary()` ~24 times; `tests/database/SystemDiocesanOrdinariesFeatureTest.php` twice. All must seed an approved review first — add a private `seedApprovedReview()` helper in each test that exercises the real service flow (create → confirm slot 1 → confirm slot 2). This is correct: the control should be unbypassable in tests too.

## 4. Controller + routes — extend `SystemDiocesanOrdinaries`

All routes under the existing `system.admin` + `isSystemAdmin()` gates:

| Route | Method | Purpose |
|---|---|---|
| `GET system/diocesan-ordinaries/review/(:num)` | `reviewPage($dioceseId)` | Review form/status page |
| `POST .../review/(:num)/store` | `storeReview` | Create review |
| `POST .../review/(:num)/confirm` | `confirmReview` | `review_id`, `slot`, `items[]` |
| `POST .../review/(:num)/reject` | `rejectReview` | `review_id`, `reason` |
| `POST .../review/(:num)/cancel` | `cancelReview` | `review_id` |

`index()` additionally loads latest review per diocese → `reviews_by_diocese` view data. `install()` drops `evidence_reference` from validation rules; on service `null` return, flash a distinct "approved review required" error (keeps `open_modal` restore pattern).

## 5. Views

- `diocesan_ordinaries.php` actions column per diocese: **Start Review** → **Review in progress** (link to review page, shows confirmed-slot badges) → **Install** (enabled only when `status=approved`; modal loses the evidence field, gains a read-only review summary) → rejected/cancelled offers **Start new review**.
- New `app/Views/System/ordinary_review.php`: candidate card (name/email/diocese), office dates, documents reference, two reviewer cards each with the five checkboxes + confirm button, review notes, status timeline, reject/cancel actions. Follow `views.md` rules (outline badges, action row, no thead colors).

## 6. i18n + docs

- `app/Language/{en,es,fr}/System.php`: ~20 new keys (review titles, five item labels, status labels, buttons, errors).
- `ORDINARY_AUTHORIZATION.md` §Controlled rollout step 4 + "Ordinary bootstrap" section: replace procedural description with the in-app gate once shipped.
- `DEPLOYMENT_RUNBOOK.md` §7: update the two-person-review bullet to reference the UI flow.

## 7. Tests

- **`tests/database/DiocesanOrdinaryReviewTest.php`** (new): full flow create→confirm×2→approved→gate passes; negatives — non-sysadmin actor, ineligible candidate, identical reviewer names, duplicate pending review, partial item set rejected, re-confirm locked, reject/cancel transitions, `approvedReviewFor` empty before approval.
- **`tests/ClergyOrdinaryBootstrapTest.php`**: add `seedApprovedReview()`; new case — `installOrdinary()` returns `null` without approved review; date-mismatch case.
- **`tests/database/SystemDiocesanOrdinariesFeatureTest.php`**: seed review in install tests; feature-test the review page + confirm POST (CSRF pattern per `parish-finance` rule).

## 8. Rollout

- One additive migration; deploy via normal `php spark migrate`.
- **Sequencing vs Moises Quezada:** if this ships before his install, his install *requires* the in-app review — which is the intended dogfood. Otherwise install him under the current procedural control first, then ship.
- No backfill: existing installed ordinaries are unaffected (`position_id` link is forward-only).

## Edge cases

- **Candidate account changes after review** (email/diocese fix): review pins `candidate_user_id` + `diocese_id`; a different user needs a new review.
- **Approved but never installed**: review stays `approved`, `position_id NULL`; install can proceed any time. `cancelReview` allowed only while `pending`.
- **Two candidates, one diocese**: pending reviews are per `(diocese, candidate)` pair; recommend UI limit of one active review per diocese for clarity (service enforces per-pair; per-diocese uniqueness is a UI concern for v1).
- **Reviewer is also sysadm**: allowed — sysadm attests on their behalf; the audit trail records it. The control structures evidence, it does not prove reviewer independence.

## Open questions

- Should `installOrdinary()` also verify `review.candidate_user_id`'s profile/person still matches at install time (account edited between review and install)? Leaning yes — cheap re-check inside the transaction.
- Reviewer accounts (Option B) deferred — revisit if external reviewers need their own login trail.
- Per-diocese single-active-review enforcement: service-level or UI-only?
