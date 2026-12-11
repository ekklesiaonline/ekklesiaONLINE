# Inter-Diocese Clergy Transfer Workflow (Letters Dimissory)

This document defines the canonical workflow, schema, authorization boundaries, and operational procedures for transferring Priests and Deacons between dioceses in **ekklesiaONLINE**.

## Canonical Foundation (2024 Episcopal Church Constitution & Canons)

Every workflow rule maps directly to the 2024 *Constitution and Canons of The Episcopal Church*:

| Provision | Canonical Requirement | Implementation in ekklesiaONLINE |
|---|---|---|
| **Canon III.9.4.a** (Priests) / **III.7.6.b.1 & .4** (Deacons) | Cleric initiates transfer; sending Ecclesiastical Authority certifies good standing and three-year freedom from evil report; accompanied by Church Pension Fund payment record. | Supported via both diocesan-office intake (`ClergyTransferService::initiateByDiocese()`, documenting written letter, email, or in-person signification for portal-linked and non-portal/registry-only clerics) and optional cleric self-service (`/me/clergy-transfer`). Both immediately notify the sending Ecclesiastical Authority; `saveDraftPreparation()` lets processors stage CPG/letters references (frozen once Standing Committee `issue` attestations begin); issuance requires mandatory `pension_statement_reference`, `letters_evidence_reference`, and `good_standing_certified` checkbox, and UI surfaces any 3-year disciplinary history. `recordDelivery()` tracks delivery (`portal_and_email`, `email`, `certified_mail`, `in_person`, `courier`) to the cleric. |
| **Canon III.9.4.b** / **III.7.6.b.2** | Canonical residence dates from the receiving Ecclesiastical Authority's acceptance; prompt notice to applicant and sending authority. | Completion cascade writes `transferred` (sending) and `resident` or `retired` (receiving) effective on `accepted_on`; post-commit prompt notice sent via `ClergyTransferNotificationService` (`EmailScopeService`). |
| **Canon III.9.4.c** / **III.7.6.b.3** | Letters Dimissory become void if not **presented** within 6 months of receipt/transmission. | `valid_until = issued_on + 6 months`. Receipt tracked via `received_on` (must satisfy `received_on <= valid_until`). Daily `clergy:expire-transfers` sweep voids only unpresented overdue rows (`received_on IS NULL AND valid_until < today`). Letters presented on time may still be accepted after `valid_until`. |
| **Canon III.9.4.d** | When called to a Cure, receiving authority should accept within 3 months unless credible information forming grounds for Title IV inquiry exists (notify sending authority and hold until exculpated). | `called_to_cure` + optional `to_parish_id` sets `accept_by = received_on + 3 months` and disallows `no_ministry_need` decline; `on_hold` non-terminal state (`placeOnHold()` requires `received_on` and, during vacancy, Standing Committee President/Secretary; releasing a hold during vacancy requires full committee majority `attest('resume')`) notifies sending authority without exposing confidential details. |
| **Canon III.9.4.e** | Transferred priest shall not take charge of a congregation in the receiving diocese without a certificate of canonical transfer. | Acceptance leaves `certificate_issued_on` unset (`NULL`); receiving Ordinary (`clergy.transfer.sign`) or Standing Committee officer explicitly issues it post-acceptance via `issueTransferCertificate()` (`POST .../issue-certificate/{transferId}`), and `ClergyReviewService::approveOffice()` blocks parish-charge approvals (`rector`, `priest_in_charge`, `interim_rector`, `vicar`, `cathedral_dean` with `pastoral_in_charge=1`) until `certificate_issued_on` is recorded. |
| **Canon III.9.4.f** | Person previously refused ordination or reception as a candidate in a diocese cannot transfer there without its Ecclesiastical Authority's consent. | Acceptance requires explicit `prior_refusal_cleared = 1` confirmation. |
| **Constitution Art. IV** & **Canons I.12 / III.5.2.a** | Standing Committee is Ecclesiastical Authority only when **no Bishop, Bishop Coadjutor, or Bishop Suffragan** is canonically authorized to act; elects one President and one Secretary; testimonials require a majority of the whole committee at a duly convened meeting. | `EcclesiasticalAuthorityService::authorityFor()` returns `ordinary` → `none` (if active Coadjutor/Suffragan) → `standing_committee` → `none`. Collegial acts (`issue`, `refuse`, `accept`, `decline`, `resume`) require `floor(snapshot / 2) + 1` distinct member attestations sharing the same `meeting_date` and `minutes_reference`, snapshotted per act. Direct signing by Ordinaries/delegates uses the dedicated `clergy.transfer.sign` capability (separate from `clergy.ordination.verify`). |

