<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ClergyCanonicalStatusModel;
use CodeIgniter\Database\BaseConnection;

/** Review is restricted to the ordinary or an explicitly delegated reviewer. */
final class ClergyReviewService
{
    private BaseConnection $db;
    private ClergyAuthorizationService $authorization;
    private LeadershipPositionService $positions;
    private DiocesanOrdinaryReviewService $ordinaryReviews;
    /** @var list<int> */
    private array $lastRevokedDelegationIds = [];

    /** @var list<string> */
    public const EXPECTATION_DISMISSAL_REASONS = ['wrong_order', 'duplicate', 'not_in_diocese', 'entered_in_error'];

    public const OFFICE_PERMISSIONS = [
        'diocesan_bishop' => [
            'governance.diocese.approve', 'clergy.appointment.manage', 'clergy.ordination.verify', 'clergy.transfer.sign', 'clergy.transfer.process',
        ],
        'rector' => ['pastoral.parish.view', 'pastoral.parish.manage', 'registration.moderate', 'governance.report.finalize_clergy', 'parish.register.edit', 'parish.sacrament.edit', 'finance.report.view', 'budget.view', 'fund.view'],
        'priest_in_charge' => ['pastoral.parish.view', 'pastoral.parish.manage', 'registration.moderate', 'governance.report.finalize_clergy', 'parish.register.edit', 'parish.sacrament.edit', 'finance.report.view', 'budget.view', 'fund.view'],
        'interim_rector' => ['pastoral.parish.view', 'pastoral.parish.manage', 'registration.moderate', 'governance.report.finalize_clergy', 'parish.register.edit', 'parish.sacrament.edit', 'finance.report.view', 'budget.view', 'fund.view'],
        'vicar' => ['pastoral.parish.view', 'pastoral.parish.manage', 'registration.moderate', 'governance.report.finalize_clergy', 'parish.register.edit', 'parish.sacrament.edit', 'finance.report.view', 'budget.view', 'fund.view'],
        'cathedral_dean' => ['pastoral.parish.view', 'pastoral.parish.manage', 'registration.moderate', 'governance.report.finalize_clergy', 'parish.register.edit', 'parish.sacrament.edit', 'finance.report.view', 'budget.view', 'fund.view'],
        'regional_dean' => ['deanery.view', 'deanery.coordinate', 'pastoral.parish.view'],
        'deanery_dean' => ['deanery.view', 'deanery.coordinate', 'pastoral.parish.view'],
        'coadjutor_bishop' => [],
        'suffragan_bishop' => [],
        'assisting_bishop' => [],
    ];

    /**
     * Title-only diocesan offices approved through approveDiocesanNoticeOffice()
     * without clergy_access_grant provisioning. They still require approval —
     * an unapproved notice office is pending, not appointed.
     *
     * @var list<string>
     */
    public const NOTICE_OFFICES = ['canon_to_ordinary', 'diocesan_secretary', 'archdeacon'];

    public function __construct(?BaseConnection $db = null, ?ClergyAuthorizationService $authorization = null,
        ?DiocesanOrdinaryReviewService $ordinaryReviews = null)
    {
        $this->db = $db ?? db_connect();
        $this->authorization = $authorization ?? new ClergyAuthorizationService($this->db);
        $this->positions = new LeadershipPositionService();
        $this->ordinaryReviews = $ordinaryReviews ?? new DiocesanOrdinaryReviewService(
            $this->db, $this->authorization, $this->positions);
    }

    /** The only system-admin bypasses in clergy review are installOrdinary(), endOrdinaryOffice(), scheduleOrdinaryRetirement(), and executeSuccession(). */
    public function installOrdinary(int $actorId, int $dioceseId, int $userId, ?string $ordainedOn,
        string $officeStartedOn, string $evidenceReference, ?int $reviewId = null): ?int
    {
        $evidenceReference = trim($evidenceReference);
        $today = date('Y-m-d');
        $profile = $this->db->table('profile')->where('user_id', $userId)
            ->orderBy('id', 'DESC')->get()->getRowArray();
        $existingPersonId = (int) ($this->positions->resolvePersonIdForUser($userId) ?? 0);
        $candidate = [
            'id' => 0,
            'role_code' => 'diocesan_bishop',
            'scope_type' => 'diocese',
            'diocese_id' => $dioceseId,
            'started_at' => $officeStartedOn,
            'ended_at' => null,
        ];

        // Controlled-rollout gate: an approved two-reviewer record must exist
        // for this diocese/candidate, and the office dates must match what
        // the review pinned — reviewed is what gets installed.
        // When the caller selected a review, gate on exactly that row.
        $review = $reviewId !== null
            ? $this->ordinaryReviews->approvedInstallReview($dioceseId, $reviewId)
            : $this->ordinaryReviews->approvedReviewFor($dioceseId, $userId);
        if ($review !== null && (int) $review['candidate_user_id'] !== $userId) {
            $review = null;
        }
        $reviewOrdainedOn = $review !== null && $review['ordained_on'] !== null
            ? (string) $review['ordained_on'] : null;
        $reviewMatches = $review !== null
            && $officeStartedOn === (string) ($review['office_started_on'] ?? '')
            && $ordainedOn === $reviewOrdainedOn;

        if ($actorId <= 0 || $actorId === $userId || $dioceseId <= 0 || $userId <= 0
            || ! $this->isSystemAdminUser($actorId)
            || $this->db->table('diocese')->where('id', $dioceseId)->countAllResults() === 0
            || $this->db->table('users')->where('id', $userId)->where('active', 1)->countAllResults() === 0
            || $this->db->table('auth_groups_users')->where('user_id', $userId)
                ->where('group', 'dioceseadmin')->countAllResults() === 0
            || $profile === null || (int) ($profile['diocese_id'] ?? 0) !== $dioceseId
            || ! $this->positions->hasPortalAccess($userId)
            || $evidenceReference === '' || mb_strlen($evidenceReference, 'UTF-8') > 255
            || ! $this->validDate($officeStartedOn) || $officeStartedOn > $today
            || ($ordainedOn !== null && ! $this->validDate($ordainedOn))
            || ($existingPersonId > 0 && $this->authorization->hasDisqualifyingStanding($existingPersonId, $dioceseId))
            || $this->hasConflictingIncumbent($candidate)
            || $review === null || ! $reviewMatches) {
            return null;
        }

        $now = date('Y-m-d H:i:s');
        $this->db->transBegin();
        try {
            if ($this->db->DBDriver === 'MySQLi') {
                $this->db->query('SELECT id FROM ' . $this->db->protectIdentifiers('diocese')
                    . ' WHERE id = ? FOR UPDATE', [$dioceseId]);
            }
            if ($this->hasConflictingIncumbent($candidate)) {
                $this->db->transRollback();
                return null;
            }

            $personId = (int) ($this->positions->resolvePersonIdForUser($userId) ?? 0);
            if ($personId <= 0) {
                $ok = $this->db->table('person')->insert([
                    'first_name' => (string) ($profile['first_name'] ?? ''),
                    'last_name' => (string) ($profile['last_name'] ?? ''),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $personId = (int) $this->db->insertID();
                if (! $ok || $personId <= 0) {
                    throw new \RuntimeException('Failed to create person record');
                }
                if (! $this->db->table('user_person')->insert([
                    'user_id' => $userId,
                    'person_id' => $personId,
                    'is_primary' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]) || ! $this->db->table('profile')->where('id', $profile['id'])
                    ->update(['person_id' => $personId, 'updated_at' => $now])) {
                    throw new \RuntimeException('Failed to link person record');
                }
            }

            $verifiedBishopExists = $this->db->table('clergy_ordination')->where('person_id', $personId)
                ->where('order_code', 'bishop')->where('verification_status', 'verified')
                ->where('verified_at IS NOT NULL', null, false)->countAllResults() > 0;
            if (! $verifiedBishopExists) {
                $ordinationPayload = [
                    'ordained_on' => $ordainedOn,
                    'evidence_reference' => $evidenceReference,
                    'verification_status' => 'verified',
                    'verified_by_user_id' => $actorId,
                    'verified_at' => $now,
                    'updated_at' => $now,
                ];
                $rows = $this->ordinationRowsForUpdate($personId, 'bishop');
                $pending = null;
                foreach ($rows as $ordinationRow) {
                    if (($ordinationRow['verification_status'] ?? '') === 'pending') {
                        $pending = $ordinationRow;
                        break;
                    }
                }
                if ($pending !== null) {
                    $this->db->table('clergy_ordination')
                        ->where('id', (int) $pending['id'])
                        ->where('verification_status', 'pending')
                        ->update($ordinationPayload);
                    if ($this->db->affectedRows() !== 1) {
                        throw new \RuntimeException('Failed to promote pending ordination');
                    }
                } elseif ($rows === []) {
                    if (! $this->db->table('clergy_ordination')->insert([
                        'person_id' => $personId,
                        'order_code' => 'bishop',
                        'created_at' => $now,
                    ] + $ordinationPayload)) {
                        throw new \RuntimeException('Failed to record ordination');
                    }
                } else {
                    throw new \RuntimeException('Canonical bishop ordination row is not pending');
                }
            }

            if (! $this->authorization->hasCurrentStanding($personId, $dioceseId)
                && ! $this->db->table('clergy_canonical_status')->insert([
                    'person_id' => $personId,
                    'diocese_id' => $dioceseId,
                    'status_code' => 'licensed',
                    'effective_from' => $officeStartedOn,
                    'effective_to' => null,
                    'evidence_reference' => $evidenceReference,
                    'verified_by_user_id' => $actorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])) {
                throw new \RuntimeException('Failed to record canonical standing');
            }

            if (! $this->db->table('leadership_position')->insert([
                'user_id' => $userId,
                'person_id' => $personId,
                'scope_type' => 'diocese',
                'diocese_id' => $dioceseId,
                'title' => 'Diocesan Bishop',
                'role_code' => 'diocesan_bishop',
                'role_category' => 'clergy',
                'clergy_order' => 'bishop',
                'active' => 1,
                'started_at' => $officeStartedOn,
                'appointed_by_user_id' => $actorId,
                'approved_by_user_id' => $actorId,
                'approved_at' => $now,
                'approval_evidence_reference' => $evidenceReference,
                'created_at' => $now,
                'updated_at' => $now,
            ])) {
                throw new \RuntimeException('Failed to install ordinary office');
            }
            $positionId = (int) $this->db->insertID();
            if ($positionId <= 0) {
                throw new \RuntimeException('Failed to create ordinary office');
            }

            foreach (self::OFFICE_PERMISSIONS['diocesan_bishop'] as $permission) {
                if (! $this->db->table('clergy_access_grant')->insert([
                    'user_id' => $userId,
                    'permission' => $permission,
                    'scope_type' => 'diocese',
                    'scope_id' => $dioceseId,
                    'source_position_id' => $positionId,
                    'grant_type' => 'office',
                    'granted_by_user_id' => $actorId,
                    'starts_at' => $now,
                    'ends_at' => null,
                    'created_at' => $now,
                ])) {
                    throw new \RuntimeException('Failed to create ordinary permission grant');
                }
                $this->provisionShieldPermission($userId, $permission, $positionId, $now);
            }

            if (! $this->ordinaryReviews->linkPosition((int) $review['id'], $positionId)) {
                throw new \RuntimeException('Failed to link install review');
            }

            if (! $this->authorization->isCurrentOrdinary($userId, $dioceseId)) {
                $this->db->transRollback();
                return null;
            }
            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                return null;
            }
            $this->db->transCommit();
            return $positionId;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            return null;
        }
    }

    /** The only system-admin bypasses in clergy review are installOrdinary(), endOrdinaryOffice(), scheduleOrdinaryRetirement(), and executeSuccession(). */
    public function endOrdinaryOffice(int $actorId, int $positionId, string $endedOn, string $reason): bool
    {
        $this->lastRevokedDelegationIds = [];
        $reason = trim($reason);
        $today = date('Y-m-d');
        if (! $this->isSystemAdminUser($actorId) || ! $this->validDate($endedOn) || $endedOn > $today
            || $reason === '' || mb_strlen($reason, 'UTF-8') > 255) {
            return false;
        }

        $position = $this->db->table('leadership_position')->where('id', $positionId)->get()->getRowArray();
        if (! $this->isEndableOrdinaryPosition($position, $endedOn)) {
            return false;
        }

        $now = date('Y-m-d H:i:s');
        $this->db->transBegin();
        try {
            if ($this->db->DBDriver === 'MySQLi') {
                $this->db->query('SELECT id FROM ' . $this->db->protectIdentifiers('leadership_position')
                    . ' WHERE id = ? FOR UPDATE', [$positionId]);
            }

            $position = $this->db->table('leadership_position')->where('id', $positionId)->get()->getRowArray();
            if (! $this->isEndableOrdinaryPosition($position, $endedOn)) {
                $this->db->transRollback();
                return false;
            }

            $notes = trim((string) ($position['notes'] ?? '') . "\nOffice ended {$endedOn}: {$reason}");
            if (! $this->db->table('leadership_position')->where('id', $positionId)
                ->where('active', 1)->where('revoked_at', null)->update([
                    'active' => 0,
                    'ended_at' => $endedOn,
                    'revoked_at' => $now,
                    'updated_at' => $now,
                    'notes' => $notes,
                ])) {
                $this->db->transRollback();
                return false;
            }

            $this->db->table('clergy_access_grant')->where('source_position_id', $positionId)
                ->where('revoked_at', null)->update(['revoked_at' => $now]);
            $this->removeManagedPermissions($positionId, (int) $position['user_id']);
            $this->lastRevokedDelegationIds = $this->revokeDelegationsIssuedBy(
                (int) $position['user_id'],
                (int) $position['diocese_id'],
                $now
            );

            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                return false;
            }
            $this->db->transCommit();
            return true;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            return false;
        }
    }

