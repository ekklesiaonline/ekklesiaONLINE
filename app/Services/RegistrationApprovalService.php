<?php

namespace App\Services;

use App\Controllers\AdminHierarchyGuard;
use CodeIgniter\Database\BaseConnection;
use Config\AuthGroups;

/**
 * Centralised, hierarchy-aware registration approval/dismiss/ban/delete actions.
 *
 * This service is used both by the diocesan/parish moderation UI and by the
 * member-portal onboarding flow. It enforces that a lower-tier admin cannot
 * approve, dismiss, ban, or delete a request belonging to a higher-tier admin,
 * and that existing higher-tier Shield groups are never stripped when a lower
 * role is assigned.
 */
class RegistrationApprovalService
{
    use AdminHierarchyGuard;

    public const MAX_MODERATION_NOTE_LENGTH = 1000;

    private const TOP_TIER_GROUPS = [
        AuthGroups::SYSTEM_ADMIN,
        AuthGroups::PROVINCE_ADMIN,
        AuthGroups::DIOCESE_ADMIN,
    ];

    private const PARISH_SCOPED_ROLES = [
        'member',
        'clergy',
        'parishadmin',
        'finance',
        'vestry_secretary',
        'volunteer_coordinator',
        'followup_coordinator',
        'worship_coordinator',
        'worship_volunteer',
    ];

    private const ALLOWED_ROLES = [
        'member',
        'clergy',
        'parishadmin',
        'finance',
        'vestry_secretary',
        'volunteer_coordinator',
        'followup_coordinator',
        'worship_coordinator',
        'worship_volunteer',
    ];

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    /**
     * Approve a single registration request.
     *
     * @return string|null Error string, or null on success.
     */
    public function approve(
        int $actorUserId,
        int $requestId,
        ?string $role = null,
        ?array $actorScope = null,
        bool $restrictToMemberRole = false
    ): ?string {
        $request = $this->getRequest($requestId);
        if ($request === null || $request['status'] !== 'pending_review') {
            return lang('Diocesan.registrationRequestMissingOrReviewed');
        }

        if ((int) ($request['user_id'] ?? 0) === $actorUserId && ! $this->isTopTierAdmin($actorUserId)) {
            return lang('Diocesan.registrationSelfApprovalDenied');
        }

        if ($actorScope !== null && !$this->requestInParishScope($request, $actorScope)) {
            return lang('Diocesan.requestOutsideDioceseScope');
        }

        $scope = $actorScope ?? $this->resolveParishScope($request);
        if ($scope === null) {
            return lang('Diocesan.requestOutsideDioceseScope');
        }

        if ($code = $this->guardTargetUserMutation((int) $request['user_id'], false, $actorUserId)) {
            return $this->hierarchyGuardMessage($code);
        }

        return $this->performApprove($actorUserId, $request, $role, $scope, $restrictToMemberRole);
    }

    /**
     * Auto-approve a request for a top-tier admin that is approving their own parish join.
     *
     * @return string|null Error string, or null on success.
     */
    public function autoApproveForElevatedAdmin(int $userId, int $requestId, ?string $role = null): ?string
    {
        if (!$this->isTopTierAdmin($userId)) {
            return lang('Diocesan.accessDeniedDiocesanAdmin');
        }

        // Self-approval only: the elevated admin may auto-approve their own
        // parish-join request, never another user's request.
        $request = $this->getRequest($requestId);
        if ($request === null || (int) $request['user_id'] !== $userId) {
            return lang('Diocesan.registrationRequestMissingOrReviewed');
        }

        return $this->approve($userId, $requestId, $role, null);
    }

    /**
     * Dismiss a registration request.
     *
     * @return string|null Error string, or null on success.
     */
    public function dismiss(int $actorUserId, int $requestId, ?array $actorScope = null): ?string
    {
        // Dismissed accounts are deactivated like banned ones: the gate
        // already locks them out, and disabling the account keeps
        // users.active consistent with the terminal status.
        return $this->markReviewed($actorUserId, $requestId, 'dismissed', true, $actorScope);
    }

