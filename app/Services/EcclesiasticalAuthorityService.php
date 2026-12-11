<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * Resolves the active Ecclesiastical Authority of a diocese under Constitution Art. IV:
 *   1. Installed Diocesan Bishop (Ordinary) -> 'ordinary'
 *   2. No Ordinary, but an active approved Bishop Coadjutor or Bishop Suffragan -> 'none'
 *      (Art. IV reserves Standing Committee authority strictly to vacancies with no
 *      canonically authorized Bishop, Coadjutor, or Suffragan.)
 *   3. Vacant see with >= 1 active Standing Committee member -> 'standing_committee'
 *      acting by majority of the whole committee (`floor(n/2) + 1`, Canon III.5.2.a).
 *   4. Otherwise -> 'none'.
 *
 * Canon III.12.4.c temporary absence delegation (6+ months) is out of scope for v1.
 */
final class EcclesiasticalAuthorityService
{
    public const TYPE_ORDINARY           = 'ordinary';
    public const TYPE_STANDING_COMMITTEE = 'standing_committee';
    public const TYPE_NONE               = 'none';

    private BaseConnection $db;
    private ClergyAuthorizationService $authorization;
    private StandingCommitteeService $committee;

    public function __construct(
        ?BaseConnection $db = null,
        ?ClergyAuthorizationService $authorization = null,
        ?StandingCommitteeService $committee = null
    ) {
        $this->db = $db ?? db_connect();
        $this->authorization = $authorization ?? new ClergyAuthorizationService($this->db);
        $this->committee = $committee ?? new StandingCommitteeService($this->db);
    }

    /**
     * @return array{
     *   type: string,
     *   ordinary_user_id: ?int,
     *   active_committee_count: int,
     *   threshold: int,
     *   blocked_by_other_bishop: bool,
     *   blocking_bishop_role: ?string
     * }
     */
    public function authorityFor(int $dioceseId): array
    {
        if ($dioceseId <= 0 || ! $this->db->tableExists('leadership_position')) {
            return $this->emptyAuthority();
        }

        $ordinaryIds = $this->currentOrdinaryUserIds($dioceseId);
        if ($ordinaryIds !== []) {
            $committeeCount = count($this->committee->activeMembers($dioceseId));
            return [
                'type'                    => self::TYPE_ORDINARY,
                'ordinary_user_id'        => $ordinaryIds[0],
                'active_committee_count'  => $committeeCount,
                'threshold'               => $this->attestationThreshold($dioceseId, $committeeCount),
                'blocked_by_other_bishop' => false,
                'blocking_bishop_role'    => null,
            ];
        }

        $otherBishopRole = $this->activeOtherBishopRole($dioceseId);
        if ($otherBishopRole !== null) {
            return [
                'type'                    => self::TYPE_NONE,
                'ordinary_user_id'        => null,
                'active_committee_count'  => count($this->committee->activeMembers($dioceseId)),
                'threshold'               => 0,
                'blocked_by_other_bishop' => true,
                'blocking_bishop_role'    => $otherBishopRole,
            ];
        }

        $members = $this->committee->activeMembers($dioceseId);
        $count = count($members);
        if ($count > 0) {
            return [
                'type'                    => self::TYPE_STANDING_COMMITTEE,
                'ordinary_user_id'        => null,
                'active_committee_count'  => $count,
                'threshold'               => $this->attestationThreshold($dioceseId, $count),
                'blocked_by_other_bishop' => false,
                'blocking_bishop_role'    => null,
            ];
        }

        return $this->emptyAuthority();
    }

    /**
     * Majority of the whole committee (Canon III.5.2.a): floor(n / 2) + 1.
     */
    public function attestationThreshold(int $dioceseId, ?int $snapshotSize = null): int
    {
        $size = $snapshotSize ?? count($this->committee->activeMembers($dioceseId));

        return $size > 0 ? intdiv($size, 2) + 1 : 0;
    }

    /**
     * Whether a user may directly execute an Ecclesiastical Authority act
     * (installed Ordinary or active diocesan delegate with clergy.transfer.sign).
     */
    public function canActDirectly(int $userId, int $dioceseId, int $excludePersonId = 0): bool
    {
        if ($userId <= 0 || $dioceseId <= 0) {
            return false;
        }
        if ($excludePersonId > 0 && $this->isSamePerson($userId, $excludePersonId)) {
            return false;
        }

        $authority = $this->authorityFor($dioceseId);
        if ($authority['type'] !== self::TYPE_ORDINARY) {
            return false;
        }

        return $this->authorization->allows($userId, 'clergy.transfer.sign', 'diocese', $dioceseId);
    }

