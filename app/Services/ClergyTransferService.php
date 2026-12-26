<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ClergyTransferAttestationModel;
use App\Models\ClergyTransferModel;
use CodeIgniter\Database\BaseConnection;

/**
 * Inter-Diocese Clergy Transfer Workflow (Letters Dimissory).
 *
 * Canonical alignment (2024 Episcopal Church Constitution & Canons):
 * - Priests: Canon III.9.4 (a)–(f)
 * - Deacons: Canon III.7.6.b (1)–(4)
 * - Vacant see / Standing Committee: Constitution Art. IV, Canons I.12 & III.5.2.a
 *
 * State machine:
 *   requested -> issued -> accepted
 *   requested -> refused | withdrawn
 *   issued    -> on_hold -> issued | declined | withdrawn
 *   issued    -> declined | withdrawn | void
 *
 * Exclusions (v1):
 * - Bishops (including resigned bishops under Canon III.12.10.i–j) are excluded.
 * - Canon III.12.4.c temporary absence delegation (6+ months) is out of scope.
 */
final class ClergyTransferService
{
    public const REFUSE_REASONS = [
        'not_in_good_standing',
        'not_canonically_resident',
        'discipline_pending',
        'other',
    ];

    public const DECLINE_REASONS = [
        'credible_information',
        'letters_void',
        'prior_refusal_unconsented',
        'other_canonical',
        'no_ministry_need',
    ];

    public const ELEVATED_GROUPS = [
        'systemadmin',
        'provinceadmin',
        'dioceseadmin',
    ];

    public const EPISCOPAL_OFFICES = [
        'diocesan_bishop',
        'coadjutor_bishop',
        'suffragan_bishop',
        'assisting_bishop',
    ];

    private BaseConnection $db;
    private ClergyAuthorizationService $authorization;
    private EcclesiasticalAuthorityService $authority;
    private StandingCommitteeService $committee;
    private ClergyReviewService $review;
    /** @var callable(string, array<string, mixed>, array<string, mixed>): void|null */
    private $notificationCallback;

    private ?string $lastErrorCode = null;
    private ?string $lastErrorMessage = null;
    /** @var list<int> */
    private array $lastEndedPositionIds = [];
    /** @var list<int> */
    private array $lastAffectedParishIds = [];
    private int $lastClearedAttestationCount = 0;

    public function __construct(
        ?BaseConnection $db = null,
        ?ClergyAuthorizationService $authorization = null,
        ?EcclesiasticalAuthorityService $authority = null,
        ?StandingCommitteeService $committee = null,
        ?ClergyReviewService $review = null,
        ?callable $notificationCallback = null
    ) {
        $this->db = $db ?? db_connect();
        $this->authorization = $authorization ?? new ClergyAuthorizationService($this->db);
        $this->committee = $committee ?? new StandingCommitteeService($this->db);
        $this->authority = $authority ?? new EcclesiasticalAuthorityService($this->db, $this->authorization, $this->committee);
        $this->review = $review ?? new ClergyReviewService($this->db, $this->authorization);
        $this->notificationCallback = $notificationCallback;
    }

    public function lastErrorCode(): ?string
    {
        return $this->lastErrorCode;
    }

    public function lastErrorMessage(): ?string
    {
        return $this->lastErrorMessage;
    }

    /** @return list<int> */
    public function lastEndedPositionIds(): array
    {
        return $this->lastEndedPositionIds;
    }

    /** @return list<int> */
    public function lastAffectedParishIds(): array
    {
        return $this->lastAffectedParishIds;
    }

    public function lastClearedAttestationCount(): int
    {
        return $this->lastClearedAttestationCount;
    }

    /**
     * Evaluate the cleric's canonical eligibility for Letters Dimissory.
     *
     * @return array{
     *   eligible: bool,
     *   code: ?string,
     *   message: ?string,
     *   person_id: int,
     *   user_id: int,
     *   order_code: ?string,
     *   from_diocese_id: ?int,
     *   is_retired: bool,
     *   residence_status: ?string,
     *   open_transfer_id: ?int
     * }
     */
    public function resolveEligibility(int $userId, ?int $expectedFromDioceseId = null, bool $requireNoOpenTransfer = false): array
    {
        $base = [
            'eligible'         => false,
            'code'             => null,
            'message'          => null,
            'person_id'        => 0,
            'user_id'          => $userId,
            'order_code'       => null,
            'from_diocese_id'  => null,
            'is_retired'       => false,
            'residence_status' => null,
            'open_transfer_id' => null,
        ];

        if ($userId <= 0 || ! $this->committee->activeAccount($userId)) {
            return array_merge($base, ['code' => 'PORTAL_ACCOUNT_REQUIRED', 'message' => 'An active portal account is required for canonical transfers.']);
        }

        $personId = $this->committee->personForUser($userId);
        if ($personId <= 0) {
            return array_merge($base, ['code' => 'PERSON_IDENTITY_MISSING', 'message' => 'No unambiguous canonical person record is linked to this account.']);
        }

        return $this->resolveEligibilityForPerson($personId, $expectedFromDioceseId, $requireNoOpenTransfer, true, $userId);
    }

    /**
     * Person-first canonical eligibility check supporting both portal-linked clerics
     * and non-portal clerics initiated via diocesan office intake.
     *
     * @return array{
     *   eligible: bool,
     *   code: ?string,
     *   message: ?string,
     *   person_id: int,
     *   user_id: int,
     *   order_code: ?string,
     *   from_diocese_id: ?int,
     *   is_retired: bool,
     *   residence_status: ?string,
     *   open_transfer_id: ?int
     * }
     */
    public function resolveEligibilityForPerson(
        int $personId,
        ?int $expectedFromDioceseId = null,
        bool $requireNoOpenTransfer = false,
        bool $requirePortalAccount = false,
        ?int $knownUserId = null
    ): array {
        if ($knownUserId !== null) {
            $resolvedUserId = $knownUserId;
            $linkOk = $knownUserId <= 0 || $this->committee->personForUser($knownUserId) === $personId;
        } else {
            $link = $this->resolveUnambiguousUserIdForPerson($personId);
            $resolvedUserId = $link['user_id'];
            $linkOk = $link['ok'];
        }
        $base = [
            'eligible'         => false,
            'code'             => null,
            'message'          => null,
            'person_id'        => $personId,
            'user_id'          => $resolvedUserId,
            'order_code'       => null,
            'from_diocese_id'  => null,
            'is_retired'       => false,
            'residence_status' => null,
            'open_transfer_id' => null,
        ];

        if ($personId <= 0
            || $this->db->table('person')->where('id', $personId)->countAllResults() === 0
            || ! $linkOk
            || ($resolvedUserId > 0 && $this->committee->personForUser($resolvedUserId) !== $personId)) {
            return array_merge($base, ['code' => 'PERSON_IDENTITY_MISSING', 'message' => 'No unambiguous canonical person record was found for this cleric.']);
        }

        if ($requirePortalAccount && ($resolvedUserId <= 0 || ! $this->committee->activeAccount($resolvedUserId))) {
            return array_merge($base, ['code' => 'PORTAL_ACCOUNT_REQUIRED', 'message' => 'An active portal account is required for canonical transfers.']);
        }

        if ($resolvedUserId > 0 && $this->holdsElevatedAdminGroup($resolvedUserId)) {
            return array_merge($base, ['code' => 'ELEVATED_ADMIN_BLOCKED', 'message' => 'Elevated administrative roles must be removed before transferring between dioceses.']);
        }

        // Bishops (including resigned bishops) are excluded in v1.
        if ($this->hasVerifiedOrder($personId, 'bishop') || $this->hasActiveEpiscopalOffice($personId, $resolvedUserId)) {
            return array_merge($base, ['code' => 'BISHOP_EXCLUDED', 'message' => 'Bishops and active episcopal officeholders cannot transfer through this workflow.']);
        }

        $orderCode = null;
        if ($this->hasVerifiedOrder($personId, 'priest')) {
            $orderCode = 'priest';
        } elseif ($this->hasVerifiedOrder($personId, 'deacon')) {
            $orderCode = 'deacon';
        }

        if ($orderCode === null) {
            return array_merge($base, ['code' => 'UNVERIFIED_ORDER', 'message' => 'A verified priest or deacon ordination record is required.']);
        }
        $base['order_code'] = $orderCode;

        if ($this->authorization->hasSystemWideSuspension($personId)) {
            return array_merge($base, ['code' => 'DISQUALIFYING_STANDING', 'message' => 'Cleric has an active suspension or inhibition and is not in good standing.']);
        }

        $residence = $this->resolveCanonicalResidence($personId);
        if (! $residence['ok']) {
            return array_merge($base, ['code' => $residence['code'], 'message' => $residence['message']]);
        }

        $fromDioceseId = (int) $residence['diocese_id'];
        $base['from_diocese_id'] = $fromDioceseId;
        $base['is_retired'] = (bool) $residence['is_retired'];
        $base['residence_status'] = (string) $residence['status_code'];

        if ($expectedFromDioceseId !== null && $fromDioceseId !== $expectedFromDioceseId) {
            return array_merge($base, ['code' => 'RESIDENCE_CHANGED', 'message' => 'Canonical residence no longer matches the sending diocese of this transfer.']);
        }

        $open = $this->findOpenTransferForPerson($personId);
        if ($open !== null) {
            $base['open_transfer_id'] = (int) $open['id'];
            if ($requireNoOpenTransfer) {
                return array_merge($base, ['code' => 'OPEN_TRANSFER_EXISTS', 'message' => 'An open clergy transfer request already exists for this person.']);
            }
        }

        $base['eligible'] = true;

        return $base;
    }

    /**
     * Any suspended or inhibited standing windows overlapping the last 3 years,
     * surfaced at issuance to inform the Canon III.9.4.a / III.7.6.b.1 certification.
     *
     * @return list<array<string, mixed>>
     */
    public function recentDisciplinaryHistory(int $personId, ?string $asOf = null): array
    {
        if ($personId <= 0 || ! $this->db->tableExists('clergy_canonical_status')) {
            return [];
        }

        $date = $asOf !== null && $this->isValidDate($asOf) ? $asOf : date('Y-m-d');
        $threeYearsAgo = (new \DateTimeImmutable($date))->modify('-3 years')->format('Y-m-d');

        return $this->db->table('clergy_canonical_status ccs')
            ->select('ccs.id, ccs.diocese_id, d.name AS diocese_name, ccs.status_code, ccs.effective_from, ccs.effective_to, ccs.lifted_at')
            ->join('diocese d', 'd.id = ccs.diocese_id', 'left')
            ->where('ccs.person_id', $personId)
            ->whereIn('ccs.status_code', ['suspended', 'inhibited'])
            ->groupStart()
                ->where('ccs.effective_to IS NULL', null, false)
                ->orWhere('ccs.effective_to >=', $threeYearsAgo)
            ->groupEnd()
            ->orderBy('ccs.effective_from', 'DESC')
            ->get()
            ->getResultArray();
    }

    /**
     * Preview what will be auto-ended (and what parish staff roles should be reviewed)
     * in the sending diocese when a transfer is accepted.
     *
     * @return array{
     *   clergy_offices: list<array<string, mixed>>,
     *   committee_seats: list<array<string, mixed>>,
     *   parish_staff_roles: list<array<string, mixed>>
     * }
     */
    public function sendingConsequences(int $personId, int $userId, int $fromDioceseId): array
    {
        $offices = $this->findActiveSendingClergyOffices($personId, $userId, $fromDioceseId);

        $seats = $this->db->table('leadership_position')
            ->select('id, title, role_code, started_at, ended_at')
            ->where('scope_type', 'diocese')
            ->where('diocese_id', $fromDioceseId)
            ->where('person_id', $personId)
            ->whereIn('role_code', StandingCommitteeService::ROLE_CODES)
            ->where('active', 1)
            ->where('revoked_at IS NULL', null, false)
            ->get()
            ->getResultArray();

        $staffRoles = [];
        if ($personId > 0 && $this->db->tableExists('parish_affiliation')) {
            $staffRoles = $this->db->table('parish_affiliation pa')
                ->select('pa.parish_id, p.name AS parish_name, pa.membership_status')
                ->join('parish p', 'p.id = pa.parish_id', 'inner')
                ->where('pa.person_id', $personId)
                ->where('p.diocese_id', $fromDioceseId)
                ->where('pa.end_date IS NULL', null, false)
                ->get()
                ->getResultArray();
        }

        return [
            'clergy_offices'     => $offices,
            'committee_seats'    => $seats,
            'parish_staff_roles' => $staffRoles,
        ];
    }

    /**
     * Canonical Letters Dimissory text per Canon III.9.4.a (priests) / III.7.6.b.1 (deacons).
     */
    public function renderLettersDimissoryText(array $transfer): string
    {
        $name = trim((string) ($transfer['cleric_name'] ?? 'The Applicant'));
        $orderLabel = (($transfer['order_code'] ?? 'priest') === 'deacon') ? 'Deacon' : 'Priest';
        $fromDiocese = trim((string) ($transfer['from_diocese_name'] ?? 'the Diocese'));
        $issuedOn = (string) ($transfer['issued_on'] ?? date('Y-m-d'));

        return sprintf(
            'I hereby certify that %s, who has signified to me the desire to be transferred to the Ecclesiastical Authority of %s, '
            . 'is a %s of the Diocese of %s in regular standing, and has not, so far as I know or believe, been justly liable to evil report, '
            . 'for error in religion or for viciousness of life, for the last three years. (Issued %s)',
            $name,
            trim((string) ($transfer['to_diocese_name'] ?? 'the receiving Diocese')),
            $orderLabel,
            $fromDiocese,
            $issuedOn
        );
    }

    /**
     * Canonical Certificate of Transfer per Canon III.9.4.e.
     */
    public function renderTransferCertificateText(array $transfer): string
    {
        $name = trim((string) ($transfer['cleric_name'] ?? 'The Applicant'));
        $orderLabel = (($transfer['order_code'] ?? 'priest') === 'deacon') ? 'Deacon' : 'Priest';
        $certDate = (string) ($transfer['certificate_issued_on'] ?? $transfer['accepted_on'] ?? date('Y-m-d'));

        return sprintf(
            'I hereby certify that %s has been canonically transferred to my jurisdiction and is a %s in good standing. (Issued %s)',
            $name,
            $orderLabel,
            $certDate
        );
    }

    /**
     * Cleric self-service initiation (Canons III.9.4 / III.7.6.b).
     */
    public function requestTransfer(
        int $userId,
        int $toDioceseId,
        bool $calledToCure = false,
        ?int $toParishId = null,
        ?string $requestEvidence = null
    ): ?int {
        $this->clearError();

        $eligibility = $this->resolveEligibility($userId, null, true);
        if (! $eligibility['eligible']) {
            return $this->fail((string) $eligibility['code'], (string) $eligibility['message']);
        }

        $personId = (int) $eligibility['person_id'];
        $fromDioceseId = (int) $eligibility['from_diocese_id'];

        if ($toDioceseId <= 0 || $this->db->table('diocese')->where('id', $toDioceseId)->countAllResults() === 0) {
            return $this->fail('INVALID_TARGET_DIOCESE', 'Selected receiving diocese does not exist.');
        }
        if ($toDioceseId === $fromDioceseId) {
            return $this->fail('SAME_DIOCESE_TRANSFER', 'Receiving diocese must be different from your current diocese of canonical residence.');
        }

        $cleanParishId = ($toParishId !== null && $toParishId > 0) ? $toParishId : null;
        if ($cleanParishId !== null) {
            $parish = $this->db->table('parish')->select('id, diocese_id')->where('id', $cleanParishId)->get()->getRowArray();
            if (! is_array($parish) || (int) ($parish['diocese_id'] ?? 0) !== $toDioceseId) {
                return $this->fail('INVALID_TARGET_PARISH', 'Selected parish does not belong to the receiving diocese.');
            }
        }

        $cleanEvidence = $requestEvidence !== null ? trim($requestEvidence) : null;
        if ($cleanEvidence === '') {
            $cleanEvidence = null;
        }
        if ($cleanEvidence !== null && strlen($cleanEvidence) > 255) {
            return $this->fail('INVALID_EVIDENCE_REFERENCE', 'Request evidence reference cannot exceed 255 characters.');
        }

        $now = date('Y-m-d H:i:s');
        $this->db->transBegin();
        try {
            if ($this->db->DBDriver === 'MySQLi') {
                $this->db->query('SELECT id FROM person WHERE id = ? FOR UPDATE', [$personId]);
            }

            if ($this->findOpenTransferForPerson($personId) !== null) {
                $this->db->transRollback();
                return $this->fail('OPEN_TRANSFER_EXISTS', 'An open clergy transfer request already exists for this person.');
            }

            $this->db->table('clergy_transfer')->insert([
                'person_id'                  => $personId,
                'user_id'                    => $userId,
                'order_code'                 => (string) $eligibility['order_code'],
                'from_diocese_id'            => $fromDioceseId,
                'to_diocese_id'              => $toDioceseId,
                'to_parish_id'               => $cleanParishId,
                'called_to_cure'             => $calledToCure ? 1 : 0,
                'status_code'                => 'requested',
                'request_evidence_reference' => $cleanEvidence,
                'initiated_by_user_id'       => $userId,
                'initiation_channel'         => 'cleric_portal',
                'signified_on'               => date('Y-m-d'),
                'signification_method'       => 'portal',
                'prior_refusal_cleared'      => 0,
                'created_at'                 => $now,
                'updated_at'                 => $now,
            ]);

            $transferId = (int) $this->db->insertID();
            if ($this->db->transStatus() === false || $transferId <= 0) {
                $this->db->transRollback();
                return $this->fail('PERSISTENCE_FAILED', 'Unable to create transfer request.');
            }

            $this->db->transCommit();
            $this->notify('requested', $this->findDetailed($transferId) ?? []);
            return $transferId;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            log_message('error', 'ClergyTransferService::requestTransfer failed: ' . $e->getMessage());
            return $this->fail('PERSISTENCE_FAILED', 'Unable to create transfer request.');
        }
    }

