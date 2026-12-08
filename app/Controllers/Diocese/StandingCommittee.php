<?php

declare(strict_types=1);

namespace App\Controllers\Diocese;

use App\Controllers\BaseController;
use App\Services\EcclesiasticalAuthorityService;
use App\Services\StandingCommitteeService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Diocesan Standing Committee roster management (Constitution Art. IV, Canon I.12).
 *
 * Scoped to the logged-in diocesan admin's diocese resolved server-side.
 */
class StandingCommittee extends BaseController
{
    public function index()
    {
        $dioceseId = $this->authorizedDioceseId();
        if ($dioceseId <= 0) {
            return redirect()->to('/diocese/dashboard')->with('error', lang('Clergy.dioceseScopeRequired'));
        }

        $committee = new StandingCommitteeService();
        $authority = (new EcclesiasticalAuthorityService(null, null, $committee))->authorityFor($dioceseId);
        $showHistorical = (string) ($this->request->getGet('historical') ?? '1') !== '0';

        $roster = $committee->listRoster($dioceseId, $showHistorical);
        $activeCount = count($committee->activeMembers($dioceseId));
        $diocese = db_connect()->table('diocese')->where('id', $dioceseId)->get()->getRowArray();

        return view('Diocese\Views\StandingCommittee/index', array_merge(
            $this->getCommonViewData(lang('Clergy.standingCommitteeTitle')),
            [
                'diocese'         => $diocese,
                'diocese_id'      => $dioceseId,
                'authority'       => $authority,
                'roster'          => $roster,
                'active_count'    => $activeCount,
                'threshold'       => $activeCount > 0 ? intdiv($activeCount, 2) + 1 : 0,
                'show_historical' => $showHistorical,
                'role_codes'      => StandingCommitteeService::ROLE_CODES,
                'member_classes'  => StandingCommitteeService::MEMBER_CLASSES,
            ]
        ));
    }