    /**
     * Returns the user's active Standing Committee seat if the diocese is currently
     * governed by its Standing Committee and the user is not the subject cleric.
     *
     * @return array<string, mixed>|null
     */
    public function canActAsCommitteeMember(int $userId, int $dioceseId, int $excludePersonId = 0): ?array
    {
        if ($userId <= 0 || $dioceseId <= 0) {
            return null;
        }
        if ($excludePersonId > 0 && $this->isSamePerson($userId, $excludePersonId)) {
            return null;
        }

        $authority = $this->authorityFor($dioceseId);
        if ($authority['type'] !== self::TYPE_STANDING_COMMITTEE) {
            return null;
        }

        return $this->committee->activeSeatForUser($userId, $dioceseId);
    }

    /**
     * Returns the user's active Standing Committee officer seat (President or Secretary)
     * during a vacant see, or null otherwise.
     *
     * @return array<string, mixed>|null
     */
    public function canActAsCommitteeOfficer(int $userId, int $dioceseId, int $excludePersonId = 0): ?array
    {
        $seat = $this->canActAsCommitteeMember($userId, $dioceseId, $excludePersonId);
        if ($seat === null) {
            return null;
        }

        return in_array((string) ($seat['role_code'] ?? ''), StandingCommitteeService::OFFICER_ROLES, true)
            ? $seat
            : null;
    }

    /**
     * Whether a user may view the diocesan transfer queue.
     */
    public function canViewTransfers(int $userId, int $dioceseId): bool
    {
        if ($userId <= 0 || $dioceseId <= 0) {
            return false;
        }
        if ($this->authorization->allows($userId, 'clergy.transfer.process', 'diocese', $dioceseId)
            || $this->authorization->allows($userId, 'clergy.transfer.sign', 'diocese', $dioceseId)
            || $this->authorization->allows($userId, 'clergy.ordination.verify', 'diocese', $dioceseId)) {
            return true;
        }

        return $this->committee->activeSeatForUser($userId, $dioceseId) !== null;
    }

    public function canRecordTransferReceipt(int $userId, int $dioceseId, int $excludePersonId = 0): bool
    {
        if ($userId <= 0 || $dioceseId <= 0
            || ($excludePersonId > 0 && $this->isSamePerson($userId, $excludePersonId))) {
            return false;
        }

        return $this->authorization->allows($userId, 'clergy.transfer.process', 'diocese', $dioceseId)
            || $this->canActDirectly($userId, $dioceseId, $excludePersonId)
            || $this->canActAsCommitteeMember($userId, $dioceseId, $excludePersonId) !== null;
    }

    /**
     * Resolve user IDs that should receive canonical notices for this diocese's
     * Ecclesiastical Authority (Ordinary + active diocesan transfer-signing delegates,
     * or active portal-enabled Standing Committee members during vacancy).
     *
     * @return list<int>
     */
    public function notifyRecipients(int $dioceseId): array
    {
        $authority = $this->authorityFor($dioceseId);

        if ($authority['type'] === self::TYPE_ORDINARY) {
            $ids = $this->currentOrdinaryUserIds($dioceseId);
            if ($this->db->tableExists('clergy_access_grant')) {
                $now = date('Y-m-d H:i:s');
                $delegates = $this->db->table('clergy_access_grant')
                    ->select('user_id, granted_by_user_id')
                    ->where('grant_type', 'delegation')
                    ->where('permission', 'clergy.transfer.sign')
                    ->where('scope_type', 'diocese')
                    ->where('scope_id', $dioceseId)
                    ->where('starts_at <=', $now)
                    ->groupStart()->where('ends_at', null)->orWhere('ends_at >=', $now)->groupEnd()
                    ->where('revoked_at', null)
                    ->get()
                    ->getResultArray();
                foreach ($delegates as $row) {
                    $uid = (int) ($row['user_id'] ?? 0);
                    $grantedBy = (int) ($row['granted_by_user_id'] ?? 0);
                    if ($this->isActiveDelegateForNotification($uid, $grantedBy, $dioceseId, 'clergy.transfer.sign')) {
                        $ids[] = $uid;
                    }
                }
            }

            return array_values(array_unique(array_map('intval', $ids)));
        }

        if ($authority['type'] === self::TYPE_STANDING_COMMITTEE) {
            $ids = [];
            foreach ($this->committee->activeMembers($dioceseId) as $member) {
                if (! empty($member['has_portal_access'])) {
                    $uid = (int) ($member['user_id'] ?? 0);
                    if ($uid > 0) {
                        $ids[] = $uid;
                    }
                }
            }

            return array_values(array_unique($ids));
        }

        return [];
    }

    /**
     * @return list<int>
     */
    private function currentOrdinaryUserIds(int $dioceseId): array
    {
        $today = date('Y-m-d');
        $rows = $this->db->table('leadership_position')
            ->select('user_id')
            ->distinct()
            ->where('scope_type', 'diocese')
            ->where('diocese_id', $dioceseId)
            ->where('role_code', 'diocesan_bishop')
            ->where('active', 1)
            ->where('approved_at IS NOT NULL', null, false)
            ->where('revoked_at IS NULL', null, false)
            ->groupStart()->where('started_at IS NULL', null, false)->orWhere('started_at <=', $today)->groupEnd()
            ->groupStart()->where('ended_at IS NULL', null, false)->orWhere('ended_at >=', $today)->groupEnd()
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        $ordinaryIds = [];
        foreach ($rows as $row) {
            $uid = (int) ($row['user_id'] ?? 0);
            if ($uid > 0 && $this->authorization->isCurrentOrdinary($uid, $dioceseId)) {
                $ordinaryIds[] = $uid;
            }
        }

        return $ordinaryIds;
    }

