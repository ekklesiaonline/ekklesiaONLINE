<?php

namespace Diocese\Controllers;

use App\Controllers\BaseController;
use App\Services\RegistrationApprovalService;

/**
 * Registration request moderation for the dual parish moderation scope.
 *
 * Despite living in the Diocese module, this controller deliberately enforces
 * PARISH-level moderation: the actor must be either an active parishadmin with
 * `registration.moderate` OR a four-axis-verified clergy-in-charge holding a
 * live `registration.moderate` office grant for the resolved operational parish
 * (and never a provinceadmin, who is read-only on parish data). No route may
 * expose it to diocesan or higher scopes.
 *
 * Routed under `members/registrations/*` in Clergy/Config/Routes.php
 * (`permission:registration.moderate` / `member.delete`); the dual-path
 * resolution in `resolveParishModerationScope()` is the authoritative scope gate.
 */
class RegistrationRequests extends BaseController
{
    public function approve(int $requestId)
    {
        $scope = $this->resolveParishModerationScope();
        if ($scope === null) {
            return $this->redirectModeration('error', lang('Diocesan.accessDeniedDiocesanAdmin'));
        }

        // The role is never taken from request input: approval always grants
        // the request's requested_role (member for self-registrations).
        $actorUserId = (int) (auth()->id() ?? 0);
        $restrictToMemberRole = ($scope['via'] ?? '') === 'office';

        $service = new RegistrationApprovalService();
        $error = $service->approve($actorUserId, $requestId, null, $scope, $restrictToMemberRole);

        if ($error !== null) {
            return $this->redirectModeration('error', $error);
        }

        // Rebuild the parish snapshot so the approved member appears immediately.
        $request = model('UserRegistrationRequestModel')->find($requestId);
        $approvedParishId = (int) (
            $request['requested_parish_id']
            ?? $request['parish_id']
            ?? 0
        );

        return $this->redirectModeration('success', lang('Diocesan.registrationApproved'));
    }