    /**
     * Ban a registration request.
     *
     * @return string|null Error string, or null on success.
     */
    public function ban(int $actorUserId, int $requestId, ?array $actorScope = null, string $reason = ''): ?string
    {
        $reason = trim($reason);
        if ($reason === '') {
            return lang('Diocesan.banReasonRequired');
        }
        if (mb_strlen($reason, 'UTF-8') > self::MAX_MODERATION_NOTE_LENGTH) {
            return lang('Diocesan.moderationNoteTooLong', [self::MAX_MODERATION_NOTE_LENGTH]);
        }

        return $this->markReviewed($actorUserId, $requestId, 'banned', true, $actorScope, $reason);
    }

    /**
     * Delete a registration request and the underlying user account.
     *
     * @return string|null Error string, or null on success.
     */
    public function delete(int $actorUserId, int $requestId, ?array $actorScope = null): ?string
    {
        $request = $this->getRequest($requestId);
        if ($request === null) {
            return lang('Diocesan.registrationRequestNotFound');
        }

        // Deletion is limited to un-onboarded requests: deleting an approved
        // (or otherwise terminal) request would destroy a live member account
        // outside the member-lifecycle removal path.
        if (!in_array($request['status'], ['pending_profile', 'pending_review'], true)) {
            return lang('Diocesan.registrationRequestMissingOrReviewed');
        }

        if ($actorScope !== null && !$this->requestInParishScope($request, $actorScope)) {
            return lang('Diocesan.requestOutsideDioceseScope');
        }

        $userId = (int) $request['user_id'];

        if ($code = $this->guardTargetUserMutation($userId, true, $actorUserId)) {
            return $this->hierarchyGuardMessage($code);
        }

        $parishId = $this->resolveAuditParishId($userId, (int) ($request['requested_parish_id'] ?? 0));

        $this->db->transStart();

        $this->logModerationAudit(
            $parishId,
            $actorUserId,
            $userId,
            'registration_deleted',
            $request['requested_role'] ?? null,
            'Deleted registration request and user account during parish moderation.'
            . $this->moderationPathSuffix($actorScope['via'] ?? null, $actorUserId, (int) ($parishId ?? 0))
        );

        model('ProfileModel')->where('user_id', $userId)->delete();
        model('UserRegistrationRequestModel')->delete($requestId);
        $this->db->table('users')->where('id', $userId)->delete();

        // Remove user_person links and clean up any orphaned canonical persons.
        (new \App\Services\PersonCleanupService($this->db))->cleanupForUser($userId);

        $this->db->transComplete();

        return $this->db->transStatus() ? null : lang('Diocesan.registrationDeleteFailed');
    }

    /**
     * Reconcile open registration requests when a diocesan/system operator
     * converts an existing registrant into a parishadmin or clergy account.
     *
     * @return string|null Error string, or null on success.
     */
    public function completePendingForDiocesanConversion(
        int $actorUserId,
        int $targetUserId,
        int $dioceseId,
        ?int $parishId,
        string $assignedRole
    ): ?string {
        if ($actorUserId <= 0 || $targetUserId <= 0 || $dioceseId <= 0) {
            return lang('Diocesan.registrationUpdateFailed');
        }

        if ($code = $this->guardTargetUserMutation($targetUserId, false, $actorUserId)) {
            return $this->hierarchyGuardMessage($code);
        }

        $requestModel = model('UserRegistrationRequestModel');
        $openRequests = $requestModel
            ->where('user_id', $targetUserId)
            ->whereIn('status', ['pending_profile', 'pending_review'])
            ->orderBy('id', 'DESC')
            ->findAll();

        if ($openRequests === []) {
            return null;
        }

        $parishModel = model('ParishModel');
        $resolvedParishIds = [];
        foreach ($openRequests as $req) {
            $reqParishId = (int) ($req['requested_parish_id'] ?? $req['parish_id'] ?? 0);
            $reqDioceseId = (int) ($req['diocese_id'] ?? 0);
            if ($reqDioceseId <= 0 && $reqParishId > 0) {
                $pRow = $parishModel->findWithHierarchy($reqParishId);
                $reqDioceseId = (int) ($pRow['diocese_id'] ?? 0);
            }

            if ($reqDioceseId !== $dioceseId) {
                return lang('Diocesan.requestOutsideDioceseScope');
            }

            if ($parishId !== null && $parishId > 0 && $reqParishId > 0 && $reqParishId !== $parishId) {
                return lang('Diocesan.requestOutsideDioceseScope');
            }

            $resolvedParishIds[(int) $req['id']] = $reqParishId > 0 ? $reqParishId : ($parishId ?: null);
        }

        $now = date('Y-m-d H:i:s');
        $hasRequestedRole = $this->db->fieldExists('requested_role', $requestModel->getTableName());
        $hasProfileCompletedAt = $this->db->fieldExists('profile_completed_at', $requestModel->getTableName());
        foreach ($openRequests as $req) {
            $reqId = (int) $req['id'];
            $update = [
                'status'      => 'approved',
                'reviewed_by' => $actorUserId,
                'reviewed_at' => $now,
                'updated_at'  => $now,
            ];
            if ($hasRequestedRole) {
                $update['requested_role'] = $assignedRole;
            }
            if ($hasProfileCompletedAt && empty($req['profile_completed_at'])) {
                $update['profile_completed_at'] = $now;
            }

            $requestModel->builder()
                ->where('id', $reqId)
                ->whereIn('status', ['pending_profile', 'pending_review'])
                ->update($update);

            $auditParishId = $resolvedParishIds[$reqId] ?? null;
            $this->logModerationAudit(
                $auditParishId,
                $actorUserId,
                $targetUserId,
                'registration_approved',
                $assignedRole,
                'Approved registration request via diocesan operator conversion.'
                . $this->moderationPathSuffix('diocese_conversion', $actorUserId, (int) ($auditParishId ?? 0))
            );
        }

        return null;
    }