    public function personSearch(): ResponseInterface
    {
        $dioceseId = $this->authorizedDioceseId();
        if ($dioceseId <= 0) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403);
        }

        $term = trim((string) ($this->request->getGet('q') ?? ''));
        if (strlen($term) < 2) {
            return $this->jsonResponse(['success' => true, 'data' => []]);
        }

        $db = db_connect();
        $rows = $db->table('users u')
            ->distinct()
            ->select('u.id AS user_id, COALESCE(p.nickname, p.first_name) AS first_name, p.last_name, ai.secret AS email')
            ->join('profile p', 'p.user_id = u.id', 'inner')
            ->join('auth_identities ai', "ai.user_id = u.id AND ai.type = 'email_password'", 'inner')
            ->join('parish pa', 'pa.id = p.parish_id', 'left')
            ->where('u.active', 1)
            ->where('p.portal_access', 'enabled')
            ->groupStart()
                ->where('p.diocese_id', $dioceseId)
                ->orWhere('pa.diocese_id', $dioceseId)
            ->groupEnd()
            ->groupStart()
                ->like('p.first_name', $term)
                ->orLike('p.last_name', $term)
                ->orLike('ai.secret', $term)
            ->groupEnd()
            ->orderBy('p.last_name', 'ASC')
            ->limit(20)
            ->get()
            ->getResultArray();

        return $this->jsonResponse(['success' => true, 'data' => $rows]);
    }

    public function store(): ResponseInterface
    {
        $dioceseId = $this->authorizedDioceseId();
        if ($dioceseId <= 0) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403);
        }

        if (! $this->validate([
            'user_id'                     => 'required|is_natural_no_zero|is_not_unique[users.id]',
            'role_code'                   => 'required|in_list[' . implode(',', StandingCommitteeService::ROLE_CODES) . ']',
            'member_class'                => 'required|in_list[' . implode(',', StandingCommitteeService::MEMBER_CLASSES) . ']',
            'started_at'                  => 'required|valid_date[Y-m-d]',
            'ended_at'                    => 'permit_empty|valid_date[Y-m-d]',
            'election_evidence_reference' => 'required|max_length[255]',
        ])) {
            return $this->jsonResponse(
                $this->apiErrorPayload(lang('Clergy.standingCommitteeValidationFailed'), 422, 'VALIDATION_FAILED', $this->validator->getErrors()),
                422
            );
        }

        $service = new StandingCommitteeService();
        $endedAt = trim((string) ($this->request->getPost('ended_at') ?? ''));
        $seatId = $service->addMember(
            $dioceseId,
            (int) $this->request->getPost('user_id'),
            (string) $this->request->getPost('role_code'),
            (string) $this->request->getPost('member_class'),
            (string) $this->request->getPost('started_at'),
            $endedAt !== '' ? $endedAt : null,
            (string) $this->request->getPost('election_evidence_reference'),
            (int) auth()->id()
        );

        if ($seatId === null) {
            $code = $service->lastErrorCode() ?? 'COMMITTEE_CONFLICT';
            $status = in_array($code, ['INVALID_ROLE_CODE', 'INVALID_MEMBER_CLASS', 'ELECTION_EVIDENCE_REQUIRED', 'INVALID_TERM_DATES'], true) ? 422 : 409;
            return $this->jsonResponse(
                $this->apiErrorPayload($service->lastErrorMessage() ?? lang('Clergy.standingCommitteeAddFailed'), $status, $code),
                $status
            );
        }

        $this->audit()->log('standing_committee.member.added', [
            'entity_type'  => 'leadership_position',
            'entity_id'    => $seatId,
            'diocese_id'   => $dioceseId,
            'role_code'    => (string) $this->request->getPost('role_code'),
            'member_class' => (string) $this->request->getPost('member_class'),
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Clergy.standingCommitteeAdded'),
            'data'    => ['position_id' => $seatId],
        ], 201);
    }

    public function end(int $positionId): ResponseInterface
    {
        $dioceseId = $this->authorizedDioceseId();
        if ($dioceseId <= 0) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403);
        }

        if (! $this->validate([
            'ended_on' => 'required|valid_date[Y-m-d]',
            'reason'   => 'permit_empty|max_length[255]',
        ])) {
            return $this->jsonResponse(
                $this->apiErrorPayload(lang('Clergy.standingCommitteeValidationFailed'), 422, 'VALIDATION_FAILED', $this->validator->getErrors()),
                422
            );
        }

        $service = new StandingCommitteeService();
        $ok = $service->endMembership(
            $positionId,
            $dioceseId,
            (string) $this->request->getPost('ended_on'),
            (string) ($this->request->getPost('reason') ?? ''),
            (int) auth()->id()
        );

        if (! $ok) {
            $code = $service->lastErrorCode() ?? 'COMMITTEE_CONFLICT';
            $status = $code === 'NOT_FOUND' ? 404 : ($code === 'INVALID_TERM_DATES' ? 422 : 409);
            return $this->jsonResponse(
                $this->apiErrorPayload($service->lastErrorMessage() ?? lang('Clergy.standingCommitteeEndFailed'), $status, $code),
                $status
            );
        }

        $this->audit()->log('standing_committee.member.ended', [
            'entity_type' => 'leadership_position',
            'entity_id'   => $positionId,
            'diocese_id'  => $dioceseId,
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Clergy.standingCommitteeEnded'),
            'data'    => ['position_id' => $positionId],
        ]);
    }

    private function authorizedDioceseId(): int
    {
        if (! auth()->loggedIn() || $this->requirePermission('diocese.admin')) {
            return 0;
        }
        $userId = (int) auth()->id();
        try {
            $row = model('DioceseAdminPrimaryModel')->getByUser($userId);
            if (! empty($row['diocese_id'])) {
                return (int) $row['diocese_id'];
            }
        } catch (\Throwable $e) {
            // Fall back to profile.
        }

        $profile = db_connect()->table('profile')->select('diocese_id')->where('user_id', $userId)->get()->getRowArray();

        return (int) ($profile['diocese_id'] ?? 0);
    }
}
