<?php

namespace App\Controllers;

use App\Controllers\BaseController;

/**
 * Canonical parish-scoped member search for AJAX pickers.
 *
 * Returns the same {members: [{id, full_name, email, ...}]} envelope as
 * AttendanceController::searchMembers so Select2/native typeaheads can
 * share one response shape across modules.
 *
 * Query params:
 *   q            search term (name, email, username, phone index, or user id)
 *   limit        1..50 (default 20)
 *   members_only "0" to include visitor/regular_attender rows (default "1")
 */
class MemberSearch extends BaseController
{
    public function index()
    {
        if (!$this->checkPermission('member.view')) {
            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorUnauthorized'), 403, 'MEMBERS_VIEW_FORBIDDEN'), 403);
        }

        $term = trim((string) ($this->request->getGet('q') ?? ''));
        $limit = max(1, min((int) ($this->request->getGet('limit') ?? 20), 50));
        $membersOnly = (string) ($this->request->getGet('members_only') ?? '1') !== '0';
        $scope = strtolower(trim((string) ($this->request->getGet('scope') ?? 'parish')));

        if (in_array($scope, ['diocese', 'deanery'], true) && $this->isDioceseAdmin()) {
            $dioceseId = $this->resolveDiocesanPickerScopeId();
            if ($dioceseId <= 0) {
                return $this->jsonResponse($this->apiErrorPayload(lang('Clergy.dioceseScopeRequired'), 403, 'DIOCESE_SCOPE_REQUIRED'), 403);
            }

            $rows = $this->searchDioceseMembers($dioceseId, $term, $limit);

            return $this->jsonResponse([
                'success'   => true,
                'message'   => 'Members loaded.',
                'members'   => $rows,
                'csrf'      => csrf_hash(),
                'csrf_name' => csrf_token(),
            ]);
        }

        $requestedParishId = (int) ($this->request->getGet('parish_id') ?? 0);
        if ($requestedParishId > 0 && $this->isDioceseAdmin()) {
            $dioceseId = $this->resolveDiocesanPickerScopeId();
            $parish = model('ParishModel')->find($requestedParishId);
            if ($dioceseId <= 0 || ! is_array($parish) || (int) ($parish['diocese_id'] ?? 0) !== $dioceseId) {
                return $this->jsonResponse($this->apiErrorPayload(lang('App.errorUnauthorized'), 403, 'SCOPE_FORBIDDEN'), 403);
            }
            $parishId = $requestedParishId;
        } else {
            $parishId = (int) ($this->getOperationalParishId() ?? 0);
        }
        if ($parishId <= 0) {
            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorNoParishScope'), 403, 'PARISH_SCOPE_REQUIRED'), 403);
        }

        $rows = model('MemberParishAffiliationModel')
            ->searchMemberOptions($parishId, $term, $membersOnly, $limit);

        return $this->jsonResponse([
            'success' => true,
            'message' => 'Members loaded.',
            'members' => $rows,
            'csrf'      => csrf_hash(),
            'csrf_name' => csrf_token(),
        ]);
    }

    private function resolveDiocesanPickerScopeId(): int
    {
        $userId = (int) (auth()->id() ?? 0);
        if ($userId <= 0) {
            return 0;
        }

        try {
            $primary = model('DioceseAdminPrimaryModel')->getByUser($userId);
            if ((int) ($primary['diocese_id'] ?? 0) > 0) {
                return (int) $primary['diocese_id'];
            }
        } catch (\Throwable $e) {
            // Fall through to profile scope.
        }

        return max(0, (int) ($this->getProfile()['diocese_id'] ?? 0));
    }

    /**
     * @return list<array{id: int, full_name: string, email: string, user_active: bool, portal_access: ?string, membership_status: string}>
     */
    private function searchDioceseMembers(int $dioceseId, string $keyword, int $limit): array
    {
        $db = db_connect();
        $profileFields = [];
        try {
            $profileFields = array_map('strtolower', $db->getFieldNames('profile'));
        } catch (\Throwable $e) {
            $profileFields = [];
        }

        $hasNickname = in_array('nickname', $profileFields, true);
        $hasPortalAccess = in_array('portal_access', $profileFields, true);
        $hasDeletedAt = in_array('deleted_at', $profileFields, true);

        $firstNameExpr = $hasNickname
            ? "COALESCE(NULLIF(TRIM(p.nickname), ''), p.first_name)"
            : 'p.first_name';
        $portalSelect = $hasPortalAccess ? 'p.portal_access' : 'NULL AS portal_access';

        $paTable = $db->prefixTable('parish_affiliation');
        $parishTable = $db->prefixTable('parish');

        $builder = $db->table('profile p')
            ->distinct()
            ->select("p.user_id, {$firstNameExpr} AS first_name, p.last_name, ai.secret AS email, u.active AS user_active, {$portalSelect}", false)
            ->join('users u', 'u.id = p.user_id', 'inner')
            ->join('auth_identities ai', "ai.user_id = u.id AND ai.type = 'email_password'", 'left')
            ->groupStart()
                ->where('p.diocese_id', $dioceseId)
                ->orWhere(
                    "EXISTS (SELECT 1 FROM {$paTable} pa INNER JOIN {$parishTable} c ON c.id = pa.parish_id WHERE pa.linked_user_id = p.user_id AND pa.deleted_at IS NULL AND c.deleted_at IS NULL AND c.diocese_id = " . (int) $dioceseId . ')',
                    null,
                    false
                )
            ->groupEnd()
            ->orderBy('p.last_name', 'ASC')
            ->orderBy('first_name', 'ASC')
            ->limit($limit);

        if ($hasDeletedAt) {
            $builder->where('p.deleted_at', null);
        }

        if ($keyword !== '') {
            $builder->groupStart()
                ->like('p.first_name', $keyword)
                ->orLike('p.last_name', $keyword)
                ->orLike('ai.secret', $keyword);
            if ($hasNickname) {
                $builder->orLike('p.nickname', $keyword);
            }
            $builder->groupEnd();
        }

        $rows = $builder->get()->getResultArray();

        return array_map(static function (array $row): array {
            return [
                'id'                => (int) ($row['user_id'] ?? 0),
                'full_name'         => trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? ''))),
                'email'             => (string) ($row['email'] ?? ''),
                'user_active'       => (int) ($row['user_active'] ?? 0) === 1,
                'portal_access'     => $row['portal_access'] ?? null,
                'membership_status' => '',
            ];
        }, $rows);
    }
}