    /**
     * Schedule the ordinary's future retirement without treating the date as a
     * material office edit. Approval, managed provenance, and live grants stay
     * intact; the grants are only bounded to the approved retirement date.
     */
    public function scheduleOrdinaryRetirement(int $actorId, int $positionId, string $retirementOn,
        string $evidenceReference): bool
    {
        $evidenceReference = trim($evidenceReference);
        $today = date('Y-m-d');
        if (! $this->isSystemAdminUser($actorId) || ! $this->validDate($retirementOn)
            || $retirementOn < $today || $evidenceReference === ''
            || mb_strlen($evidenceReference, 'UTF-8') > 255) {
            return false;
        }

        $position = $this->db->table('leadership_position')->where('id', $positionId)->get()->getRowArray();
        if (! $this->isSchedulableOrdinaryPosition($position, $retirementOn)) {
            return false;
        }
        $dioceseId = (int) $position['diocese_id'];
        if ($this->retirementConflictsWithCoadjutors($dioceseId, $retirementOn)) {
            return false;
        }

        $now = date('Y-m-d H:i:s');
        $this->db->transBegin();
        try {
            if ($this->db->DBDriver === 'MySQLi') {
                $this->db->query('SELECT id FROM ' . $this->db->protectIdentifiers('diocese')
                    . ' WHERE id = ? FOR UPDATE', [$dioceseId]);
            }

            $position = $this->db->table('leadership_position')->where('id', $positionId)->get()->getRowArray();
            if (! $this->isSchedulableOrdinaryPosition($position, $retirementOn)
                || $this->retirementConflictsWithCoadjutors($dioceseId, $retirementOn)) {
                $this->db->transRollback();
                return false;
            }

            $note = "Retirement scheduled {$retirementOn} (evidence: {$evidenceReference})";
            $notes = (string) ($position['notes'] ?? '');
            if (strpos($notes, $note) === false) {
                $notes = trim($notes . "\n" . $note);
            }
            if (! $this->db->table('leadership_position')->where('id', $positionId)
                ->where('active', 1)->where('revoked_at', null)->update([
                    'ended_at' => $retirementOn,
                    'updated_at' => $now,
                    'notes' => $notes,
                ])) {
                $this->db->transRollback();
                return false;
            }

            $this->db->table('clergy_access_grant')->where('source_position_id', $positionId)
                ->where('grant_type', 'office')->where('revoked_at', null)
                ->update(['ends_at' => $retirementOn . ' 23:59:59']);

            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                return false;
            }
            $this->db->transCommit();
            return true;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            return false;
        }
    }

    /**
     * Return the unreconciled ordinary/coadjutor pair for a diocese and whether
     * it satisfies the succession preconditions on the given effective date.
     * When omitted, evaluate the form default: a past recorded retirement date,
     * otherwise today.
     *
     * @return array{ordinary: ?array, coadjutor: ?array, eligible: bool, default_ended_on: string}
     */
    public function successionEligibility(int $dioceseId, ?string $endedOn = null): array
    {
        $ordinary = $this->dioceseOrdinaryPosition($dioceseId);
        $coadjutor = $this->dioceseCoadjutorPosition($dioceseId);
        $defaultEndedOn = $this->successionDefaultEndedOn($ordinary);
        $endedOn ??= $defaultEndedOn;

        return [
            'ordinary' => $ordinary,
            'coadjutor' => $coadjutor,
            'eligible' => $this->validDate($endedOn)
                && $this->successionParticipantsEligible($ordinary, $coadjutor, $dioceseId, $endedOn),
            'default_ended_on' => $defaultEndedOn,
        ];
    }

    /**
     * Record an episcopal succession: the ordinary's office ends and the
     * diocese's single eligible coadjutor becomes the new ordinary.
     * Returns the new diocesan_bishop position id, null on any failure.
     */
    public function executeSuccession(int $actorId, int $dioceseId, string $endedOn, string $evidenceReference): ?int
    {
        $this->lastRevokedDelegationIds = [];
        $evidenceReference = trim($evidenceReference);
        $today = date('Y-m-d');
        if (! $this->isSystemAdminUser($actorId) || ! $this->validDate($endedOn) || $endedOn > $today
            || $evidenceReference === '' || mb_strlen($evidenceReference, 'UTF-8') > 255
            || $this->db->table('diocese')->where('id', $dioceseId)->countAllResults() === 0) {
            return null;
        }

        $eligibility = $this->successionEligibility($dioceseId, $endedOn);
        if (! $eligibility['eligible']) {
            return null;
        }

        $now = date('Y-m-d H:i:s');
        $this->db->transBegin();
        try {
            if ($this->db->DBDriver === 'MySQLi') {
                $this->db->query('SELECT id FROM ' . $this->db->protectIdentifiers('diocese')
                    . ' WHERE id = ? FOR UPDATE', [$dioceseId]);
            }

            $eligibility = $this->successionEligibility($dioceseId, $endedOn);
            if (! $eligibility['eligible']) {
                $this->db->transRollback();
                return null;
            }
            $ordinary = $eligibility['ordinary'];
            $coadjutor = $eligibility['coadjutor'];

            $ordinaryId = (int) $ordinary['id'];
            $coadjutorId = (int) $coadjutor['id'];
            foreach ([$ordinaryId, $coadjutorId] as $positionId) {
                $position = $positionId === $ordinaryId ? $ordinary : $coadjutor;
                $notes = trim((string) ($position['notes'] ?? '')
                    . "\nOffice ended {$endedOn}: episcopal succession (evidence: {$evidenceReference})");
                if (! $this->db->table('leadership_position')->where('id', $positionId)
                    ->where('active', 1)->where('revoked_at', null)->update([
                        'active' => 0,
                        'ended_at' => $endedOn,
                        'revoked_at' => $now,
                        'updated_at' => $now,
                        'notes' => $notes,
                    ]) || $this->db->affectedRows() !== 1) {
                    throw new \RuntimeException('Failed to end office position');
                }
                $this->db->table('clergy_access_grant')->where('source_position_id', $positionId)
                    ->where('revoked_at', null)->update(['revoked_at' => $now]);
                $this->removeManagedPermissions($positionId, (int) $position['user_id']);
            }
            $this->lastRevokedDelegationIds = $this->revokeDelegationsIssuedBy(
                (int) $ordinary['user_id'], $dioceseId, $now
            );

            if (! $this->db->table('leadership_position')->insert([
                'user_id' => (int) $coadjutor['user_id'],
                'person_id' => (int) $coadjutor['person_id'],
                'scope_type' => 'diocese',
                'diocese_id' => $dioceseId,
                'title' => 'Diocesan Bishop',
                'role_code' => 'diocesan_bishop',
                'role_category' => 'clergy',
                'clergy_order' => 'bishop',
                'active' => 1,
                'started_at' => $endedOn,
                'appointed_by_user_id' => $actorId,
                'approved_by_user_id' => $actorId,
                'approved_at' => $now,
                'approval_evidence_reference' => $evidenceReference,
                'created_at' => $now,
                'updated_at' => $now,
            ])) {
                throw new \RuntimeException('Failed to create successor office');
            }
            $positionId = (int) $this->db->insertID();
            if ($positionId <= 0) {
                throw new \RuntimeException('Failed to create successor office');
            }

            $userId = (int) $coadjutor['user_id'];
            foreach (self::OFFICE_PERMISSIONS['diocesan_bishop'] as $permission) {
                if (! $this->db->table('clergy_access_grant')->insert([
                    'user_id' => $userId,
                    'permission' => $permission,
                    'scope_type' => 'diocese',
                    'scope_id' => $dioceseId,
                    'source_position_id' => $positionId,
                    'grant_type' => 'office',
                    'granted_by_user_id' => $actorId,
                    'starts_at' => $now,
                    'ends_at' => null,
                    'created_at' => $now,
                ])) {
                    throw new \RuntimeException('Failed to create successor permission grant');
                }
                $this->provisionShieldPermission($userId, $permission, $positionId, $now);
            }

            if (! $this->authorization->isCurrentOrdinary($userId, $dioceseId)
                || $this->db->transStatus() === false) {
                $this->db->transRollback();
                return null;
            }
            $this->db->transCommit();
            return $positionId;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            return null;
        }
    }

    /** The diocese's single active approved coadjutor, or null when zero/multiple. */
    private function dioceseCoadjutorPosition(int $dioceseId): ?array
    {
        $rows = $this->db->table('leadership_position')
            ->where('scope_type', 'diocese')->where('diocese_id', $dioceseId)
            ->where('role_code', 'coadjutor_bishop')
            ->where('active', 1)->where('approved_at IS NOT NULL', null, false)
            ->where('revoked_at', null)
            ->groupStart()->where('ended_at', null)->orWhere('ended_at >=', date('Y-m-d'))->groupEnd()
            ->get()->getResultArray();
        return count($rows) === 1 ? $rows[0] : null;
    }

    private function dioceseOrdinaryPosition(int $dioceseId): ?array
    {
        return $this->db->table('leadership_position')
            ->where('scope_type', 'diocese')->where('diocese_id', $dioceseId)
            ->where('role_code', 'diocesan_bishop')
            ->where('active', 1)->where('approved_at IS NOT NULL', null, false)
            ->where('revoked_at', null)->orderBy('id', 'DESC')
            ->get()->getRowArray() ?: null;
    }

    public function hasVerifiedOrdination(int $personId, string $order): bool
    {
        return $this->db->table('clergy_ordination')
            ->where('person_id', $personId)
            ->where('order_code', $order)
            ->where('verification_status', 'verified')
            ->countAllResults() > 0;
    }

    /** Return the verified order required before $order, or null when satisfied. */
    public function missingOrdinationPrerequisite(int $personId, string $order): ?string
    {
        if ($order === 'priest' && ! $this->hasVerifiedOrdination($personId, 'deacon')) {
            return 'deacon';
        }
        if ($order === 'bishop' && ! $this->hasVerifiedOrdination($personId, 'priest')) {
            return 'priest';
        }

        return null;
    }

    public function verifiedOrdinationDate(int $personId, string $order): ?string
    {
        $row = $this->db->table('clergy_ordination')
            ->select('ordained_on')
            ->where('person_id', $personId)
            ->where('order_code', $order)
            ->where('verification_status', 'verified')
            ->orderBy('id', 'ASC')
            ->get()->getRowArray();

        $date = trim((string) ($row['ordained_on'] ?? ''));
        return $date !== '' && $this->validDate($date) ? $date : null;
    }

    public function ordinationDateIsAfterRequiredPriorOrder(int $personId, string $order, string $ordainedOn): bool
    {
        $priorOrder = match ($order) {
            'priest' => 'deacon',
            'bishop' => 'priest',
            default => null,
        };
        if ($priorOrder === null) {
            return true;
        }

        $priorOrdainedOn = $this->verifiedOrdinationDate($personId, $priorOrder);

        return $priorOrdainedOn !== null
            && strtotime($ordainedOn) !== false
            && strtotime($ordainedOn) > strtotime($priorOrdainedOn);
    }

    /**
     * Complete a legacy verified ordination whose date is missing without
     * replacing its original evidence or verification provenance.
     */
    public function completeOrdinationDate(int $personId, int $dioceseId, string $order,
        string $ordainedOn, string $evidenceReference, int $reviewerId): ?int
    {
        if (! in_array($order, ['deacon', 'priest', 'bishop'], true)
            || ! $this->validDate($ordainedOn)
            || ! $this->completedOrdinationDatePreservesSequence($personId, $order, $ordainedOn)
            || ! $this->canReview($reviewerId, $personId, $dioceseId, 'clergy.ordination.verify')
            || ! $this->personInDioceseScope($personId, $dioceseId)
            || trim($evidenceReference) === '' || strlen($evidenceReference) > 255
            || $this->db->table('person')->where('id', $personId)->countAllResults() === 0) {
            return null;
        }

        $row = $this->db->table('clergy_ordination')
            ->where('person_id', $personId)
            ->where('order_code', $order)
            ->where('verification_status', 'verified')
            ->where('ordained_on', null)
            ->orderBy('id', 'ASC')
            ->get()->getRowArray();
        if ($row === null) {
            return null;
        }

        $id = (int) $row['id'];
        $now = date('Y-m-d H:i:s');
        $this->db->table('clergy_ordination')
            ->where('id', $id)
            ->where('ordained_on', null)
            ->update([
                'ordained_on' => $ordainedOn,
                'date_completion_evidence_reference' => trim($evidenceReference),
                'date_completed_by_user_id' => $reviewerId,
                'date_completed_at' => $now,
                'updated_at' => $now,
            ]);

        return $this->db->affectedRows() === 1 ? $id : null;
    }

    private function completedOrdinationDatePreservesSequence(int $personId, string $order, string $ordainedOn): bool
    {
        $time = strtotime($ordainedOn);
        if ($time === false) {
            return false;
        }

        if ($order !== 'deacon') {
            $priorOrder = $order === 'priest' ? 'deacon' : 'priest';
            $priorDate = $this->verifiedOrdinationDate($personId, $priorOrder);
            if ($priorDate === null || $time <= strtotime($priorDate)) {
                return false;
            }
        }
        $higherOrders = match ($order) {
            'deacon' => ['priest', 'bishop'],
            'priest' => ['bishop'],
            default => [],
        };
        foreach ($higherOrders as $higherOrder) {
            $higherDate = $this->earliestVerifiedOrdinationDate($personId, $higherOrder);
            if ($higherDate !== null && $time >= strtotime($higherDate)) {
                return false;
            }
        }

        return true;
    }

    private function earliestVerifiedOrdinationDate(int $personId, string $order): ?string
    {
        $row = $this->db->table('clergy_ordination')
            ->select('ordained_on')
            ->where('person_id', $personId)
            ->where('order_code', $order)
            ->where('verification_status', 'verified')
            ->where('ordained_on IS NOT NULL', null, false)
            ->orderBy('ordained_on', 'ASC')
            ->orderBy('id', 'ASC')
            ->get()->getRowArray();

        $date = trim((string) ($row['ordained_on'] ?? ''));
        return $date !== '' && $this->validDate($date) ? $date : null;
    }

    /**
     * A reviewer may complete dates only for clergy with a concrete canonical,
     * account, membership, or office association to the reviewer's diocese.
     * Ordination rows themselves are global sacramental evidence and therefore
     * cannot be used as the diocese-scope proof.
     */
    private function personInDioceseScope(int $personId, int $dioceseId): bool
    {
        if ($personId <= 0 || $dioceseId <= 0) {
            return false;
        }
        if ($this->activePositiveStandingCount($personId, $dioceseId) > 0) {
            return true;
        }
        if ($this->db->table('profile')->where('person_id', $personId)
            ->where('diocese_id', $dioceseId)->countAllResults() > 0) {
            return true;
        }
        if ($this->db->table('profile p')
            ->join('user_person up', 'up.user_id = p.user_id', 'inner')
            ->where('up.person_id', $personId)->where('p.diocese_id', $dioceseId)
            ->countAllResults() > 0) {
            return true;
        }
        $today = date('Y-m-d');
        if ($this->db->table('parish_affiliation pa')
            ->join('parish c', 'c.id = pa.parish_id', 'inner')
            ->where('pa.person_id', $personId)->where('pa.deleted_at', null)
            ->where('c.diocese_id', $dioceseId)
            ->groupStart()->where('pa.end_date', null)->orWhere('pa.end_date >=', $today)->groupEnd()
            ->countAllResults() > 0) {
            return true;
        }
        $currentOffice = static function ($builder) use ($today) {
            return $builder->where('lp.active', 1)->where('lp.revoked_at', null)
                ->groupStart()->where('lp.ended_at', null)->orWhere('lp.ended_at >=', $today)->groupEnd();
        };
        if ($currentOffice($this->db->table('leadership_position lp'))
            ->where('lp.person_id', $personId)->where('lp.scope_type', 'diocese')
            ->where('lp.diocese_id', $dioceseId)->countAllResults() > 0) {
            return true;
        }
        if ($currentOffice($this->db->table('leadership_position lp'))
            ->join('parish c', 'c.id = lp.parish_id', 'inner')
            ->where('lp.person_id', $personId)->where('lp.scope_type', 'parish')
            ->where('c.diocese_id', $dioceseId)->countAllResults() > 0) {
            return true;
        }
        return $currentOffice($this->db->table('leadership_position lp'))
            ->join('deanery d', 'd.id = lp.deanery_id', 'inner')
            ->where('lp.person_id', $personId)->where('lp.scope_type', 'deanery')
            ->where('d.diocese_id', $dioceseId)->countAllResults() > 0;
    }

    public function verifyOrdination(int $personId, int $dioceseId, string $order, ?string $track,
        ?string $ordainedOn, string $evidenceReference, int $reviewerId): ?int
    {
        $track = $track === '' ? null : $track;
        $ordainedOn = $ordainedOn === '' ? null : $ordainedOn;
        if (! in_array($order, ['deacon', 'priest', 'bishop'], true)
            || $ordainedOn === null || ! $this->validDate($ordainedOn)
            || ($order === 'deacon' && ! in_array($track, ['vocational', 'transitional'], true))
            || ($order !== 'deacon' && $track !== null)
            || $this->missingOrdinationPrerequisite($personId, $order) !== null
            || ! $this->ordinationDateIsAfterRequiredPriorOrder($personId, $order, $ordainedOn)
            || ! $this->canReview($reviewerId, $personId, $dioceseId, 'clergy.ordination.verify')
            || ! $this->personInDioceseScope($personId, $dioceseId)
            || trim($evidenceReference) === '' || strlen($evidenceReference) > 255
            || $this->db->table('person')->where('id', $personId)->countAllResults() === 0
            || $this->hasVerifiedOrdination($personId, $order)) {
            return null;
        }

        $now = date('Y-m-d H:i:s');
        $payload = [
            'person_id' => $personId, 'order_code' => $order, 'deacon_track' => $track,
            'ordained_on' => $ordainedOn, 'evidence_reference' => trim($evidenceReference),
            'verification_status' => 'verified', 'verified_by_user_id' => $reviewerId,
            'verified_at' => $now,
        ];

        // Serialize the person/order write boundary. On MySQL the row read is
        // a locking read; when no row exists yet, the canonical unique key is
        // the final backstop and turns the losing insert into a conflict.
        $this->db->transBegin();
        try {
            $rows = $this->ordinationRowsForUpdate($personId, $order);
            $pending = null;
            foreach ($rows as $row) {
                if (($row['verification_status'] ?? '') === 'verified') {
                    $this->db->transRollback();
                    return null;
                }
                if ($pending === null && ($row['verification_status'] ?? '') === 'pending') {
                    $pending = $row;
                }
            }

            if ($pending !== null) {
                $pendingId = (int) $pending['id'];
                $this->db->table('clergy_ordination')
                    ->where('id', $pendingId)
                    ->where('verification_status', 'pending')
                    ->update($payload + ['updated_at' => $now]);
                if ($this->db->affectedRows() !== 1) {
                    $this->db->transRollback();
                    return null;
                }
                if (! $this->db->transCommit()) {
                    $this->db->transRollback();
                    return null;
                }
                return $pendingId;
            }

            // A rejected or otherwise non-pending row is still the canonical
            // row for this order and must not be overwritten or duplicated.
            if ($rows !== []) {
                $this->db->transRollback();
                return null;
            }

            $inserted = $this->db->table('clergy_ordination')->insert(
                $payload + ['created_at' => $now, 'updated_at' => $now]
            );
            $id = (int) $this->db->insertID();
            if (! $inserted || $id <= 0) {
                $this->db->transRollback();
                return null;
            }
            if (! $this->db->transCommit()) {
                $this->db->transRollback();
                return null;
            }
            return $id;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            return null;
        }
    }

    /**
     * Dismiss an evidence-less pending ordination expectation explicitly, for
     * example when intake staged the wrong order and the reviewer verified the
     * correct one. The pending row carries no verification evidence by
     * construction, so it is deleted rather than transitioned: a terminal
     * 'rejected' state would permanently block genuine later verification of
     * the same order through the canonical (person_id, order_code) unique key.
     * The caller is responsible for writing the audit record preserving the
     * dismissal provenance (reviewer, reason, order, person).
     */
    public function dismissOrdinationExpectation(int $personId, int $dioceseId, string $order,
        string $reasonCode, int $reviewerId): ?int
    {
        if (! in_array($order, ['deacon', 'priest', 'bishop'], true)
            || ! in_array($reasonCode, self::EXPECTATION_DISMISSAL_REASONS, true)
            || ! $this->canReview($reviewerId, $personId, $dioceseId, 'clergy.ordination.verify')
            || ! $this->personInDioceseScope($personId, $dioceseId)
            || $this->db->table('person')->where('id', $personId)->countAllResults() === 0) {
            return null;
        }

        $this->db->transBegin();
        try {
            $rows = $this->ordinationRowsForUpdate($personId, $order);
            $pending = null;
            foreach ($rows as $row) {
                if (($row['verification_status'] ?? '') === 'pending') {
                    $pending = $row;
                    break;
                }
            }
            // Refuse to touch a row carrying anything resembling evidence;
            // pending rows are evidence-less by construction, so such a row
            // is anomalous and needs manual review instead of deletion.
            if ($pending === null
                || trim((string) ($pending['evidence_reference'] ?? '')) !== ''
                || ($pending['verified_at'] ?? null) !== null
                || ($pending['ordained_on'] ?? null) !== null) {
                $this->db->transRollback();
                return null;
            }

            $pendingId = (int) $pending['id'];
            $this->db->table('clergy_ordination')
                ->where('id', $pendingId)
                ->where('verification_status', 'pending')
                ->delete();
            if ($this->db->affectedRows() !== 1) {
                $this->db->transRollback();
                return null;
            }
            if (! $this->db->transCommit()) {
                $this->db->transRollback();
                return null;
            }
            return $pendingId;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            return null;
        }
    }

    /**
     * Read the canonical row boundary for a person/order inside the review
     * transaction. MySQL uses FOR UPDATE so overlapping reviewers serialize on
     * an existing pending/verified row before either writer can replace it.
     *
     * @return list<array<string, mixed>>
     */
    private function ordinationRowsForUpdate(int $personId, string $order): array
    {
        if ($this->db->DBDriver === 'MySQLi') {
            return $this->db->query(
                'SELECT id, verification_status, evidence_reference, verified_at, ordained_on FROM ' . $this->db->protectIdentifiers('clergy_ordination', true) . '
                 WHERE person_id = ? AND order_code = ?
                 ORDER BY id ASC
                 FOR UPDATE',
                [$personId, $order]
            )->getResultArray();
        }

        return $this->db->table('clergy_ordination')
            ->select('id, verification_status, evidence_reference, verified_at, ordained_on')
            ->where('person_id', $personId)
            ->where('order_code', $order)
            ->orderBy('id', 'ASC')
            ->get()->getResultArray();
    }

    public function recordStanding(int $personId, int $dioceseId, string $status, string $from,
        ?string $to, string $evidenceReference, int $reviewerId): ?int
    {
        if (! in_array($status, ['resident', 'licensed', 'transferred', 'retired', 'suspended', 'inhibited'], true)
            || ! $this->canReview($reviewerId, $personId, $dioceseId, 'clergy.ordination.verify')
            || ! $this->personInDioceseScope($personId, $dioceseId)
            || $this->db->table('person')->where('id', $personId)->countAllResults() === 0
            || trim($evidenceReference) === '' || strlen($evidenceReference) > 255
            || ($to !== null && $to < $from)) {
            return null;
        }
        $id = model(ClergyCanonicalStatusModel::class)->insert([
            'person_id' => $personId, 'diocese_id' => $dioceseId, 'status_code' => $status,
            'effective_from' => $from, 'effective_to' => $to,
            'evidence_reference' => trim($evidenceReference), 'verified_by_user_id' => $reviewerId,
        ]);
        return $id !== false ? (int) $id : null;
    }

    /**
     * Lift an active suspension/inhibition by closing its effective window.
     * Writes no new standing row: the original evidence_reference and
     * verified_by_user_id still record the decree that imposed it.
     * Returns true on success, null on any validation/scope failure.
     */
    public function liftStanding(int $statusId, string $liftedOn, string $evidenceReference, int $reviewerId): ?bool
    {
        $row = $this->db->table('clergy_canonical_status')->where('id', $statusId)->get()->getRowArray();
        if ($row === null || ! in_array((string) ($row['status_code'] ?? ''), ['suspended', 'inhibited'], true)) {
            return null;
        }
        $today = date('Y-m-d');
        $currentTo = $row['effective_to'] === null ? null : (string) $row['effective_to'];
        if (($row['lifted_at'] ?? null) !== null
            || ($currentTo !== null && $currentTo < $today)
            || ! $this->validDate($liftedOn) || $liftedOn > $today
            || $liftedOn < (string) $row['effective_from']
            || trim($evidenceReference) === '' || mb_strlen(trim($evidenceReference), 'UTF-8') > 255
            || ! $this->canReview($reviewerId, (int) $row['person_id'],
                (int) $row['diocese_id'], 'clergy.ordination.verify')) {
            return null;
        }
        // Guard on the effective_to we read so a concurrent lift or a
        // rescheduled end fails instead of silently overwriting; the
        // lifted_at IS NULL check stops a second same-day lift from
        // replacing the first lift's evidence.
        $update = $this->db->table('clergy_canonical_status')->where('id', $statusId)
            ->where('lifted_at', null);
        if ($currentTo === null) {
            $update->where('effective_to', null);
        } else {
            $update->where('effective_to', $currentTo);
        }
        $update->update([
                'effective_to' => $liftedOn,
                'lift_evidence_reference' => trim($evidenceReference),
                'lifted_by_user_id' => $reviewerId,
                'lifted_at' => date('Y-m-d H:i:s'),
            ]);
        return $this->db->affectedRows() === 1 ? true : null;
    }

    /** Count of currently-effective resident/licensed standing rows for a person in a diocese. */
    public function activePositiveStandingCount(int $personId, int $dioceseId): int
    {
        if ($personId <= 0 || $dioceseId <= 0) {
            return 0;
        }
        $today = date('Y-m-d');
        return (int) $this->db->table('clergy_canonical_status')
            ->where('person_id', $personId)->where('diocese_id', $dioceseId)
            ->whereIn('status_code', ['resident', 'licensed'])
            ->where('effective_from <=', $today)
            ->groupStart()->where('effective_to', null)->orWhere('effective_to >=', $today)->groupEnd()
            ->countAllResults();
    }

    /** Reviewing a migrated candidate records evidence only, never a grant. */
    public function reviewCandidate(int $candidateId, int $dioceseId, string $decision,
        ?string $confirmedOrder, ?string $reasonCode, int $reviewerId): bool
    {
        $candidate = $this->db->table('clergy_transition_candidate')
            ->where('id', $candidateId)->where('review_status', 'pending')->get()->getRowArray();
        if ($candidate === null || ! in_array($decision, ['approved', 'rejected'], true)
            || (int) ($candidate['person_id'] ?? 0) <= 0 || ! $this->candidateInDiocese($candidate, $dioceseId)
            || ! $this->canReview($reviewerId, (int) $candidate['person_id'],
                $dioceseId, 'clergy.ordination.verify')) {
            return false;
        }
        if ($decision === 'approved') {
            $personId = (int) $candidate['person_id'];
            if (! in_array($confirmedOrder, ['deacon', 'priest', 'bishop'], true)
                || ($candidate['proposed_order'] !== null && $candidate['proposed_order'] !== $confirmedOrder)
                || $this->positions->resolvePersonIdForUser((int) $candidate['user_id']) !== $personId
                || $this->db->table('clergy_ordination')->where('person_id', $personId)
                    ->where('order_code', $confirmedOrder)->where('verification_status', 'verified')
                    ->where('verified_at IS NOT NULL', null, false)->countAllResults() === 0
                || ! $this->authorization->hasCurrentStanding($personId, $dioceseId)) {
                return false;
            }
        } elseif (! in_array($reasonCode, ['wrong_person', 'invalid_order', 'not_in_diocese', 'duplicate'], true)) {
            return false;
        }
        return $this->db->table('clergy_transition_candidate')->where('id', $candidateId)
            ->where('review_status', 'pending')->update([
                'review_status' => $decision, 'review_reason_code' => $decision === 'rejected' ? $reasonCode : null,
                'reviewed_by_user_id' => $reviewerId, 'reviewed_at' => date('Y-m-d H:i:s'),
            ]) && $this->db->affectedRows() === 1;
    }

    private function candidateInDiocese(array $candidate, int $dioceseId): bool
    {
        $scope = (string) ($candidate['scope_type'] ?? '');
        $id = (int) ($candidate['scope_id'] ?? 0);
        if ($scope === 'diocese') {
            return $id > 0 && $id === $dioceseId;
        }
        if ($scope === 'parish') {
            return $id > 0 && $this->dioceseFor('parish', $id) === $dioceseId;
        }
        if ($scope !== '' || $dioceseId <= 0) {
            return false; // No province-wide inference from a legacy position.
        }
        $profile = $this->db->table('profile')->select('diocese_id, parish_id')
            ->where('user_id', $candidate['user_id'])->get()->getRowArray();
        $declaredDiocese = (int) ($profile['diocese_id'] ?? 0);
        $parishDiocese = $this->dioceseFor('parish', (int) ($profile['parish_id'] ?? 0));
        if ($declaredDiocese > 0 && $parishDiocese > 0 && $declaredDiocese !== $parishDiocese) {
            return false;
        }
        return $declaredDiocese === $dioceseId || $parishDiocese === $dioceseId;
    }

    /** Approved office provisions only role-policy capabilities, never an admin group. */
    public function approveOffice(int $positionId, int $reviewerId, string $evidenceReference): bool
    {
        $position = $this->positions->find($positionId);
        if (trim($evidenceReference) === '' || strlen($evidenceReference) > 255
            || $position === null || (int) ($position['person_id'] ?? 0) <= 0
            || (int) ($position['active'] ?? 0) !== 1
            || ! empty($position['approved_at'])
            || ! isset(self::OFFICE_PERMISSIONS[(string) ($position['role_code'] ?? '')])
            || ! $this->positions->validPositionPayload($position)
            || ! $this->positions->hasPortalAccess((int) $position['user_id'])) {
            return false;
        }
        $scope = (string) $position['scope_type'];
        $scopeId = (int) ($position[$scope . '_id'] ?? 0);
        $dioceseId = $this->dioceseFor($scope, $scopeId);
        if ($scopeId <= 0 || ! $this->canReview($reviewerId, (int) $position['person_id'],
            $dioceseId, 'clergy.appointment.manage')) {
            return false;
        }
        $now = date('Y-m-d H:i:s');
        if (! empty($position['ended_at']) && $position['ended_at'] < date('Y-m-d')) {
            return false;
        }
        // Canon III.9.4.e: a transferred priest may not take charge of a congregation
        // in the receiving diocese without a certificate of canonical transfer.
        if ($this->lacksRequiredTransferCertificate($position, $dioceseId)) {
            return false;
        }
        $this->db->transBegin();
        try {
            if ($this->db->DBDriver === 'MySQLi') {
                $this->db->query('SELECT id FROM ' . $this->db->protectIdentifiers($scope)
                    . ' WHERE id = ? FOR UPDATE', [$scopeId]);
            }
            if ($this->hasConflictingIncumbent($position)
                || ((string) $position['role_code'] === 'coadjutor_bishop'
                    && $this->coadjutorBoundViolated($position))) {
                $this->db->transRollback();
                return false;
            }
            $this->db->table('leadership_position')->where('id', $positionId)->update([
                'approved_by_user_id' => $reviewerId, 'approved_at' => $now,
                'approval_evidence_reference' => trim($evidenceReference),
                'revoked_at' => null, 'updated_at' => $now,
            ]);
            $start = max($now, ! empty($position['started_at']) ? $position['started_at'] . ' 00:00:00' : $now);
            $end = ! empty($position['ended_at']) ? $position['ended_at'] . ' 23:59:59' : null;
            $isNonInChargeCathedralDean = (string) $position['role_code'] === 'cathedral_dean'
                && (int) ($position['pastoral_in_charge'] ?? 0) !== 1;
            foreach (self::OFFICE_PERMISSIONS[(string) $position['role_code']] as $permission) {
                if ($isNonInChargeCathedralDean
                    && in_array($permission, ClergyAuthorizationService::CHARGE_ONLY_OFFICE_PERMISSIONS, true)) {
                    continue;
                }
                $this->provisionOfficePermission(
                    (int) $position['user_id'],
                    $positionId,
                    $permission,
                    $scope,
                    $scopeId,
                    $reviewerId,
                    $start,
                    $end,
                    $now
                );
            }
            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                return false;
            }
            $this->db->transCommit();
            return true;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            return false;
        }
    }

    /**
     * Whether the user holds a current clergy office: active, unrevoked,
     * inside its term, and non-lay, and either approved or a title-only/custom
     * office that never passes through an approval path (e.g. curate,
     * associate_priest, parish_deacon). Permission-bearing offices
     * (OFFICE_PERMISSIONS) and notice offices (NOTICE_OFFICES) only count
     * once approved. Drives the portal "awaiting appointment" state —
     * profile.parish_id is never written for clergy, so it cannot be the
     * signal.
     */
    public function hasAppointedOffice(int $userId): bool
    {
        if ($userId <= 0 || ! $this->db->tableExists('leadership_position')) {
            return false;
        }

        return $this->appointedOfficeQuery()
            ->where('user_id', $userId)
            ->countAllResults() > 0;
    }

    /**
     * Batched hasAppointedOffice() for queue rendering: returns the subset
     * of $userIds holding a current office under the same predicate.
     *
     * @param list<int> $userIds
     * @return array<int, true>
     */
    public function appointedUserIds(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter(
            array_map('intval', $userIds),
            static fn (int $id): bool => $id > 0
        )));
        if ($userIds === [] || ! $this->db->tableExists('leadership_position')) {
            return [];
        }

        $appointed = [];
        foreach ($this->appointedOfficeQuery()
            ->select('user_id')->distinct()
            ->whereIn('user_id', $userIds)
            ->get()->getResultArray() as $row) {
            $appointed[(int) $row['user_id']] = true;
        }

        return $appointed;
    }

    /**
     * Current appointed office rows for one user under the same predicate as
     * hasAppointedOffice(). Display consumers must not infer appointment from
     * profile.parish_id or a legacy clergy group.
     *
     * @return list<array<string, mixed>>
     */
    public function appointedOfficesForUser(int $userId): array
    {
        if ($userId <= 0 || ! $this->db->tableExists('leadership_position')) {
            return [];
        }

        return $this->appointedOfficeQuery()
            ->select('id, user_id, person_id, scope_type, parish_id, deanery_id, diocese_id, province_id, title, role_code, role_category, clergy_order, started_at, ended_at, approved_at')
            ->where('user_id', $userId)
            ->orderBy('id', 'DESC')
            ->get()
            ->getResultArray();
    }

    /**
     * Shared "current office" predicate used by hasAppointedOffice() and
     * appointedUserIds() — keep the two in lockstep.
     */
    private function appointedOfficeQuery(): \CodeIgniter\Database\BaseBuilder
    {
        $today = date('Y-m-d');
        $approvalManagedRoles = array_merge(
            array_keys(self::OFFICE_PERMISSIONS),
            self::NOTICE_OFFICES
        );

        return $this->db->table('leadership_position')
            ->where('active', 1)
            ->where('revoked_at', null)
            ->groupStart()->where('started_at', null)->orWhere('started_at <=', $today)->groupEnd()
            ->groupStart()->where('ended_at', null)->orWhere('ended_at >=', $today)->groupEnd()
            ->groupStart()
                ->where('role_category IS NULL', null, false)
                ->orWhere('role_category !=', 'lay_staff')
            ->groupEnd()
            ->groupStart()
                ->where('approved_at IS NOT NULL', null, false)
                ->orWhere('role_code IS NULL', null, false)
                ->orWhereNotIn('role_code', $approvalManagedRoles)
            ->groupEnd();
    }

    /**
     * Review a parish-initiated appointment request.
     *
     * Rejection only flips the request's review_status. Approval runs
     * eligibilityFor() and, when eligible, activates a parish-scoped
     * clergy leadership_position — the only writer of approved positions
     * in this flow; the parish never writes it.
     *
     * Returns the created position id on approval, 0 on rejection, null on
     * any scope/eligibility conflict.
     */
    public function reviewAppointmentRequest(int $requestId, int $dioceseId, string $decision,
        ?string $reasonCode, int $reviewerId): ?int
    {
        if (! $this->db->tableExists('clergy_appointment_request')
            || ! in_array($decision, ['approved', 'rejected'], true)) {
            return null;
        }

        $request = $this->db->table('clergy_appointment_request')->where('id', $requestId)->get()->getRowArray();
        if (! is_array($request)
            || (int) ($request['diocese_id'] ?? 0) !== $dioceseId
            || ($request['review_status'] ?? '') !== 'pending'
            || ! $this->canReview($reviewerId, (int) ($request['person_id'] ?? 0),
                $dioceseId, 'clergy.appointment.manage')) {
            return null;
        }

        $now = date('Y-m-d H:i:s');

        if ($decision === 'rejected') {
            $ok = $this->db->table('clergy_appointment_request')->where('id', $requestId)
                ->where('review_status', 'pending')->update([
                    'review_status' => 'rejected',
                    'review_reason_code' => $reasonCode !== null && $reasonCode !== '' ? substr($reasonCode, 0, 32) : null,
                    'reviewed_by_user_id' => $reviewerId,
                    'reviewed_at' => $now,
                    'updated_at' => $now,
                ]);

            return $ok ? 0 : null;
        }

        $personId = (int) $request['person_id'];
        $parishId = (int) $request['parish_id'];
        $office = (string) $request['proposed_office'];
        if (! isset(self::OFFICE_PERMISSIONS[$office])) {
            return null;
        }

        $link = $this->db->table('user_person')->where('person_id', $personId)
            ->where('is_primary', 1)->get()->getRowArray()
            ?: $this->db->table('user_person')->where('person_id', $personId)->get()->getRowArray();
        if (! is_array($link) || (int) ($link['user_id'] ?? 0) <= 0) {
            return null;
        }
        $userId = (int) $link['user_id'];

        $requiredOrder = $this->positions->requiredOrderForOffice($office);
        if ($requiredOrder === null) {
            return null;
        }

        $payload = [
            'user_id' => $userId,
            'person_id' => $personId,
            'scope_type' => 'parish',
            'parish_id' => $parishId,
            'title' => $office,
            'role_code' => $office,
            'role_category' => 'clergy',
            'clergy_order' => $requiredOrder,
            'active' => 1,
            'started_at' => date('Y-m-d'),
            'appointed_by_user_id' => (int) ($request['requested_by_user_id'] ?? $reviewerId),
        ];

        $eligibility = $this->positions->eligibilityFor($userId, $personId, $parishId, $payload);
        if (! $eligibility['eligible']) {
            return null;
        }

        $this->db->transBegin();
        try {
            $positionId = $this->positions->create($payload);
            if ($positionId === null) {
                $this->db->transRollback();
                return null;
            }
            $this->db->table('clergy_appointment_request')->where('id', $requestId)
                ->where('review_status', 'pending')->update([
                    'review_status' => 'approved',
                    'review_reason_code' => null,
                    'reviewed_by_user_id' => $reviewerId,
                    'reviewed_at' => $now,
                    'position_id' => $positionId,
                    'updated_at' => $now,
                ]);
            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                return null;
            }
            $this->db->transCommit();
            return $positionId;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            return null;
        }
    }

    public function revokeOffice(int $positionId, int $reviewerId): bool
    {
        $this->lastRevokedDelegationIds = [];
        $position = $this->positions->find($positionId);
        if ($position === null || (int) ($position['person_id'] ?? 0) <= 0) {
            return false;
        }
        // Notice offices may be lay_staff (e.g. a lay diocesan secretary);
        // they remain revocable here alongside clergy offices.
        if (($position['role_category'] ?? '') !== 'clergy'
            && ! in_array((string) ($position['role_code'] ?? ''), self::NOTICE_OFFICES, true)) {
            return false;
        }
        $scope = (string) $position['scope_type'];
        if (! $this->canReview($reviewerId, (int) $position['person_id'],
            $this->dioceseFor($scope, (int) ($position[$scope . '_id'] ?? 0)), 'clergy.appointment.manage')) {
            return false;
        }
        if (! $this->positions->revoke($positionId)) {
            return false;
        }
        $this->removeManagedPermissions($positionId, (int) $position['user_id']);
        if (($position['role_code'] ?? '') === 'diocesan_bishop' && $scope === 'diocese') {
            $this->lastRevokedDelegationIds = $this->revokeDelegationsIssuedBy(
                (int) $position['user_id'],
                (int) ($position['diocese_id'] ?? 0),
                date('Y-m-d H:i:s')
            );
        }
        return true;
    }

    /**
     * End a sending-diocese clergy office during an accepted canonical transfer.
     *
     * Intentionally bypasses canReview(): authorization was already proven by the
     * receiving Ecclesiastical Authority (Ordinary or Standing Committee majority)
     * in ClergyTransferService::acceptLetters() / attest(), and the office belongs
     * to the sending diocese. Must be called inside the transfer completion transaction.
     */
    public function endOfficeForCanonicalTransfer(int $positionId, string $endedOn, string $note = ''): bool
    {
        if ($positionId <= 0 || ! $this->validDate($endedOn) || ! $this->db->tableExists('leadership_position')) {
            return false;
        }

        $position = $this->db->table('leadership_position')->where('id', $positionId)->get()->getRowArray();
        if (! is_array($position) || (int) ($position['active'] ?? 0) !== 1) {
            return false;
        }

        $effectiveEnd = $endedOn;
        $startedAt = trim((string) ($position['started_at'] ?? ''));
        if ($startedAt !== '' && $effectiveEnd < substr($startedAt, 0, 10)) {
            $effectiveEnd = substr($startedAt, 0, 10);
        }

        $now = date('Y-m-d H:i:s');
        $notes = trim((string) ($position['notes'] ?? ''));
        $cleanNote = trim($note);
        if ($cleanNote !== '') {
            $notes = $notes === '' ? $cleanNote : $notes . "\n" . $cleanNote;
        }

        $this->db->table('leadership_position')
            ->where('id', $positionId)
            ->where('active', 1)
            ->update([
                'active'     => 0,
                'ended_at'   => $effectiveEnd,
                'revoked_at' => $now,
                'notes'      => $notes !== '' ? $notes : null,
                'updated_at' => $now,
            ]);

        if ($this->db->affectedRows() === 0) {
            return false;
        }

        if ($this->db->tableExists('clergy_access_grant')) {
            $this->db->table('clergy_access_grant')
                ->where('source_position_id', $positionId)
                ->where('revoked_at', null)
                ->update(['revoked_at' => $now]);
        }

        $this->removeManagedPermissions($positionId, (int) $position['user_id']);

        return true;
    }

    /** @return list<int> */
    public function lastRevokedDelegationIds(): array
    {
        return $this->lastRevokedDelegationIds;
    }

    /** A lay signer requires a distinct approver and a documented local appointment. */
    public function approveLayOffice(int $positionId, int $reviewerId, string $evidenceReference,
        int $authorizedParishId, bool $bishopDesignatedMission = false): bool
    {
        $position = $this->positions->find($positionId);
        if (trim($evidenceReference) === '' || strlen($evidenceReference) > 255
            || $position === null || (int) ($position['person_id'] ?? 0) <= 0
            || (int) $position['user_id'] === $reviewerId || ! empty($position['approved_at'])
            || (int) $position['active'] !== 1 || $position['scope_type'] !== 'parish'
            || (int) $position['parish_id'] !== $authorizedParishId
            || $position['role_category'] !== 'lay_staff'
            || ! $this->positions->validPositionPayload($position)) {
            return false;
        }
        $code = (string) $position['role_code'];
        $mission = $this->db->table('parish')->select('congregation_type, diocese_id')
            ->where('id', $authorizedParishId)->get()->getRowArray();
        $isMission = ($mission['congregation_type'] ?? '') === 'mission';
        if (($bishopDesignatedMission !== $isMission)
            || ! in_array($code, $isMission
                ? ['mission_governance_signer', 'mission_approver']
                : ['vestry_secretary', 'vestry_clerk', 'warden'], true)) {
            return false;
        }
        if ($bishopDesignatedMission) {
            if (! $this->authorization->allows($reviewerId, 'clergy.appointment.manage',
                'diocese', (int) $mission['diocese_id'])) {
                return false;
            }
        } elseif ((int) auth()->id() !== $reviewerId
            || auth()->user()?->can('governance.vestry.manage') !== true) {
            return false;
        }
        $eligibility = $this->positions->eligibilityFor((int) $position['user_id'],
            (int) $position['person_id'], $authorizedParishId, $position);
        if (! $eligibility['eligible']) {
            return false;
        }
        return $this->db->table('leadership_position')->where('id', $positionId)
            ->where('approved_at', null)->update([
                'approved_by_user_id' => $reviewerId,
                'approved_at' => date('Y-m-d H:i:s'),
                'approval_evidence_reference' => trim($evidenceReference),
                'revoked_at' => null,
            ]);
    }

    /**
     * Review and approve a title-only diocesan notice office (`canon_to_ordinary`,
     * `diocesan_secretary`, or `archdeacon`) without creating any `clergy_access_grant`
     * or Shield permission rows.
     */
    public function approveDiocesanNoticeOffice(int $positionId, int $reviewerId, string $evidenceReference): bool
    {
        $cleanEvidence = trim($evidenceReference);
        $position = $this->positions->find($positionId);
        if ($cleanEvidence === '' || strlen($cleanEvidence) > 255
            || $position === null || (int) ($position['person_id'] ?? 0) <= 0
            || (int) ($position['active'] ?? 0) !== 1
            || ! empty($position['approved_at'])
            || ! empty($position['revoked_at'])
            || (string) ($position['scope_type'] ?? '') !== 'diocese'
            || ! in_array((string) ($position['role_code'] ?? ''), self::NOTICE_OFFICES, true)
            || ! $this->positions->validPositionPayload($position)
            || ! $this->positions->hasPortalAccess((int) ($position['user_id'] ?? 0))) {
            return false;
        }

        $dioceseId = (int) ($position['diocese_id'] ?? 0);
        if ($dioceseId <= 0 || ! $this->canReview($reviewerId, (int) $position['person_id'], $dioceseId, 'clergy.appointment.manage')) {
            return false;
        }

        return $this->db->table('leadership_position')
            ->where('id', $positionId)
            ->where('approved_at', null)
            ->update([
                'approved_by_user_id'         => $reviewerId,
                'approved_at'                 => date('Y-m-d H:i:s'),
                'approval_evidence_reference' => $cleanEvidence,
                'revoked_at'                  => null,
            ]);
    }

    /** Delegation is explicit, diocesan, documentary, non-self, and expires. */
    public function issueDelegation(int $ordinaryId, int $recipientId, int $dioceseId,
        string $permission, string $endsOn, string $evidenceReference): ?int
    {
        if (! in_array($permission, [
            'governance.diocese.approve', 'clergy.ordination.verify', 'clergy.appointment.manage', 'clergy.transfer.sign', 'clergy.transfer.process',
        ], true) || $ordinaryId === $recipientId || $recipientId <= 0 || $dioceseId <= 0
            || trim($evidenceReference) === '' || strlen($evidenceReference) > 255
            || ! $this->validDate($endsOn) || $endsOn < date('Y-m-d')
            || ! $this->authorization->isCurrentOrdinary($ordinaryId, $dioceseId)
            || ! $this->authorization->allows($ordinaryId, 'governance.diocese.approve', 'diocese', $dioceseId)
            || ! $this->positions->hasPortalAccess($recipientId)) {
            return null;
        }
        $now = date('Y-m-d H:i:s');
        $this->db->transBegin();
        try {
            $ok = $this->db->table('clergy_access_grant')->insert([
                'user_id' => $recipientId, 'permission' => $permission,
                'scope_type' => 'diocese', 'scope_id' => $dioceseId,
                'source_position_id' => null, 'grant_type' => 'delegation',
                'granted_by_user_id' => $ordinaryId, 'evidence_reference' => trim($evidenceReference),
                'starts_at' => $now, 'ends_at' => $endsOn . ' 23:59:59', 'created_at' => $now,
            ]);
            $grantId = (int) $this->db->insertID();
            if (! $ok || $grantId <= 0) {
                $this->db->transRollback();
                return null;
            }
            $this->provisionShieldPermission($recipientId, $permission, $grantId, $now, 'delegation');
            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                return null;
            }
            $this->db->transCommit();
            return $grantId;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            return null;
        }
    }

    public function issueParishVacancyDelegation(int $ordinaryId, int $recipientId, int $parishId,
        string $endsOn, string $evidenceReference): ?int
    {
        $dioceseId = $this->dioceseFor('parish', $parishId);
        if ($ordinaryId === $recipientId || $recipientId <= 0 || $dioceseId <= 0
            || trim($evidenceReference) === '' || strlen($evidenceReference) > 255
            || ! $this->validDate($endsOn) || $endsOn < date('Y-m-d')
            || ! $this->authorization->isCurrentOrdinary($ordinaryId, $dioceseId)
            || ! $this->authorization->allows($ordinaryId, 'governance.diocese.approve', 'diocese', $dioceseId)
            || ! $this->authorization->canServeAsPriest($recipientId, $dioceseId)
            || ! $this->authorization->isVacantParish($parishId)) {
            return null;
        }
        $now = date('Y-m-d H:i:s');
        $this->db->transBegin();
        try {
            $this->db->table('clergy_access_grant')->insert([
                'user_id' => $recipientId, 'permission' => 'governance.report.finalize_clergy',
                'scope_type' => 'parish', 'scope_id' => $parishId,
                'source_position_id' => null, 'grant_type' => 'delegation',
                'granted_by_user_id' => $ordinaryId, 'evidence_reference' => trim($evidenceReference),
                'starts_at' => $now, 'ends_at' => $endsOn . ' 23:59:59', 'created_at' => $now,
            ]);
            $id = (int) $this->db->insertID();
            if ($id <= 0 || $this->db->transStatus() === false) {
                $this->db->transRollback();
                return null;
            }
            $this->provisionShieldPermission($recipientId, 'governance.report.finalize_clergy',
                $id, $now, 'delegation');
            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                return null;
            }
            $this->db->transCommit();
            return $id;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            return null;
        }
    }

    public function setReportSignaturePolicy(int $ordinaryId, int $dioceseId,
        bool $enabled, string $evidenceReference): bool
    {
        if ($dioceseId <= 0 || trim($evidenceReference) === '' || strlen($evidenceReference) > 255
            || ! $this->authorization->isCurrentOrdinary($ordinaryId, $dioceseId)
            || ! $this->authorization->allows($ordinaryId, 'governance.diocese.approve', 'diocese', $dioceseId)) {
            return false;
        }
        $this->db->transBegin();
        try {
            $now = date('Y-m-d H:i:s');
            foreach ([
                'governance.report.signatures_enabled' => $enabled ? '1' : '0',
                'governance.report.signatures_policy_reference' => trim($evidenceReference),
            ] as $key => $value) {
                $existing = $this->db->table('diocese_setting')->select('id')
                    ->where('diocese_id', $dioceseId)->where('key', $key)->get()->getRowArray();
                if ($existing === null) {
                    $this->db->table('diocese_setting')->insert([
                        'diocese_id' => $dioceseId, 'key' => $key, 'value' => $value,
                        'is_encrypted' => 0, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                } else {
                    $this->db->table('diocese_setting')->where('id', $existing['id'])
                        ->update(['value' => $value, 'updated_at' => $now]);
                }
            }
            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                return false;
            }
            $this->db->transCommit();
            return true;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            return false;
        }
    }

    public function revokeDelegation(int $grantId, int $ordinaryId): bool
    {
        $grant = $this->db->table('clergy_access_grant')->where('id', $grantId)
            ->where('grant_type', 'delegation')->get()->getRowArray();
        $dioceseId = $grant !== null ? $this->dioceseFor((string) $grant['scope_type'], (int) $grant['scope_id']) : 0;
        if ($grant === null || ! in_array($grant['scope_type'], ['diocese', 'parish'], true)
            || ! $this->authorization->isCurrentOrdinary($ordinaryId, $dioceseId)) {
            return false;
        }
        $this->db->table('clergy_access_grant')->where('id', $grantId)
            ->update(['revoked_at' => date('Y-m-d H:i:s')]);
        $this->removeManagedPermissionSource('delegation', $grantId, (int) $grant['user_id']);
        return true;
    }

    private function validDate(string $value): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function isSystemAdminUser(int $userId): bool
    {
        $sessionUserId = function_exists('auth') ? auth()->id() : null;
        if ($sessionUserId !== null && (int) $sessionUserId !== $userId) {
            return false;
        }

        return $userId > 0 && $this->db->table('auth_groups_users')->where('user_id', $userId)
            ->where('group', 'systemadmin')->countAllResults() > 0;
    }

    private function isEndableOrdinaryPosition(?array $position, string $endedOn): bool
    {
        if ($position === null || ($position['role_code'] ?? '') !== 'diocesan_bishop'
            || ($position['scope_type'] ?? '') !== 'diocese' || (int) ($position['active'] ?? 0) !== 1
            || empty($position['approved_at']) || ($position['revoked_at'] ?? null) !== null) {
            return false;
        }

        $startedAt = trim((string) ($position['started_at'] ?? ''));
        return $startedAt === '' || substr($startedAt, 0, 10) <= $endedOn;
    }

    private function successionParticipantsEligible(?array $ordinary, ?array $coadjutor,
        int $dioceseId, string $endedOn): bool
    {
        if (! $this->isEndableOrdinaryPosition($ordinary, $endedOn) || $coadjutor === null) {
            return false;
        }
        $coadjutorStarted = substr((string) ($coadjutor['started_at'] ?? ''), 0, 10);
        return $this->validDate($coadjutorStarted)
            && $this->withinCoadjutorWindow($endedOn, $coadjutorStarted)
            && ! $this->authorization->hasDisqualifyingStanding((int) $coadjutor['person_id'], $dioceseId);
    }

    private function successionDefaultEndedOn(?array $ordinary): string
    {
        $today = date('Y-m-d');
        $recordedEnd = substr((string) ($ordinary['ended_at'] ?? ''), 0, 10);
        return $this->validDate($recordedEnd) && $recordedEnd <= $today ? $recordedEnd : $today;
    }

    private function isSchedulableOrdinaryPosition(?array $position, string $retirementOn): bool
    {
        if ($position === null || ($position['role_code'] ?? '') !== 'diocesan_bishop'
            || ($position['scope_type'] ?? '') !== 'diocese' || (int) ($position['active'] ?? 0) !== 1
            || (int) ($position['diocese_id'] ?? 0) <= 0 || empty($position['approved_at'])
            || ($position['revoked_at'] ?? null) !== null) {
            return false;
        }

        $startedAt = trim((string) ($position['started_at'] ?? ''));
        if ($startedAt !== '' && substr($startedAt, 0, 10) > $retirementOn) {
            return false;
        }
        $currentEnd = empty($position['ended_at']) ? null : substr((string) $position['ended_at'], 0, 10);
        return $currentEnd === null || $currentEnd >= date('Y-m-d');
    }

    /**
     * An approved coadjutor fixes the constitutional retirement cap. Staged
     * candidates are considered only while no approved coadjutor exists.
     *
     * @phpstan-impure
     */
    private function retirementConflictsWithCoadjutors(int $dioceseId, string $retirementOn): bool
    {
        $rows = $this->db->table('leadership_position')
            ->select('id, started_at, ended_at, approved_at')->where('scope_type', 'diocese')
            ->where('diocese_id', $dioceseId)->where('role_code', 'coadjutor_bishop')
            ->where('active', 1)->where('revoked_at', null)
            ->get()->getResultArray();

        $approved = [];
        $stagedCompatible = false;
        $hasStagedCandidate = false;
        foreach ($rows as $row) {
            if (! empty($row['approved_at'])) {
                $approved[] = $row;
                continue;
            }
            if (! empty($row['ended_at'])) {
                continue;
            }
            $consecration = substr((string) ($row['started_at'] ?? ''), 0, 10);
            if (! $this->validDate($consecration)) {
                continue;
            }
            $hasStagedCandidate = true;
            if ($this->withinCoadjutorWindow($retirementOn, $consecration)) {
                $stagedCompatible = true;
            }
        }

        if ($approved !== []) {
            if (count($approved) !== 1) {
                return true;
            }
            $consecration = substr((string) ($approved[0]['started_at'] ?? ''), 0, 10);
            return ! $this->validDate($consecration)
                || ! $this->withinCoadjutorWindow($retirementOn, $consecration);
        }

        return $hasStagedCandidate && ! $stagedCompatible;
    }

    private function withinCoadjutorWindow(string $effectiveOn, string $consecration): bool
    {
        $cap = (new \DateTimeImmutable($consecration))->modify('+36 months')->format('Y-m-d');
        return $effectiveOn >= $consecration && $effectiveOn <= $cap;
    }

    /**
     * @phpstan-impure
     */
    private function hasConflictingIncumbent(array $candidate): bool
    {
        $role = (string) $candidate['role_code'];
        if ($role === 'diocesan_bishop') {
            $codes = ['diocesan_bishop'];
        } elseif ($role === 'coadjutor_bishop') {
            $codes = ['coadjutor_bishop'];
        } elseif (in_array($role, ['rector', 'priest_in_charge', 'interim_rector', 'vicar', 'cathedral_dean'], true)) {
            $codes = ['rector', 'priest_in_charge', 'interim_rector', 'vicar', 'cathedral_dean'];
        } else {
            return false; // Multiple concurrent regional/associate clergy are allowed.
        }
        $scope = (string) $candidate['scope_type'];
        $scopeId = (int) ($candidate[$scope . '_id'] ?? 0);
        $rows = $this->db->table('leadership_position')
            ->select('id, started_at, ended_at')->where('scope_type', $scope)
            ->where($scope . '_id', $scopeId)->whereIn('role_code', $codes)
            ->where('active', 1)->where('approved_at IS NOT NULL', null, false)
            ->where('revoked_at', null)->where('id !=', (int) $candidate['id'])
            ->get()->getResultArray();
        $start = $candidate['started_at'] ?? null;
        $end = $candidate['ended_at'] ?? null;
        foreach ($rows as $row) {
            if (($end === null || $row['started_at'] === null || $row['started_at'] <= $end)
                && ($row['ended_at'] === null || $start === null || $start <= $row['ended_at'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Coadjutor approval invariant (Constitution Art. II §1): the coadjutor's
     * consecration (started_at) bounds the ordinary's retirement at +36 months.
     * An open-ended ordinary incumbency cannot coexist with a consecrated coadjutor.
     */
    private function coadjutorBoundViolated(array $position): bool
    {
        if (! empty($position['ended_at']) || empty($position['started_at'])) {
            return true;
        }
        $consecration = substr((string) $position['started_at'], 0, 10);
        if (! $this->validDate($consecration)) {
            return true;
        }
        $dioceseId = (int) ($position['diocese_id'] ?? 0);
        $ordinary = $this->db->table('leadership_position')
            ->select('id, started_at, ended_at')->where('scope_type', 'diocese')
            ->where('diocese_id', $dioceseId)->where('role_code', 'diocesan_bishop')
            ->where('active', 1)->where('approved_at IS NOT NULL', null, false)
            ->where('revoked_at', null)->where('id !=', (int) $position['id'])
            ->get()->getResultArray();
        if ($ordinary === []) {
            return true;
        }
        $retirementCap = (new \DateTimeImmutable($consecration))->modify('+36 months')->format('Y-m-d');
        foreach ($ordinary as $row) {
            $ordinaryEnd = empty($row['ended_at']) ? null : substr((string) $row['ended_at'], 0, 10);
            if ($ordinaryEnd === null || $ordinaryEnd < $consecration || $ordinaryEnd > $retirementCap) {
                return true;
            }
        }
        return false;
    }

    private function canReview(int $reviewerId, int $personId, int $dioceseId, string $permission): bool
    {
        if ($reviewerId <= 0 || $personId <= 0 || $dioceseId <= 0) {
            return false;
        }
        $linked = $this->db->table('user_person')->where('user_id', $reviewerId)
            ->where('person_id', $personId)->countAllResults() > 0;
        if ($linked || $this->db->table('profile')->where('user_id', $reviewerId)
            ->where('person_id', $personId)->countAllResults() > 0) {
            return false;
        }
        return $this->authorization->allows($reviewerId, $permission, 'diocese', $dioceseId);
    }

    private function dioceseFor(string $scope, int $id): int
    {
        if ($id <= 0) {
            return 0;
        }
        if ($scope === 'diocese') {
            return $this->db->table('diocese')->where('id', $id)->countAllResults() > 0 ? $id : 0;
        }
        if (! in_array($scope, ['parish', 'deanery'], true)) {
            return 0;
        }
        $row = $this->db->table($scope)->select('diocese_id')->where('id', $id)->get()->getRowArray();
        return (int) ($row['diocese_id'] ?? 0);
    }

    /**
     * Provision one office clergy_access_grant row and its managed Shield permission.
     * Caller is responsible for transaction boundaries and eligibility/idempotency checks.
     */
    public function provisionOfficePermission(
        int $userId,
        int $positionId,
        string $permission,
        string $scope,
        int $scopeId,
        int $grantedByUserId,
        string $startsAt,
        ?string $endsAt,
        string $now
    ): int {
        $inserted = $this->db->table('clergy_access_grant')->insert([
            'user_id'            => $userId,
            'permission'         => $permission,
            'scope_type'         => $scope,
            'scope_id'           => $scopeId,
            'source_position_id' => $positionId,
            'grant_type'         => 'office',
            'granted_by_user_id' => $grantedByUserId,
            'starts_at'          => $startsAt,
            'ends_at'            => $endsAt,
            'created_at'         => $now,
        ]);
        if ($inserted === false) {
            throw new \RuntimeException('Failed to insert clergy_access_grant row.');
        }
        $grantId = (int) $this->db->insertID();
        $this->provisionShieldPermission($userId, $permission, $positionId, $now);

        return $grantId;
    }

    /**
     * Dry-run or backfill provenance-tracked `registration.moderate` grants for
     * eligible approved parish clergy offices (rector, priest_in_charge,
     * interim_rector, vicar, cathedral_dean with pastoral_in_charge = 1).
     * Never revives an explicitly revoked grant.
     *
     * @return array{inspected:int, eligible:int, would_provision:int, provisioned:int, skipped_existing:int, skipped_revoked:int, skipped_ineligible:int}
     */
    public function backfillRegistrationModerate(
        bool $apply = false,
        ?int $actorUserId = null,
        string $source = 'backfill'
    ): array {
        return $this->backfillOfficePermission('registration.moderate', $apply, $actorUserId, $source);
    }

    /**
     * Generalized dry-run/apply backfill of provenance-tracked office grants
     * for one parish-charge permission. Mirrors the registration.moderate
     * backfill contract exactly: preserves original office approval provenance,
     * never revives a revoked grant, emits audit records strictly after commit.
     *
     * @return array{inspected:int, eligible:int, would_provision:int, provisioned:int, skipped_existing:int, skipped_revoked:int, skipped_ineligible:int}
     */
    public function backfillOfficePermission(
        string $permission,
        bool $apply = false,
        ?int $actorUserId = null,
        string $source = 'backfill'
    ): array {
        if (! in_array($permission, [
            'registration.moderate',
            'parish.register.edit',
            'parish.sacrament.edit',
            'finance.report.view',
            'budget.view',
            'fund.view',
        ], true)) {
            throw new \InvalidArgumentException('Unsupported office-permission backfill: ' . $permission);
        }

        if ($actorUserId !== null && (
            $actorUserId <= 0
            || ! $this->db->tableExists('users')
            || $this->db->table('users')->where('id', $actorUserId)->countAllResults() === 0
        )) {
            throw new \InvalidArgumentException('Invalid backfill actor user ID.');
        }

        $summary = [
            'inspected'          => 0,
            'eligible'           => 0,
            'would_provision'    => 0,
            'provisioned'        => 0,
            'skipped_existing'   => 0,
            'skipped_revoked'    => 0,
            'skipped_ineligible' => 0,
        ];

        if (! $this->db->tableExists('leadership_position') || ! $this->db->tableExists('clergy_access_grant')) {
            return $summary;
        }

        $today = date('Y-m-d');
        $now = date('Y-m-d H:i:s');
        $positions = $this->db->table('leadership_position')
            ->where('scope_type', 'parish')
            ->where('parish_id IS NOT NULL', null, false)
            ->where('parish_id >', 0)
            ->where('active', 1)
            ->where('approved_at IS NOT NULL', null, false)
            ->where('approved_by_user_id IS NOT NULL', null, false)
            ->where('approved_by_user_id >', 0)
            ->where('revoked_at', null)
            ->whereIn('role_code', ['rector', 'priest_in_charge', 'interim_rector', 'vicar', 'cathedral_dean'])
            ->groupStart()->where('ended_at', null)->orWhere('ended_at >=', $today)->groupEnd()
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        $offlineAuth = new ClergyAuthorizationService($this->db, static fn (): bool => true);
        /** @var list<array{user_id:int, position_id:int, parish_id:int, role_code:string, granted_by:int, starts_at:string, ends_at:?string}> $toProvision */
        $toProvision = [];

        foreach ($positions as $position) {
            $summary['inspected']++;
            $positionId = (int) ($position['id'] ?? 0);
            $userId = (int) ($position['user_id'] ?? 0);
            $parishId = (int) ($position['parish_id'] ?? 0);

            if ($positionId <= 0 || $userId <= 0 || $parishId <= 0
                || ! $offlineAuth->officeEligible($userId, $positionId, $permission)) {
                $summary['skipped_ineligible']++;
                continue;
            }

            $summary['eligible']++;

            // Inspect all historical rows (including revoked) so an explicit
            // diocesan/parish revocation is never silently re-granted.
            $existingGrants = $this->db->table('clergy_access_grant')
                ->select('id, revoked_at')
                ->where('source_position_id', $positionId)
                ->where('permission', $permission)
                ->where('grant_type', 'office')
                ->get()
                ->getResultArray();

            if ($existingGrants !== []) {
                $hasActive = false;
                foreach ($existingGrants as $grantRow) {
                    if ($grantRow['revoked_at'] === null) {
                        $hasActive = true;
                        break;
                    }
                }
                if ($hasActive) {
                    $summary['skipped_existing']++;
                } else {
                    $summary['skipped_revoked']++;
                }
                continue;
            }

            $startsAt = ! empty($position['started_at'])
                ? substr((string) $position['started_at'], 0, 10) . ' 00:00:00'
                : (string) $position['approved_at'];
            $endsAt = ! empty($position['ended_at'])
                ? substr((string) $position['ended_at'], 0, 10) . ' 23:59:59'
                : null;
            $grantedBy = (int) $position['approved_by_user_id'];

            $toProvision[] = [
                'user_id'     => $userId,
                'position_id' => $positionId,
                'parish_id'   => $parishId,
                'role_code'   => (string) ($position['role_code'] ?? ''),
                'granted_by'  => $grantedBy,
                'starts_at'   => $startsAt,
                'ends_at'     => $endsAt,
            ];
        }

        if (! $apply) {
            $summary['would_provision'] = count($toProvision);
            return $summary;
        }

        if ($toProvision === []) {
            return $summary;
        }

        usort(
            $toProvision,
            static fn (array $a, array $b): int => ($a['user_id'] <=> $b['user_id']) ?: ($a['position_id'] <=> $b['position_id'])
        );

        if ($this->db->transBegin() === false) {
            throw new \RuntimeException('Failed to begin ' . $permission . ' backfill transaction.');
        }

        /** @var list<array{grant_id:int, user_id:int, position_id:int, parish_id:int, role_code:string, granted_by:int, starts_at:string, ends_at:?string}> $provisionedItems */
        $provisionedItems = [];

        try {
            foreach ($toProvision as $item) {
                $grantId = $this->provisionOfficePermission(
                    $item['user_id'],
                    $item['position_id'],
                    $permission,
                    'parish',
                    $item['parish_id'],
                    $item['granted_by'],
                    $item['starts_at'],
                    $item['ends_at'],
                    $now
                );
                if ($this->db->transStatus() === false) {
                    throw new \RuntimeException('Failed while provisioning ' . $permission . ' grant.');
                }
                $provisionedItems[] = ['grant_id' => $grantId] + $item;
            }

            if ($this->db->transCommit() === false) {
                throw new \RuntimeException('Failed to commit ' . $permission . ' backfill transaction.');
            }

            $summary['provisioned'] = count($toProvision);
        } catch (\Throwable $e) {
            try {
                $this->db->transRollback();
                $this->db->resetTransStatus();
            } catch (\Throwable) {
            }
            throw $e;
        }

        // Emit audit events strictly after commit so rolled-back batches produce zero audit records.
        // The audit action is derived per-permission so registration.moderate keeps
        // its original clergy.registration_moderate.backfill contract.
        $auditAction = 'clergy.' . str_replace('.', '_', $permission) . '.backfill';
        $operation = $permission === 'registration.moderate'
            ? 'clergy:provision-registration-moderate'
            : 'clergy:provision-parish-clergy-grants';
        foreach ($provisionedItems as $item) {
            $this->recordAuditEvent('clergy.access_grant.backfill', [
                'user_id'     => $actorUserId,
                'parish_id'   => $item['parish_id'],
                'entity_type' => 'clergy_access_grant',
                'entity_id'   => $item['grant_id'],
                'new_values'  => [
                    'grant_id'             => $item['grant_id'],
                    'target_user_id'       => $item['user_id'],
                    'source_position_id'   => $item['position_id'],
                    'role_code'            => $item['role_code'],
                    'permission'           => $permission,
                    'scope_type'           => 'parish',
                    'scope_id'             => $item['parish_id'],
                    'grant_type'           => 'office',
                    'office_approved_by_id' => $item['granted_by'],
                    'starts_at'            => $item['starts_at'],
                    'ends_at'              => $item['ends_at'],
                    'provisioning_source'  => $source,
                ],
                'meta' => [
                    'operation' => $operation,
                    'source'    => $source,
                ],
            ]);
        }

        $this->recordAuditEvent($auditAction, [
            'user_id'     => $actorUserId,
            'entity_type' => 'clergy_access_grant',
            'new_values'  => [
                'permission'          => $permission,
                'provisioning_source' => $source,
                'inspected'           => $summary['inspected'],
                'eligible'            => $summary['eligible'],
                'provisioned'         => $summary['provisioned'],
                'skipped_existing'    => $summary['skipped_existing'],
                'skipped_revoked'     => $summary['skipped_revoked'],
                'skipped_ineligible'  => $summary['skipped_ineligible'],
            ],
            'meta' => [
                'operation' => $operation,
                'source'    => $source,
            ],
        ]);

        return $summary;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function recordAuditEvent(string $action, array $payload): void
    {
        try {
            if (function_exists('service')) {
                $audit = service('audit');
                if ($audit instanceof AuditService) {
                    $audit->log($action, $payload);
                }
            }
        } catch (\Throwable $e) {
            log_message('warning', 'ClergyReviewService::recordAuditEvent failed: ' . $e->getMessage());
        }
    }

    private function provisionShieldPermission(int $userId, string $permission, int $sourceId, string $now,
        string $sourceType = 'office'): void
    {
        $startedTransaction = $this->db->transDepth === 0;
        if ($startedTransaction && $this->db->transBegin() === false) {
            throw new \RuntimeException('Failed to begin Shield permission provisioning transaction.');
        }

        try {
            // Serialize Shield permission creation/removal per user under REPEATABLE READ.
            $this->lockUserForShieldSync($userId);

            $existing = $this->findShieldPermissionRow($userId, $permission);
            if ($existing === null) {
                $insertedPerm = $this->db->table('auth_permissions_users')->insert([
                    'user_id' => $userId, 'permission' => $permission, 'created_at' => $now,
                ]);
                if ($insertedPerm === false) {
                    throw new \RuntimeException('Failed to insert auth_permissions_users row.');
                }
                $permissionId = (int) $this->db->insertID();
            } else {
                $permissionId = (int) $existing['id'];
            }

            // Do not claim a pre-existing direct grant without managed provenance.
            $managed = $this->countManagedSourcesForPermission($userId, $permission, $permissionId) > 0;
            if (($existing === null || $managed)
                && $this->countManagedSourceMatch($userId, $permission, $permissionId, $sourceType, (string) $sourceId) === 0) {
                $insertedManaged = $this->db->table('permission_role_sync_managed')->insert([
                    'user_id' => $userId, 'permission' => $permission,
                    'permission_user_id' => $permissionId,
                    'source_type' => $sourceType, 'source_key' => (string) $sourceId,
                    'created_at' => $now,
                ]);
                if ($insertedManaged === false) {
                    throw new \RuntimeException('Failed to insert permission_role_sync_managed row.');
                }
            }

            if ($startedTransaction) {
                if ($this->db->transStatus() === false || $this->db->transCommit() === false) {
                    throw new \RuntimeException('Failed to commit Shield permission provisioning transaction.');
                }
            }
        } catch (\Throwable $e) {
            if ($startedTransaction) {
                try {
                    $this->db->transRollback();
                    $this->db->resetTransStatus();
                } catch (\Throwable) {
                }
            }
            throw $e;
        }
    }

    private function removeManagedPermissions(int $positionId, ?int $userId = null): void
    {
        $this->removeManagedPermissionSource('office', $positionId, $userId);
    }

    /**
     * Canon III.9.4.e: a priest transferred into a diocese shall not be in charge
     * of a congregation until receiving the certificate of canonical transfer.
     */
    private function lacksRequiredTransferCertificate(array $position, int $dioceseId): bool
    {
        if ($dioceseId <= 0 || ! $this->db->tableExists('clergy_transfer')
            || (string) ($position['scope_type'] ?? '') !== 'parish') {
            return false;
        }

        $roleCode = (string) ($position['role_code'] ?? '');
        $isParishCharge = in_array($roleCode, ['rector', 'priest_in_charge', 'interim_rector', 'vicar'], true)
            || ($roleCode === 'cathedral_dean' && (int) ($position['pastoral_in_charge'] ?? 0) === 1);

        if (! $isParishCharge) {
            return false;
        }

        $personId = (int) ($position['person_id'] ?? 0);
        if ($personId <= 0) {
            return false;
        }

        $latest = $this->db->table('clergy_transfer')
            ->select('certificate_issued_on')
            ->where('person_id', $personId)
            ->where('to_diocese_id', $dioceseId)
            ->where('status_code', 'accepted')
            ->orderBy('accepted_on', 'DESC')
            ->orderBy('id', 'DESC')
            ->get()
            ->getRowArray();

        if (! is_array($latest)) {
            return false;
        }

        return empty($latest['certificate_issued_on']);
    }

    /** @return list<int> */
    private function revokeDelegationsIssuedBy(int $issuerUserId, int $dioceseId, string $now): array
    {
        if ($issuerUserId <= 0 || $dioceseId <= 0
            || $this->authorization->isCurrentOrdinary($issuerUserId, $dioceseId)) {
            return [];
        }

        $parishIds = array_map(
            'intval',
            array_column($this->db->table('parish')->select('id')
                ->where('diocese_id', $dioceseId)->get()->getResultArray(), 'id')
        );
        $query = $this->db->table('clergy_access_grant')
            ->where('grant_type', 'delegation')
            ->where('revoked_at', null)
            ->where('granted_by_user_id', $issuerUserId)
            ->groupStart()
                ->groupStart()->where('scope_type', 'diocese')->where('scope_id', $dioceseId)->groupEnd();
        if ($parishIds !== []) {
            $query->orGroupStart()->where('scope_type', 'parish')->whereIn('scope_id', $parishIds)->groupEnd();
        }
        $delegations = $query->groupEnd()->orderBy('id')->get()->getResultArray();

        $revokedIds = [];
        foreach ($delegations as $delegation) {
            $grantId = (int) $delegation['id'];
            $this->db->table('clergy_access_grant')->where('id', $grantId)
                ->where('revoked_at', null)->update(['revoked_at' => $now]);
            $this->removeManagedPermissionSource('delegation', $grantId, (int) $delegation['user_id']);
            $revokedIds[] = $grantId;
        }

        return $revokedIds;
    }

    private function removeManagedPermissionSource(string $sourceType, int $sourceId, ?int $userId = null): void
    {
        $startedTransaction = $this->db->transDepth === 0;
        if ($startedTransaction && $this->db->transBegin() === false) {
            throw new \RuntimeException('Failed to begin Shield permission removal transaction.');
        }

        try {
            if ($userId !== null && $userId > 0) {
                $this->lockUserForShieldSync($userId);
            } else {
                $lockUserIds = $this->discoverSourceUserIds($sourceType, $sourceId);
                sort($lockUserIds, SORT_NUMERIC);
                foreach ($lockUserIds as $lockUserId) {
                    $this->lockUserForShieldSync($lockUserId);
                }
            }

            $sources = $this->findManagedSourcesBySource($sourceType, (string) $sourceId, $userId);
            foreach ($sources as $source) {
                $sourceUserId = (int) ($source['user_id'] ?? 0);
                if ($userId === null && $sourceUserId > 0) {
                    $this->lockUserForShieldSync($sourceUserId);
                }
                $this->db->table('permission_role_sync_managed')->where('id', $source['id'])->delete();
                if ($this->countManagedSourcesByPermissionUserId(
                    (int) $source['permission_user_id'],
                    $sourceUserId,
                    (string) $source['permission']
                ) === 0) {
                    $this->db->table('auth_permissions_users')
                        ->where('id', $source['permission_user_id'])
                        ->where('user_id', $source['user_id'])
                        ->where('permission', $source['permission'])->delete();
                }
            }

            if ($startedTransaction) {
                if ($this->db->transStatus() === false || $this->db->transCommit() === false) {
                    throw new \RuntimeException('Failed to commit Shield permission removal transaction.');
                }
            }
        } catch (\Throwable $e) {
            if ($startedTransaction) {
                try {
                    $this->db->transRollback();
                    $this->db->resetTransStatus();
                } catch (\Throwable) {
                }
            }
            throw $e;
        }
    }

    private function lockUserForShieldSync(int $userId): void
    {
        if ($userId <= 0 || $this->db->DBDriver !== 'MySQLi') {
            return;
        }

        $usersTable = $this->db->protectIdentifiers($this->db->prefixTable('users'));
        $result = $this->db->query('SELECT id FROM ' . $usersTable . ' WHERE id = ? FOR UPDATE', [$userId]);
        if ($result === false) {
            $err = $this->db->error();
            throw new \RuntimeException((string) ($err['message'] ?? '') ?: 'Failed to lock user for Shield sync.');
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findShieldPermissionRow(int $userId, string $permission): ?array
    {
        if ($this->db->DBDriver === 'MySQLi') {
            $table = $this->db->protectIdentifiers($this->db->prefixTable('auth_permissions_users'));
            $result = $this->db->query(
                'SELECT id FROM ' . $table . ' WHERE user_id = ? AND permission = ? ORDER BY id ASC FOR UPDATE',
                [$userId, $permission]
            );
            if ($result === false) {
                $err = $this->db->error();
                throw new \RuntimeException((string) ($err['message'] ?? '') ?: 'Failed to read Shield permission row.');
            }
            return $result->getRowArray();
        }

        return $this->db->table('auth_permissions_users')
            ->select('id')
            ->where('user_id', $userId)
            ->where('permission', $permission)
            ->orderBy('id', 'ASC')
            ->get()
            ->getRowArray();
    }

    private function countManagedSourcesForPermission(int $userId, string $permission, int $permissionId): int
    {
        if ($this->db->DBDriver === 'MySQLi') {
            $table = $this->db->protectIdentifiers($this->db->prefixTable('permission_role_sync_managed'));
            $result = $this->db->query(
                'SELECT COUNT(*) AS cnt FROM ' . $table . ' WHERE user_id = ? AND permission = ? AND permission_user_id = ? FOR UPDATE',
                [$userId, $permission, $permissionId]
            );
            if ($result === false) {
                $err = $this->db->error();
                throw new \RuntimeException((string) ($err['message'] ?? '') ?: 'Failed to count managed Shield sources.');
            }
            $row = $result->getRowArray();
            return (int) ($row['cnt'] ?? 0);
        }

        return $this->db->table('permission_role_sync_managed')
            ->where('user_id', $userId)
            ->where('permission', $permission)
            ->where('permission_user_id', $permissionId)
            ->countAllResults();
    }

    private function countManagedSourceMatch(
        int $userId,
        string $permission,
        int $permissionId,
        string $sourceType,
        string $sourceKey
    ): int {
        if ($this->db->DBDriver === 'MySQLi') {
            $table = $this->db->protectIdentifiers($this->db->prefixTable('permission_role_sync_managed'));
            $result = $this->db->query(
                'SELECT COUNT(*) AS cnt FROM ' . $table . ' WHERE user_id = ? AND permission = ? AND permission_user_id = ? AND source_type = ? AND source_key = ? FOR UPDATE',
                [$userId, $permission, $permissionId, $sourceType, $sourceKey]
            );
            if ($result === false) {
                $err = $this->db->error();
                throw new \RuntimeException((string) ($err['message'] ?? '') ?: 'Failed to check managed Shield source.');
            }
            $row = $result->getRowArray();
            return (int) ($row['cnt'] ?? 0);
        }

        return $this->db->table('permission_role_sync_managed')
            ->where('user_id', $userId)
            ->where('permission', $permission)
            ->where('permission_user_id', $permissionId)
            ->where('source_type', $sourceType)
            ->where('source_key', $sourceKey)
            ->countAllResults();
    }

    private function countManagedSourcesByPermissionUserId(int $permissionUserId, int $userId = 0, string $permission = ''): int
    {
        if ($this->db->DBDriver === 'MySQLi') {
            $table = $this->db->protectIdentifiers($this->db->prefixTable('permission_role_sync_managed'));
            if ($userId > 0 && $permission !== '') {
                $result = $this->db->query(
                    'SELECT COUNT(*) AS cnt FROM ' . $table . ' WHERE user_id = ? AND permission = ? AND permission_user_id = ? FOR UPDATE',
                    [$userId, $permission, $permissionUserId]
                );
            } else {
                $result = $this->db->query(
                    'SELECT COUNT(*) AS cnt FROM ' . $table . ' WHERE permission_user_id = ? FOR UPDATE',
                    [$permissionUserId]
                );
            }
            if ($result === false) {
                $err = $this->db->error();
                throw new \RuntimeException((string) ($err['message'] ?? '') ?: 'Failed to count remaining managed sources.');
            }
            $row = $result->getRowArray();
            return (int) ($row['cnt'] ?? 0);
        }

        return $this->db->table('permission_role_sync_managed')
            ->where('permission_user_id', $permissionUserId)
            ->countAllResults();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function findManagedSourcesBySource(string $sourceType, string $sourceKey, ?int $userId = null): array
    {
        if ($this->db->DBDriver === 'MySQLi') {
            $table = $this->db->protectIdentifiers($this->db->prefixTable('permission_role_sync_managed'));
            if ($userId !== null && $userId > 0) {
                $result = $this->db->query(
                    'SELECT id, user_id, permission, permission_user_id FROM ' . $table . ' WHERE user_id = ? AND source_type = ? AND source_key = ? ORDER BY id ASC FOR UPDATE',
                    [$userId, $sourceType, $sourceKey]
                );
            } else {
                $result = $this->db->query(
                    'SELECT id, user_id, permission, permission_user_id FROM ' . $table . ' WHERE source_type = ? AND source_key = ? ORDER BY id ASC FOR UPDATE',
                    [$sourceType, $sourceKey]
                );
            }
            if ($result === false) {
                $err = $this->db->error();
                throw new \RuntimeException((string) ($err['message'] ?? '') ?: 'Failed to read managed sources.');
            }
            return $result->getResultArray();
        }

        return $this->db->table('permission_role_sync_managed')
            ->select('id, user_id, permission, permission_user_id')
            ->where('source_type', $sourceType)
            ->where('source_key', $sourceKey)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();
    }

    /**
     * @return list<int>
     */
    private function discoverSourceUserIds(string $sourceType, int $sourceId): array
    {
        $ids = [];
        $rows = $this->db->table('permission_role_sync_managed')
            ->select('user_id')
            ->where('source_type', $sourceType)
            ->where('source_key', (string) $sourceId)
            ->get()
            ->getResultArray();
        foreach ($rows as $row) {
            $uid = (int) ($row['user_id'] ?? 0);
            if ($uid > 0) {
                $ids[$uid] = $uid;
            }
        }
        if ($sourceType === 'office' && $this->db->tableExists('leadership_position')) {
            $pos = $this->db->table('leadership_position')->select('user_id')->where('id', $sourceId)->get()->getRowArray();
            $uid = (int) ($pos['user_id'] ?? 0);
            if ($uid > 0) {
                $ids[$uid] = $uid;
            }
        } elseif ($sourceType === 'delegation' && $this->db->tableExists('clergy_access_grant')) {
            $grant = $this->db->table('clergy_access_grant')->select('user_id')->where('id', $sourceId)->get()->getRowArray();
            $uid = (int) ($grant['user_id'] ?? 0);
            if ($uid > 0) {
                $ids[$uid] = $uid;
            }
        }

        return array_values($ids);
    }
}