    /**
     * Diocesan-office intake documenting a cleric's signified desire to transfer
     * (Canons III.9.4.a / III.7.6.b.1) for both portal-linked and non-portal clerics.
     */
    public function initiateByDiocese(
        int $actorId,
        int $fromDioceseId,
        int $personId,
        int $toDioceseId,
        string $signifiedOn,
        string $significationMethod,
        string $requestEvidence,
        bool $calledToCure = false,
        ?int $toParishId = null,
        ?string $pensionRef = null,
        ?string $lettersEvidenceRef = null
    ): ?int {
        $this->clearError();

        if (! $this->authority->canProcessTransfers($actorId, $fromDioceseId, $personId)) {
            return $this->fail('AUTHORITY_REQUIRED', 'Only authorized sending-diocese transfer officers may initiate a transfer dossier.');
        }

        if (! $this->isValidDate($signifiedOn) || $signifiedOn > date('Y-m-d')) {
            return $this->fail('INVALID_DATE', 'A valid signification date (YYYY-MM-DD, not in the future) is required.');
        }

        if (! in_array($significationMethod, ClergyTransferModel::SIGNIFICATION_METHODS, true)) {
            return $this->fail('INVALID_SIGNIFICATION_METHOD', 'A valid signification method is required.');
        }

        $cleanEvidence = trim($requestEvidence);
        if ($cleanEvidence === '' || strlen($cleanEvidence) > 255) {
            return $this->fail('EVIDENCE_REQUIRED', 'Documentary evidence of the cleric\'s signified desire is required (max 255 characters).');
        }

        $cleanPension = $pensionRef !== null ? trim($pensionRef) : null;
        if ($cleanPension === '') {
            $cleanPension = null;
        }
        if ($cleanPension !== null && strlen($cleanPension) > 255) {
            return $this->fail('PENSION_STATEMENT_REQUIRED', 'Church Pension Fund reference cannot exceed 255 characters.');
        }

        $cleanLetters = $lettersEvidenceRef !== null ? trim($lettersEvidenceRef) : null;
        if ($cleanLetters === '') {
            $cleanLetters = null;
        }
        if ($cleanLetters !== null && strlen($cleanLetters) > 255) {
            return $this->fail('LETTERS_EVIDENCE_REQUIRED', 'Letters Dimissory reference cannot exceed 255 characters.');
        }

        if (! $this->hasActiveResidenceInDiocese($personId, $fromDioceseId)) {
            return $this->fail('CLERIC_OUT_OF_SCOPE', 'Selected cleric is not canonically resident in this diocese.');
        }

        $eligibility = $this->resolveEligibilityForPerson($personId, $fromDioceseId, true, false);
        if (! $eligibility['eligible']) {
            return $this->fail((string) $eligibility['code'], (string) $eligibility['message']);
        }

        if ($toDioceseId <= 0 || $this->db->table('diocese')->where('id', $toDioceseId)->countAllResults() === 0) {
            return $this->fail('INVALID_TARGET_DIOCESE', 'Selected receiving diocese does not exist.');
        }
        if ($toDioceseId === $fromDioceseId) {
            return $this->fail('SAME_DIOCESE_TRANSFER', 'Receiving diocese must be different from the current diocese of canonical residence.');
        }

        $cleanParishId = ($toParishId !== null && $toParishId > 0) ? $toParishId : null;
        if ($cleanParishId !== null) {
            $parish = $this->db->table('parish')->select('id, diocese_id')->where('id', $cleanParishId)->get()->getRowArray();
            if (! is_array($parish) || (int) ($parish['diocese_id'] ?? 0) !== $toDioceseId) {
                return $this->fail('INVALID_TARGET_PARISH', 'Selected parish does not belong to the receiving diocese.');
            }
        }

        $linkedUserId = (int) ($eligibility['user_id'] ?? 0);
        $now = date('Y-m-d H:i:s');
        $this->db->transBegin();
        try {
            if ($this->db->DBDriver === 'MySQLi') {
                $this->db->query('SELECT id FROM person WHERE id = ? FOR UPDATE', [$personId]);
            }

            if ($this->findOpenTransferForPerson($personId) !== null) {
                $this->db->transRollback();
                return $this->fail('OPEN_TRANSFER_EXISTS', 'An open clergy transfer request already exists for this person.');
            }

            $this->db->table('clergy_transfer')->insert([
                'person_id'                   => $personId,
                'user_id'                     => $linkedUserId > 0 ? $linkedUserId : null,
                'order_code'                  => (string) $eligibility['order_code'],
                'from_diocese_id'             => $fromDioceseId,
                'to_diocese_id'               => $toDioceseId,
                'to_parish_id'                => $cleanParishId,
                'called_to_cure'              => $calledToCure ? 1 : 0,
                'status_code'                 => 'requested',
                'request_evidence_reference'  => $cleanEvidence,
                'initiated_by_user_id'        => $actorId,
                'initiation_channel'          => 'diocesan_office',
                'signified_on'                => $signifiedOn,
                'signification_method'        => $significationMethod,
                'pension_statement_reference' => $cleanPension,
                'letters_evidence_reference'  => $cleanLetters,
                'prepared_by_user_id'         => ($cleanPension !== null || $cleanLetters !== null) ? $actorId : null,
                'prior_refusal_cleared'       => 0,
                'created_at'                  => $now,
                'updated_at'                  => $now,
            ]);

            $transferId = (int) $this->db->insertID();
            if ($this->db->transStatus() === false || $transferId <= 0) {
                $this->db->transRollback();
                return $this->fail('PERSISTENCE_FAILED', 'Unable to initiate transfer dossier.');
            }

            $this->db->transCommit();
            $this->recordAuditEvent('clergy.transfer.initiated_by_diocese', $transferId, $actorId, [
                'initiation_channel'   => 'diocesan_office',
                'signified_on'         => $signifiedOn,
                'signification_method' => $significationMethod,
                'from_diocese_id'      => $fromDioceseId,
                'to_diocese_id'        => $toDioceseId,
            ]);
            $this->notify('requested', $this->findDetailed($transferId) ?? []);
            return $transferId;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            log_message('error', 'ClergyTransferService::initiateByDiocese failed: ' . $e->getMessage());
            return $this->fail('PERSISTENCE_FAILED', 'Unable to initiate transfer dossier.');
        }
    }

    /**
     * Sending diocesan transfer processor stages CPG / dossier references on a requested transfer
     * before the Ordinary (or Standing Committee) signs and issues Letters Dimissory.
     */
    public function saveDraftPreparation(
        int $transferId,
        int $actorId,
        ?string $pensionRef,
        ?string $lettersEvidenceRef
    ): bool {
        $this->clearError();

        $cleanPension = $pensionRef !== null ? trim($pensionRef) : null;
        if ($cleanPension === '') {
            $cleanPension = null;
        }
        $cleanLetters = $lettersEvidenceRef !== null ? trim($lettersEvidenceRef) : null;
        if ($cleanLetters === '') {
            $cleanLetters = null;
        }

        if ($cleanPension === null && $cleanLetters === null) {
            return $this->failBool('EVIDENCE_REQUIRED', 'Provide a Church Pension Fund or Letters Dimissory evidence reference to stage.');
        }
        if ($cleanPension !== null && strlen($cleanPension) > 255) {
            return $this->failBool('PENSION_STATEMENT_REQUIRED', 'Church Pension Fund reference cannot exceed 255 characters.');
        }
        if ($cleanLetters !== null && strlen($cleanLetters) > 255) {
            return $this->failBool('LETTERS_EVIDENCE_REQUIRED', 'Letters Dimissory reference cannot exceed 255 characters.');
        }

        $this->db->transBegin();
        try {
            $transfer = $this->lockTransfer($transferId);
            if ($transfer === null) {
                $this->db->transRollback();
                return $this->failBool('NOT_FOUND', 'Transfer request not found.');
            }
            if ($transfer['status_code'] !== 'requested') {
                $this->db->transRollback();
                return $this->failBool('INVALID_STATE', 'Draft preparation can only be saved while the transfer is requested.');
            }

            $fromDioceseId = (int) $transfer['from_diocese_id'];
            $personId = (int) $transfer['person_id'];
            if (! $this->authority->canProcessTransfers($actorId, $fromDioceseId, $personId)) {
                $this->db->transRollback();
                return $this->failBool('AUTHORITY_REQUIRED', 'Only authorized sending-diocese transfer officers may prepare this dossier.');
            }

            $hasIssueAttestations = $this->db->table('clergy_transfer_attestation')
                ->where('transfer_id', $transferId)
                ->where('action', 'issue')
                ->countAllResults() > 0;
            if ($hasIssueAttestations) {
                $this->db->transRollback();
                return $this->failBool('DRAFT_LOCKED_BY_ATTESTATION', 'Draft references cannot be modified after Standing Committee issuance attestations have begun.');
            }

            $update = [
                'prepared_by_user_id' => $actorId,
                'updated_at'          => date('Y-m-d H:i:s'),
            ];
            if ($cleanPension !== null) {
                $update['pension_statement_reference'] = $cleanPension;
            }
            if ($cleanLetters !== null) {
                $update['letters_evidence_reference'] = $cleanLetters;
            }

            $this->db->table('clergy_transfer')
                ->where('id', $transferId)
                ->where('status_code', 'requested')
                ->update($update);

            if ($this->db->affectedRows() === 0 || $this->db->transStatus() === false) {
                $this->db->transRollback();
                return $this->failBool('CONFLICT', 'Unable to save draft preparation for this transfer.');
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            log_message('error', 'ClergyTransferService::saveDraftPreparation failed: ' . $e->getMessage());
            return $this->failBool('PERSISTENCE_FAILED', 'Unable to save draft preparation for this transfer.');
        }

        $this->recordAuditEvent('clergy.transfer.draft_prepared', $transferId, $actorId, [
            'has_pension_ref' => $cleanPension !== null,
            'has_letters_ref' => $cleanLetters !== null,
        ]);

        return true;
    }

    /**
     * Record physical or electronic delivery of issued Letters Dimissory to the cleric.
     */
    public function recordDelivery(
        int $transferId,
        int $actorId,
        string $deliveryMethod,
        ?string $deliveryReference = null,
        ?string $deliveredAt = null,
        bool $resendNotice = false
    ): bool {
        $this->clearError();

        if (! in_array($deliveryMethod, ClergyTransferModel::DELIVERY_METHODS, true)) {
            return $this->failBool('INVALID_DELIVERY_METHOD', 'A valid delivery method is required.');
        }

        $cleanRef = $deliveryReference !== null ? trim($deliveryReference) : null;
        if ($cleanRef === '') {
            $cleanRef = null;
        }
        if ($cleanRef !== null && strlen($cleanRef) > 255) {
            return $this->failBool('EVIDENCE_REQUIRED', 'Delivery reference cannot exceed 255 characters.');
        }

        $now = date('Y-m-d H:i:s');
        $effectiveDeliveredAt = $now;
        if ($deliveredAt !== null && trim($deliveredAt) !== '') {
            $raw = trim($deliveredAt);
            if ($this->isValidDate($raw)) {
                if ($raw > date('Y-m-d')) {
                    return $this->failBool('INVALID_DATE', 'Delivery date cannot be in the future.');
                }
                $effectiveDeliveredAt = $raw . ' 00:00:00';
            } else {
                $dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw);
                if ($dt === false || $dt->format('Y-m-d H:i:s') !== $raw || $raw > $now) {
                    return $this->failBool('INVALID_DATE', 'A valid delivery date/timestamp (not in the future) is required.');
                }
                $effectiveDeliveredAt = $raw;
            }
        }

        $transfer = $this->findDetailed($transferId);
        if ($transfer === null) {
            return $this->failBool('NOT_FOUND', 'Transfer request not found.');
        }
        if (! in_array($transfer['status_code'], ['issued', 'on_hold', 'accepted'], true)) {
            return $this->failBool('INVALID_STATE', 'Delivery can only be recorded after Letters Dimissory have been issued.');
        }
        if ($resendNotice && $transfer['status_code'] !== 'issued') {
            return $this->failBool('INVALID_STATE', 'Issued Letters Dimissory notices can only be resent while the transfer is in issued status.');
        }
        if (! empty($transfer['issued_on']) && substr($effectiveDeliveredAt, 0, 10) < (string) $transfer['issued_on']) {
            return $this->failBool('INVALID_DATE', 'Delivery date cannot precede the date Letters Dimissory were issued.');
        }

        $fromDioceseId = (int) $transfer['from_diocese_id'];
        $personId = (int) $transfer['person_id'];
        if (! $this->authority->canProcessTransfers($actorId, $fromDioceseId, $personId)) {
            return $this->failBool('AUTHORITY_REQUIRED', 'Only authorized sending-diocese transfer officers may record delivery.');
        }

        if ($deliveryMethod === 'portal_and_email') {
            $portalUid = (int) ($transfer['user_id'] ?? 0);
            if ($portalUid <= 0) {
                $link = $this->resolveUnambiguousUserIdForPerson($personId);
                $portalUid = $link['ok'] ? $link['user_id'] : 0;
            }
            if ($portalUid <= 0 || ! $this->committee->activeAccount($portalUid)) {
                return $this->failBool('PORTAL_ACCOUNT_REQUIRED', 'Portal delivery requires an active portal account for this cleric.');
            }
        }

        $this->db->table('clergy_transfer')
            ->where('id', $transferId)
            ->whereIn('status_code', ['issued', 'on_hold', 'accepted'])
            ->update([
                'delivered_to_cleric_at' => $effectiveDeliveredAt,
                'delivered_by_user_id'   => $actorId,
                'delivery_method'        => $deliveryMethod,
                'delivery_reference'     => $cleanRef,
                'updated_at'             => $now,
            ]);

        if ($this->db->affectedRows() === 0) {
            return $this->failBool('CONFLICT', 'Unable to record delivery for this transfer.');
        }

        $this->recordAuditEvent('clergy.transfer.delivered', $transferId, $actorId, [
            'delivery_method' => $deliveryMethod,
            'delivered_at'    => $effectiveDeliveredAt,
            'resend_notice'   => $resendNotice,
        ]);

        if ($resendNotice) {
            $this->resendClericIssuedNotice($this->findDetailed($transferId) ?? $transfer);
        }

        return true;
    }

    /**
     * Optional non-blocking receiving-side pre-clearance acknowledgement while requested.
     */
    public function acknowledgeIntent(int $transferId, int $actorId): bool
    {
        $this->clearError();

        $transfer = $this->findDetailed($transferId);
        if ($transfer === null) {
            return $this->failBool('NOT_FOUND', 'Transfer request not found.');
        }
        if ($transfer['status_code'] !== 'requested') {
            return $this->failBool('INVALID_STATE', 'Intent can only be acknowledged while the transfer is requested.');
        }

        $toDioceseId = (int) $transfer['to_diocese_id'];
        $personId = (int) $transfer['person_id'];
        $authorized = $this->authority->canActDirectly($actorId, $toDioceseId, $personId)
            || $this->authority->canProcessTransfers($actorId, $toDioceseId, $personId)
            || $this->authority->canActAsCommitteeMember($actorId, $toDioceseId, $personId) !== null;

        if (! $authorized) {
            return $this->failBool('AUTHORITY_REQUIRED', 'Only the receiving Ecclesiastical Authority may acknowledge transfer intent.');
        }

        $now = date('Y-m-d H:i:s');
        $this->db->table('clergy_transfer')
            ->where('id', $transferId)
            ->where('status_code', 'requested')
            ->update([
                'intent_acknowledged_by_user_id' => $actorId,
                'intent_acknowledged_at'         => $now,
                'updated_at'                     => $now,
            ]);

        return $this->db->affectedRows() > 0;
    }