    /**
     * Determine whether a user belongs to a top-tier admin group.
     */
    public function isTopTierAdmin(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        return $this->db->table('auth_groups_users')
            ->where('user_id', $userId)
            ->whereIn('group', self::TOP_TIER_GROUPS)
            ->countAllResults() > 0;
    }

    private function performApprove(
        int $actorUserId,
        array $request,
        ?string $role,
        array $scope,
        bool $restrictToMemberRole = false
    ): ?string {
        $users = auth()->getProvider();

        $allowedRoles = self::ALLOWED_ROLES;
        if ($role === null || $role === '') {
            $role = (string) ($request['requested_role'] ?? 'member');
        }
        if (!in_array($role, $allowedRoles, true)) {
            return lang('Diocesan.invalidRoleSelected');
        }
        if ($restrictToMemberRole && $role !== 'member') {
            return lang('Diocesan.invalidRoleSelected');
        }

        $parishId = (int) (($request['requested_parish_id'] ?? 0) ?: $scope['parish_id']);

        if (!in_array($role, self::PARISH_SCOPED_ROLES, true)) {
            $parishId = 0;
        }

        $user = $users->findById((int) $request['user_id']);
        if (!$user) {
            return lang('Diocesan.associatedUserNotFound');
        }

        $profileModel = model('ProfileModel');
        $profile = $profileModel->where('user_id', $user->id)->first();
        if (!$profile) {
            return lang('Diocesan.userProfileNotFound');
        }

        $targetWasTopTierAdmin = $this->isTopTierAdmin((int) $request['user_id']);

        $this->db->transStart();

        // Atomically claim the request inside the transaction so a concurrent
        // moderation action (approve/dismiss/ban/escalate) cannot interleave
        // into an inconsistent state; rollback restores pending_review.
        $reqModel = model('UserRegistrationRequestModel');
        $claimUpdate = [
            'status'      => 'approved',
            'reviewed_by' => $actorUserId,
            'reviewed_at' => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ];
        if ($this->db->fieldExists('requested_role', $reqModel->getTableName())) {
            $claimUpdate['requested_role'] = $role;
        }
        $reqModel->builder()
            ->where('id', (int) $request['id'])
            ->where('status', 'pending_review')
            ->update($claimUpdate);

        if ($this->db->affectedRows() === 0) {
            $this->db->transRollback();
            return lang('Diocesan.registrationRequestMissingOrReviewed');
        }

        $this->setUserGroups($user->id, [$role]);

        // Approval affiliates the person but does not confer canonical
        // membership: the parish promotes visitor -> member once
        // sacramental/standing requirements are verified. The affiliation
        // row (created below) owns membership_status. Elevated admin scope is
        // system-managed, so a personal parish join must not overwrite it.
        $profileUpdate = [
            'parish_id' => $parishId > 0 ? $parishId : null,
        ];
        if (! $targetWasTopTierAdmin) {
            $profileUpdate['province_id'] = (int) $scope['province_id'];
            $profileUpdate['diocese_id'] = (int) $scope['diocese_id'];
        }
        $profileModel->update($profile['id'], $profileUpdate);

        // Sync the canonical person record with the approved profile.
        $personId = (new \App\Services\PersonProfileSyncService())->syncFromProfile((int) $profile['id'])
            ?? ((int) ($profile['person_id'] ?? 0) ?: null);

        // The people directory is affiliation-driven: approval must create
        // the person's canonical parish_affiliation row or they remain
        // invisible to parish people lists. visitor keeps them out
        // of member counts until a parish admin promotes them.
        if ($parishId > 0) {
            (new MemberAffiliationService($this->db))->ensurePrimaryAffiliationForUser(
                (int) $user->id,
                $parishId,
                $personId
            );

            $affiliationCreated = $this->db->table('parish_affiliation')
                ->where('linked_user_id', (int) $user->id)
                ->where('parish_id', $parishId)
                ->where('deleted_at', null)
                ->countAllResults() > 0;

            if (! $affiliationCreated) {
                $this->db->transRollback();
                return lang('Diocesan.registrationApproveFailed');
            }
        }

        $this->logModerationAudit(
            $parishId > 0 ? $parishId : null,
            $actorUserId,
            (int) $request['user_id'],
            'registration_approved',
            $role,
            'Approved registration request for parish onboarding.'
            . $this->moderationPathSuffix($scope['via'] ?? null, $actorUserId, $parishId)
        );

        $this->db->transComplete();

        return $this->db->transStatus() ? null : lang('Diocesan.registrationApproveFailed');
    }

