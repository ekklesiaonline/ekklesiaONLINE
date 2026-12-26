<?php

namespace App\Services;

use App\Controllers\AdminHierarchyGuard;
use CodeIgniter\Database\BaseConnection;
use Config\AuthGroups;

/**
 * ClergyAccountConversionService
 *
 * Governed diocesan workflow to enroll an existing registered lay portal
 * account into the diocesan clergy roster without duplicating users or
 * canonical person rows, while explicitly disposing of prior lay parish
 * affiliations and preserving four-axis separation (no ordination or
 * standing is auto-verified).
 */
class ClergyAccountConversionService
{
    use AdminHierarchyGuard;

    public const DISPOSITION_CLOSE_TRANSFERRED = 'close_transferred';
    public const DISPOSITION_RETAIN_PERSONAL = 'retain_historical_personal';

    private const BLOCKED_ADMIN_GROUPS = [
        AuthGroups::CLERGY,
        AuthGroups::SYSTEM_ADMIN,
        AuthGroups::PROVINCE_ADMIN,
        AuthGroups::DIOCESE_ADMIN,
        AuthGroups::PARISH_ADMIN,
    ];

    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? db_connect();
    }

    /**
     * Search non-clergy, non-admin portal accounts scoped to $dioceseId.
     *
     * @return list<array<string, mixed>>
     */
    public function searchConvertibleAccounts(int $dioceseId, string $query, int $limit = 25): array
    {
        $q = trim($query);
        if ($dioceseId <= 0 || mb_strlen($q) < 2) {
            return [];
        }

        $limit = max(1, min(50, $limit));
        $builder = $this->db->table('users u')
            ->distinct()
            ->select('u.id, u.username, p.first_name, p.last_name, ai.secret AS email')
            ->join('profile p', 'p.user_id = u.id', 'left')
            ->join('auth_identities ai', "ai.user_id = u.id AND ai.type = 'email_password'", 'inner');

        if ($this->db->fieldExists('deleted_at', 'users')) {
            $builder->where('u.deleted_at', null);
        }
        if ($this->db->fieldExists('deleted_at', 'profile')) {
            $builder->groupStart()->where('p.deleted_at', null)->orWhere('p.id IS NULL', null, false)->groupEnd();
        }

        $groupsTable = $this->db->protectIdentifiers('auth_groups_users', true, false);
        $groupCol = $this->db->protectIdentifiers('group', false, true);
        $blockedList = implode("', '", self::BLOCKED_ADMIN_GROUPS);
        $builder->where("NOT EXISTS (SELECT 1 FROM {$groupsTable} agu WHERE agu.user_id = u.id AND agu.{$groupCol} IN ('{$blockedList}'))", null, false);

        $parishTable = $this->db->protectIdentifiers('parish', true, false);
        $affTable = $this->db->protectIdentifiers('parish_affiliation', true, false);
        $affDeletedClause = $this->db->fieldExists('deleted_at', 'parish_affiliation') ? 'AND pa.deleted_at IS NULL' : '';

        // Exclude accounts whose profile or live affiliation belongs to another diocese
        // (mirrors userBelongsToDiocese() on the write path).
        $builder->groupStart()
            ->where('p.diocese_id', null)
            ->orWhere('p.diocese_id', $dioceseId)
            ->groupEnd();
        $builder->where(
            "NOT EXISTS (SELECT 1 FROM {$parishTable} pp WHERE pp.id = p.parish_id AND pp.diocese_id <> " . (int) $dioceseId . ')',
            null,
            false
        );
        $today = $this->db->escape(date('Y-m-d'));
        $builder->where(
            "NOT EXISTS (SELECT 1 FROM {$affTable} pa2 INNER JOIN {$parishTable} op ON op.id = pa2.parish_id WHERE pa2.linked_user_id = u.id AND op.diocese_id <> " . (int) $dioceseId
            . " AND pa2.membership_status NOT IN ('transferred', 'deceased') AND (pa2.end_date IS NULL OR pa2.end_date >= {$today})"
            . ($affDeletedClause !== '' ? ' AND pa2.deleted_at IS NULL' : '') . ')',
            null,
            false
        );

        $scopeGroup = $builder->groupStart()
            ->where('p.diocese_id', $dioceseId)
            ->orWhere("EXISTS (SELECT 1 FROM {$affTable} pa INNER JOIN {$parishTable} cp ON cp.id = pa.parish_id WHERE pa.linked_user_id = u.id AND cp.diocese_id = " . (int) $dioceseId . " {$affDeletedClause})", null, false);

        $regTable = $this->resolveRegistrationTable();
        if ($regTable !== null) {
            $regProtected = $this->db->protectIdentifiers($regTable, true, false);
            $scopeGroup->orWhere(
                "EXISTS (SELECT 1 FROM {$regProtected} urr WHERE urr.user_id = u.id AND urr.diocese_id = " . (int) $dioceseId . " AND urr.status IN ('pending_profile', 'pending_review'))",
                null,
                false
            );
            $builder->where(
                "NOT EXISTS (SELECT 1 FROM {$regProtected} urr2 WHERE urr2.user_id = u.id AND urr2.status IN ('banned', 'dismissed') AND urr2.id = (SELECT MAX(urr3.id) FROM {$regProtected} urr3 WHERE urr3.user_id = u.id))",
                null,
                false
            );
        }
        $scopeGroup->groupEnd();

        $builder->where("TRIM(COALESCE(p.first_name, '')) <> ''", null, false)
            ->where("TRIM(COALESCE(p.last_name, '')) <> ''", null, false);

        $builder->groupStart()
            ->like('p.first_name', $q)
            ->orLike('p.last_name', $q)
            ->orLike('u.username', $q)
            ->orLike('ai.secret', $q)
            ->groupEnd();

        $rows = $builder
            ->orderBy('p.last_name', 'ASC')
            ->orderBy('p.first_name', 'ASC')
            ->limit($limit)
            ->get()
            ->getResultArray();

        if ($rows === []) {
            return [];
        }

        $userIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $affiliationsByUser = $this->openAffiliationsByUser($userIds, $dioceseId);

        foreach ($rows as &$row) {
            $uid = (int) $row['id'];
            $row['id'] = $uid;
            $row['affiliations'] = $affiliationsByUser[$uid] ?? [];
        }
        unset($row);

        return $rows;
    }

    /**
     * Convert an existing lay account into a diocesan clergy account.
     *
     * @return array{ok: bool, code: string, message: string, user_id: int, person_id: ?int, affected_parish_ids: list<int>}
     */
    public function convertToClergy(
        int $actorId,
        int $dioceseId,
        int $targetUserId,
        string $expectedOrder,
        string $disposition,
        ?string $reason = null
    ): array {
        $expectedOrder = strtolower(trim($expectedOrder));
        $disposition = trim($disposition);
        $reason = trim((string) ($reason ?? ''));

        if ($actorId <= 0 || $dioceseId <= 0 || $targetUserId <= 0
            || ! in_array($expectedOrder, ['deacon', 'priest', 'bishop'], true)
            || ! in_array($disposition, [self::DISPOSITION_CLOSE_TRANSFERRED, self::DISPOSITION_RETAIN_PERSONAL], true)) {
            return $this->fail('INVALID_INPUT', lang('Clergy.convertFailed'), $targetUserId);
        }

        $user = $this->db->table('users')->where('id', $targetUserId)->get()->getRowArray();
        if (! is_array($user)) {
            return $this->fail('USER_NOT_FOUND', lang('Clergy.notFound'), $targetUserId);
        }

        if ($this->guardTargetUserMutation($targetUserId, false, $actorId) !== null
            || $this->getUserRolePriority($targetUserId) > 0) {
            return $this->fail('TARGET_IS_ADMIN', lang('Clergy.convertTargetIsAdmin'), $targetUserId);
        }

        if ($this->db->table('auth_groups_users')->where('user_id', $targetUserId)->where('group', AuthGroups::CLERGY)->countAllResults() > 0) {
            return $this->fail('ALREADY_CLERGY', lang('Clergy.convertAlreadyClergy'), $targetUserId);
        }

        $regTable = $this->resolveRegistrationTable();
        if ($regTable !== null) {
            $latestReg = $this->db->table($regTable)->where('user_id', $targetUserId)->orderBy('id', 'DESC')->get(1)->getRowArray();
            if (is_array($latestReg) && in_array((string) ($latestReg['status'] ?? ''), ['banned', 'dismissed'], true)) {
                return $this->fail('BLOCKED_REGISTRATION', lang('System.parishAdminConvertBlockedStatus'), $targetUserId);
            }
        }

        if (! $this->userBelongsToDiocese($targetUserId, $dioceseId)) {
            return $this->fail('OUT_OF_DIOCESE_SCOPE', lang('Clergy.convertOutOfScope'), $targetUserId);
        }

        $openAffiliations = $this->openAffiliationsByUser([$targetUserId], $dioceseId)[$targetUserId] ?? [];
        if ($disposition === self::DISPOSITION_CLOSE_TRANSFERRED && $openAffiliations !== [] && $reason === '') {
            return $this->fail('REASON_REQUIRED', lang('Clergy.convertReasonRequired'), $targetUserId);
        }

        $existingProfile = model('ProfileModel')->where('user_id', $targetUserId)->first();
        if (! is_array($existingProfile)
            || trim((string) ($existingProfile['first_name'] ?? '')) === ''
            || trim((string) ($existingProfile['last_name'] ?? '')) === '') {
            return $this->fail('PROFILE_INCOMPLETE', lang('Clergy.convertFailed'), $targetUserId);
        }

        $identity = $this->db->table('auth_identities')
            ->where('user_id', $targetUserId)
            ->where('type', 'email_password')
            ->get()
            ->getRowArray();
        $needsPasswordSetup = is_array($identity) && (int) ($identity['force_reset'] ?? 0) === 1;
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $affectedParishIds = [];

        $this->db->resetTransStatus();
        $this->db->transStart();

        try {
            $this->db->table('users')->where('id', $targetUserId)->update([
                'active'     => 1,
                'updated_at' => $now,
            ]);

            $profile = model('ProfileModel')->where('user_id', $targetUserId)->first();
            $profileUpdate = [
                'diocese_id' => $dioceseId,
                'parish_id'  => null,
            ];
            if ($this->db->fieldExists('portal_access', 'profile')) {
                $profileUpdate['portal_access'] = $needsPasswordSetup ? 'invited' : 'enabled';
            }

            if (is_array($profile)) {
                model('ProfileModel')->update((int) $profile['id'], $profileUpdate);
                $profileId = (int) $profile['id'];
            } else {
                $profileUpdate['user_id'] = $targetUserId;
                $profileId = (int) model('ProfileModel')->insert($profileUpdate, true);
            }

            $personId = $profileId > 0
                ? (new PersonProfileSyncService())->syncFromProfile($profileId)
                : null;
            if ($personId === null || $personId <= 0) {
                $personId = model('MemberParishAffiliationModel')->getOrCreatePersonIdForUser($targetUserId);
            }

            $conversionError = (new RegistrationApprovalService())->completePendingForDiocesanConversion(
                $actorId,
                $targetUserId,
                $dioceseId,
                null,
                AuthGroups::CLERGY
            );
            if ($conversionError !== null) {
                $this->db->transRollback();
                return $this->fail('REGISTRATION_CONFLICT', $conversionError, $targetUserId);
            }

            if ($disposition === self::DISPOSITION_CLOSE_TRANSFERRED && $openAffiliations !== []) {
                /** @var \App\Models\MemberParishAffiliationModel $affiliationModel */
                $affiliationModel = model('MemberParishAffiliationModel');

                foreach ($openAffiliations as $aff) {
                    $affId = (int) $aff['id'];
                    $affParishId = (int) $aff['parish_id'];
                    $fromStatus = (string) ($aff['membership_status'] ?? 'visitor');

                    $affiliationModel->closeAffiliationAsTransferred(
                        $affId,
                        $affParishId,
                        $personId,
                        $fromStatus,
                        $today,
                        $actorId,
                        $reason
                    );

                    $affectedParishIds[] = $affParishId;
                }
            }

            $this->db->table('auth_groups_users')->insert([
                'user_id'    => $targetUserId,
                'group'      => AuthGroups::CLERGY,
                'created_at' => $now,
            ]);

            if ($personId !== null && $personId > 0 && $this->db->tableExists('clergy_ordination')) {
                $exists = $this->db->table('clergy_ordination')
                    ->where('person_id', $personId)
                    ->where('order_code', $expectedOrder)
                    ->whereIn('verification_status', ['pending', 'verified'])
                    ->countAllResults() > 0;
                if (! $exists) {
                    $this->db->table('clergy_ordination')->insert([
                        'person_id'           => $personId,
                        'order_code'          => $expectedOrder,
                        'verification_status' => 'pending',
                        'created_at'          => $now,
                        'updated_at'          => $now,
                    ]);
                }
            }

            $this->db->transComplete();
            if ($this->db->transStatus() === false) {
                log_message('error', '[ClergyAccountConversionService] transStatus false: {err}', ['err' => json_encode($this->db->error())]);
                return $this->fail('TRANSACTION_FAILED', lang('Clergy.convertFailed'), $targetUserId);
            }

            if ($disposition === self::DISPOSITION_CLOSE_TRANSFERRED && $personId !== null && $personId > 0) {
                $pathwayStage = new PathwayStageService($this->db);
                foreach (array_unique($affectedParishIds) as $affParishId) {
                    try {
                        $pathwayStage->recompute($personId, $affParishId);
                    } catch (\Throwable $e) {
                        // Best-effort derived stage refresh.
                    }
                }
            }

            return [
                'ok'                  => true,
                'code'                => 'CONVERTED',
                'message'             => lang('Clergy.convertSuccess'),
                'user_id'             => $targetUserId,
                'person_id'           => $personId,
                'affected_parish_ids' => array_values(array_unique($affectedParishIds)),
            ];
        } catch (\Throwable $e) {
            $this->db->transRollback();
            log_message('error', '[ClergyAccountConversionService] conversion failed: {message}', ['message' => $e->getMessage()]);
            return $this->fail('EXCEPTION', lang('Clergy.convertFailed'), $targetUserId);
        }
    }

    /**
     * @param list<int> $userIds
     * @return array<int, list<array<string, mixed>>>
     */
    private function openAffiliationsByUser(array $userIds, int $dioceseId): array
    {
        if ($userIds === [] || ! $this->db->tableExists('parish_affiliation')) {
            return [];
        }

        $today = date('Y-m-d');
        $builder = $this->db->table('parish_affiliation pa')
            ->select('pa.id, pa.linked_user_id, pa.parish_id, pa.membership_status, p.name AS parish_name')
            ->join('parish p', 'p.id = pa.parish_id', 'inner')
            ->whereIn('pa.linked_user_id', $userIds)
            ->where('p.diocese_id', $dioceseId)
            ->whereNotIn('pa.membership_status', ['transferred', 'deceased'])
            ->groupStart()->where('pa.end_date', null)->orWhere('pa.end_date >=', $today)->groupEnd()
            ->orderBy('pa.id', 'ASC');

        if ($this->db->fieldExists('deleted_at', 'parish_affiliation')) {
            $builder->where('pa.deleted_at', null);
        }

        $grouped = [];
        foreach ($builder->get()->getResultArray() as $row) {
            $uid = (int) ($row['linked_user_id'] ?? 0);
            if ($uid > 0) {
                $grouped[$uid][] = [
                    'id'                => (int) $row['id'],
                    'parish_id'         => (int) $row['parish_id'],
                    'parish_name'       => (string) ($row['parish_name'] ?? ''),
                    'membership_status' => (string) ($row['membership_status'] ?? 'visitor'),
                ];
            }
        }

        return $grouped;
    }

    private function userBelongsToDiocese(int $userId, int $dioceseId): bool
    {
        $profile = model('ProfileModel')->where('user_id', $userId)->first();
        if (is_array($profile)) {
            $profDiocese = (int) ($profile['diocese_id'] ?? 0);
            if ($profDiocese > 0 && $profDiocese !== $dioceseId) {
                return false;
            }
            $profParish = (int) ($profile['parish_id'] ?? 0);
            if ($profParish > 0) {
                $pRow = $this->db->table('parish')->select('diocese_id')->where('id', $profParish)->get()->getRowArray();
                if (is_array($pRow) && (int) ($pRow['diocese_id'] ?? 0) !== $dioceseId) {
                    return false;
                }
            }
        }

        if ($this->db->tableExists('parish_affiliation')) {
            $today = date('Y-m-d');
            $outsideAff = $this->db->table('parish_affiliation pa')
                ->join('parish p', 'p.id = pa.parish_id', 'inner')
                ->where('pa.linked_user_id', $userId)
                ->where('p.diocese_id !=', $dioceseId)
                ->whereNotIn('pa.membership_status', ['transferred', 'deceased'])
                ->groupStart()->where('pa.end_date', null)->orWhere('pa.end_date >=', $today)->groupEnd();
            if ($this->db->fieldExists('deleted_at', 'parish_affiliation')) {
                $outsideAff->where('pa.deleted_at', null);
            }
            if ($outsideAff->countAllResults() > 0) {
                return false;
            }

            $inDioceseAff = $this->db->table('parish_affiliation pa')
                ->join('parish p', 'p.id = pa.parish_id', 'inner')
                ->where('pa.linked_user_id', $userId)
                ->where('p.diocese_id', $dioceseId);
            if ($this->db->fieldExists('deleted_at', 'parish_affiliation')) {
                $inDioceseAff->where('pa.deleted_at', null);
            }
            if ($inDioceseAff->countAllResults() > 0) {
                return true;
            }
        }

        if (is_array($profile) && (int) ($profile['diocese_id'] ?? 0) === $dioceseId) {
            return true;
        }

        $regTable = $this->resolveRegistrationTable();
        if ($regTable !== null) {
            return $this->db->table($regTable)
                ->where('user_id', $userId)
                ->where('diocese_id', $dioceseId)
                ->whereIn('status', ['pending_profile', 'pending_review'])
                ->countAllResults() > 0;
        }

        return false;
    }

    private function resolveRegistrationTable(): ?string
    {
        foreach (['user_registration_requests', 'user_registration_request'] as $candidate) {
            if ($this->db->tableExists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return array{ok: bool, code: string, message: string, user_id: int, person_id: ?int, affected_parish_ids: list<int>}
     */
    private function fail(string $code, string $message, int $userId): array
    {
        return [
            'ok'                  => false,
            'code'                => $code,
            'message'             => $message,
            'user_id'             => $userId,
            'person_id'           => null,
            'affected_parish_ids' => [],
        ];
    }
}