    /**
     * Cleric (or authorized sending diocesan processor with evidence) withdraws an open transfer.
     */
    public function withdraw(int $transferId, int $userId, ?string $evidence = null): bool
    {
        $this->clearError();

        $transfer = $this->findDetailed($transferId);
        if ($transfer === null) {
            return $this->failBool('NOT_FOUND', 'Transfer request not found.');
        }

        $personId = (int) $transfer['person_id'];
        $storedUserId = (int) ($transfer['user_id'] ?? 0);
        $isClericOwner = ($storedUserId > 0 && $storedUserId === $userId)
            || ($userId > 0 && $this->committee->personForUser($userId) === $personId);
        $isOfficeProcessor = ! $isClericOwner
            && $this->authority->canProcessTransfers($userId, (int) $transfer['from_diocese_id'], $personId);

        if (! $isClericOwner && ! $isOfficeProcessor) {
            return $this->failBool('FORBIDDEN', 'Only the requesting cleric or an authorized sending-diocese officer may withdraw this transfer.');
        }
        $cleanEvidence = null;
        if ($isOfficeProcessor) {
            $cleanEvidence = $evidence !== null ? trim($evidence) : '';
            if ($cleanEvidence === '' || strlen($cleanEvidence) > 255) {
                return $this->failBool('EVIDENCE_REQUIRED', 'Documentary evidence of withdrawal is required when recorded by the diocesan office.');
            }
        }
        if (! in_array($transfer['status_code'], ClergyTransferModel::OPEN_STATUSES, true)) {
            return $this->failBool('INVALID_STATE', 'Only an open transfer can be withdrawn.');
        }

        $now = date('Y-m-d H:i:s');
        $updateData = [
            'status_code'          => 'withdrawn',
            'decided_by_user_id'   => $userId,
            'decided_at'           => $now,
            'decision_reason_code' => $isClericOwner ? 'cleric_withdrawn' : 'office_recorded_withdrawal',
            'updated_at'           => $now,
        ];
        if ($isOfficeProcessor && $cleanEvidence !== null) {
            $updateData['withdrawal_evidence_reference'] = $cleanEvidence;
        }

        $this->db->table('clergy_transfer')
            ->where('id', $transferId)
            ->whereIn('status_code', ClergyTransferModel::OPEN_STATUSES)
            ->update($updateData);

        if ($this->db->affectedRows() === 0) {
            return $this->failBool('CONFLICT', 'Transfer state changed before withdrawal completed.');
        }

        if ($isOfficeProcessor) {
            $this->recordAuditEvent('clergy.transfer.office_withdrawn', $transferId, $userId, [
                'decision_reason_code' => 'office_recorded_withdrawal',
            ]);
        }

        $this->notify('withdrawn', $this->findDetailed($transferId) ?? $transfer);

        return true;
    }