    private function markReviewed(
        int $actorUserId,
        int $requestId,
        string $status,
        bool $deactivateUser,
        ?array $actorScope,
        ?string $reviewNotes = null
    ): ?string {
        $request = $this->getRequest($requestId);
        if ($request === null || !in_array($request['status'], ['pending_profile', 'pending_review'], true)) {
            return lang('Diocesan.registrationRequestMissingOrReviewed');
        }

        if ($actorScope !== null && !$this->requestInParishScope($request, $actorScope)) {
            return lang('Diocesan.requestOutsideDioceseScope');
        }

        if ($code = $this->guardTargetUserMutation((int) $request['user_id'], $deactivateUser, $actorUserId)) {
            return $this->hierarchyGuardMessage($code);
        }

        $parishId = $this->resolveAuditParishId((int) $request['user_id'], (int) ($request['requested_parish_id'] ?? 0));

        $this->db->transStart();

        $updatePayload = [
            'status' => $status,
            'reviewed_by' => $actorUserId,
            'reviewed_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        if ($reviewNotes !== null) {
            $updatePayload['review_notes'] = mb_substr($reviewNotes, 0, 1000);
        }

        // Atomically claim the request so a concurrent moderation action
        // (approve/dismiss/ban) cannot interleave into an inconsistent state.
        model('UserRegistrationRequestModel')->builder()
            ->where('id', (int) $request['id'])
            ->whereIn('status', ['pending_profile', 'pending_review'])
            ->update($updatePayload);

        if ($this->db->affectedRows() === 0) {
            $this->db->transRollback();
            return lang('Diocesan.registrationRequestMissingOrReviewed');
        }

        $pathSuffix = $this->moderationPathSuffix($actorScope['via'] ?? null, $actorUserId, (int) ($parishId ?? 0));

        $this->logModerationAudit(
            $parishId,
            $actorUserId,
            (int) $request['user_id'],
            $status === 'banned' ? 'registration_banned' : 'registration_dismissed',
            $request['requested_role'] ?? null,
            ($status === 'banned'
                ? 'Banned registration request during parish moderation.'
                : 'Dismissed registration request during parish moderation.')
            . $pathSuffix
        );

        if ($deactivateUser) {
            $this->db->table('users')
                ->where('id', (int) $request['user_id'])
                ->update(['active' => 0]);

            // Security: banned/dismissed accounts lose all trusted devices
            // and tracked sessions immediately. Best-effort: never let a
            // missing table break moderation actions.
            try {
                (new \App\Services\TrustedDeviceService())->revokeAll((int) $request['user_id'], null, $actorUserId);
                model('UserSessionModel')->removeAllForUser((int) $request['user_id']);
            } catch (\Throwable $e) {
                log_message('warning', 'Post-ban session/trust cleanup failed: {error}', ['error' => $e->getMessage()]);
            }
        }

        $this->db->transComplete();

        return $this->db->transStatus() ? null : lang('Diocesan.registrationUpdateFailed');
    }

