<?php

namespace Diocese\Controllers;

use App\Controllers\AdminHierarchyGuard;
use App\Controllers\BaseController;
use App\Services\DiocesanMembershipBootstrapService;
use App\Services\MembershipPathwayService;
use App\Services\MembershipStatusService;
use App\Services\ParishOperatorVacancyService;
use CodeIgniter\HTTP\ResponseInterface;
use Config\AuthGroups;

/**
 * Diocesan vacant-parish membership bootstrap workflow.
 *
 * This controller is intentionally outside the parish-operator /people and
 * /visitors route space. It permits membership lifecycle writes only for an
 * exactly scoped parish that currently has no local operational operator.
 */
class MembershipBootstrap extends BaseController
{
    use AdminHierarchyGuard;

    private ?DiocesanMembershipBootstrapService $bootstrapService = null;
    private ?ParishOperatorVacancyService $vacancyService = null;
    private ?MembershipPathwayService $pathwayService = null;

    public function index(int $parishId)
    {
        $scope = $this->bootstrapScope($parishId, false);
        if ($scope['response'] instanceof ResponseInterface) {
            return $scope['response'];
        }

        $isUnstaffed = $this->vacancyService()->isUnstaffed($parishId);
        $affiliations = $isUnstaffed ? $this->bootstrapService()->affiliationsForParish($parishId) : [];
        $pendingCounts = $isUnstaffed
            ? $this->bootstrapService()->pendingRegistrationCountsForParish($parishId)
            : ['pending_review' => 0, 'pending_profile' => 0];
        $dioceseId = (int) $scope['diocese_id'];
        $canManageParishAdmins = $this->isPrimaryDioceseOperator($dioceseId);
        $canManageClergy = $this->user !== null && $this->user->can('clergy.manage');

        return view('Diocese\Views\MembershipBootstrap/index', array_merge(
            $this->getCommonViewData(lang('Diocesan.membershipBootstrapTitle'), false),
            [
                'parish' => $scope['parish'],
                'affiliations' => $affiliations,
                'bootstrapAvailable' => $isUnstaffed,
                'pendingReviewCount' => $pendingCounts['pending_review'],
                'pendingProfileCount' => $pendingCounts['pending_profile'],
                'canManageParishAdmins' => $canManageParishAdmins,
                'canManageClergy' => $canManageClergy,
                'statusOptions' => $this->statusOptions(),
                'terminalStatuses' => $this->terminalStatuses(),
            ]
        ));
    }

    private function isPrimaryDioceseOperator(int $dioceseId): bool
    {
        if ($this->user === null || ! $this->user->can('diocese.primary') || $dioceseId <= 0) {
            return false;
        }

        try {
            $primary = model('DioceseAdminPrimaryModel')->getByDiocese($dioceseId);

            return is_array($primary) && (int) ($primary['user_id'] ?? 0) === (int) auth()->id();
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function update(int $parishId, int $affiliationId): ResponseInterface
    {
        $scope = $this->bootstrapScope($parishId, true);
        if ($scope['response'] instanceof ResponseInterface) {
            return $scope['response'];
        }

        if (! $this->vacancyService()->isUnstaffed($parishId)) {
            return $this->jsonResponse($this->apiErrorPayload(
                lang('Diocesan.membershipBootstrapOperatorExists'),
                409,
                'PARISH_OPERATOR_EXISTS'
            ), 409);
        }

        $statuses = implode(',', MembershipStatusService::affiliationStatuses());
        if (! $this->validate([
            'membership_status' => 'required|in_list[' . $statuses . ']',
            'reason' => 'permit_empty|max_length[500]',
        ])) {
            return $this->jsonResponse($this->apiErrorPayload(
                lang('Diocesan.membershipBootstrapInvalidInput'),
                422,
                'VALIDATION_FAILED',
                $this->validator->getErrors()
            ), 422);
        }

        $affiliation = $this->bootstrapService()->findAffiliationInParish($affiliationId, $parishId);
        if ($affiliation === null) {
            return $this->jsonResponse($this->apiErrorPayload(
                lang('Diocesan.membershipBootstrapAffiliationNotFound'),
                404,
                'AFFILIATION_NOT_IN_SCOPE'
            ), 404);
        }

        foreach ($this->targetUserIds($affiliation) as $targetUserId) {
            if ($this->guardTargetUserMutation($targetUserId, false, (int) auth()->id()) !== null) {
                return $this->jsonResponse($this->apiErrorPayload(
                    lang('App.errorCannotModifyHigherAdmin'),
                    403,
                    'HIERARCHY_FORBIDDEN'
                ), 403);
            }
        }

        $toStatus = (string) $this->request->getPost('membership_status');
        $reason = trim((string) ($this->request->getPost('reason') ?? ''));

        try {
            $result = $this->pathwayService()->transitionAffiliationInParish(
                $affiliationId,
                $parishId,
                $toStatus,
                (int) auth()->id(),
                $reason !== '' ? $reason : null
            );
        } catch (\Throwable $e) {
            return $this->safeJsonError(lang('Diocesan.membershipBootstrapUpdateFailed'), 500, $e);
        }

        if (! (bool) ($result['ok'] ?? false)) {
            return $this->pathwayErrorResponse($result);
        }

        if (($result['classification'] ?? '') !== MembershipPathwayService::MOVE_NONE) {
            $this->audit()->log('diocese.membership_bootstrap.status_updated', [
                'parish_id' => $parishId,
                'entity_type' => 'parish_affiliation',
                'entity_id' => $affiliationId,
                'old_values' => ['membership_status' => (string) ($result['from_status'] ?? '')],
                'new_values' => ['membership_status' => (string) ($result['to_status'] ?? '')],
                'meta' => [
                    'diocese_id' => (int) $scope['diocese_id'],
                    'classification' => (string) ($result['classification'] ?? ''),
                ],
            ]);
        }

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Diocesan.membershipBootstrapUpdated'),
            'data' => [
                'affiliation_id' => $affiliationId,
                'from_status' => (string) ($result['from_status'] ?? ''),
                'to_status' => (string) ($result['to_status'] ?? ''),
                'classification' => (string) ($result['classification'] ?? ''),
            ],
        ]);
    }

