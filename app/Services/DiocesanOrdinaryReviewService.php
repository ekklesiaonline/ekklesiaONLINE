<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * Two-person diocesan record review required before a diocese's first
 * ordinary is installed. Reviewers are recorded names — they need no app
 * accounts. installOrdinary() is gated on an approved review for the
 * candidate/diocese pair; the review pins the office dates so what was
 * reviewed is what gets installed.
 */
final class DiocesanOrdinaryReviewService
{
    /** The five canonical items each reviewer independently confirms. */
    public const REVIEW_ITEMS = [
        'identity',
        'ordination_documents',
        'canonical_standing',
        'current_ordinary',
        'appointment',
    ];

    private const TABLE = 'diocesan_ordinary_review';

    private BaseConnection $db;
    private LeadershipPositionService $positions;
    private ClergyAuthorizationService $authorization;

    public function __construct(?BaseConnection $db = null, ?ClergyAuthorizationService $authorization = null,
        ?LeadershipPositionService $positions = null)
    {
        $this->db = $db ?? db_connect();
        $this->authorization = $authorization ?? new ClergyAuthorizationService($this->db);
        $this->positions = $positions ?? new LeadershipPositionService();
    }

    /**
     * Start a review for a first-ordinary candidate. Validates the same
     * eligibility rules installOrdinary() enforces, plus reviewer identity.
     */
    public function createReview(int $actorId, int $dioceseId, int $candidateUserId,
        string $officeStartedOn, ?string $ordainedOn, string $documentsReference,
        string $reviewerOneName, string $reviewerTwoName, ?string $reviewNotes): ?int
    {
        $documentsReference = trim($documentsReference);
        $reviewerOneName = trim($reviewerOneName);
        $reviewerTwoName = trim($reviewerTwoName);
        $reviewNotes = $reviewNotes !== null ? trim($reviewNotes) : null;
        $today = date('Y-m-d');

        if (! $this->tableExists() || ! $this->isSystemAdminUser($actorId)
            || $actorId === $candidateUserId || $dioceseId <= 0 || $candidateUserId <= 0
            || $this->db->table('diocese')->where('id', $dioceseId)->countAllResults() === 0
            || $this->db->table('users')->where('id', $candidateUserId)->where('active', 1)->countAllResults() === 0
            || $this->db->table('auth_groups_users')->where('user_id', $candidateUserId)
                ->where('group', 'dioceseadmin')->countAllResults() === 0
            || ! $this->candidateProfileMatches($candidateUserId, $dioceseId)
            || ! $this->positions->hasPortalAccess($candidateUserId)
            || ! $this->validDate($officeStartedOn) || $officeStartedOn > $today
            || ($ordainedOn !== null && $ordainedOn !== '' && ! $this->validDate($ordainedOn))
            || $this->candidateHasDisqualifyingStanding($candidateUserId, $dioceseId)
            || $this->hasIncumbentConflict($dioceseId, $officeStartedOn)
            || $documentsReference === '' || mb_strlen($documentsReference, 'UTF-8') > 255
            || $reviewerOneName === '' || $reviewerTwoName === ''
            || mb_strlen($reviewerOneName, 'UTF-8') > 191 || mb_strlen($reviewerTwoName, 'UTF-8') > 191
            || mb_strtolower($reviewerOneName, 'UTF-8') === mb_strtolower($reviewerTwoName, 'UTF-8')
            || ($reviewNotes !== null && mb_strlen($reviewNotes, 'UTF-8') > 2000)
            || $this->hasPendingReview($dioceseId, $candidateUserId)) {
            return null;
        }

        $now = date('Y-m-d H:i:s');
        $this->db->table(self::TABLE)->insert([
            'diocese_id' => $dioceseId,
            'candidate_user_id' => $candidateUserId,
            'office_started_on' => $officeStartedOn,
            'ordained_on' => $ordainedOn !== null && $ordainedOn !== '' ? $ordainedOn : null,
            'documents_reference' => $documentsReference,
            'reviewer_one_name' => $reviewerOneName,
            'reviewer_two_name' => $reviewerTwoName,
            'review_notes' => $reviewNotes,
            'status' => 'pending',
            'created_by_user_id' => $actorId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $id = (int) $this->db->insertID();

        return $id > 0 ? $id : null;
    }

    /**
     * Record one reviewer's confirmation. All five items must be confirmed
     * in a single submission; the slot locks once confirmed. When both
     * reviewers have confirmed, the review becomes approved.
     *
     * @param array<int|string, mixed> $items item keys or key => truthy map
     */
    public function recordConfirmation(int $reviewId, int $slot, int $actorId, array $items): bool
    {
        if (! $this->tableExists() || ! $this->isSystemAdminUser($actorId)
            || ! in_array($slot, [1, 2], true)) {
            return false;
        }

        $review = $this->find($reviewId);
        $confirmedColumn = $slot === 1 ? 'reviewer_one_confirmed_at' : 'reviewer_two_confirmed_at';
        $itemsColumn = $slot === 1 ? 'reviewer_one_items' : 'reviewer_two_items';
        if ($review === null || (string) $review['status'] !== 'pending'
            || $review[$confirmedColumn] !== null) {
            return false;
        }

        $confirmed = $this->normalizeItems($items);
        if ($confirmed === null) {
            return false;
        }

        $now = date('Y-m-d H:i:s');
        $this->db->transBegin();
        try {
            // Conditional write: only a still-pending review with an empty slot.
            $this->db->table(self::TABLE)->where('id', $reviewId)
                ->where('status', 'pending')->where($confirmedColumn, null)->update([
                    $itemsColumn => json_encode($confirmed),
                    $confirmedColumn => $now,
                    'updated_at' => $now,
                ]);
            if ($this->db->affectedRows() === 0) {
                $this->db->transRollback();
                return false;
            }

            // Promote only if still pending and both slots are filled.
            $this->db->table(self::TABLE)->where('id', $reviewId)->where('status', 'pending')
                ->where('reviewer_one_confirmed_at IS NOT NULL', null, false)
                ->where('reviewer_two_confirmed_at IS NOT NULL', null, false)
                ->update([
                    'status' => 'approved',
                    'approved_at' => $now,
                    'updated_at' => $now,
                ]);
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return true;
    }

    public function rejectReview(int $reviewId, int $actorId, string $reason): bool
    {
        $reason = trim($reason);
        if (! $this->tableExists() || ! $this->isSystemAdminUser($actorId)
            || $reason === '' || mb_strlen($reason, 'UTF-8') > 500) {
            return false;
        }
        $review = $this->find($reviewId);
        if ($review === null || (string) $review['status'] !== 'pending') {
            return false;
        }
        $notes = trim((string) ($review['review_notes'] ?? '') . "\nRejected: {$reason}");

        $this->db->table(self::TABLE)->where('id', $reviewId)->where('status', 'pending')->update([
            'status' => 'rejected',
            'review_notes' => $notes,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->db->affectedRows() > 0;
    }

    public function cancelReview(int $reviewId, int $actorId): bool
    {
        if (! $this->tableExists() || ! $this->isSystemAdminUser($actorId)) {
            return false;
        }
        $review = $this->find($reviewId);
        if ($review === null || (string) $review['status'] !== 'pending') {
            return false;
        }

        $this->db->table(self::TABLE)->where('id', $reviewId)->where('status', 'pending')->update([
            'status' => 'cancelled',
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->db->affectedRows() > 0;
    }

    /**
     * Supersede an approved but unconsumed review (e.g. candidate became
     * ineligible) so a new review can be started. History is retained.
     */
    public function supersedeApprovedReview(int $reviewId, int $actorId): bool
    {
        if (! $this->tableExists() || ! $this->isSystemAdminUser($actorId)) {
            return false;
        }
        $this->db->table(self::TABLE)->where('id', $reviewId)->where('status', 'approved')
            ->where('position_id', null)->update([
                'status' => 'cancelled',
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

        return $this->db->affectedRows() > 0;
    }

    /** The installOrdinary() gate: approved, unconsumed review for the pair. */
    public function approvedReviewFor(int $dioceseId, int $userId): ?array
    {
        if (! $this->tableExists() || $dioceseId <= 0 || $userId <= 0) {
            return null;
        }

        return $this->db->table(self::TABLE)->where('diocese_id', $dioceseId)
            ->where('candidate_user_id', $userId)->where('status', 'approved')
            ->where('position_id', null)->orderBy('id', 'DESC')->get()->getRowArray() ?: null;
    }

    /** Approved, unconsumed review by id within a diocese — used by install POST. */
    public function approvedInstallReview(int $dioceseId, int $reviewId): ?array
    {
        if (! $this->tableExists() || $dioceseId <= 0 || $reviewId <= 0) {
            return null;
        }

        return $this->db->table(self::TABLE)->where('id', $reviewId)
            ->where('diocese_id', $dioceseId)->where('status', 'approved')
            ->where('position_id', null)->get()->getRowArray() ?: null;
    }

    public function find(int $reviewId): ?array
    {
        if (! $this->tableExists() || $reviewId <= 0) {
            return null;
        }

        return $this->db->table(self::TABLE)->where('id', $reviewId)->get()->getRowArray() ?: null;
    }

    /** Most recent review (any status) for a diocese, with candidate name. */
    public function latestForDiocese(int $dioceseId): ?array
    {
        if (! $this->tableExists() || $dioceseId <= 0) {
            return null;
        }

        return $this->db->table(self::TABLE . ' r')
            ->select('r.*, p.first_name AS candidate_first_name, p.last_name AS candidate_last_name')
            ->join('profile p', 'p.user_id = r.candidate_user_id', 'left')
            ->where('r.diocese_id', $dioceseId)->orderBy('r.id', 'DESC')
            ->get()->getRowArray() ?: null;
    }

    /**
     * Latest review per diocese (any status), keyed by diocese_id.
     *
     * @return array<int, array<string, mixed>>
     */
    public function latestByDiocese(): array
    {
        if (! $this->tableExists()) {
            return [];
        }
        $rows = $this->db->table(self::TABLE . ' r')
            ->select('r.*, p.first_name AS candidate_first_name, p.last_name AS candidate_last_name')
            ->join('profile p', 'p.user_id = r.candidate_user_id', 'left')
            ->orderBy('r.id', 'DESC')->get()->getResultArray();
        $map = [];
        foreach ($rows as $row) {
            $dioceseId = (int) $row['diocese_id'];
            if (! isset($map[$dioceseId])) {
                $map[$dioceseId] = $row;
            }
        }

        return $map;
    }

    /** Link the review to the position installOrdinary() created. */
    public function linkPosition(int $reviewId, int $positionId): bool
    {
        if (! $this->tableExists() || $reviewId <= 0 || $positionId <= 0) {
            return false;
        }

        $this->db->table(self::TABLE)->where('id', $reviewId)
            ->where('status', 'approved')->where('position_id', null)->update([
                'position_id' => $positionId,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

        return $this->db->affectedRows() > 0;
    }

    /** @return list<string>|null sorted item keys, or null when not exactly the five items */
    private function normalizeItems(array $items): ?array
    {
        $confirmed = [];
        foreach ($items as $key => $value) {
            if (is_int($key)) {
                $confirmed[] = (string) $value;
            } elseif ($value) {
                $confirmed[] = (string) $key;
            }
        }
        $confirmed = array_values(array_unique($confirmed));
        sort($confirmed);
        $expected = self::REVIEW_ITEMS;
        sort($expected);

        return $confirmed === $expected ? $confirmed : null;
    }

    private function candidateProfileMatches(int $userId, int $dioceseId): bool
    {
        $profile = $this->db->table('profile')->where('user_id', $userId)
            ->orderBy('id', 'DESC')->get()->getRowArray();

        return $profile !== null && (int) ($profile['diocese_id'] ?? 0) === $dioceseId;
    }

    private function candidateHasDisqualifyingStanding(int $userId, int $dioceseId): bool
    {
        $personId = (int) ($this->positions->resolvePersonIdForUser($userId) ?? 0);

        return $personId > 0 && $this->authorization->hasDisqualifyingStanding($personId, $dioceseId);
    }

    /** Same overlap rule installOrdinary() applies via hasConflictingIncumbent(). */
    private function hasIncumbentConflict(int $dioceseId, string $officeStartedOn): bool
    {
        $rows = $this->db->table('leadership_position')
            ->select('id, started_at, ended_at')->where('scope_type', 'diocese')
            ->where('diocese_id', $dioceseId)->where('role_code', 'diocesan_bishop')
            ->where('active', 1)->where('approved_at IS NOT NULL', null, false)
            ->where('revoked_at', null)->get()->getResultArray();
        foreach ($rows as $row) {
            // The candidate office is open-ended, so any incumbent whose term
            // has not ended before the candidate start conflicts.
            if ($row['ended_at'] === null || $officeStartedOn <= (string) $row['ended_at']) {
                return true;
            }
        }

        return false;
    }

    private function hasPendingReview(int $dioceseId, int $candidateUserId): bool
    {
        return $this->db->table(self::TABLE)->where('diocese_id', $dioceseId)
            ->where('candidate_user_id', $candidateUserId)->where('status', 'pending')
            ->countAllResults() > 0;
    }

    private function tableExists(): bool
    {
        return $this->db->tableExists(self::TABLE);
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
}