    public function bulkAction()
    {
        $scope = $this->resolveParishModerationScope();
        if ($scope === null) {
            return $this->redirectModeration('error', lang('Diocesan.accessDeniedDiocesanAdmin'));
        }

        $requestIds = array_map('intval', (array) ($this->request->getPost('request_ids') ?? []));
        if ($requestIds === []) {
            return $this->redirectModeration('error', lang('Diocesan.noPendingRegistrations'));
        }

        $action = (string) ($this->request->getPost('bulk_action') ?? 'approve');
        $validActions = ['approve', 'dismiss', 'ban', 'delete', 'escalate'];
        if (!in_array($action, $validActions, true)) {
            return $this->redirectModeration('error', lang('Diocesan.invalidBulkAction'));
        }

        $user = auth()->user();
        if ($action === 'delete' && ($user === null || !$user->can('member.delete'))) {
            return $this->redirectModeration('error', lang('App.errorForbidden'));
        }

        $banReason = trim((string) ($this->request->getPost('ban_reason') ?? ''));
        if ($action === 'ban' && $banReason === '') {
            return $this->redirectModeration('error', lang('Diocesan.banReasonRequired'));
        }
        if ($action === 'ban' && mb_strlen($banReason, 'UTF-8') > RegistrationApprovalService::MAX_MODERATION_NOTE_LENGTH) {
            return $this->redirectModeration('error', lang('Diocesan.moderationNoteTooLong', [RegistrationApprovalService::MAX_MODERATION_NOTE_LENGTH]));
        }

        $consultNotes = trim((string) ($this->request->getPost('escalate_notes') ?? ''));
        if ($action === 'escalate' && mb_strlen($consultNotes, 'UTF-8') > RegistrationApprovalService::MAX_MODERATION_NOTE_LENGTH) {
            return $this->redirectModeration('error', lang('Diocesan.moderationNoteTooLong', [RegistrationApprovalService::MAX_MODERATION_NOTE_LENGTH]));
        }
        $restrictToMemberRole = ($scope['via'] ?? '') === 'office';

        $actorUserId = (int) (auth()->id() ?? 0);
        $service = new RegistrationApprovalService();

        $successCount = 0;
        $consultedRequestIds = [];
        $firstError = null;
        foreach ($requestIds as $requestId) {
            $error = match ($action) {
                'approve' => $service->approve($actorUserId, $requestId, null, $scope, $restrictToMemberRole),
                'dismiss' => $service->dismiss($actorUserId, $requestId, $scope),
                'ban' => $service->ban($actorUserId, $requestId, $scope, $banReason),
                'delete' => $service->delete($actorUserId, $requestId, $scope),
                'escalate' => $service->escalate($actorUserId, $requestId, $scope, $consultNotes !== '' ? $consultNotes : null),
            };

            if ($error === null) {
                $successCount++;
                if ($action === 'escalate') {
                    $consultedRequestIds[] = $requestId;
                }
            } elseif ($firstError === null) {
                $firstError = $error;
            }
        }

        $consultDelivered = 0;
        if ($action === 'escalate' && $consultedRequestIds !== []) {
            try {
                $requesterNames = $this->resolveRequesterDisplayNames($consultedRequestIds);
                $consultDelivered = $this->registrationNotificationService()->notifyDiocesanConsultation(
                    (int) $scope['parish_id'],
                    $requesterNames,
                    $consultNotes,
                    $actorUserId
                );
            } catch (\Throwable $e) {
                log_message('warning', 'Bulk diocesan consultation notification failed: {error}', ['error' => $e->getMessage()]);
            }
        }

        $total = count($requestIds);

        if ($action === 'escalate' && $successCount > 0 && $consultDelivered < 1) {
            if ($successCount === $total) {
                return $this->redirectModeration('warning', lang('Diocesan.bulkConsultationNotDelivered', [$successCount]));
            }

            return $this->redirectModeration('warning', lang('Diocesan.bulkConsultationPartialNotDelivered', [$successCount, $total]));
        }

        $successKey = match ($action) {
            'approve' => 'Diocesan.bulkApprovedSuccess',
            'dismiss' => 'Diocesan.bulkDismissedSuccess',
            'ban' => 'Diocesan.bulkBannedSuccess',
            'delete' => 'Diocesan.bulkDeletedSuccess',
            'escalate' => 'Diocesan.bulkEscalatedSuccess',
        };
        $partialKey = match ($action) {
            'approve' => 'Diocesan.bulkApprovedPartial',
            'dismiss' => 'Diocesan.bulkDismissedPartial',
            'ban' => 'Diocesan.bulkBannedPartial',
            'delete' => 'Diocesan.bulkDeletedPartial',
            'escalate' => 'Diocesan.bulkEscalatedPartial',
        };

        if ($successCount === $total) {
            return $this->redirectModeration('success', lang($successKey, [$successCount]));
        }

        if ($successCount > 0) {
            return $this->redirectModeration('warning', lang($partialKey, [$successCount, $total - $successCount]));
        }

        return $this->redirectModeration('error', $firstError ?? lang('Diocesan.bulkActionFailed'));
    }

    public function escalate(int $requestId)
    {
        $scope = $this->resolveParishModerationScope();
        if ($scope === null) {
            return $this->redirectModeration('error', lang('Diocesan.accessDeniedDiocesanAdmin'));
        }

        $actorUserId = (int) (auth()->id() ?? 0);
        $notes = trim((string) ($this->request->getPost('escalate_notes') ?? ''));
        $service = new RegistrationApprovalService();
        $error = $service->escalate($actorUserId, $requestId, $scope, $notes !== '' ? $notes : null);

        if ($error !== null) {
            return $this->redirectModeration('error', $error);
        }

        $delivered = 0;
        try {
            $reqRow = model('UserRegistrationRequestModel')->find($requestId);
            $targetUserId = (int) ($reqRow['user_id'] ?? 0);
            $requesterNames = $this->resolveRequesterDisplayNames([$requestId]);
            $delivered = $this->registrationNotificationService()->notifyDiocesanConsultation(
                (int) $scope['parish_id'],
                $requesterNames,
                $notes,
                $actorUserId,
                $targetUserId > 0 ? $targetUserId : null
            );
        } catch (\Throwable $e) {
            log_message('warning', 'Diocesan consultation notification failed: {error}', ['error' => $e->getMessage()]);
        }

        if ($delivered < 1) {
            return $this->redirectModeration('warning', lang('Diocesan.registrationConsultationNotDelivered'));
        }

        return $this->redirectModeration('success', lang('Diocesan.registrationConsultationSent'));
    }