    /**
     * Validate the actor's application capability and exact diocesan target.
     *
     * @return array{parish: ?array, diocese_id: int, response: ?ResponseInterface}
     */
    private function bootstrapScope(int $parishId, bool $json): array
    {
        $failure = static fn(?ResponseInterface $response): array => [
            'parish' => null,
            'diocese_id' => 0,
            'response' => $response,
        ];

        $user = $this->user;
        $hasCapability = $user !== null
            && $this->hasOperationalPortalAccount((int) $user->id)
            && $user->inGroup(AuthGroups::DIOCESE_ADMIN)
            && $user->can('diocese.admin')
            && $user->can('member.edit')
            && ! $this->isSystemAdmin()
            && ! $this->isProvinceAdmin();

        if (! $hasCapability) {
            $this->audit()->logAuthorizationDenial('permission.denied', 'DIOCESAN_OPERATOR_REQUIRED', [
                'permissions' => ['diocese.admin', 'member.edit'],
                'parish_id' => $parishId,
            ]);

            return $failure($this->scopeError(
                lang('Diocesan.membershipBootstrapAccessDenied'),
                403,
                'DIOCESAN_OPERATOR_REQUIRED',
                $json
            ));
        }

        $parish = $this->bootstrapService()->findActiveParish($parishId);
        if ($parish === null) {
            return $failure($this->scopeError(
                lang('Diocesan.parishNotFound'),
                404,
                'PARISH_NOT_FOUND',
                $json
            ));
        }

        $dioceseId = $this->resolveDiocesanScopeId();
        if ($dioceseId <= 0) {
            $this->audit()->logAuthorizationDenial('scope.denied', 'DIOCESE_SCOPE_REQUIRED', [
                'parish_id' => $parishId,
            ]);

            return $failure($this->scopeError(
                lang('Diocesan.diocesanScopeResolveFailed'),
                403,
                'DIOCESE_SCOPE_REQUIRED',
                $json
            ));
        }

        if ((int) ($parish['diocese_id'] ?? 0) !== $dioceseId) {
            $this->audit()->logAuthorizationDenial('scope.denied', 'PARISH_NOT_IN_SCOPE', [
                'parish_id' => $parishId,
            ]);

            return $failure($this->scopeError(
                lang('Diocesan.parishAccessDenied'),
                404,
                'PARISH_NOT_IN_SCOPE',
                $json
            ));
        }

        return [
            'parish' => $parish,
            'diocese_id' => $dioceseId,
            'response' => null,
        ];
    }