### Explicit v1 Scope Exclusions

1. **Bishops & Resigned Bishops (Canon III.12.10.i–j):** Anyone holding a verified `bishop` order row or an active episcopal office (`diocesan_bishop`, `coadjutor_bishop`, `suffragan_bishop`, `assisting_bishop`) is blocked from this workflow (`BISHOP_EXCLUDED`). Active episcopal transitions continue to use `ClergyReviewService::installOrdinary()` and `executeSuccession()`.
2. **Temporary Bishop Absence Delegation (Canon III.12.4.c):** Standing Committee authority activates only during an actual vacancy (no installed Ordinary and no active Coadjutor/Suffragan). Six-month absence delegation is out of scope for v1.
3. **Church Pension Group (CPG) Reporting:** CPG notification remains out-of-band; `pension_statement_reference` records documentary evidence and emails include a CPG notification reminder.

## Schema & Models

Migrations:
- `app/Database/Migrations/2026-12-08-132840_CreateClergyTransferWorkflow.php` (additive only; `down()` refuses to drop non-empty canonical history).
- `app/Database/Migrations/2026-12-11-001807_AddDiocesanIntakeAndDeliveryToClergyTransfer.php` (nullable `user_id` for non-portal clerics, 9 intake/draft/delivery tracking columns, and `clergy.transfer.process` backfill for installed `diocesan_bishop`s).
- `app/Database/Migrations/2026-12-11-103911_AddWithdrawalEvidenceToClergyTransfer.php` (`withdrawal_evidence_reference VARCHAR(255) NULL`).

- **`leadership_position` additions:** `member_class VARCHAR(10) NULL` (`clerical` | `lay`, informational only — clerical/lay balance is diocesan law) and `election_evidence_reference VARCHAR(255) NULL`. Standing Committee seats reuse `leadership_position` with `scope_type='diocese'` and `role_code IN ('standing_committee_member', 'standing_committee_president', 'standing_committee_secretary')`. Never create Shield groups for Standing Committee membership.
- **`clergy_transfer` (`App\Models\ClergyTransferModel`):** Workflow state machine row with RESTRICT FKs to `person`, `users`, `diocese`, `parish`, per-act Standing Committee size snapshots (`issued_committee_size_snapshot`, `accepted_committee_size_snapshot`), and a MySQL 8 stored generated column `open_person_id` + `UNIQUE KEY uq_clergy_transfer_open_person` enforcing at most one open transfer (`requested`, `issued`, `on_hold`) per person.
- **`clergy_transfer_attestation` (`App\Models\ClergyTransferAttestationModel`):** Immutable per-member signatures (`UNIQUE(transfer_id, action, member_id)`) storing `meeting_date`, `minutes_reference`, and `evidence_reference`.

## State Machine & Gates

```
requested ──► issued ──► accepted
   │            │  ▲
   │            ▼  │
   │          on_hold ──► declined
   │            │
   ├──► refused ├──► withdrawn
   └──► withdrawn
        issued ──► declined | withdrawn | void
```

### Positive-Standing & Residence Gate (`ClergyTransferService::resolveEligibility()`)

Re-verified at **request**, **issuance**, and **acceptance**:

1. Active portal account (`users.active = 1`, `auth_identities(type='email_password')`, `profile.portal_access = 'enabled'`) and unambiguous `person_id`.
2. No elevated admin group (`systemadmin`, `provinceadmin`, `dioceseadmin`) — fail-fast (`ELEVATED_ADMIN_BLOCKED`).
3. Verified `priest` or `deacon` order; no verified `bishop` order and no active episcopal office anywhere.
4. No active system-wide `suspended` or `inhibited` standing.
5. **Single diocese of canonical residence:**
   - Single active `resident` diocese (not retired/transferred) → active transfer;
   - Else single active `retired` diocese (not transferred) → retired transfer (writes `retired` in receiving diocese);
   - Else single active `licensed` diocese (not transferred) → fallback residence.
   - Multiple dioceses at the winning tier fail closed with `MULTIPLE_RESIDENCE_DRIFT`. Third-diocese `licensed` rows never cause drift and are left untouched on completion.

### Completion Cascade (Single Transaction)