    /**
     * Detect an active, approved, verified Coadjutor or Suffragan Bishop in the
     * diocese. Per Constitution Art. IV, when such a bishop is canonically
     * authorized to act, the Standing Committee does NOT become the Ecclesiastical
     * Authority.
     */
    private function activeOtherBishopRole(int $dioceseId): ?string
    {
        $today = date('Y-m-d');
        $rows = $this->db->table('leadership_position')
            ->select('user_id, person_id, role_code')
            ->where('scope_type', 'diocese')
            ->where('diocese_id', $dioceseId)
            ->whereIn('role_code', ['coadjutor_bishop', 'suffragan_bishop'])
            ->where('active', 1)
            ->where('approved_at IS NOT NULL', null, false)
            ->where('revoked_at IS NULL', null, false)
            ->groupStart()->where('started_at IS NULL', null, false)->orWhere('started_at <=', $today)->groupEnd()
            ->groupStart()->where('ended_at IS NULL', null, false)->orWhere('ended_at >=', $today)->groupEnd()
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        foreach ($rows as $row) {
            $uid = (int) ($row['user_id'] ?? 0);
            $personId = (int) ($row['person_id'] ?? 0);
            if ($uid <= 0 || $personId <= 0 || ! $this->committee->activeAccount($uid)) {
                continue;
            }
            $hasBishopOrder = $this->db->table('clergy_ordination')
                ->where('person_id', $personId)
                ->where('order_code', 'bishop')
                ->where('verification_status', 'verified')
                ->where('verified_at IS NOT NULL', null, false)
                ->countAllResults() > 0;
            if ($hasBishopOrder && $this->authorization->hasCurrentStanding($personId, $dioceseId)) {
                return (string) $row['role_code'];
            }
        }

        return null;
    }

    private function isActiveDelegateForNotification(int $userId, int $grantedByUserId, int $dioceseId, string $permission): bool
    {
        if ($userId <= 0 || $grantedByUserId <= 0 || $grantedByUserId === $userId) {
            return false;
        }
        if (! $this->committee->activeAccount($userId)) {
            return false;
        }
        if (! $this->authorization->isCurrentOrdinary($grantedByUserId, $dioceseId)) {
            return false;
        }

        $personId = $this->committee->personForUser($userId);
        if ($this->authorization->hasSystemWideSuspension($personId)) {
            return false;
        }

        return $this->userHasShieldPermission($userId, $permission);
    }

    private function userHasShieldPermission(int $userId, string $permission): bool
    {
        if ($this->db->tableExists('auth_permissions_users')) {
            $direct = $this->db->table('auth_permissions_users')
                ->where('user_id', $userId)
                ->where('permission', $permission)
                ->countAllResults();
            if ($direct > 0) {
                return true;
            }
        }

        if (! $this->db->tableExists('auth_groups_users')) {
            return false;
        }

        $groups = $this->db->table('auth_groups_users')
            ->select('group')
            ->where('user_id', $userId)
            ->get()
            ->getResultArray();

        if ($groups === []) {
            return false;
        }

        $matrix = config('AuthGroups')->matrix ?? [];
        foreach ($groups as $row) {
            $group = (string) ($row['group'] ?? '');
            foreach ($matrix[$group] ?? [] as $candidate) {
                $candidate = (string) $candidate;
                if ($candidate === '*' || $candidate === $permission) {
                    return true;
                }
                if (str_ends_with($candidate, '.*') && str_starts_with($permission, substr($candidate, 0, -1))) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isSamePerson(int $userId, int $personId): bool
    {
        if ($userId <= 0 || $personId <= 0) {
            return false;
        }
        if ($this->db->table('user_person')->where('user_id', $userId)->where('person_id', $personId)->countAllResults() > 0) {
            return true;
        }

        return $this->db->table('profile')->where('user_id', $userId)->where('person_id', $personId)->countAllResults() > 0;
    }

    /**
     * @return array{
     *   type: string,
     *   ordinary_user_id: ?int,
     *   active_committee_count: int,
     *   threshold: int,
     *   blocked_by_other_bishop: bool,
     *   blocking_bishop_role: ?string
     * }
     */
    private function emptyAuthority(): array
    {
        return [
            'type'                    => self::TYPE_NONE,
            'ordinary_user_id'        => null,
            'active_committee_count'  => 0,
            'threshold'               => 0,
            'blocked_by_other_bishop' => false,
            'blocking_bishop_role'    => null,
        ];
    }
}