    private function getRequest(int $requestId): ?array
    {
        $requestModel = model('UserRegistrationRequestModel');

        return $requestModel->find($requestId) ?: null;
    }

    private function resolveParishScope(array $request): ?array
    {
        $parishId = (int) ($request['requested_parish_id'] ?? $request['parish_id'] ?? 0);

        return $this->resolveParishScopeById($parishId);
    }

    private function resolveParishScopeById(int $parishId): ?array
    {
        if ($parishId <= 0) {
            return null;
        }

        $parish = model('ParishModel')->findWithHierarchy($parishId);
        if (!$parish || empty($parish['diocese_id']) || empty($parish['province_id'])) {
            return null;
        }

        return [
            'parish_id' => $parishId,
            'diocese_id' => (int) $parish['diocese_id'],
            'province_id' => (int) $parish['province_id'],
        ];
    }

    private function resolveAuditParishId(int $userId, int $requestedParishId = 0): ?int
    {
        if ($requestedParishId > 0) {
            return $requestedParishId;
        }

        $profile = model('ProfileModel')->where('user_id', $userId)->first();
        if (!empty($profile['parish_id'])) {
            return (int) $profile['parish_id'];
        }

        return null;
    }

    private function requestInParishScope(array $request, array $scope): bool
    {
        // Parish-scoped actors may only act on requests that named their
        // parish; a parish-less diocesan request never enters a parish queue.
        $requestParishId = (int) ($request['requested_parish_id'] ?? $request['parish_id'] ?? 0);

        return $requestParishId > 0 && $requestParishId === (int) $scope['parish_id'];
    }