Executed atomically in `ClergyTransferService::acceptLetters()` or upon reaching Standing Committee majority in `ClergyTransferService::attest()`:

1. Lock `clergy_transfer` row (`FOR UPDATE`), re-verify `issued` status, `received_on <= valid_until`, and full eligibility gate.
2. Close open sending-diocese positive/retired standing rows with `effective_to = accepted_on - 1 day` (clamped to `effective_from` if same-day), leaving third-diocese licenses untouched.
3. Insert `transferred` in sending diocese and `resident` (or `retired`) in receiving diocese, both effective `accepted_on`.
4. Auto-end all active sending-diocese clergy offices (parish, deanery, diocese) via `ClergyReviewService::endOfficeForCanonicalTransfer()` (revokes `clergy_access_grant` rows and removes managed Shield permissions without disturbing unmanaged direct grants; sending parishes become vacant for `isVacantParish()`).
5. Auto-end any active sending-diocese Standing Committee seats held by the cleric.
6. Flip `profile.diocese_id` to `to_diocese_id` and clear `profile.parish_id` if it points to a parish in `from_diocese_id`.
7. Mark transfer `accepted` (leaving `certificate_issued_on` `NULL` until explicitly issued via `issueTransferCertificate()`) and dispatch post-commit notifications via `ClergyTransferNotificationService`.

## Routes & Operations

- **MemberPortal (cleric self-service, `session`):**
  - `GET /me/clergy-transfer`, `GET /me/clergy-transfer/parishes/{dioceseId}`
  - `POST /me/clergy-transfer/store`, `POST /me/clergy-transfer/withdraw/{transferId}`
- **Diocese Transfer Queue (`Diocese\Controllers\ClergyTransfers`, canonical `/diocese/clergy-transfers/*`):**
  - `GET /diocese/clergy-transfers` (resolves actor's diocese directly), `GET /diocese/clergy-transfers/diocese/{dioceseId}` (paginated queue with KPI counts and search)
  - `GET /diocese/clergy-transfers/clergy-search`, `GET /diocese/clergy-transfers/parishes/{toDioceseId}`
  - `POST /diocese/clergy-transfers/store` (diocesan intake), `GET /diocese/clergy-transfers/{transferId}` (dossier), `GET /diocese/clergy-transfers/{transferId}/print/(letters|certificate)`
  - `POST /diocese/clergy-transfers/{transferId}/{prepare|deliver|acknowledge-intent|receive|hold|issue-certificate|attest|withdraw}` (`session` + service-layer Ordinary/delegate/processor/committee-officer/committee authority)
  - `POST /diocese/clergy-transfers/{transferId}/{issue|refuse|resume|accept|decline}` (`permission:clergy.transfer.sign`)
  - Legacy `diocese/clergy-review/transfers/*` endpoints remain as backward-compatible aliases.
  - **Processing vs Signing Segregation:** `clergy.transfer.process` permits intake, draft prep, receipt logging, delivery logging, and intent acknowledgment, while **never** conferring `clergy.transfer.sign` or committee attestation authority.
  - **Elevated Admin Exclusion:** `systemadmin` and `provinceadmin` are hard-excluded (`403` / `/me` redirect) from `/diocese/clergy-transfers/*`, sidebar navigation, and transfer notifications.
  - **Multi-Recipient & Confidential Hold Notices:** `issued` dispatches simultaneously to the cleric (with decrypted `person.email` fallback) and receiving office (`EcclesiasticalAuthorityService::notifyOfficeRecipients()`: Ordinary/delegates/SC + approved `canon_to_ordinary`, `diocesan_secretary`, `archdeacon` for deacons only + active `clergy.transfer.process` delegates + scoped primary `dioceseadmin`). Confidential Canon III.9.4.d `on_hold` / `resumed` events notify only the Ecclesiastical Authority (`notifyRecipients()`) and cleric.
- **Diocese Standing Committee (`diocese/standing-committee/*`, `permission:diocese.admin`):**
  - `GET /diocese/standing-committee`, `GET /diocese/standing-committee/person-search`
  - `POST /diocese/standing-committee/store`, `POST /diocese/standing-committee/end/{positionId}`
- **Daily Expiry Sweep:**
  - `php spark clergy:expire-transfers` (dry-run) / `php spark clergy:expire-transfers --apply`
  - Wrapper: `build/clergy_expire_transfers_cron.sh` (scheduled daily at 03:20 in `docs/CRON_SCHEDULE.md`).