    public function dismiss(int $requestId)
    {
        $scope = $this->resolveParishModerationScope();
        if ($scope === null) {
            return $this->redirectModeration('error', lang('Diocesan.accessDeniedDiocesanAdmin'));
        }

        $actorUserId = (int) (auth()->id() ?? 0);
        $service = new RegistrationApprovalService();
        $error = $service->dismiss($actorUserId, $requestId, $scope);

        if ($error !== null) {
            return $this->redirectModeration('error', $error);
        }

        return $this->redirectModeration('success', lang('Diocesan.registrationUpdated'));
    }

    public function ban(int $requestId)
    {
        $scope = $this->resolveParishModerationScope();
        if ($scope === null) {
            return $this->redirectModeration('error', lang('Diocesan.accessDeniedDiocesanAdmin'));
        }

        $actorUserId = (int) (auth()->id() ?? 0);
        $banReason = trim((string) ($this->request->getPost('ban_reason') ?? ''));
        $service = new RegistrationApprovalService();
        $error = $service->ban($actorUserId, $requestId, $scope, $banReason);

        if ($error !== null) {
            return $this->redirectModeration('error', $error);
        }

        return $this->redirectModeration('success', lang('Diocesan.registrationUpdated'));
    }

    public function delete(int $requestId)
    {
        $scope = $this->resolveParishModerationScope();
        if ($scope === null) {
            return $this->redirectModeration('error', lang('Diocesan.accessDeniedDiocesanAdmin'));
        }

        $actorUserId = (int) (auth()->id() ?? 0);
        $service = new RegistrationApprovalService();
        $error = $service->delete($actorUserId, $requestId, $scope);

        if ($error !== null) {
            return $this->redirectModeration('error', $error);
        }

        return $this->redirectModeration('success', lang('Diocesan.registrationDeleted'));
    }

    private function redirectModeration(string $type, string $message): \CodeIgniter\HTTP\RedirectResponse
    {
        $fallback = '/people#pendingRegistrationsCard';
        $previous = previous_url();
        $isRoot = ($previous === site_url('/') || $previous === base_url() || $previous === rtrim(base_url(), '/'));
        if ($previous !== null && $previous !== '' && !$isRoot && !str_contains($previous, '/diocese/dashboard')) {
            return redirect()->back()->with($type, $message);
        }

        return redirect()->to($fallback)->with($type, $message);
    }

    /**
     * Resolve display names for one or more registration requests (for consultation emails).
     *
     * @param list<int> $requestIds
     * @return list<string>
     */
    private function resolveRequesterDisplayNames(array $requestIds): array
    {
        $requestIds = array_values(array_unique(array_filter(array_map('intval', $requestIds), static fn (int $id): bool => $id > 0)));
        if ($requestIds === []) {
            return [];
        }

        $rows = model('UserRegistrationRequestModel')->whereIn('id', $requestIds)->findAll();
        $userIds = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) ($r['user_id'] ?? 0), $rows))));
        if ($userIds === []) {
            return [];
        }

        $profiles = model('ProfileModel')->whereIn('user_id', $userIds)->findAll();
        $namesByUser = [];
        foreach ($profiles as $profile) {
            $name = trim((string) ($profile['first_name'] ?? '') . ' ' . (string) ($profile['last_name'] ?? ''));
            if ($name !== '') {
                $namesByUser[(int) $profile['user_id']] = $name;
            }
        }

        $names = [];
        foreach ($rows as $row) {
            $uid = (int) ($row['user_id'] ?? 0);
            $names[] = $namesByUser[$uid] ?? lang('Auth.registrationPendingNoName');
        }

        return $names;
    }

    protected function registrationNotificationService(): \App\Services\RegistrationNotificationService
    {
        return new \App\Services\RegistrationNotificationService();
    }

    private function resolveParishModerationScope(): ?array
    {
        $parishId = (int) ($this->getOperationalParishId() ?? 0);
        if ($parishId <= 0) {
            return null;
        }

        $via = $this->resolveRegistrationModerationPath($parishId);
        if ($via === null) {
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
            'via' => $via,
        ];
    }
}