    /**
     * Resolve every account linked to the canonical person as a conservative
     * hierarchy target. parish_affiliation.linked_user_id remains primary;
     * user_person is a fallback for legacy rows missing that denormalized link.
     *
     * @param array<string, mixed> $affiliation
     * @return array<int, int>
     */
    private function targetUserIds(array $affiliation): array
    {
        $ids = [];
        $linkedUserId = (int) ($affiliation['linked_user_id'] ?? 0);
        if ($linkedUserId > 0) {
            $ids[] = $linkedUserId;
        }

        $personId = (int) ($affiliation['person_id'] ?? 0);
        if ($personId > 0 && db_connect()->tableExists('user_person')) {
            $rows = db_connect()->table('user_person')
                ->select('user_id')
                ->where('person_id', $personId)
                ->get()
                ->getResultArray();
            foreach ($rows as $row) {
                $userId = (int) ($row['user_id'] ?? 0);
                if ($userId > 0) {
                    $ids[] = $userId;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Application authority requires an active, linked portal account. This is
     * deliberately independent of authentication state because this endpoint
     * performs tenant-scoped membership mutations.
     */
    private function hasOperationalPortalAccount(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        $db = db_connect();
        foreach (['users', 'profile', 'auth_identities'] as $table) {
            if (! $db->tableExists($table)) {
                return false;
            }
        }
        if (! $db->fieldExists('portal_access', 'profile')) {
            return false;
        }

        $builder = $db->table('users u')
            ->join('profile p', 'p.user_id = u.id', 'inner')
            ->join('auth_identities ai', "ai.user_id = u.id AND ai.type = 'email_password'", 'inner')
            ->where('u.id', $userId)
            ->where('u.active', 1)
            ->where('p.portal_access', 'enabled');

        if ($db->fieldExists('deleted_at', 'users')) {
            $builder->where('u.deleted_at', null);
        }
        if ($db->fieldExists('deleted_at', 'profile')) {
            $builder->where('p.deleted_at', null);
        }

        return (int) $builder->countAllResults() > 0;
    }

    private function scopeError(string $message, int $status, string $code, bool $json): ResponseInterface
    {
        if ($json) {
            return $this->jsonResponse($this->apiErrorPayload($message, $status, $code), $status);
        }

        return redirect()->to('/parish_list')->with('error', $message);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function pathwayErrorResponse(array $result): ResponseInterface
    {
        $code = (string) ($result['code'] ?? 'update_failed');

        if ($code === 'invalid_status') {
            return $this->jsonResponse($this->apiErrorPayload(
                lang('Diocesan.membershipBootstrapInvalidInput'),
                422,
                'VALIDATION_FAILED',
                ['membership_status' => lang('Diocesan.membershipBootstrapInvalidStatus')]
            ), 422);
        }

        if ($code === 'reason_required') {
            return $this->jsonResponse($this->apiErrorPayload(
                lang('Diocesan.membershipBootstrapReasonRequired'),
                422,
                'REASON_REQUIRED',
                ['reason' => lang('Diocesan.membershipBootstrapReasonRequired')]
            ), 422);
        }

        if ($code === 'affiliation_not_found') {
            return $this->jsonResponse($this->apiErrorPayload(
                lang('Diocesan.membershipBootstrapAffiliationNotFound'),
                404,
                'AFFILIATION_NOT_IN_SCOPE'
            ), 404);
        }

        if ($code === 'parish_scope_required') {
            return $this->jsonResponse($this->apiErrorPayload(
                lang('Diocesan.parishAccessDenied'),
                403,
                'PARISH_SCOPE_REQUIRED'
            ), 403);
        }

        return $this->jsonResponse($this->apiErrorPayload(
            lang('Diocesan.membershipBootstrapUpdateFailed'),
            500,
            'UPDATE_FAILED'
        ), 500);
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function statusOptions(): array
    {
        return array_map(
            static fn(string $status): array => [
                'value' => $status,
                'label' => MembershipStatusService::label($status),
            ],
            MembershipStatusService::affiliationStatuses()
        );
    }

    /**
     * @return array<int, string>
     */
    private function terminalStatuses(): array
    {
        return array_values(array_filter(
            MembershipStatusService::affiliationStatuses(),
            static fn(string $status): bool => MembershipStatusService::isTerminalStatus($status)
        ));
    }

    private function bootstrapService(): DiocesanMembershipBootstrapService
    {
        return $this->bootstrapService ??= new DiocesanMembershipBootstrapService();
    }

    private function vacancyService(): ParishOperatorVacancyService
    {
        return $this->vacancyService ??= new ParishOperatorVacancyService();
    }

    private function pathwayService(): MembershipPathwayService
    {
        return $this->pathwayService ??= new MembershipPathwayService();
    }
}
