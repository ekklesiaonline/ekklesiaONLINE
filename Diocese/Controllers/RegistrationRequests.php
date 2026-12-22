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

        return $this->redirectModeration('success', lang('Diocesan.registrationApproved'), (int) $scope['parish_id']);
    }

    public function bulkAction()
    {
        $scope = $this->resolveParishModerationScope();
        if ($scope === null) {
            return $this->redirectModeration('error', lang('Diocesan.accessDeniedDiocesanAdmin'));
        }

        $rawRequestIds = $this->request->getPost('request_ids');
        if (!is_array($rawRequestIds) || $rawRequestIds === []) {
            return $this->redirectModeration('error', lang('Diocesan.noPendingRegistrations'));
        }

        $normalizedIds = array_map(
            static fn ($id): mixed => is_int($id) ? (string) $id : (is_string($id) ? trim($id) : $id),
            $rawRequestIds
        );

        $rawAction = $this->request->getPost('bulk_action');
        if ($rawAction === null || $rawAction === '') {
            $normalizedAction = 'approve';
        } else {
            $normalizedAction = is_string($rawAction) ? trim($rawAction) : $rawAction;
        }

        $rawBanReason = $this->normalizePostText('ban_reason');
        $rawConsultNotes = $this->normalizePostText('escalate_notes');
        $rawModParish = $this->request->getPost('moderation_parish_id');
        $normalizedModParish = is_int($rawModParish) ? (string) $rawModParish : (is_string($rawModParish) ? trim($rawModParish) : $rawModParish);
        $maxLen = RegistrationApprovalService::MAX_MODERATION_NOTE_LENGTH;
        $tooLongMsg = lang('Diocesan.moderationNoteTooLong', [$maxLen]);

        $payload = [
            'request_ids'          => $normalizedIds,
            'bulk_action'          => $normalizedAction,
            'ban_reason'           => $rawBanReason,
            'escalate_notes'       => $rawConsultNotes,
            'moderation_parish_id' => $normalizedModParish,
        ];
        $rules = [
            'request_ids.*'        => 'required|string|is_natural_no_zero',
            'bulk_action'          => 'required|string|in_list[approve,dismiss,ban,delete,escalate]',
            'ban_reason'           => ($normalizedAction === 'ban' ? 'required' : 'permit_empty') . "|string|max_length[{$maxLen}]",
            'escalate_notes'       => "permit_empty|string|max_length[{$maxLen}]",
            'moderation_parish_id' => 'permit_empty|string|is_natural_no_zero',
        ];
        $messages = [
            'request_ids.*' => [
                'required'           => lang('Diocesan.noPendingRegistrations'),
                'string'             => lang('Diocesan.noPendingRegistrations'),
                'is_natural_no_zero' => lang('Diocesan.noPendingRegistrations'),
            ],
            'bulk_action' => [
                'required' => lang('Diocesan.invalidBulkAction'),
                'string'   => lang('Diocesan.invalidBulkAction'),
                'in_list'  => lang('Diocesan.invalidBulkAction'),
            ],
            'ban_reason' => [
                'required'   => lang('Diocesan.banReasonRequired'),
                'string'     => lang('Diocesan.banReasonRequired'),
                'max_length' => $tooLongMsg,
            ],
            'escalate_notes' => [
                'string'     => $tooLongMsg,
                'max_length' => $tooLongMsg,
            ],
            'moderation_parish_id' => [
                'string'             => lang('Diocesan.accessDeniedDiocesanAdmin'),
                'is_natural_no_zero' => lang('Diocesan.accessDeniedDiocesanAdmin'),
            ],
        ];

        service('validation')->reset();
        if (!$this->validateData($payload, $rules, $messages)) {
            $errors = $this->validator->getErrors();
            $firstError = reset($errors);
            return $this->redirectModeration('error', is_string($firstError) && $firstError !== '' ? $firstError : lang('Diocesan.bulkActionFailed'));
        }

        /** @var 'approve'|'dismiss'|'ban'|'delete'|'escalate' $action */
        $action = $normalizedAction;
        $user = auth()->user();
        if ($action === 'delete' && (($scope['via'] ?? '') !== 'admin' || $user === null || !$user->can('member.delete'))) {
            return $this->redirectModeration('error', lang('App.errorForbidden'), (int) $scope['parish_id']);
        }

        /** @var list<int> $requestIds */
        $requestIds = array_map('intval', $normalizedIds);
        $banReason = (string) ($rawBanReason ?? '');
        $consultNotes = (string) ($rawConsultNotes ?? '');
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
                $notificationService = $this->registrationNotificationService();
                $consultDelivered = $notificationService->notifyDiocesanConsultation(
                    (int) $scope['parish_id'],
                    $requesterNames,
                    $consultNotes,
                    $actorUserId
                );

                // Delivery evidence per consulted request: the single-request
                // endpoint audits inside the service, so the bulk path mirrors
                // that granularity here (one row per target user).
                if ($consultDelivered > 0) {
                    foreach ($this->resolveRequestUserIds($consultedRequestIds) as $targetUserId) {
                        $notificationService->logAudit(
                            (int) $scope['parish_id'],
                            $actorUserId,
                            $targetUserId,
                            'registration_consultation_notification_sent',
                            'Diocesan consultation email dispatched to ' . $consultDelivered . ' recipient(s).'
                        );
                    }
                }
            } catch (\Throwable $e) {
                log_message('warning', 'Bulk diocesan consultation notification failed: {error}', ['error' => $e->getMessage()]);
            }
        }

        $total = count($requestIds);

        if ($action === 'escalate' && $successCount > 0 && $consultDelivered < 1) {
            if ($successCount === $total) {
                return $this->redirectModeration('warning', lang('Diocesan.bulkConsultationNotDelivered', [$successCount]), (int) $scope['parish_id']);
            }

            return $this->redirectModeration('warning', lang('Diocesan.bulkConsultationPartialNotDelivered', [$successCount, $total]), (int) $scope['parish_id']);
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
            return $this->redirectModeration('success', lang($successKey, [$successCount]), (int) $scope['parish_id']);
        }

        if ($successCount > 0) {
            return $this->redirectModeration('warning', lang($partialKey, [$successCount, $total - $successCount]), (int) $scope['parish_id']);
        }

        return $this->redirectModeration('error', $firstError ?? lang('Diocesan.bulkActionFailed'), (int) $scope['parish_id']);
    }

    public function escalate(int $requestId)
    {
        $scope = $this->resolveParishModerationScope();
        if ($scope === null) {
            return $this->redirectModeration('error', lang('Diocesan.accessDeniedDiocesanAdmin'));
        }

        $actorUserId = (int) (auth()->id() ?? 0);
        $rawNotes = $this->normalizePostText('escalate_notes');
        $maxLen = RegistrationApprovalService::MAX_MODERATION_NOTE_LENGTH;
        $tooLongMsg = lang('Diocesan.moderationNoteTooLong', [$maxLen]);

        service('validation')->reset();
        if (!$this->validateData(
            ['escalate_notes' => $rawNotes],
            ['escalate_notes' => "permit_empty|string|max_length[{$maxLen}]"],
            ['escalate_notes' => ['string' => $tooLongMsg, 'max_length' => $tooLongMsg]]
        )) {
            $errors = $this->validator->getErrors();
            $firstError = reset($errors);
            return $this->redirectModeration('error', is_string($firstError) && $firstError !== '' ? $firstError : $tooLongMsg);
        }

        $notes = (string) ($rawNotes ?? '');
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
            return $this->redirectModeration('warning', lang('Diocesan.registrationConsultationNotDelivered'), (int) $scope['parish_id']);
        }

        return $this->redirectModeration('success', lang('Diocesan.registrationConsultationSent'), (int) $scope['parish_id']);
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

        return $this->redirectModeration('success', lang('Diocesan.registrationUpdated'), (int) $scope['parish_id']);
    }

    public function ban(int $requestId)
    {
        $scope = $this->resolveParishModerationScope();
        if ($scope === null) {
            return $this->redirectModeration('error', lang('Diocesan.accessDeniedDiocesanAdmin'));
        }

        $actorUserId = (int) (auth()->id() ?? 0);
        $rawReason = $this->normalizePostText('ban_reason');
        $maxLen = RegistrationApprovalService::MAX_MODERATION_NOTE_LENGTH;
        $tooLongMsg = lang('Diocesan.moderationNoteTooLong', [$maxLen]);

        service('validation')->reset();
        if (!$this->validateData(
            ['ban_reason' => $rawReason],
            ['ban_reason' => "required|string|max_length[{$maxLen}]"],
            ['ban_reason' => [
                'required'   => lang('Diocesan.banReasonRequired'),
                'string'     => lang('Diocesan.banReasonRequired'),
                'max_length' => $tooLongMsg,
            ]]
        )) {
            $errors = $this->validator->getErrors();
            $firstError = reset($errors);
            return $this->redirectModeration('error', is_string($firstError) && $firstError !== '' ? $firstError : lang('Diocesan.banReasonRequired'));
        }

        $banReason = (string) $rawReason;
        $service = new RegistrationApprovalService();
        $error = $service->ban($actorUserId, $requestId, $scope, $banReason);

        if ($error !== null) {
            return $this->redirectModeration('error', $error);
        }

        return $this->redirectModeration('success', lang('Diocesan.registrationUpdated'), (int) $scope['parish_id']);
    }

    public function delete(int $requestId)
    {
        $scope = $this->resolveParishModerationScope();
        if ($scope === null) {
            return $this->redirectModeration('error', lang('Diocesan.accessDeniedDiocesanAdmin'));
        }

        $user = auth()->user();
        if (($scope['via'] ?? '') !== 'admin' || $user === null || !$user->can('member.delete')) {
            return $this->redirectModeration('error', lang('App.errorForbidden'), (int) $scope['parish_id']);
        }

        $actorUserId = (int) (auth()->id() ?? 0);
        $service = new RegistrationApprovalService();
        $error = $service->delete($actorUserId, $requestId, $scope);

        if ($error !== null) {
            return $this->redirectModeration('error', $error);
        }

        return $this->redirectModeration('success', lang('Diocesan.registrationDeleted'), (int) $scope['parish_id']);
    }

    private function redirectModeration(string $type, string $message, ?int $moderationParishId = null): \CodeIgniter\HTTP\RedirectResponse
    {
        $operationalParishId = (int) ($this->getOperationalParishId() ?? 0);
        $fallback = ($moderationParishId !== null && $moderationParishId > 0 && $moderationParishId !== $operationalParishId)
            ? '/people?moderation_parish_id=' . $moderationParishId . '#pendingRegistrationsCard'
            : '/people#pendingRegistrationsCard';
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

    /**
     * Resolve the target user ids for a set of registration requests.
     *
     * @param list<int> $requestIds
     * @return list<int>
     */
    private function resolveRequestUserIds(array $requestIds): array
    {
        $requestIds = array_values(array_unique(array_filter(array_map('intval', $requestIds), static fn (int $id): bool => $id > 0)));
        if ($requestIds === []) {
            return [];
        }

        $rows = model('UserRegistrationRequestModel')->whereIn('id', $requestIds)->findAll();
        $userIds = [];
        foreach ($rows as $row) {
            $uid = (int) ($row['user_id'] ?? 0);
            if ($uid > 0) {
                $userIds[] = $uid;
            }
        }

        return array_values(array_unique($userIds));
    }

    protected function registrationNotificationService(): \App\Services\RegistrationNotificationService
    {
        return new \App\Services\RegistrationNotificationService();
    }

    private function normalizePostText(string $field): mixed
    {
        $value = $this->request->getPost($field);

        return is_string($value) ? trim($value) : $value;
    }

    private function resolveParishModerationScope(): ?array
    {
        $rawModParish = $this->request->getPost('moderation_parish_id');
        $normalizedModParish = is_int($rawModParish)
            ? (string) $rawModParish
            : (is_string($rawModParish) ? trim($rawModParish) : $rawModParish);

        service('validation')->reset();
        if (!$this->validateData(
            ['moderation_parish_id' => $normalizedModParish],
            ['moderation_parish_id' => ($rawModParish === null || $rawModParish === '')
                ? 'permit_empty|string|is_natural_no_zero'
                : 'required|string|is_natural_no_zero'],
            ['moderation_parish_id' => [
                'string'             => lang('Diocesan.accessDeniedDiocesanAdmin'),
                'is_natural_no_zero' => lang('Diocesan.accessDeniedDiocesanAdmin'),
            ]]
        )) {
            return null;
        }

        $parishId = ($normalizedModParish !== null && $normalizedModParish !== '')
            ? (int) $normalizedModParish
            : (int) ($this->getOperationalParishId() ?? 0);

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