    private function setUserGroups(int $userId, array $newGroups): void
    {
        $existing = $this->db->table('auth_groups_users')
            ->where('user_id', $userId)
            ->get()
            ->getResultArray();

        $groups = [];
        foreach ($existing as $row) {
            $groups[] = (string) $row['group'];
        }

        foreach ($newGroups as $group) {
            $groups[] = (string) $group;
        }

        $groups = array_values(array_unique($groups));

        $this->db->table('auth_groups_users')->where('user_id', $userId)->delete();

        foreach ($groups as $group) {
            $this->db->table('auth_groups_users')->insert([
                'user_id' => $userId,
                'group' => $group,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }
    }

    /**
     * Request diocesan consultation for a pending registration request.
     *
     * The request remains in `pending_review` inside the parish queue;
     * freeform consultation notes are stored on `review_notes` and kept out
     * of `parish_role_audit_log.details`.
     *
     * @return string|null Error string, or null on success.
     */
    public function escalate(int $actorUserId, int $requestId, ?array $actorScope = null, ?string $notes = null): ?string
    {
        $trimmedNotes = $notes !== null ? trim($notes) : '';
        if ($trimmedNotes !== '' && mb_strlen($trimmedNotes, 'UTF-8') > self::MAX_MODERATION_NOTE_LENGTH) {
            return lang('Diocesan.moderationNoteTooLong', [self::MAX_MODERATION_NOTE_LENGTH]);
        }

        $request = $this->getRequest($requestId);
        if ($request === null || $request['status'] !== 'pending_review') {
            return lang('Diocesan.registrationRequestMissingOrReviewed');
        }

        if ((int) ($request['user_id'] ?? 0) === $actorUserId && ! $this->isTopTierAdmin($actorUserId)) {
            return lang('Diocesan.registrationSelfApprovalDenied');
        }

        if ($actorScope !== null && !$this->requestInParishScope($request, $actorScope)) {
            return lang('Diocesan.requestOutsideDioceseScope');
        }

        // A requester who already holds a top-tier admin role (e.g. a diocese
        // admin who also submitted a personal parish-join request) must never
        // be left stuck in "pending_review" limbo by an escalation — auto-approve
        // instead, the same way completeSubmit()/joinParishSubmit() do. The
        // shortcut is self-approval only: a parish admin may never mutate a
        // higher-tier account.
        if (
            $this->isTopTierAdmin((int) $request['user_id'])
            && (int) $request['user_id'] === $actorUserId
        ) {
            $scope = $actorScope ?? $this->resolveParishScope($request);
            if ($scope !== null) {
                return $this->performApprove($actorUserId, $request, null, $scope);
            }
        }

        if ($code = $this->guardTargetUserMutation((int) $request['user_id'], false, $actorUserId)) {
            return $this->hierarchyGuardMessage($code);
        }

        $parishId = $this->resolveAuditParishId((int) $request['user_id'], (int) ($request['requested_parish_id'] ?? 0));

        $this->db->transStart();

        $this->logModerationAudit(
            $parishId,
            $actorUserId,
            (int) $request['user_id'],
            'registration_consultation_requested',
            $request['requested_role'] ?? null,
            // Freeform moderator notes stay on the request row, out of the
            // audit log (audit details must not carry freeform text).
            'Requested diocesan consultation for pending registration.'
            . $this->moderationPathSuffix($actorScope['via'] ?? null, $actorUserId, (int) ($parishId ?? 0))
        );

        model('UserRegistrationRequestModel')->builder()
            ->where('id', (int) $request['id'])
            ->where('status', 'pending_review')
            ->update([
                'reviewed_by' => $actorUserId,
                'reviewed_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
                'review_notes' => $trimmedNotes !== '' ? mb_substr($trimmedNotes, 0, 1000) : lang('Diocesan.escalatedToHigherAdmin'),
            ]);

        if ($this->db->affectedRows() === 0) {
            $this->db->transRollback();
            return lang('Diocesan.registrationRequestMissingOrReviewed');
        }

        $this->db->transComplete();

        return $this->db->transStatus() ? null : lang('Diocesan.registrationUpdateFailed');
    }

    /**
     * Fixed-vocabulary audit suffix recording HOW the actor was authorized:
     * the parishadmin path or a verified clergy office grant (with the backing
     * position id for canonical accountability). No freeform content.
     */
    private function moderationPathSuffix(mixed $via, int $actorUserId, int $parishId): string
    {
        if ($via === 'admin') {
            return ' actor_path=admin';
        }

        if ($via === 'diocese_conversion') {
            return ' actor_path=diocese_conversion';
        }

        if ($via !== 'office' || $actorUserId <= 0 || $parishId <= 0) {
            return '';
        }

        $suffix = ' actor_path=office';

        try {
            $now = date('Y-m-d H:i:s');
            $grant = $this->db->table('clergy_access_grant')
                ->select('source_position_id')
                ->where('user_id', $actorUserId)
                ->where('permission', 'registration.moderate')
                ->where('grant_type', 'office')
                ->where('scope_type', 'parish')
                ->where('scope_id', $parishId)
                ->where('revoked_at', null)
                ->where('starts_at <=', $now)
                ->groupStart()->where('ends_at', null)->orWhere('ends_at >=', $now)->groupEnd()
                ->orderBy('id', 'DESC')
                ->get(1)
                ->getRowArray();

            $positionId = (int) ($grant['source_position_id'] ?? 0);
            if ($positionId > 0) {
                $suffix .= ' source_position_id=' . $positionId;
            }
        } catch (\Throwable $e) {
            // Provenance enrichment is best-effort; never break moderation.
        }

        return $suffix;
    }

    private function logModerationAudit(?int $parishId, int $actorUserId, int $targetUserId, string $action, ?string $role, string $details): void
    {
        if ($actorUserId <= 0 || $targetUserId <= 0 || ! $this->db->tableExists('parish_role_audit_log')) {
            return;
        }

        try {
            model('ParishRoleAuditModel')->insert([
                'parish_id' => $parishId,
                'actor_user_id' => $actorUserId,
                'target_user_id' => $targetUserId,
                'action' => $action,
                'role' => $role,
                'details' => $details,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            log_message('warning', 'Failed to write moderation audit log: {message}', ['message' => $e->getMessage()]);
        }
    }
}