    /**
     * Sending Ordinary (or active diocesan delegate) issues Letters Dimissory.
     */
    public function issueLetters(
        int $transferId,
        int $actorId,
        string $lettersEvidence,
        string $pensionStatementRef,
        bool $goodStandingCertified,
        ?string $issuedOn = null
    ): bool {
        $this->clearError();

        $evidence = trim($lettersEvidence);
        $pensionRef = trim($pensionStatementRef);
        if ($evidence === '' || strlen($evidence) > 255) {
            return $this->failBool('LETTERS_EVIDENCE_REQUIRED', 'Letters Dimissory documentary reference is required (max 255 characters).');
        }
        if ($pensionRef === '' || strlen($pensionRef) > 255) {
            return $this->failBool('PENSION_STATEMENT_REQUIRED', 'Church Pension Fund payment record reference is required (Canon III.9.4.a / III.7.6.b.4).');
        }
        if (! $goodStandingCertified) {
            return $this->failBool('GOOD_STANDING_CERTIFICATION_REQUIRED', 'Issuing authority must certify good standing and the three-year canonical testimonial.');
        }

        $issueDate = $issuedOn !== null && $this->isValidDate($issuedOn) ? $issuedOn : date('Y-m-d');
        $validUntil = (new \DateTimeImmutable($issueDate))->modify('+6 months')->format('Y-m-d');
        $now = date('Y-m-d H:i:s');

        $this->db->transBegin();
        try {
            $transfer = $this->lockTransfer($transferId);
            if ($transfer === null) {
                $this->db->transRollback();
                return $this->failBool('NOT_FOUND', 'Transfer request not found.');
            }
            if ($transfer['status_code'] !== 'requested') {
                $this->db->transRollback();
                return $this->failBool('INVALID_STATE', 'Letters Dimissory can only be issued for a requested transfer.');
            }

            $fromDioceseId = (int) $transfer['from_diocese_id'];
            $personId = (int) $transfer['person_id'];
            if (! $this->authority->canActDirectly($actorId, $fromDioceseId, $personId)) {
                $this->db->transRollback();
                return $this->failBool('AUTHORITY_REQUIRED', 'Only the sending diocese Ordinary (or authorized delegate) may issue Letters Dimissory directly.');
            }

            $requirePortal = ((string) ($transfer['initiation_channel'] ?? 'cleric_portal')) === 'cleric_portal';
            $storedUserId = (int) ($transfer['user_id'] ?? 0);
            $eligibility = $this->resolveEligibilityForPerson($personId, $fromDioceseId, false, $requirePortal, $storedUserId > 0 ? $storedUserId : null);
            if (! $eligibility['eligible']) {
                $this->db->transRollback();
                return $this->failBool((string) $eligibility['code'], (string) $eligibility['message']);
            }

            $this->db->table('clergy_transfer')
                ->where('id', $transferId)
                ->where('status_code', 'requested')
                ->update([
                    'status_code'                 => 'issued',
                    'letters_evidence_reference'  => $evidence,
                    'pension_statement_reference' => $pensionRef,
                    'good_standing_certified_at'  => $now,
                    'issued_on'                   => $issueDate,
                    'valid_until'                 => $validUntil,
                    'issued_authority_type'       => EcclesiasticalAuthorityService::TYPE_ORDINARY,
                    'issued_by_user_id'           => $actorId,
                    'issued_attestation_count'    => null,
                    'updated_at'                  => $now,
                ]);

            if ($this->db->affectedRows() === 0 || $this->db->transStatus() === false) {
                $this->db->transRollback();
                return $this->failBool('CONFLICT', 'Transfer state changed before issuance completed.');
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            log_message('error', 'ClergyTransferService::issueLetters failed: ' . $e->getMessage());
            return $this->failBool('PERSISTENCE_FAILED', 'Unable to issue Letters Dimissory.');
        }

        $detailed = $this->findDetailed($transferId) ?? [];
        $this->notify('issued', $detailed);

        return true;
    }

    /**
     * Sending Ecclesiastical Authority refuses to issue Letters Dimissory.
     */
    public function refuseIssuance(int $transferId, int $actorId, string $reasonCode, string $evidence): bool
    {
        $this->clearError();

        if (! in_array($reasonCode, self::REFUSE_REASONS, true)) {
            return $this->failBool('INVALID_REASON_CODE', 'A valid refusal reason code is required.');
        }
        $cleanEvidence = trim($evidence);
        if ($cleanEvidence === '' || strlen($cleanEvidence) > 255) {
            return $this->failBool('EVIDENCE_REQUIRED', 'Documentary reference is required (max 255 characters).');
        }

        $transfer = $this->findDetailed($transferId);
        if ($transfer === null) {
            return $this->failBool('NOT_FOUND', 'Transfer request not found.');
        }
        if ($transfer['status_code'] !== 'requested') {
            return $this->failBool('INVALID_STATE', 'Only a requested transfer can be refused.');
        }

        $fromDioceseId = (int) $transfer['from_diocese_id'];
        $personId = (int) $transfer['person_id'];
        if (! $this->authority->canActDirectly($actorId, $fromDioceseId, $personId)) {
            return $this->failBool('AUTHORITY_REQUIRED', 'Only the sending Ecclesiastical Authority may refuse issuance.');
        }

        $now = date('Y-m-d H:i:s');
        $this->db->table('clergy_transfer')
            ->where('id', $transferId)
            ->where('status_code', 'requested')
            ->update([
                'status_code'                => 'refused',
                'letters_evidence_reference' => $cleanEvidence,
                'decided_by_user_id'         => $actorId,
                'decided_at'                 => $now,
                'decision_reason_code'       => $reasonCode,
                'updated_at'                 => $now,
            ]);

        if ($this->db->affectedRows() === 0) {
            return $this->failBool('CONFLICT', 'Transfer state changed before refusal completed.');
        }

        $this->notify('refused', $this->findDetailed($transferId) ?? $transfer);

        return true;
    }

    /**
     * Receiving Ecclesiastical Authority records presentation/receipt of Letters Dimissory.
     *
     * Canons III.9.4.c / III.7.6.b.3: letters are void only if not presented within
     * 6 months (`received_on <= valid_until`). When `called_to_cure = 1`, Canon III.9.4.d
     * sets the 3-month acceptance expectation (`accept_by = received_on + 3 months`).
     */
    public function markReceived(int $transferId, int $actorId, string $receivedOn): bool
    {
        $this->clearError();

        if (! $this->isValidDate($receivedOn)) {
            return $this->failBool('INVALID_DATE', 'A valid receipt date (YYYY-MM-DD) is required.');
        }

        $today = date('Y-m-d');
        if ($receivedOn > $today) {
            return $this->failBool('INVALID_DATE', 'Receipt date cannot be in the future.');
        }

        $transfer = $this->findDetailed($transferId);
        if ($transfer === null) {
            return $this->failBool('NOT_FOUND', 'Transfer request not found.');
        }
        if ($transfer['status_code'] !== 'issued') {
            return $this->failBool('INVALID_STATE', 'Receipt can only be recorded for issued Letters Dimissory.');
        }

        $toDioceseId = (int) $transfer['to_diocese_id'];
        $personId = (int) $transfer['person_id'];
        if (! $this->authority->canRecordTransferReceipt($actorId, $toDioceseId, $personId)) {
            return $this->failBool('AUTHORITY_REQUIRED', 'Only the receiving Ecclesiastical Authority or an authorized processing delegate may record letter receipt.');
        }

        if (! empty($transfer['issued_on']) && $receivedOn < (string) $transfer['issued_on']) {
            return $this->failBool('INVALID_DATE', 'Receipt date cannot precede the date Letters Dimissory were issued.');
        }
        if (! empty($transfer['valid_until']) && $receivedOn > (string) $transfer['valid_until']) {
            return $this->failBool('LETTERS_VOID', 'Letters Dimissory were presented after the six-month canonical validity deadline.');
        }

        $acceptBy = ! empty($transfer['called_to_cure'])
            ? (new \DateTimeImmutable($receivedOn))->modify('+3 months')->format('Y-m-d')
            : null;

        $this->db->table('clergy_transfer')
            ->where('id', $transferId)
            ->where('status_code', 'issued')
            ->update([
                'received_on' => $receivedOn,
                'accept_by'   => $acceptBy,
                'updated_at'  => date('Y-m-d H:i:s'),
            ]);

        return $this->db->affectedRows() > 0;
    }

    /**
     * Canon III.9.4.d non-terminal hold pending Title IV inquiry on credible information.
     */
    public function placeOnHold(int $transferId, int $actorId, string $evidence): bool
    {
        $this->clearError();
        $this->lastClearedAttestationCount = 0;

        $cleanEvidence = trim($evidence);
        if ($cleanEvidence === '' || strlen($cleanEvidence) > 255) {
            return $this->failBool('EVIDENCE_REQUIRED', 'Documentary reference for the canonical hold is required (max 255 characters).');
        }

        $now = date('Y-m-d H:i:s');
        $this->db->transBegin();
        try {
            $transfer = $this->lockTransfer($transferId);
            if ($transfer === null) {
                $this->db->transRollback();
                return $this->failBool('NOT_FOUND', 'Transfer request not found.');
            }
            if ($transfer['status_code'] !== 'issued') {
                $this->db->transRollback();
                return $this->failBool('INVALID_STATE', 'Only issued Letters Dimissory can be placed on canonical hold.');
            }
            if (empty($transfer['received_on'])) {
                $this->db->transRollback();
                return $this->failBool('RECEIPT_REQUIRED', 'Letters Dimissory must be marked as presented/received before placing a canonical hold.');
            }

            $toDioceseId = (int) $transfer['to_diocese_id'];
            $personId = (int) $transfer['person_id'];
            $authorized = $this->authority->canActDirectly($actorId, $toDioceseId, $personId)
                || $this->authority->canActAsCommitteeOfficer($actorId, $toDioceseId, $personId) !== null;
            if (! $authorized) {
                $this->db->transRollback();
                return $this->failBool('AUTHORITY_REQUIRED', 'Only the receiving Ordinary (or Standing Committee President/Secretary during vacancy) may place a transfer on hold.');
            }

            $cleared = 0;
            if ($this->db->tableExists('clergy_transfer_attestation')) {
                $this->db->table('clergy_transfer_attestation')
                    ->where('transfer_id', $transferId)
                    ->whereIn('action', ['accept', 'decline', 'resume'])
                    ->delete();
                $cleared = $this->db->affectedRows();
                $this->lastClearedAttestationCount = $cleared;
            }

            $update = [
                'status_code'                   => 'on_hold',
                'decision_reason_code'          => 'credible_information',
                'acceptance_evidence_reference' => $cleanEvidence,
                'decided_by_user_id'            => $actorId,
                'decided_at'                    => $now,
                'updated_at'                    => $now,
            ];
            if ($cleared > 0 || ! empty($transfer['accepted_committee_size_snapshot'])) {
                $update['accepted_committee_size_snapshot'] = null;
                $update['prior_refusal_cleared'] = 0;
            }

            $this->db->table('clergy_transfer')
                ->where('id', $transferId)
                ->where('status_code', 'issued')
                ->update($update);

            if ($this->db->affectedRows() === 0 || $this->db->transStatus() === false) {
                $this->db->transRollback();
                return $this->failBool('CONFLICT', 'Transfer state changed before hold was recorded.');
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            log_message('error', 'ClergyTransferService::placeOnHold failed: ' . $e->getMessage());
            return $this->failBool('PERSISTENCE_FAILED', 'Unable to place transfer on canonical hold.');
        }

        $this->notify('on_hold', $this->findDetailed($transferId) ?? []);

        return true;
    }

    /**
     * Release a Canon III.9.4.d hold after exculpation, returning the transfer to 'issued'.
     * During a vacant see, holding release requires Standing Committee majority attestation.
     */
    public function resumeFromHold(int $transferId, int $actorId, string $evidence): bool
    {
        $this->clearError();

        $cleanEvidence = trim($evidence);
        if ($cleanEvidence === '' || strlen($cleanEvidence) > 255) {
            return $this->failBool('EVIDENCE_REQUIRED', 'Documentary reference for exculpation/hold release is required (max 255 characters).');
        }

        $now = date('Y-m-d H:i:s');
        $this->db->transBegin();
        try {
            $transfer = $this->lockTransfer($transferId);
            if ($transfer === null) {
                $this->db->transRollback();
                return $this->failBool('NOT_FOUND', 'Transfer request not found.');
            }
            if ($transfer['status_code'] !== 'on_hold') {
                $this->db->transRollback();
                return $this->failBool('INVALID_STATE', 'Only a transfer on hold can be resumed.');
            }

            $toDioceseId = (int) $transfer['to_diocese_id'];
            $personId = (int) $transfer['person_id'];
            if (! $this->authority->canActDirectly($actorId, $toDioceseId, $personId)) {
                $this->db->transRollback();
                $authority = $this->authority->authorityFor($toDioceseId);
                $msg = $authority['type'] === EcclesiasticalAuthorityService::TYPE_STANDING_COMMITTEE
                    ? 'During a vacancy, releasing a canonical hold requires Standing Committee majority attestation.'
                    : 'Only the receiving Ecclesiastical Authority may release a canonical hold.';
                return $this->failBool('AUTHORITY_REQUIRED', $msg);
            }

            if ($this->db->tableExists('clergy_transfer_attestation')) {
                $this->db->table('clergy_transfer_attestation')
                    ->where('transfer_id', $transferId)
                    ->where('action', 'decline')
                    ->delete();
            }

            $this->db->table('clergy_transfer')
                ->where('id', $transferId)
                ->where('status_code', 'on_hold')
                ->update([
                    'status_code'                   => 'issued',
                    'decision_reason_code'          => null,
                    'acceptance_evidence_reference' => $cleanEvidence,
                    'decided_by_user_id'            => $actorId,
                    'decided_at'                    => $now,
                    'updated_at'                    => $now,
                ]);

            if ($this->db->affectedRows() === 0 || $this->db->transStatus() === false) {
                $this->db->transRollback();
                return $this->failBool('CONFLICT', 'Transfer state changed before hold release completed.');
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            log_message('error', 'ClergyTransferService::resumeFromHold failed: ' . $e->getMessage());
            return $this->failBool('PERSISTENCE_FAILED', 'Unable to release canonical hold.');
        }

        $this->notify('resumed', $this->findDetailed($transferId) ?? []);

        return true;
    }

    /**
     * Issue the Canon III.9.4.e Certificate of Canonical Transfer for an accepted transfer.
     * Required before a transferred priest may be approved for charge of a congregation.
     */
    public function issueTransferCertificate(int $transferId, int $actorId, ?string $issuedOn = null): bool
    {
        $this->clearError();

        $certDate = $issuedOn !== null && trim($issuedOn) !== '' ? trim($issuedOn) : date('Y-m-d');
        if (! $this->isValidDate($certDate) || $certDate > date('Y-m-d')) {
            return $this->failBool('INVALID_DATE', 'A valid certificate issuance date (YYYY-MM-DD, not in the future) is required.');
        }

        $now = date('Y-m-d H:i:s');
        $this->db->transBegin();
        try {
            $transfer = $this->lockTransfer($transferId);
            if ($transfer === null) {
                $this->db->transRollback();
                return $this->failBool('NOT_FOUND', 'Transfer request not found.');
            }
            if ($transfer['status_code'] !== 'accepted') {
                $this->db->transRollback();
                return $this->failBool('INVALID_STATE', 'A Certificate of Canonical Transfer can only be issued after Letters Dimissory have been accepted.');
            }
            if (! empty($transfer['certificate_issued_on'])) {
                $this->db->transRollback();
                return $this->failBool('CERTIFICATE_ALREADY_ISSUED', 'Certificate of Canonical Transfer has already been issued for this transfer.');
            }

            $toDioceseId = (int) $transfer['to_diocese_id'];
            $personId = (int) $transfer['person_id'];
            $authorized = $this->authority->canActDirectly($actorId, $toDioceseId, $personId)
                || $this->authority->canActAsCommitteeOfficer($actorId, $toDioceseId, $personId) !== null;
            if (! $authorized) {
                $this->db->transRollback();
                return $this->failBool('AUTHORITY_REQUIRED', 'Only the receiving Ordinary (or Standing Committee President/Secretary during vacancy) may issue the Certificate of Canonical Transfer.');
            }

            if ($this->authorization->hasSystemWideSuspension($personId)) {
                $this->db->transRollback();
                return $this->failBool('DISQUALIFYING_STANDING', 'Cleric has an active suspension or inhibition and cannot receive a Certificate of Canonical Transfer.');
            }

            if (! empty($transfer['accepted_on']) && $certDate < (string) $transfer['accepted_on']) {
                $this->db->transRollback();
                return $this->failBool('INVALID_DATE', 'Certificate issuance date cannot precede the transfer acceptance date.');
            }

            $this->db->table('clergy_transfer')
                ->where('id', $transferId)
                ->where('status_code', 'accepted')
                ->where('certificate_issued_on IS NULL', null, false)
                ->update([
                    'certificate_issued_on'         => $certDate,
                    'certificate_issued_by_user_id' => $actorId,
                    'updated_at'                    => $now,
                ]);

            if ($this->db->affectedRows() === 0 || $this->db->transStatus() === false) {
                $this->db->transRollback();
                return $this->failBool('CONFLICT', 'Transfer state changed before certificate issuance completed.');
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            log_message('error', 'ClergyTransferService::issueTransferCertificate failed: ' . $e->getMessage());
            return $this->failBool('PERSISTENCE_FAILED', 'Unable to issue Certificate of Canonical Transfer.');
        }

        $this->notify('certificate_issued', $this->findDetailed($transferId) ?? []);

        return true;
    }

    /**
     * Receiving Ordinary (or active diocesan delegate) accepts Letters Dimissory
     * and executes the canonical completion cascade in one transaction.
     */
    public function acceptLetters(
        int $transferId,
        int $actorId,
        string $acceptanceEvidence,
        bool $priorRefusalCleared,
        ?string $receivedOn = null,
        ?string $acceptedOn = null
    ): bool {
        $this->clearError();
        $this->lastEndedPositionIds = [];
        $this->lastAffectedParishIds = [];

        $evidence = trim($acceptanceEvidence);
        if ($evidence === '' || strlen($evidence) > 255) {
            return $this->failBool('ACCEPTANCE_EVIDENCE_REQUIRED', 'Acceptance documentary reference is required (max 255 characters).');
        }
        if (! $priorRefusalCleared) {
            return $this->failBool('PRIOR_REFUSAL_CLEARANCE_REQUIRED', 'Confirmation of Canon III.9.4.f prior-refusal clearance is required.');
        }

        $acceptDate = $acceptedOn !== null && $this->isValidDate($acceptedOn) ? $acceptedOn : date('Y-m-d');

        $this->db->transBegin();
        try {
            $transfer = $this->lockTransfer($transferId);
            if ($transfer === null) {
                $this->db->transRollback();
                return $this->failBool('NOT_FOUND', 'Transfer request not found.');
            }

            $toDioceseId = (int) $transfer['to_diocese_id'];
            $personId = (int) $transfer['person_id'];
            if (! $this->authority->canActDirectly($actorId, $toDioceseId, $personId)) {
                $this->db->transRollback();
                return $this->failBool('AUTHORITY_REQUIRED', 'Only the receiving diocese Ordinary (or authorized delegate) may accept Letters Dimissory directly.');
            }

            $ok = $this->executeAcceptanceLocked(
                $transfer,
                EcclesiasticalAuthorityService::TYPE_ORDINARY,
                $actorId,
                null,
                $evidence,
                $receivedOn,
                $acceptDate
            );
            if (! $ok) {
                $this->db->transRollback();
                return false;
            }

            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                return $this->failBool('PERSISTENCE_FAILED', 'Unable to complete canonical transfer acceptance.');
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            log_message('error', 'ClergyTransferService::acceptLetters failed: ' . $e->getMessage());
            return $this->failBool('PERSISTENCE_FAILED', 'Unable to complete canonical transfer acceptance.');
        }

        $this->notify('accepted', $this->findDetailed($transferId) ?? [], [
            'ended_position_ids'  => $this->lastEndedPositionIds,
            'affected_parish_ids' => $this->lastAffectedParishIds,
        ]);

        return true;
    }

    /**
     * Receiving Ecclesiastical Authority declines Letters Dimissory.
     */
    public function declineLetters(int $transferId, int $actorId, string $reasonCode, string $evidence): bool
    {
        $this->clearError();

        if (! in_array($reasonCode, self::DECLINE_REASONS, true)) {
            return $this->failBool('INVALID_REASON_CODE', 'A valid decline reason code is required.');
        }
        $cleanEvidence = trim($evidence);
        if ($cleanEvidence === '' || strlen($cleanEvidence) > 255) {
            return $this->failBool('EVIDENCE_REQUIRED', 'Documentary reference is required (max 255 characters).');
        }

        $transfer = $this->findDetailed($transferId);
        if ($transfer === null) {
            return $this->failBool('NOT_FOUND', 'Transfer request not found.');
        }
        if (! in_array($transfer['status_code'], ['issued', 'on_hold'], true)) {
            return $this->failBool('INVALID_STATE', 'Only issued or on-hold Letters Dimissory can be declined.');
        }
        if (! empty($transfer['called_to_cure']) && $reasonCode === 'no_ministry_need') {
            return $this->failBool('CURE_DECLINE_DISALLOWED', 'Canon III.9.4.d does not permit declining a priest called to a cure on grounds of no ministry need.');
        }

        $toDioceseId = (int) $transfer['to_diocese_id'];
        $personId = (int) $transfer['person_id'];
        if (! $this->authority->canActDirectly($actorId, $toDioceseId, $personId)) {
            return $this->failBool('AUTHORITY_REQUIRED', 'Only the receiving Ecclesiastical Authority may decline Letters Dimissory.');
        }

        $now = date('Y-m-d H:i:s');
        $this->db->table('clergy_transfer')
            ->where('id', $transferId)
            ->whereIn('status_code', ['issued', 'on_hold'])
            ->update([
                'status_code'                   => 'declined',
                'acceptance_evidence_reference' => $cleanEvidence,
                'decided_by_user_id'            => $actorId,
                'decided_at'                    => $now,
                'decision_reason_code'          => $reasonCode,
                'updated_at'                    => $now,
            ]);

        if ($this->db->affectedRows() === 0) {
            return $this->failBool('CONFLICT', 'Transfer state changed before decline completed.');
        }

        $this->notify('declined', $this->findDetailed($transferId) ?? $transfer);

        return true;
    }

    /**
     * Standing Committee collegial attestation during a vacant see (Constitution Art. IV,
     * Canon III.5.2.a). Executes issuance, refusal, acceptance, decline, or hold release
     * atomically once attestations reach `floor(snapshot / 2) + 1`.
     *
     * @param array<string, mixed> $extra Optional act metadata:
     *   - For 'issue': 'pension_statement_reference', 'good_standing_certified' (bool), 'issued_on'
     *   - For 'accept': 'prior_refusal_cleared' (bool), 'received_on', 'accepted_on'
     *   - For 'refuse'/'decline': 'reason_code'
     *
     * @return array{
     *   ok: bool,
     *   code: ?string,
     *   message: ?string,
     *   executed: bool,
     *   attestation_count: int,
     *   threshold: int,
     *   snapshot_size: int,
     *   status_code: ?string
     * }
     */
    public function attest(
        int $transferId,
        string $action,
        int $memberUserId,
        string $meetingDate,
        string $minutesRef,
        string $evidence,
        array $extra = []
    ): array {
        $this->clearError();
        $this->lastEndedPositionIds = [];
        $this->lastAffectedParishIds = [];

        $failResult = function (string $code, string $message): array {
            $this->lastErrorCode = $code;
            $this->lastErrorMessage = $message;

            return [
                'ok'                => false,
                'code'              => $code,
                'message'           => $message,
                'executed'          => false,
                'attestation_count' => 0,
                'threshold'         => 0,
                'snapshot_size'     => 0,
                'status_code'       => null,
            ];
        };

        if (! in_array($action, ['issue', 'refuse', 'accept', 'decline', 'resume'], true)) {
            return $failResult('INVALID_ACTION', 'Attestation action must be issue, refuse, accept, decline, or resume.');
        }
        if (! $this->isValidDate($meetingDate) || $meetingDate > date('Y-m-d')) {
            return $failResult('INVALID_MEETING_DATE', 'A valid duly-convened meeting date (YYYY-MM-DD, not in the future) is required.');
        }
        $cleanMinutes = trim($minutesRef);
        $cleanEvidence = trim($evidence);
        if ($cleanMinutes === '' || strlen($cleanMinutes) > 255) {
            return $failResult('MINUTES_REFERENCE_REQUIRED', 'Standing Committee meeting minutes reference is required (max 255 characters).');
        }
        if ($cleanEvidence === '' || strlen($cleanEvidence) > 255) {
            return $failResult('EVIDENCE_REQUIRED', 'Documentary reference is required (max 255 characters).');
        }

        $executed = false;
        $newCount = 0;
        $threshold = 0;
        $snapshotSize = 0;
        $finalStatus = null;
        $now = date('Y-m-d H:i:s');

        $this->db->transBegin();
        try {
            $transfer = $this->lockTransfer($transferId);
            if ($transfer === null) {
                $this->db->transRollback();
                return $failResult('NOT_FOUND', 'Transfer request not found.');
            }

            $allowedStatuses = match ($action) {
                'issue', 'refuse' => ['requested'],
                'accept'          => ['issued'],
                'decline'         => ['issued', 'on_hold'],
                'resume'          => ['on_hold'],
            };
            if (! in_array($transfer['status_code'], $allowedStatuses, true)) {
                $this->db->transRollback();
                return $failResult(
                    'INVALID_STATE',
                    sprintf('Transfer must be in %s status for %s attestation.', implode(' or ', $allowedStatuses), $action)
                );
            }

            $targetDioceseId = in_array($action, ['issue', 'refuse'], true)
                ? (int) $transfer['from_diocese_id']
                : (int) $transfer['to_diocese_id'];
            $personId = (int) $transfer['person_id'];

            $authorityInfo = $this->authority->authorityFor($targetDioceseId);
            if ($authorityInfo['type'] !== EcclesiasticalAuthorityService::TYPE_STANDING_COMMITTEE) {
                $this->db->transRollback();
                $reason = $authorityInfo['type'] === EcclesiasticalAuthorityService::TYPE_ORDINARY
                    ? 'Standing Committee attestation is unavailable while a Diocesan Bishop is installed.'
                    : (! empty($authorityInfo['blocked_by_other_bishop'])
                        ? 'Standing Committee does not act as Ecclesiastical Authority while a Coadjutor or Suffragan Bishop is authorized to act.'
                        : 'No active Standing Committee is configured for this diocese.');
                return $failResult('STANDING_COMMITTEE_NOT_AUTHORITY', $reason);
            }

            $seat = $this->authority->canActAsCommitteeMember($memberUserId, $targetDioceseId, $personId);
            if ($seat === null) {
                $this->db->transRollback();
                return $failResult('COMMITTEE_SEAT_REQUIRED', 'Only an active, portal-enabled Standing Committee member (not the transferring cleric) may attest.');
            }

            $memberId = (int) $seat['id'];
            $existing = $this->db->table('clergy_transfer_attestation')
                ->where('transfer_id', $transferId)
                ->where('action', $action)
                ->orderBy('id', 'ASC')
                ->get()
                ->getResultArray();

            foreach ($existing as $row) {
                if ((int) $row['member_id'] === $memberId) {
                    $this->db->transRollback();
                    return $failResult('DUPLICATE_ATTESTATION', 'You have already attested to this act.');
                }
            }

            $snapshotCol = match ($action) {
                'issue'  => 'issued_committee_size_snapshot',
                'accept' => 'accepted_committee_size_snapshot',
                default  => null,
            };

            // Canon III.5.2.a: all attestations for an act belong to one duly convened meeting.
            if ($existing !== []) {
                $first = $existing[0];
                if ((string) $first['meeting_date'] !== $meetingDate || (string) $first['minutes_reference'] !== $cleanMinutes) {
                    $this->db->transRollback();
                    return $failResult(
                        'MEETING_MISMATCH',
                        sprintf(
                            'Attestation meeting date (%s) and minutes reference (%s) must match the first attestation for this act.',
                            (string) $first['meeting_date'],
                            (string) $first['minutes_reference']
                        )
                    );
                }
                $snapshotSize = (int) ($first['committee_size_snapshot'] ?? 0);
                if ($snapshotSize <= 0 && $snapshotCol !== null) {
                    $snapshotSize = (int) ($transfer[$snapshotCol] ?? $transfer['committee_size_snapshot'] ?? 0);
                }
                if ($snapshotSize <= 0) {
                    $snapshotSize = (int) $authorityInfo['active_committee_count'];
                }
            } else {
                $snapshotSize = (int) $authorityInfo['active_committee_count'];
                if ($snapshotCol !== null) {
                    $this->db->table('clergy_transfer')->where('id', $transferId)->update([
                        $snapshotCol              => $snapshotSize,
                        'committee_size_snapshot' => $snapshotSize,
                        'updated_at'              => $now,
                    ]);
                    $transfer[$snapshotCol] = $snapshotSize;
                }
            }

            // Re-verify positive eligibility only for positive issuance/acceptance acts.
            if (in_array($action, ['issue', 'accept'], true)) {
                $requirePortal = ((string) ($transfer['initiation_channel'] ?? 'cleric_portal')) === 'cleric_portal';
                $storedUserId = (int) ($transfer['user_id'] ?? 0);
                $eligibility = $this->resolveEligibilityForPerson((int) $transfer['person_id'], (int) $transfer['from_diocese_id'], false, $requirePortal, $storedUserId > 0 ? $storedUserId : null);
                if (! $eligibility['eligible']) {
                    $this->db->transRollback();
                    return $failResult((string) $eligibility['code'], (string) $eligibility['message']);
                }
            }

            $reasonCode = '';

            // Validate and stage act-specific canonical fields.
            if ($action === 'issue') {
                $pensionRef = trim((string) ($extra['pension_statement_reference'] ?? $transfer['pension_statement_reference'] ?? ''));
                if ($pensionRef === '' || strlen($pensionRef) > 255) {
                    $this->db->transRollback();
                    return $failResult('PENSION_STATEMENT_REQUIRED', 'Church Pension Fund payment record reference is required (Canon III.9.4.a / III.7.6.b.4).');
                }
                $certified = ! empty($extra['good_standing_certified']) || ! empty($transfer['good_standing_certified_at']);
                if (! $certified) {
                    $this->db->transRollback();
                    return $failResult('GOOD_STANDING_CERTIFICATION_REQUIRED', 'Good standing and three-year testimonial certification is required.');
                }

                $this->db->table('clergy_transfer')->where('id', $transferId)->update([
                    'pension_statement_reference' => $pensionRef,
                    'letters_evidence_reference'  => $cleanEvidence,
                    'good_standing_certified_at'  => $transfer['good_standing_certified_at'] ?? $now,
                    'updated_at'                  => $now,
                ]);
                $transfer['pension_statement_reference'] = $pensionRef;
                $transfer['letters_evidence_reference'] = $cleanEvidence;
                $transfer['good_standing_certified_at'] = $transfer['good_standing_certified_at'] ?? $now;
            } elseif ($action === 'accept') {
                $priorCleared = ! empty($extra['prior_refusal_cleared']) || ! empty($transfer['prior_refusal_cleared']);
                if (! $priorCleared) {
                    $this->db->transRollback();
                    return $failResult('PRIOR_REFUSAL_CLEARANCE_REQUIRED', 'Confirmation of Canon III.9.4.f prior-refusal clearance is required.');
                }
                $receivedOnInput = isset($extra['received_on']) && trim((string) $extra['received_on']) !== ''
                    ? trim((string) $extra['received_on'])
                    : null;

                $acceptStageUpdate = [
                    'prior_refusal_cleared'         => 1,
                    'acceptance_evidence_reference' => $cleanEvidence,
                    'updated_at'                    => $now,
                ];

                if (empty($transfer['received_on']) && $receivedOnInput !== null) {
                    if (! $this->isValidDate($receivedOnInput) || $receivedOnInput > date('Y-m-d')) {
                        $this->db->transRollback();
                        return $failResult('INVALID_DATE', 'A valid presentation/receipt date (YYYY-MM-DD, not in the future) is required.');
                    }
                    if (! empty($transfer['issued_on']) && $receivedOnInput < (string) $transfer['issued_on']) {
                        $this->db->transRollback();
                        return $failResult('INVALID_DATE', 'Receipt date cannot precede Letters Dimissory issuance date.');
                    }
                    if (! empty($transfer['valid_until']) && $receivedOnInput > (string) $transfer['valid_until']) {
                        $this->db->transRollback();
                        return $failResult('LETTERS_VOID', 'Letters Dimissory were presented after the six-month canonical validity deadline.');
                    }
                    $acceptBy = ! empty($transfer['called_to_cure'])
                        ? (new \DateTimeImmutable($receivedOnInput))->modify('+3 months')->format('Y-m-d')
                        : ($transfer['accept_by'] ?? null);
                    $acceptStageUpdate['received_on'] = $receivedOnInput;
                    $acceptStageUpdate['accept_by'] = $acceptBy;
                    $transfer['received_on'] = $receivedOnInput;
                    $transfer['accept_by'] = $acceptBy;
                }

                $this->db->table('clergy_transfer')->where('id', $transferId)->update($acceptStageUpdate);
                $transfer['prior_refusal_cleared'] = 1;
                $transfer['acceptance_evidence_reference'] = $cleanEvidence;
            } elseif ($action === 'refuse') {
                $reasonCode = trim((string) ($extra['reason_code'] ?? ''));
                if (! in_array($reasonCode, self::REFUSE_REASONS, true)) {
                    $this->db->transRollback();
                    return $failResult('INVALID_REASON_CODE', 'A valid refusal reason code is required.');
                }
            } elseif ($action === 'decline') {
                $reasonCode = trim((string) ($extra['reason_code'] ?? ''));
                if (! in_array($reasonCode, self::DECLINE_REASONS, true)) {
                    $this->db->transRollback();
                    return $failResult('INVALID_REASON_CODE', 'A valid decline reason code is required.');
                }
                if (! empty($transfer['called_to_cure']) && $reasonCode === 'no_ministry_need') {
                    $this->db->transRollback();
                    return $failResult('CURE_DECLINE_DISALLOWED', 'Canon III.9.4.d does not permit declining a priest called to a cure on grounds of no ministry need.');
                }
            }

            $this->db->table('clergy_transfer_attestation')->insert([
                'transfer_id'             => $transferId,
                'action'                  => $action,
                'member_id'               => $memberId,
                'meeting_date'            => $meetingDate,
                'minutes_reference'       => $cleanMinutes,
                'evidence_reference'      => $cleanEvidence,
                'committee_size_snapshot' => $snapshotSize,
                'attested_at'             => $now,
                'created_at'              => $now,
            ]);

            $newCount = count($existing) + 1;
            $threshold = $this->authority->attestationThreshold($targetDioceseId, $snapshotSize);
            $finalStatus = (string) $transfer['status_code'];

            if ($threshold > 0 && $newCount >= $threshold) {
                if ($action === 'issue') {
                    $issueDate = isset($extra['issued_on']) && $this->isValidDate((string) $extra['issued_on'])
                        ? (string) $extra['issued_on']
                        : date('Y-m-d');
                    $validUntil = (new \DateTimeImmutable($issueDate))->modify('+6 months')->format('Y-m-d');

                    $this->db->table('clergy_transfer')
                        ->where('id', $transferId)
                        ->where('status_code', 'requested')
                        ->update([
                            'status_code'              => 'issued',
                            'issued_on'                => $issueDate,
                            'valid_until'              => $validUntil,
                            'issued_authority_type'    => EcclesiasticalAuthorityService::TYPE_STANDING_COMMITTEE,
                            'issued_by_user_id'        => null,
                            'issued_attestation_count' => $newCount,
                            'updated_at'               => $now,
                        ]);

                    if ($this->db->affectedRows() === 0) {
                        $this->db->transRollback();
                        return $failResult('CONFLICT', 'Transfer state changed before collegial issuance completed.');
                    }
                    $executed = true;
                    $finalStatus = 'issued';
                } elseif ($action === 'accept') {
                    $acceptDate = isset($extra['accepted_on']) && $this->isValidDate((string) $extra['accepted_on'])
                        ? (string) $extra['accepted_on']
                        : date('Y-m-d');
                    $ok = $this->executeAcceptanceLocked(
                        $transfer,
                        EcclesiasticalAuthorityService::TYPE_STANDING_COMMITTEE,
                        null,
                        $newCount,
                        $cleanEvidence,
                        $transfer['received_on'] ?? null,
                        $acceptDate,
                        $memberUserId
                    );
                    if (! $ok) {
                        $this->db->transRollback();
                        return $failResult((string) ($this->lastErrorCode ?? 'ACCEPTANCE_FAILED'), (string) ($this->lastErrorMessage ?? 'Unable to complete acceptance.'));
                    }
                    $executed = true;
                    $finalStatus = 'accepted';
                } elseif ($action === 'refuse') {
                    $this->db->table('clergy_transfer')
                        ->where('id', $transferId)
                        ->where('status_code', 'requested')
                        ->update([
                            'status_code'                => 'refused',
                            'letters_evidence_reference' => $cleanEvidence,
                            'decided_by_user_id'         => null,
                            'decided_at'                 => $now,
                            'decision_reason_code'       => $reasonCode,
                            'updated_at'                 => $now,
                        ]);

                    if ($this->db->affectedRows() === 0) {
                        $this->db->transRollback();
                        return $failResult('CONFLICT', 'Transfer state changed before collegial refusal completed.');
                    }
                    $executed = true;
                    $finalStatus = 'refused';
                } elseif ($action === 'decline') {
                    $this->db->table('clergy_transfer')
                        ->where('id', $transferId)
                        ->whereIn('status_code', ['issued', 'on_hold'])
                        ->update([
                            'status_code'                   => 'declined',
                            'acceptance_evidence_reference' => $cleanEvidence,
                            'decided_by_user_id'            => null,
                            'decided_at'                    => $now,
                            'decision_reason_code'          => $reasonCode,
                            'updated_at'                    => $now,
                        ]);

                    if ($this->db->affectedRows() === 0) {
                        $this->db->transRollback();
                        return $failResult('CONFLICT', 'Transfer state changed before collegial decline completed.');
                    }
                    $executed = true;
                    $finalStatus = 'declined';
                } elseif ($action === 'resume') {
                    $this->db->table('clergy_transfer_attestation')
                        ->where('transfer_id', $transferId)
                        ->where('action', 'decline')
                        ->delete();

                    $this->db->table('clergy_transfer')
                        ->where('id', $transferId)
                        ->where('status_code', 'on_hold')
                        ->update([
                            'status_code'                   => 'issued',
                            'decision_reason_code'          => null,
                            'acceptance_evidence_reference' => $cleanEvidence,
                            'decided_by_user_id'            => null,
                            'decided_at'                    => $now,
                            'updated_at'                    => $now,
                        ]);

                    if ($this->db->affectedRows() === 0) {
                        $this->db->transRollback();
                        return $failResult('CONFLICT', 'Transfer state changed before collegial hold release completed.');
                    }
                    $executed = true;
                    $finalStatus = 'issued';
                }
            }

            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                return $failResult('PERSISTENCE_FAILED', 'Unable to record Standing Committee attestation.');
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            log_message('error', 'ClergyTransferService::attest failed: ' . $e->getMessage());
            return $failResult('PERSISTENCE_FAILED', 'Unable to record Standing Committee attestation.');
        }

        if ($executed) {
            $event = match ($action) {
                'issue'   => 'issued',
                'refuse'  => 'refused',
                'accept'  => 'accepted',
                'decline' => 'declined',
                'resume'  => 'resumed',
            };
            $detailed = $this->findDetailed($transferId) ?? [];
            $this->notify($event, $detailed, [
                'ended_position_ids'  => $this->lastEndedPositionIds,
                'affected_parish_ids' => $this->lastAffectedParishIds,
            ]);
        }

        return [
            'ok'                => true,
            'code'              => null,
            'message'           => null,
            'executed'          => $executed,
            'attestation_count' => $newCount,
            'threshold'         => $threshold,
            'snapshot_size'     => $snapshotSize,
            'status_code'       => $finalStatus,
        ];
    }

    /**
     * Sweep issued Letters Dimissory that were never presented within 6 months
     * (`received_on IS NULL AND valid_until < $asOf`).
     *
     * Canons III.9.4.c / III.7.6.b.3: letters already received on time remain valid
     * past `valid_until` and are never voided by this sweep.
     */
    public function expireVoidLetters(?string $asOf = null): int
    {
        if (! $this->db->tableExists('clergy_transfer')) {
            return 0;
        }

        $today = $asOf !== null && $this->isValidDate($asOf) ? $asOf : date('Y-m-d');
        $now = date('Y-m-d H:i:s');

        $expired = $this->db->table('clergy_transfer')
            ->select('id')
            ->where('status_code', 'issued')
            ->where('received_on IS NULL', null, false)
            ->where('valid_until IS NOT NULL', null, false)
            ->where('valid_until <', $today)
            ->get()
            ->getResultArray();

        $voidedCount = 0;
        foreach ($expired as $row) {
            $id = (int) $row['id'];
            $this->db->table('clergy_transfer')
                ->where('id', $id)
                ->where('status_code', 'issued')
                ->where('received_on IS NULL', null, false)
                ->update([
                    'status_code'          => 'void',
                    'decided_at'           => $now,
                    'decision_reason_code' => 'letters_expired',
                    'updated_at'           => $now,
                ]);
            if ($this->db->affectedRows() > 0) {
                $voidedCount++;
                $detailed = $this->findDetailed($id);
                if ($detailed !== null) {
                    $this->notify('void', $detailed);
                }
            }
        }

        return $voidedCount;
    }

    /**
     * Fetch a transfer row enriched with cleric/diocese/parish labels and attestations.
     *
     * @return array<string, mixed>|null
     */
    public function findDetailed(int $transferId): ?array
    {
        if ($transferId <= 0 || ! $this->db->tableExists('clergy_transfer')) {
            return null;
        }

        $row = $this->db->table('clergy_transfer ct')
            ->select(
                'ct.*, '
                . 'p.nickname AS profile_nickname, p.first_name AS profile_first_name, p.last_name AS profile_last_name, '
                . 'per.email AS person_email, '
                . 'per.first_name AS person_first_name, per.last_name AS person_last_name, '
                . 'ai.secret AS cleric_email, '
                . 'fd.name AS from_diocese_name, td.name AS to_diocese_name, tp.name AS to_parish_name'
            )
            ->join('person per', 'per.id = ct.person_id', 'left')
            ->join('profile p', 'p.user_id = ct.user_id', 'left')
            ->join('auth_identities ai', "ai.user_id = ct.user_id AND ai.type = 'email_password'", 'left')
            ->join('diocese fd', 'fd.id = ct.from_diocese_id', 'left')
            ->join('diocese td', 'td.id = ct.to_diocese_id', 'left')
            ->join('parish tp', 'tp.id = ct.to_parish_id', 'left')
            ->where('ct.id', $transferId)
            ->get()
            ->getRowArray();

        if (! is_array($row)) {
            return null;
        }

        if (! empty($row['person_email'])) {
            $row['person_email'] = PersonContactService::decrypt((string) $row['person_email']);
        }
        if (empty($row['user_id']) && (int) ($row['person_id'] ?? 0) > 0) {
            $profiles = $this->loadCurrentProfilesByPersonIds([(int) $row['person_id']]);
            $prof = $profiles[(int) $row['person_id']] ?? null;
            if (is_array($prof)) {
                $row['profile_nickname'] = $prof['nickname'] ?? null;
                $row['profile_first_name'] = $prof['first_name'] ?? null;
                $row['profile_last_name'] = $prof['last_name'] ?? null;
            }
        }

        $row['cleric_name'] = $this->formatClericName($row);
        $row['attestations'] = $this->listAttestations($transferId);

        return $row;
    }

    /**
     * List transfers for a diocese, split or filtered by direction ('outgoing'|'incoming'|'all')
     * and optional status filter.
     *
     * @return list<array<string, mixed>>
     */
    public function listForDiocese(int $dioceseId, string $direction = 'all', ?string $status = null): array
    {
        if ($dioceseId <= 0 || ! $this->db->tableExists('clergy_transfer')) {
            return [];
        }

        $builder = $this->db->table('clergy_transfer ct')
            ->select(
                'ct.*, '
                . 'p.nickname AS profile_nickname, p.first_name AS profile_first_name, p.last_name AS profile_last_name, '
                . 'per.first_name AS person_first_name, per.last_name AS person_last_name, '
                . 'fd.name AS from_diocese_name, td.name AS to_diocese_name, tp.name AS to_parish_name'
            )
            ->join('person per', 'per.id = ct.person_id', 'left')
            ->join('profile p', 'p.user_id = ct.user_id', 'left')
            ->join('diocese fd', 'fd.id = ct.from_diocese_id', 'left')
            ->join('diocese td', 'td.id = ct.to_diocese_id', 'left')
            ->join('parish tp', 'tp.id = ct.to_parish_id', 'left');

        if ($direction === 'outgoing') {
            $builder->where('ct.from_diocese_id', $dioceseId);
        } elseif ($direction === 'incoming') {
            $builder->where('ct.to_diocese_id', $dioceseId);
        } else {
            $builder->groupStart()
                ->where('ct.from_diocese_id', $dioceseId)
                ->orWhere('ct.to_diocese_id', $dioceseId)
                ->groupEnd();
        }

        if ($status !== null && $status !== '') {
            if ($status === 'open') {
                $builder->whereIn('ct.status_code', ClergyTransferModel::OPEN_STATUSES);
            } else {
                $builder->where('ct.status_code', $status);
            }
        }

        $rows = $builder
            ->orderBy("CASE ct.status_code WHEN 'requested' THEN 1 WHEN 'issued' THEN 2 WHEN 'on_hold' THEN 3 WHEN 'accepted' THEN 4 WHEN 'declined' THEN 5 WHEN 'refused' THEN 6 WHEN 'withdrawn' THEN 7 ELSE 8 END", '', false)
            ->orderBy('ct.updated_at', 'DESC')
            ->orderBy('ct.id', 'DESC')
            ->get()
            ->getResultArray();

        $nullUserPersonIds = [];
        foreach ($rows as $row) {
            if (empty($row['user_id']) && (int) ($row['person_id'] ?? 0) > 0) {
                $nullUserPersonIds[] = (int) $row['person_id'];
            }
        }
        $fallbackProfiles = $this->loadCurrentProfilesByPersonIds($nullUserPersonIds);

        foreach ($rows as &$row) {
            if (empty($row['user_id']) && isset($fallbackProfiles[(int) ($row['person_id'] ?? 0)])) {
                $prof = $fallbackProfiles[(int) $row['person_id']];
                $row['profile_nickname'] = $prof['nickname'] ?? null;
                $row['profile_first_name'] = $prof['first_name'] ?? null;
                $row['profile_last_name'] = $prof['last_name'] ?? null;
            }
            $row['cleric_name'] = $this->formatClericName($row);
        }
        unset($row);

        return $rows;
    }

    /**
     * Paginated, searchable transfer queue for a diocese with batched attestations.
     *
     * @return array{
     *   rows: list<array<string, mixed>>,
     *   total: int,
     *   page: int,
     *   per_page: int,
     *   total_pages: int
     * }
     */
    public function listForDiocesePaginated(
        int $dioceseId,
        string $direction = 'all',
        ?string $status = null,
        ?string $search = null,
        int $page = 1,
        int $perPage = 10,
        ?string $asOf = null
    ): array {
        $allowedPerPage = [10, 25, 50, 100];
        $cleanPerPage = in_array($perPage, $allowedPerPage, true) ? $perPage : 10;
        $cleanPage = max(1, $page);

        if ($dioceseId <= 0 || ! $this->db->tableExists('clergy_transfer')) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => $cleanPerPage, 'total_pages' => 1];
        }

        $today = $asOf !== null && $this->isValidDate($asOf) ? $asOf : date('Y-m-d');
        $soonCutoff = (new \DateTimeImmutable($today))->modify('+30 days')->format('Y-m-d');

        $builder = $this->db->table('clergy_transfer ct')
            ->select(
                'ct.*, '
                . 'p.nickname AS profile_nickname, p.first_name AS profile_first_name, p.last_name AS profile_last_name, '
                . 'per.first_name AS person_first_name, per.last_name AS person_last_name, '
                . 'fd.name AS from_diocese_name, td.name AS to_diocese_name, tp.name AS to_parish_name'
            )
            ->join('person per', 'per.id = ct.person_id', 'left')
            ->join('profile p', 'p.user_id = ct.user_id', 'left')
            ->join('diocese fd', 'fd.id = ct.from_diocese_id', 'left')
            ->join('diocese td', 'td.id = ct.to_diocese_id', 'left')
            ->join('parish tp', 'tp.id = ct.to_parish_id', 'left');

        if ($direction === 'outgoing') {
            $builder->where('ct.from_diocese_id', $dioceseId);
        } elseif ($direction === 'incoming') {
            $builder->where('ct.to_diocese_id', $dioceseId);
        } else {
            $builder->groupStart()
                ->where('ct.from_diocese_id', $dioceseId)
                ->orWhere('ct.to_diocese_id', $dioceseId)
                ->groupEnd();
        }

        $cleanStatus = $status !== null ? trim($status) : '';
        if ($cleanStatus !== '') {
            if ($cleanStatus === 'open') {
                $builder->whereIn('ct.status_code', ClergyTransferModel::OPEN_STATUSES);
            } elseif ($cleanStatus === 'awaiting_certificate') {
                $builder->where('ct.to_diocese_id', $dioceseId)
                    ->where('ct.status_code', 'accepted')
                    ->where('ct.certificate_issued_on IS NULL', null, false);
            } elseif ($cleanStatus === 'expiring_soon') {
                $builder->whereIn('ct.status_code', ['issued', 'on_hold'])
                    ->groupStart()
                        ->groupStart()
                            ->where('ct.received_on IS NULL', null, false)
                            ->where('ct.valid_until IS NOT NULL', null, false)
                            ->where('ct.valid_until >=', $today)
                            ->where('ct.valid_until <=', $soonCutoff)
                        ->groupEnd()
                        ->orGroupStart()
                            ->where('ct.called_to_cure', 1)
                            ->where('ct.accept_by IS NOT NULL', null, false)
                            ->where('ct.accept_by >=', $today)
                            ->where('ct.accept_by <=', $soonCutoff)
                        ->groupEnd()
                    ->groupEnd();
            } else {
                $builder->where('ct.status_code', $cleanStatus);
            }
        }

        $cleanSearch = $search !== null ? strtolower(trim($search)) : '';
        if ($cleanSearch !== '') {
            $builder->groupStart()
                ->like('LOWER(COALESCE(per.first_name, \'\'))', $cleanSearch, 'both', null, false)
                ->orLike('LOWER(COALESCE(per.last_name, \'\'))', $cleanSearch, 'both', null, false)
                ->orLike('LOWER(COALESCE(p.first_name, \'\'))', $cleanSearch, 'both', null, false)
                ->orLike('LOWER(COALESCE(p.last_name, \'\'))', $cleanSearch, 'both', null, false)
                ->orLike('LOWER(COALESCE(p.nickname, \'\'))', $cleanSearch, 'both', null, false)
                ->orLike('LOWER(COALESCE(ct.request_evidence_reference, \'\'))', $cleanSearch, 'both', null, false)
                ->orLike('LOWER(COALESCE(ct.letters_evidence_reference, \'\'))', $cleanSearch, 'both', null, false)
                ->orLike('LOWER(COALESCE(ct.acceptance_evidence_reference, \'\'))', $cleanSearch, 'both', null, false)
                ->orLike('LOWER(COALESCE(ct.pension_statement_reference, \'\'))', $cleanSearch, 'both', null, false)
                ->groupEnd();
        }

        $total = (int) $builder->countAllResults(false);
        $totalPages = max(1, (int) ceil($total / $cleanPerPage));
        if ($cleanPage > $totalPages) {
            $cleanPage = $totalPages;
        }
        $offset = ($cleanPage - 1) * $cleanPerPage;

        $rows = $builder
            ->orderBy("CASE ct.status_code WHEN 'requested' THEN 1 WHEN 'issued' THEN 2 WHEN 'on_hold' THEN 3 WHEN 'accepted' THEN 4 WHEN 'declined' THEN 5 WHEN 'refused' THEN 6 WHEN 'withdrawn' THEN 7 ELSE 8 END", '', false)
            ->orderBy('ct.updated_at', 'DESC')
            ->orderBy('ct.id', 'DESC')
            ->limit($cleanPerPage, $offset)
            ->get()
            ->getResultArray();

        $transferIds = array_map(static fn (array $r): int => (int) ($r['id'] ?? 0), $rows);
        $groupedAttestations = (new ClergyTransferAttestationModel($this->db))->listGroupedByTransferIds($transferIds);
        $nullUserPersonIds = [];
        foreach ($rows as $row) {
            if (empty($row['user_id']) && (int) ($row['person_id'] ?? 0) > 0) {
                $nullUserPersonIds[] = (int) $row['person_id'];
            }
        }
        $fallbackProfiles = $this->loadCurrentProfilesByPersonIds($nullUserPersonIds);

        foreach ($rows as &$row) {
            $tid = (int) ($row['id'] ?? 0);
            if (empty($row['user_id']) && isset($fallbackProfiles[(int) ($row['person_id'] ?? 0)])) {
                $prof = $fallbackProfiles[(int) $row['person_id']];
                $row['profile_nickname'] = $prof['nickname'] ?? null;
                $row['profile_first_name'] = $prof['first_name'] ?? null;
                $row['profile_last_name'] = $prof['last_name'] ?? null;
            }
            $row['cleric_name'] = $this->formatClericName($row);
            $row['attestations'] = $groupedAttestations[$tid] ?? [];
        }
        unset($row);

        return [
            'rows'        => $rows,
            'total'       => $total,
            'page'        => $cleanPage,
            'per_page'    => $cleanPerPage,
            'total_pages' => $totalPages,
        ];
    }

    /**
     * Search priests and deacons with active canonical standing in $dioceseId
     * for diocesan-office transfer intake, annotated with live eligibility.
     *
     * @return list<array<string, mixed>>
     */
    public function searchEligibleClergyForDiocese(int $dioceseId, string $query = '', int $limit = 20): array
    {
        if ($dioceseId <= 0 || ! $this->db->tableExists('clergy_canonical_status') || ! $this->db->tableExists('clergy_ordination')) {
            return [];
        }

        $today = date('Y-m-d');
        $cleanLimit = max(1, min(50, $limit));
        $cleanQuery = strtolower(trim($query));
        $hasProfileTable = $this->db->tableExists('profile');
        $hasProfileDeletedAt = $hasProfileTable && $this->db->fieldExists('deleted_at', 'profile');
        $hasPersonEmailHash = $this->db->fieldExists('email_hash', 'person');

        $matchingProfilePids = [];
        $emailHash = null;
        if ($cleanQuery !== '') {
            $emailHash = str_contains($cleanQuery, '@') ? PersonContactService::emailIndex($cleanQuery) : null;
            if ($hasProfileTable) {
                $profQuery = $this->db->table('profile')->select('person_id')->where('person_id >', 0);
                if ($hasProfileDeletedAt) {
                    $profQuery->where('deleted_at IS NULL', null, false);
                }
                $profQuery->groupStart()
                    ->like('LOWER(COALESCE(first_name, \'\'))', $cleanQuery, 'both', null, false)
                    ->orLike('LOWER(COALESCE(last_name, \'\'))', $cleanQuery, 'both', null, false)
                    ->orLike('LOWER(COALESCE(nickname, \'\'))', $cleanQuery, 'both', null, false)
                    ->groupEnd();
                $matchingProfilePids = array_values(array_unique(array_filter(array_map(
                    static fn (array $r): int => (int) ($r['person_id'] ?? 0),
                    $profQuery->get()->getResultArray()
                ))));
            }
        }

        $builder = $this->db->table('clergy_canonical_status ccs')
            ->select('per.id AS person_id, per.first_name AS person_first_name, per.last_name AS person_last_name, per.email AS person_email')
            ->distinct()
            ->join('person per', 'per.id = ccs.person_id', 'inner')
            ->join('clergy_ordination co', 'co.person_id = per.id', 'inner')
            ->whereIn('co.order_code', ['priest', 'deacon'])
            ->where('co.verification_status', 'verified')
            ->where('co.verified_at IS NOT NULL', null, false)
            ->where('ccs.diocese_id', $dioceseId)
            ->whereIn('ccs.status_code', ['resident', 'retired', 'licensed'])
            ->where('ccs.effective_from <=', $today)
            ->groupStart()
                ->where('ccs.effective_to IS NULL', null, false)
                ->orWhere('ccs.effective_to >=', $today)
            ->groupEnd();

        if ($cleanQuery !== '') {
            $builder->groupStart()
                ->like('LOWER(COALESCE(per.first_name, \'\'))', $cleanQuery, 'both', null, false)
                ->orLike('LOWER(COALESCE(per.last_name, \'\'))', $cleanQuery, 'both', null, false)
                ->orLike('LOWER(COALESCE(per.email, \'\'))', $cleanQuery, 'both', null, false);
            if ($emailHash !== null && $hasPersonEmailHash) {
                $builder->orWhere('per.email_hash', $emailHash);
            }
            if ($matchingProfilePids !== []) {
                $builder->orWhereIn('ccs.person_id', $matchingProfilePids);
            }
            $builder->groupEnd();
        }

        $candidates = $builder->orderBy('per.last_name', 'ASC')
            ->orderBy('per.first_name', 'ASC')
            ->limit($cleanLimit)
            ->get()
            ->getResultArray();

        if ($candidates === []) {
            return [];
        }

        $personIds = array_values(array_unique(array_filter(array_map(
            static fn (array $r): int => (int) ($r['person_id'] ?? 0),
            $candidates
        ))));

        // Batch-load all supporting tables for the candidate slice.
        $profilesByPerson = $this->loadCurrentProfilesByPersonIds($personIds);
        $linksByPerson = [];
        $allCandidateUserIds = [];
        if ($this->db->tableExists('user_person')) {
            foreach ($this->db->table('user_person')->select('user_id, person_id, is_primary')->whereIn('person_id', $personIds)->get()->getResultArray() as $r) {
                $pid = (int) ($r['person_id'] ?? 0);
                $uid = (int) ($r['user_id'] ?? 0);
                if ($pid > 0 && $uid > 0) {
                    $linksByPerson[$pid][$uid] = true;
                    $allCandidateUserIds[$uid] = true;
                }
            }
        }
        if ($this->db->tableExists('profile')) {
            $pLinkQuery = $this->db->table('profile')->select('user_id, person_id')->whereIn('person_id', $personIds)->where('user_id IS NOT NULL', null, false)->where('user_id >', 0);
            if ($this->db->fieldExists('deleted_at', 'profile')) {
                $pLinkQuery->where('deleted_at IS NULL', null, false);
            }
            foreach ($pLinkQuery->get()->getResultArray() as $r) {
                $pid = (int) ($r['person_id'] ?? 0);
                $uid = (int) ($r['user_id'] ?? 0);
                if ($pid > 0 && $uid > 0) {
                    $linksByPerson[$pid][$uid] = true;
                    $allCandidateUserIds[$uid] = true;
                }
            }
        }

        $userIds = array_keys($allCandidateUserIds);
        $authEmailsByUser = [];
        $elevatedByUser = [];
        $activePortalByUser = [];
        $personForUserCache = [];
        if ($userIds !== []) {
            if ($this->db->tableExists('auth_identities')) {
                foreach ($this->db->table('auth_identities')->select('user_id, secret')->where('type', 'email_password')->whereIn('user_id', $userIds)->get()->getResultArray() as $r) {
                    $authEmailsByUser[(int) $r['user_id']] = trim((string) ($r['secret'] ?? ''));
                }
            }
            if ($this->db->tableExists('auth_groups_users')) {
                foreach ($this->db->table('auth_groups_users')->select('user_id')->whereIn('user_id', $userIds)->whereIn('group', self::ELEVATED_GROUPS)->get()->getResultArray() as $r) {
                    $elevatedByUser[(int) $r['user_id']] = true;
                }
            }
            foreach ($userIds as $uid) {
                $activePortalByUser[$uid] = $this->committee->activeAccount($uid);
                $personForUserCache[$uid] = $this->committee->personForUser($uid);
            }
        }

        $verifiedOrdersByPerson = [];
        foreach ($this->db->table('clergy_ordination')->select('person_id, order_code')->whereIn('person_id', $personIds)->where('verification_status', 'verified')->where('verified_at IS NOT NULL', null, false)->get()->getResultArray() as $r) {
            $verifiedOrdersByPerson[(int) $r['person_id']][(string) $r['order_code']] = true;
        }

        $episcopalByPerson = [];
        $episcopalByUser = [];
        if ($this->db->tableExists('leadership_position')) {
            $epQuery = $this->db->table('leadership_position')
                ->select('person_id, user_id')
                ->whereIn('role_code', self::EPISCOPAL_OFFICES)
                ->where('active', 1)
                ->where('revoked_at IS NULL', null, false)
                ->groupStart()->where('started_at IS NULL', null, false)->orWhere('started_at <=', $today)->groupEnd()
                ->groupStart()->where('ended_at IS NULL', null, false)->orWhere('ended_at >=', $today)->groupEnd();
            $epQuery->groupStart()->whereIn('person_id', $personIds);
            if ($userIds !== []) {
                $epQuery->orWhereIn('user_id', $userIds);
            }
            $epQuery->groupEnd();
            foreach ($epQuery->get()->getResultArray() as $r) {
                if ((int) ($r['person_id'] ?? 0) > 0) {
                    $episcopalByPerson[(int) $r['person_id']] = true;
                }
                if ((int) ($r['user_id'] ?? 0) > 0) {
                    $episcopalByUser[(int) $r['user_id']] = true;
                }
            }
        }

        $standingByPerson = [];
        foreach ($this->db->table('clergy_canonical_status')
            ->select('person_id, diocese_id, status_code')
            ->whereIn('person_id', $personIds)
            ->where('effective_from <=', $today)
            ->groupStart()->where('effective_to IS NULL', null, false)->orWhere('effective_to >=', $today)->groupEnd()
            ->get()->getResultArray() as $r) {
            $standingByPerson[(int) $r['person_id']][] = $r;
        }

        $openTransferByPerson = [];
        foreach ($this->db->table('clergy_transfer')->select('id, person_id')->whereIn('person_id', $personIds)->whereIn('status_code', ClergyTransferModel::OPEN_STATUSES)->get()->getResultArray() as $r) {
            $openTransferByPerson[(int) $r['person_id']] = (int) $r['id'];
        }

        $results = [];
        foreach ($candidates as $row) {
            $pid = (int) ($row['person_id'] ?? 0);
            if ($pid <= 0) {
                continue;
            }
            $prof = $profilesByPerson[$pid] ?? null;
            if (is_array($prof)) {
                $row['profile_nickname'] = $prof['nickname'] ?? null;
                $row['profile_first_name'] = $prof['first_name'] ?? null;
                $row['profile_last_name'] = $prof['last_name'] ?? null;
            }

            $distinctUids = array_keys($linksByPerson[$pid] ?? []);
            $linkOk = true;
            $uid = 0;
            if (count($distinctUids) > 1) {
                $linkOk = false;
            } elseif (count($distinctUids) === 1) {
                $uid = (int) $distinctUids[0];
                if (($personForUserCache[$uid] ?? 0) !== $pid) {
                    $linkOk = false;
                }
            }

            $orders = $verifiedOrdersByPerson[$pid] ?? [];
            $orderCode = isset($orders['priest']) ? 'priest' : (isset($orders['deacon']) ? 'deacon' : null);

            $hasSuspension = false;
            $byDiocese = [];
            foreach ($standingByPerson[$pid] ?? [] as $sRow) {
                $sc = (string) ($sRow['status_code'] ?? '');
                if (in_array($sc, ['suspended', 'inhibited'], true)) {
                    $hasSuspension = true;
                }
                $dId = (int) ($sRow['diocese_id'] ?? 0);
                if ($dId > 0) {
                    $byDiocese[$dId][$sc] = true;
                }
            }

            $residentD = [];
            $retiredD = [];
            $licensedD = [];
            foreach ($byDiocese as $dId => $codes) {
                if (isset($codes['transferred'])) {
                    continue;
                }
                if (isset($codes['retired'])) {
                    $retiredD[] = $dId;
                } elseif (isset($codes['resident'])) {
                    $residentD[] = $dId;
                } elseif (isset($codes['licensed'])) {
                    $licensedD[] = $dId;
                }
            }

            $residenceStatus = null;
            $fromDiocese = null;
            $residenceErr = null;
            if ($residentD !== []) {
                if (count($residentD) > 1) {
                    $residenceErr = ['MULTIPLE_RESIDENCE_DRIFT', 'Multiple dioceses record active resident standing for this cleric.'];
                } else {
                    $fromDiocese = $residentD[0];
                    $residenceStatus = 'resident';
                }
            } elseif ($retiredD !== []) {
                if (count($retiredD) > 1) {
                    $residenceErr = ['MULTIPLE_RESIDENCE_DRIFT', 'Multiple dioceses record active retired standing for this cleric.'];
                } else {
                    $fromDiocese = $retiredD[0];
                    $residenceStatus = 'retired';
                }
            } elseif ($licensedD !== []) {
                if (count($licensedD) > 1) {
                    $residenceErr = ['MULTIPLE_RESIDENCE_DRIFT', 'Multiple dioceses record active licensed standing without a single diocese of canonical residence.'];
                } else {
                    $fromDiocese = $licensedD[0];
                    $residenceStatus = 'licensed';
                }
            } else {
                $residenceErr = ['NO_CANONICAL_RESIDENCE', 'No active diocese of canonical residence was found for this cleric.'];
            }

            $eligible = false;
            $code = null;
            $msg = null;
            if (! $linkOk) {
                $code = 'PERSON_IDENTITY_MISSING';
                $msg = 'No unambiguous canonical person record was found for this cleric.';
            } elseif ($uid > 0 && ! empty($elevatedByUser[$uid])) {
                $code = 'ELEVATED_ADMIN_BLOCKED';
                $msg = 'Elevated administrative roles must be removed before transferring between dioceses.';
            } elseif (isset($orders['bishop']) || isset($episcopalByPerson[$pid]) || ($uid > 0 && isset($episcopalByUser[$uid]))) {
                $code = 'BISHOP_EXCLUDED';
                $msg = 'Bishops and active episcopal officeholders cannot transfer through this workflow.';
            } elseif ($orderCode === null) {
                $code = 'UNVERIFIED_ORDER';
                $msg = 'A verified priest or deacon ordination record is required.';
            } elseif ($hasSuspension) {
                $code = 'DISQUALIFYING_STANDING';
                $msg = 'Cleric has an active suspension or inhibition and is not in good standing.';
            } elseif ($residenceErr !== null) {
                [$code, $msg] = $residenceErr;
            } elseif ($fromDiocese !== $dioceseId) {
                $code = 'RESIDENCE_CHANGED';
                $msg = 'Canonical residence no longer matches the sending diocese of this transfer.';
            } elseif (isset($openTransferByPerson[$pid])) {
                $code = 'OPEN_TRANSFER_EXISTS';
                $msg = 'An open clergy transfer request already exists for this person.';
            } else {
                $eligible = true;
            }

            $decryptedEmail = PersonContactService::decrypt($row['person_email'] ?? null);
            $email = trim((string) ($decryptedEmail ?? ''));
            if ($email === '' && $uid > 0) {
                $email = $authEmailsByUser[$uid] ?? '';
            }

            $results[] = [
                'person_id'        => $pid,
                'user_id'          => $uid > 0 ? $uid : null,
                'name'             => $this->formatClericName($row),
                'email'            => $email !== '' ? $email : null,
                'order_code'       => $orderCode,
                'residence_status' => $residenceStatus,
                'eligible'         => $eligible,
                'ineligible_code'  => $code,
                'ineligible_msg'   => $msg,
            ];
        }

        return $results;
    }

    /**
     * Redacted audit trail entries for a transfer dossier.
     *
     * @return list<array<string, mixed>>
     */
    public function getAuditTimeline(int $transferId, int $limit = 50): array
    {
        if ($transferId <= 0 || ! $this->db->tableExists('audit_log')) {
            return [];
        }

        $cleanLimit = max(1, min(200, $limit));

        return $this->db->table('audit_log al')
            ->select(
                'al.id, al.user_id, al.action, al.entity_type, al.entity_id, al.new_values, al.created_at, '
                . 'COALESCE(p.nickname, p.first_name) AS actor_first_name, p.last_name AS actor_last_name'
            )
            ->join('profile p', 'p.user_id = al.user_id', 'left')
            ->where('al.entity_type', 'clergy_transfer')
            ->where('al.entity_id', $transferId)
            ->orderBy('al.created_at', 'DESC')
            ->orderBy('al.id', 'DESC')
            ->limit($cleanLimit)
            ->get()
            ->getResultArray();
    }

    /**
     * List all transfers (open and historical) for a specific person.
     *
     * @return list<array<string, mixed>>
     */
    public function listForPerson(int $personId): array
    {
        if ($personId <= 0 || ! $this->db->tableExists('clergy_transfer')) {
            return [];
        }

        return $this->db->table('clergy_transfer ct')
            ->select('ct.*, fd.name AS from_diocese_name, td.name AS to_diocese_name, tp.name AS to_parish_name')
            ->join('diocese fd', 'fd.id = ct.from_diocese_id', 'left')
            ->join('diocese td', 'td.id = ct.to_diocese_id', 'left')
            ->join('parish tp', 'tp.id = ct.to_parish_id', 'left')
            ->where('ct.person_id', $personId)
            ->orderBy('ct.id', 'DESC')
            ->get()
            ->getResultArray();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAttestations(int $transferId, ?string $action = null): array
    {
        if ($transferId <= 0 || ! $this->db->tableExists('clergy_transfer_attestation')) {
            return [];
        }

        $builder = $this->db->table('clergy_transfer_attestation cta')
            ->select(
                'cta.*, lp.user_id, lp.role_code, lp.member_class, '
                . 'COALESCE(p.nickname, p.first_name) AS first_name, p.last_name'
            )
            ->join('leadership_position lp', 'lp.id = cta.member_id', 'left')
            ->join('profile p', 'p.user_id = lp.user_id', 'left')
            ->where('cta.transfer_id', $transferId);

        if ($action !== null) {
            $builder->where('cta.action', $action);
        }

        return $builder->orderBy('cta.attested_at', 'ASC')->orderBy('cta.id', 'ASC')->get()->getResultArray();
    }

    /**
     * Execute canonical transfer acceptance inside an open transaction with the
     * transfer row already locked FOR UPDATE.
     */
    private function executeAcceptanceLocked(
        array $transfer,
        string $authorityType,
        ?int $acceptedByUserId,
        ?int $attestationCount,
        string $acceptanceEvidence,
        ?string $receivedOnInput,
        string $acceptDate,
        ?int $verifierUserIdFallback = null
    ): bool {
        if ($transfer['status_code'] !== 'issued') {
            return $this->failBool('INVALID_STATE', 'Letters Dimissory must be in issued status to be accepted (release any canonical hold first).');
        }

        $transferId = (int) $transfer['id'];
        $personId = (int) $transfer['person_id'];
        $userId = (int) ($transfer['user_id'] ?? 0);
        $fromDioceseId = (int) $transfer['from_diocese_id'];
        $toDioceseId = (int) $transfer['to_diocese_id'];

        // Determine presentation/receipt date (Canons III.9.4.c / III.7.6.b.3):
        // Valid if presented on or before valid_until; once received on time,
        // acceptance may occur even after valid_until.
        $effectiveReceivedOn = ! empty($transfer['received_on'])
            ? (string) $transfer['received_on']
            : ($receivedOnInput !== null && $this->isValidDate($receivedOnInput) ? $receivedOnInput : $acceptDate);

        if (! empty($transfer['issued_on']) && $effectiveReceivedOn < (string) $transfer['issued_on']) {
            return $this->failBool('INVALID_DATE', 'Receipt date cannot precede Letters Dimissory issuance date.');
        }
        if (! empty($transfer['valid_until']) && $effectiveReceivedOn > (string) $transfer['valid_until']) {
            return $this->failBool('LETTERS_VOID', 'Letters Dimissory were not presented within the six-month canonical validity window.');
        }
        if ($acceptDate < $effectiveReceivedOn) {
            return $this->failBool('INVALID_DATE', 'Acceptance date cannot precede the date letters were received.');
        }

        // Re-verify cleric eligibility (catches post-issuance suspension/inhibition,
        // elevated admin group assignment, or canonical residence drift).
        $requirePortal = ((string) ($transfer['initiation_channel'] ?? 'cleric_portal')) === 'cleric_portal';
        $eligibility = $this->resolveEligibilityForPerson($personId, $fromDioceseId, false, $requirePortal, $userId > 0 ? $userId : null);
        if (! $eligibility['eligible']) {
            return $this->failBool((string) $eligibility['code'], (string) $eligibility['message']);
        }

        $now = date('Y-m-d H:i:s');
        $isRetiredPath = (bool) $eligibility['is_retired'];
        $receivingStatusCode = $isRetiredPath ? 'retired' : 'resident';
        $closingCodes = $isRetiredPath ? ['retired', 'resident', 'licensed'] : ['resident', 'licensed'];
        $dayBeforeAccept = (new \DateTimeImmutable($acceptDate))->modify('-1 day')->format('Y-m-d');
        $verifierId = $acceptedByUserId ?? $verifierUserIdFallback;

        // 1. Refuse anomalous future-dated positive standing rows in the sending diocese,
        //    then close open positive/retired standing rows so no same-day overlap exists.
        $futureSendingCount = $this->db->table('clergy_canonical_status')
            ->where('person_id', $personId)
            ->where('diocese_id', $fromDioceseId)
            ->whereIn('status_code', $closingCodes)
            ->where('effective_from >', $acceptDate)
            ->countAllResults();
        if ($futureSendingCount > 0) {
            return $this->failBool(
                'FUTURE_STANDING_CONFLICT',
                'Future-dated positive standing rows exist in the sending diocese; reconcile them before accepting this transfer.'
            );
        }

        // Third-diocese licenses stay untouched.
        $sendingRows = $this->db->table('clergy_canonical_status')
            ->where('person_id', $personId)
            ->where('diocese_id', $fromDioceseId)
            ->whereIn('status_code', $closingCodes)
            ->where('effective_from <=', $acceptDate)
            ->groupStart()
                ->where('effective_to IS NULL', null, false)
                ->orWhere('effective_to >=', $acceptDate)
            ->groupEnd()
            ->get()
            ->getResultArray();

        foreach ($sendingRows as $row) {
            $rowStart = substr((string) $row['effective_from'], 0, 10);
            $closeDate = $rowStart < $acceptDate ? $dayBeforeAccept : $rowStart;
            $this->db->table('clergy_canonical_status')
                ->where('id', (int) $row['id'])
                ->update([
                    'effective_to' => $closeDate,
                    'updated_at'   => $now,
                ]);
        }

        // 2. Write 'transferred' row in sending diocese effective on acceptance date.
        $this->db->table('clergy_canonical_status')->insert([
            'person_id'           => $personId,
            'diocese_id'          => $fromDioceseId,
            'status_code'         => 'transferred',
            'effective_from'      => $acceptDate,
            'effective_to'        => null,
            'evidence_reference'  => substr(sprintf('Transfer #%d: %s', $transferId, $acceptanceEvidence), 0, 255),
            'verified_by_user_id' => $verifierId,
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);

        // 3. Write 'resident' (or 'retired') row in receiving diocese effective on acceptance date.
        $this->db->table('clergy_canonical_status')->insert([
            'person_id'           => $personId,
            'diocese_id'          => $toDioceseId,
            'status_code'         => $receivingStatusCode,
            'effective_from'      => $acceptDate,
            'effective_to'        => null,
            'evidence_reference'  => substr(sprintf('Transfer #%d: %s', $transferId, $acceptanceEvidence), 0, 255),
            'verified_by_user_id' => $verifierId,
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);

        // 4. Auto-end all active clergy offices in the sending diocese (parish, deanery, diocese)
        //    with grant revocation and managed-permission cleanup.
        $sendingOffices = $this->findActiveSendingClergyOffices($personId, $userId, $fromDioceseId);
        $cascadeNote = sprintf('Ended automatically by canonical transfer #%d accepted %s.', $transferId, $acceptDate);
        $endedIds = [];
        $affectedParishes = [];

        foreach ($sendingOffices as $office) {
            $posId = (int) $office['id'];
            if (! $this->review->endOfficeForCanonicalTransfer($posId, $acceptDate, $cascadeNote)) {
                return $this->failBool(
                    'OFFICE_CASCADE_FAILED',
                    sprintf('Unable to end active sending-diocese office #%d during canonical transfer completion.', $posId)
                );
            }
            $endedIds[] = $posId;
            if ((string) ($office['scope_type'] ?? '') === 'parish' && (int) ($office['parish_id'] ?? 0) > 0) {
                $affectedParishes[] = (int) ($office['parish_id']);
            }
        }
        $this->lastEndedPositionIds = $endedIds;
        $this->lastAffectedParishIds = array_values(array_unique($affectedParishes));

        // 5. Auto-end any active Standing Committee seats held in the sending diocese.
        $this->committee->endActiveSeatsForPersonInDiocese($personId, $fromDioceseId, $acceptDate, $cascadeNote);

        // 6. Flip profile.diocese_id to receiving diocese and clear sending-diocese profile.parish_id.
        $effectiveUserId = (int) ($eligibility['user_id'] ?? $userId);
        $profileQuery = $this->db->table('profile')->select('id, parish_id');
        if ($this->db->fieldExists('deleted_at', 'profile')) {
            $profileQuery->where('deleted_at IS NULL', null, false);
        }
        if ($effectiveUserId > 0) {
            $profileQuery->where('user_id', $effectiveUserId);
        } else {
            $profileQuery->where('person_id', $personId)->orderBy('id', 'DESC');
        }
        $profile = $profileQuery->get()->getRowArray();

        if (is_array($profile)) {
            $profileUpdate = [
                'diocese_id' => $toDioceseId,
                'updated_at' => $now,
            ];
            $currentParishId = (int) ($profile['parish_id'] ?? 0);
            if ($currentParishId > 0) {
                $parish = $this->db->table('parish')->select('diocese_id')->where('id', $currentParishId)->get()->getRowArray();
                if (is_array($parish) && (int) ($parish['diocese_id'] ?? 0) === $fromDioceseId) {
                    $profileUpdate['parish_id'] = null;
                }
            }
            $this->db->table('profile')->where('id', (int) $profile['id'])->update($profileUpdate);
        }

        // 6b. Close open sending-diocese parish affiliations so home-parish resolution
        //     never continues pointing to the sending diocese after transfer.
        if ($this->db->tableExists('parish_affiliation')) {
            $affBuilder = $this->db->table('parish_affiliation pa')
                ->select('pa.id, pa.parish_id, pa.membership_status')
                ->join('parish p', 'p.id = pa.parish_id', 'inner')
                ->where('p.diocese_id', $fromDioceseId)
                ->whereNotIn('pa.membership_status', ['transferred', 'deceased'])
                ->groupStart()->where('pa.end_date IS NULL', null, false)->orWhere('pa.end_date >=', $acceptDate)->groupEnd();

            if ($this->db->fieldExists('deleted_at', 'parish_affiliation')) {
                $affBuilder->where('pa.deleted_at IS NULL', null, false);
            }

            $affBuilder->groupStart()->where('pa.person_id', $personId);
            if ($effectiveUserId > 0) {
                $affBuilder->orWhere('pa.linked_user_id', $effectiveUserId);
            }
            $affBuilder->groupEnd();

            $openSendingAffs = $affBuilder->get()->getResultArray();
            if ($openSendingAffs !== []) {
                /** @var \App\Models\MemberParishAffiliationModel $affiliationModel */
                $affiliationModel = model('MemberParishAffiliationModel');

                foreach ($openSendingAffs as $affRow) {
                    $affiliationModel->closeAffiliationAsTransferred(
                        (int) $affRow['id'],
                        (int) $affRow['parish_id'],
                        $personId > 0 ? $personId : null,
                        (string) ($affRow['membership_status'] ?? 'visitor'),
                        $acceptDate,
                        $acceptedByUserId,
                        $cascadeNote
                    );
                }
            }
        }

        // 7. Mark transfer accepted; Canon III.9.4.e Certificate of Transfer is issued explicitly post-acceptance.
        $acceptBy = $transfer['accept_by'];
        if (empty($acceptBy) && ! empty($transfer['called_to_cure'])) {
            $acceptBy = (new \DateTimeImmutable($effectiveReceivedOn))->modify('+3 months')->format('Y-m-d');
        }

        $this->db->table('clergy_transfer')
            ->where('id', $transferId)
            ->where('status_code', 'issued')
            ->update([
                'status_code'                   => 'accepted',
                'received_on'                   => $effectiveReceivedOn,
                'accept_by'                     => $acceptBy,
                'acceptance_evidence_reference' => $acceptanceEvidence,
                'accepted_on'                   => $acceptDate,
                'accepted_authority_type'       => $authorityType,
                'accepted_by_user_id'           => $acceptedByUserId,
                'accepted_attestation_count'    => $attestationCount,
                'prior_refusal_cleared'         => 1,
                'updated_at'                    => $now,
            ]);

        if ($this->db->affectedRows() === 0) {
            return $this->failBool('CONFLICT', 'Transfer state changed before acceptance completed.');
        }

        return true;
    }

    /**
     * Resolve single diocese of canonical residence:
     *   1. Single active 'resident' diocese (not retired/transferred) -> active residence
     *   2. Else single active 'retired' diocese (not transferred) -> retired residence
     *   3. Else single active 'licensed' diocese (not transferred) -> fallback residence
     * Multiple matching dioceses at the winning tier => MULTIPLE_RESIDENCE_DRIFT.
     *
     * @return array{ok: bool, code: ?string, message: ?string, diocese_id: ?int, is_retired: bool, status_code: ?string}
     */
    private function resolveCanonicalResidence(int $personId): array
    {
        $today = date('Y-m-d');
        $rows = $this->db->table('clergy_canonical_status')
            ->select('diocese_id, status_code')
            ->where('person_id', $personId)
            ->where('effective_from <=', $today)
            ->groupStart()
                ->where('effective_to IS NULL', null, false)
                ->orWhere('effective_to >=', $today)
            ->groupEnd()
            ->get()
            ->getResultArray();

        $byDiocese = [];
        foreach ($rows as $row) {
            $dId = (int) ($row['diocese_id'] ?? 0);
            if ($dId <= 0) {
                continue;
            }
            $byDiocese[$dId][(string) $row['status_code']] = true;
        }

        $residentDioceses = [];
        $retiredDioceses = [];
        $licensedDioceses = [];

        foreach ($byDiocese as $dId => $codes) {
            if (isset($codes['transferred'])) {
                continue;
            }
            if (isset($codes['retired'])) {
                $retiredDioceses[] = $dId;
                continue;
            }
            if (isset($codes['resident'])) {
                $residentDioceses[] = $dId;
                continue;
            }
            if (isset($codes['licensed'])) {
                $licensedDioceses[] = $dId;
            }
        }

        if ($residentDioceses !== []) {
            if (count($residentDioceses) > 1) {
                return [
                    'ok' => false, 'code' => 'MULTIPLE_RESIDENCE_DRIFT',
                    'message' => 'Canonical data drift: multiple dioceses record active resident standing for this cleric. Reconcile standing before transferring.',
                    'diocese_id' => null, 'is_retired' => false, 'status_code' => null,
                ];
            }

            return [
                'ok' => true, 'code' => null, 'message' => null,
                'diocese_id' => $residentDioceses[0], 'is_retired' => false, 'status_code' => 'resident',
            ];
        }

        if ($retiredDioceses !== []) {
            if (count($retiredDioceses) > 1) {
                return [
                    'ok' => false, 'code' => 'MULTIPLE_RESIDENCE_DRIFT',
                    'message' => 'Canonical data drift: multiple dioceses record active retired standing for this cleric. Reconcile standing before transferring.',
                    'diocese_id' => null, 'is_retired' => false, 'status_code' => null,
                ];
            }

            return [
                'ok' => true, 'code' => null, 'message' => null,
                'diocese_id' => $retiredDioceses[0], 'is_retired' => true, 'status_code' => 'retired',
            ];
        }

        if ($licensedDioceses !== []) {
            if (count($licensedDioceses) > 1) {
                return [
                    'ok' => false, 'code' => 'MULTIPLE_RESIDENCE_DRIFT',
                    'message' => 'Canonical data drift: multiple dioceses record active licensed standing without a single diocese of canonical residence. Reconcile standing before transferring.',
                    'diocese_id' => null, 'is_retired' => false, 'status_code' => null,
                ];
            }

            return [
                'ok' => true, 'code' => null, 'message' => null,
                'diocese_id' => $licensedDioceses[0], 'is_retired' => false, 'status_code' => 'licensed',
            ];
        }

        return [
            'ok' => false, 'code' => 'NO_CANONICAL_RESIDENCE',
            'message' => 'No active diocese of canonical residence was found for this cleric.',
            'diocese_id' => null, 'is_retired' => false, 'status_code' => null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function findActiveSendingClergyOffices(int $personId, int $userId, int $fromDioceseId): array
    {
        if ($fromDioceseId <= 0 || ! $this->db->tableExists('leadership_position')) {
            return [];
        }

        $parishIds = array_map(
            'intval',
            array_column(
                $this->db->table('parish')->select('id')->where('diocese_id', $fromDioceseId)->get()->getResultArray(),
                'id'
            )
        );
        $deaneryIds = $this->db->tableExists('deanery')
            ? array_map(
                'intval',
                array_column(
                    $this->db->table('deanery')->select('id')->where('diocese_id', $fromDioceseId)->get()->getResultArray(),
                    'id'
                )
            )
            : [];

        $builder = $this->db->table('leadership_position lp')
            ->select('lp.id, lp.scope_type, lp.parish_id, lp.deanery_id, lp.diocese_id, lp.title, lp.role_code, lp.started_at, p.name AS parish_name')
            ->join('parish p', 'p.id = lp.parish_id', 'left')
            ->where('lp.active', 1)
            ->where('lp.revoked_at IS NULL', null, false)
            ->where('lp.role_category', 'clergy');
        if ($userId > 0) {
            $builder->groupStart()
                ->where('lp.person_id', $personId)
                ->orWhere('lp.user_id', $userId)
                ->groupEnd();
        } else {
            $builder->where('lp.person_id', $personId);
        }
        $builder->groupStart()
                ->groupStart()
                    ->where('lp.scope_type', 'diocese')
                    ->where('lp.diocese_id', $fromDioceseId)
                ->groupEnd();

        if ($parishIds !== []) {
            $builder->orGroupStart()
                ->where('lp.scope_type', 'parish')
                ->whereIn('lp.parish_id', $parishIds)
                ->groupEnd();
        }
        if ($deaneryIds !== []) {
            $builder->orGroupStart()
                ->where('lp.scope_type', 'deanery')
                ->whereIn('lp.deanery_id', $deaneryIds)
                ->groupEnd();
        }

        return $builder->groupEnd()->orderBy('lp.id', 'ASC')->get()->getResultArray();
    }

    private function lockTransfer(int $transferId): ?array
    {
        if ($transferId <= 0) {
            return null;
        }
        if ($this->db->DBDriver === 'MySQLi') {
            $row = $this->db->query('SELECT * FROM clergy_transfer WHERE id = ? FOR UPDATE', [$transferId])->getRowArray();
            return is_array($row) ? $row : null;
        }
        $row = $this->db->table('clergy_transfer')->where('id', $transferId)->get()->getRowArray();

        return is_array($row) ? $row : null;
    }

    private function findOpenTransferForPerson(int $personId): ?array
    {
        $row = $this->db->table('clergy_transfer')
            ->where('person_id', $personId)
            ->whereIn('status_code', ClergyTransferModel::OPEN_STATUSES)
            ->orderBy('id', 'DESC')
            ->get()
            ->getRowArray();

        return is_array($row) ? $row : null;
    }

    private function hasVerifiedOrder(int $personId, string $orderCode): bool
    {
        return $this->db->table('clergy_ordination')
            ->where('person_id', $personId)
            ->where('order_code', $orderCode)
            ->where('verification_status', 'verified')
            ->where('verified_at IS NOT NULL', null, false)
            ->countAllResults() > 0;
    }

    private function hasActiveEpiscopalOffice(int $personId, int $userId): bool
    {
        $today = date('Y-m-d');

        $builder = $this->db->table('leadership_position')
            ->whereIn('role_code', self::EPISCOPAL_OFFICES)
            ->where('active', 1)
            ->where('revoked_at IS NULL', null, false);

        if ($userId > 0) {
            $builder->groupStart()
                ->where('person_id', $personId)
                ->orWhere('user_id', $userId)
                ->groupEnd();
        } else {
            $builder->where('person_id', $personId);
        }

        return $builder
            ->groupStart()
                ->where('started_at IS NULL', null, false)
                ->orWhere('started_at <=', $today)
            ->groupEnd()
            ->groupStart()
                ->where('ended_at IS NULL', null, false)
                ->orWhere('ended_at >=', $today)
            ->groupEnd()
            ->countAllResults() > 0;
    }

    private function holdsElevatedAdminGroup(int $userId): bool
    {
        return $this->db->table('auth_groups_users')
            ->where('user_id', $userId)
            ->whereIn('group', self::ELEVATED_GROUPS)
            ->countAllResults() > 0;
    }

    /**
     * Dispatch post-commit canonical notice. Errors are logged and swallowed so mail
     * outages never roll back committed canonical state.
     *
     * @param array<string, mixed> $transfer
     * @param array<string, mixed> $context
     */
    private function notify(string $event, array $transfer, array $context = []): void
    {
        if ($transfer === []) {
            return;
        }
        try {
            if ($this->notificationCallback !== null) {
                ($this->notificationCallback)($event, $transfer, $context);
                return;
            }
            if (class_exists(ClergyTransferNotificationService::class)) {
                $notif = new ClergyTransferNotificationService($this->db, $this->authority);
                $notif->dispatch($event, $transfer, $context);
            }
        } catch (\Throwable $e) {
            log_message('warning', sprintf('ClergyTransferService notify(%s) failed: %s', $event, $e->getMessage()));
        }
    }

    private function resendClericIssuedNotice(array $transfer): void
    {
        if ($transfer === []) {
            return;
        }
        try {
            if ($this->notificationCallback !== null) {
                ($this->notificationCallback)('issued', $transfer, ['cleric_only' => true]);
                return;
            }
            if (class_exists(ClergyTransferNotificationService::class)) {
                (new ClergyTransferNotificationService($this->db, $this->authority))
                    ->resendIssuedToClericOnly($transfer);
            }
        } catch (\Throwable $e) {
            log_message('warning', 'ClergyTransferService resendClericIssuedNotice failed: ' . $e->getMessage());
        }
    }

    private function hasActiveResidenceInDiocese(int $personId, int $dioceseId): bool
    {
        if ($personId <= 0 || $dioceseId <= 0 || ! $this->db->tableExists('clergy_canonical_status')) {
            return false;
        }

        $today = date('Y-m-d');
        $rows = $this->db->table('clergy_canonical_status')
            ->select('status_code')
            ->where('person_id', $personId)
            ->where('diocese_id', $dioceseId)
            ->where('effective_from <=', $today)
            ->groupStart()
                ->where('effective_to IS NULL', null, false)
                ->orWhere('effective_to >=', $today)
            ->groupEnd()
            ->get()
            ->getResultArray();

        $codes = [];
        foreach ($rows as $r) {
            $codes[(string) ($r['status_code'] ?? '')] = true;
        }

        if (isset($codes['transferred'])) {
            return false;
        }

        return isset($codes['resident']) || isset($codes['retired']) || isset($codes['licensed']);
    }

    /**
     * Load one active, non-deleted profile per person_id without multiplying rows.
     *
     * @param list<int> $personIds
     * @return array<int, array<string, mixed>>
     */
    private function loadCurrentProfilesByPersonIds(array $personIds): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $personIds), static fn (int $id): bool => $id > 0)));
        if ($cleanIds === [] || ! $this->db->tableExists('profile')) {
            return [];
        }

        $query = $this->db->table('profile')
            ->select('id, person_id, user_id, nickname, first_name, last_name')
            ->whereIn('person_id', $cleanIds);
        if ($this->db->fieldExists('deleted_at', 'profile')) {
            $query->where('deleted_at IS NULL', null, false);
        }
        $rows = $query->orderBy('id', 'DESC')->get()->getResultArray();

        $grouped = [];
        foreach ($rows as $row) {
            $pid = (int) ($row['person_id'] ?? 0);
            if ($pid > 0 && ! isset($grouped[$pid])) {
                $grouped[$pid] = $row;
            }
        }

        return $grouped;
    }

    /**
     * @param array<string, mixed> $newValues
     */
    private function recordAuditEvent(string $action, int $transferId, int $actorId, array $newValues = []): void
    {
        if (! $this->db->tableExists('audit_log')) {
            return;
        }
        try {
            if (function_exists('service')) {
                $audit = service('audit');
                if ($audit instanceof AuditService) {
                    $audit->log($action, [
                        'user_id'     => $actorId > 0 ? $actorId : null,
                        'entity_type' => 'clergy_transfer',
                        'entity_id'   => $transferId,
                        'new_values'  => $newValues,
                    ]);
                    return;
                }
            }
        } catch (\Throwable $e) {
            log_message('warning', 'ClergyTransferService::recordAuditEvent failed: ' . $e->getMessage());
        }
    }

    /**
     * @return array{ok: bool, user_id: int}
     */
    private function resolveUnambiguousUserIdForPerson(int $personId): array
    {
        if ($personId <= 0) {
            return ['ok' => false, 'user_id' => 0];
        }

        $candidateIds = [];
        if ($this->db->tableExists('user_person')) {
            $rows = $this->db->table('user_person')
                ->select('user_id')
                ->where('person_id', $personId)
                ->get()
                ->getResultArray();
            foreach ($rows as $row) {
                $uid = (int) ($row['user_id'] ?? 0);
                if ($uid > 0) {
                    $candidateIds[$uid] = true;
                }
            }
        }

        if ($this->db->tableExists('profile')) {
            $rows = $this->db->table('profile')
                ->select('user_id')
                ->where('person_id', $personId)
                ->where('user_id IS NOT NULL', null, false)
                ->where('user_id >', 0)
                ->get()
                ->getResultArray();
            foreach ($rows as $row) {
                $uid = (int) ($row['user_id'] ?? 0);
                if ($uid > 0) {
                    $candidateIds[$uid] = true;
                }
            }
        }

        $distinctIds = array_keys($candidateIds);
        if ($distinctIds === []) {
            return ['ok' => true, 'user_id' => 0];
        }
        if (count($distinctIds) > 1) {
            return ['ok' => false, 'user_id' => 0];
        }

        $uid = (int) $distinctIds[0];
        if ($this->committee->personForUser($uid) !== $personId) {
            return ['ok' => false, 'user_id' => $uid];
        }

        return ['ok' => true, 'user_id' => $uid];
    }

    private function isValidDate(string $value): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function formatClericName(array $row): string
    {
        $first = trim((string) ($row['profile_nickname'] ?? ''));
        if ($first === '') {
            $first = trim((string) ($row['profile_first_name'] ?? ''));
        }
        $last = trim((string) ($row['profile_last_name'] ?? ''));
        $name = trim($first . ' ' . $last);
        if ($name !== '') {
            return $name;
        }

        return trim((string) ($row['person_first_name'] ?? '') . ' ' . (string) ($row['person_last_name'] ?? ''));
    }

    private function clearError(): void
    {
        $this->lastErrorCode = null;
        $this->lastErrorMessage = null;
    }

    private function fail(string $code, string $message): null
    {
        $this->lastErrorCode = $code;
        $this->lastErrorMessage = $message;

        return null;
    }

    private function failBool(string $code, string $message): bool
    {
        $this->lastErrorCode = $code;
        $this->lastErrorMessage = $message;

        return false;
    }
}
