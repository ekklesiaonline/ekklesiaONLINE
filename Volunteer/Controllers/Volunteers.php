<?php

namespace Volunteer\Controllers;

use App\Controllers\BaseController;

class Volunteers extends BaseController
{
    protected $volunteerTeamModel;
    protected $teamMemberModel;
    protected $volunteerScheduleModel;
    protected $memberParishAffiliationModel;

    public function __construct()
    {
        $this->volunteerTeamModel = model('VolunteerTeamModel');
        $this->teamMemberModel = model('TeamMemberModel');
        $this->volunteerScheduleModel = model('VolunteerScheduleModel');
    }

    protected function getMemberParishAffiliationModel()
    {
        if ($this->memberParishAffiliationModel === null) {
            $this->memberParishAffiliationModel = model('MemberParishAffiliationModel');
        }

        return $this->memberParishAffiliationModel;
    }

    /**
     * Resolve the canonical person id for a portal user (null when unlinked).
     */
    private function resolvePersonIdForUser(int $userId): ?int
    {
        if ($userId <= 0) {
            return null;
        }

        try {
            $row = db_connect()->table('user_person')
                ->select('person_id')
                ->where('user_id', $userId)
                ->orderBy('is_primary', 'DESC')
                ->get()
                ->getRowArray();
        } catch (\Throwable $e) {
            return null;
        }

        $personId = (int) ($row['person_id'] ?? 0);

        return $personId > 0 ? $personId : null;
    }

    /**
     * Best-effort pathway stage recompute after a team roster change.
     * Team placement is the Stage 3 criterion.
     */
    private function recomputePathwayStage(?int $personId): void
    {
        $parishId = (int) ($this->getOperationalParishId() ?? 0);

        if ($personId === null || $personId <= 0 || $parishId <= 0) {
            return;
        }

        try {
            (new \App\Services\PathwayStageService())->recompute($personId, $parishId);
        } catch (\Throwable $e) {
            log_message('error', 'Pathway stage recompute failed after team change: ' . $e->getMessage());
        }
    }

    /**
     * Display volunteer teams
     */
    public function index()
    {
        if ($redirect = $this->requirePermission('volunteer.manage')) {
            return $redirect;
        }

        if ($redirect = $this->requireParish()) {
            return $redirect;
        }

        $parishId = (int) ($this->getOperationalParishId() ?? 0);
        $page = max(1, (int) ($this->request->getGet('page') ?? 1));
        $perPage = (int) ($this->request->getGet('per_page') ?? 25);
        if (!in_array($perPage, [25, 50, 100], true)) {
            $perPage = 25;
        }

        $teamPage = $this->volunteerTeamModel->getParishTeamsPaginated($parishId, $perPage, $page);
        $pagerLinks = service('pager')->makeLinks($page, $perPage, (int) ($teamPage['total'] ?? 0));
        $totalItems = (int) ($teamPage['total'] ?? 0);
        $totalPages = max(1, (int) ceil($totalItems / $perPage));

        return view('Volunteer\Views\Volunteers/index', array_merge($this->getCommonViewData(lang('Volunteer.pageTitleTeams')), [
            'teams' => $teamPage['rows'] ?? [],
            'pager_links' => $pagerLinks,
            'current_page' => $page,
            'per_page' => $perPage,
            'total_items' => $totalItems,
            'total_pages' => $totalPages,
        ]));
    }

    /**
     * Create team
     */
    public function createTeam()
    {
        if ($redirect = $this->requirePermission('volunteer.manage')) {
            return $redirect;
        }

        if ($redirect = $this->requireParish()) {
            return $redirect;
        }

        return view('Volunteer\Views\Volunteers/create_team', $this->getCommonViewData(lang('Volunteer.pageTitleCreateTeam')));
    }

    /**
     * Store team
     */
    public function storeTeam()
    {
        if ($redirect = $this->requirePermission('volunteer.manage')) {
            return $redirect;
        }

        if ($redirect = $this->requireParish()) {
            return $redirect;
        }

        $rules = [
            'name'      => 'required|min_length[3]',
            'leader_id' => 'permit_empty|is_not_unique[users.id]',
        ];

        if (!$this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $leaderId = (int) ($this->request->getPost('leader_id') ?: 0);
        if ($leaderId > 0
            && !$this->getMemberParishAffiliationModel()->isUserAffiliatedWithParish($leaderId, (int) ($this->getOperationalParishId() ?? 0), true)
        ) {
            return redirect()->back()->withInput()->with('error', lang('Volunteer.invalidLeader'));
        }

        $data = [
            'parish_id' => $this->getOperationalParishId(),
            'name' => $this->request->getPost('name'),
            'description' => $this->request->getPost('description'),
            'leader_id' => $leaderId > 0 ? $leaderId : null,
        ];

        $teamId = (int) $this->volunteerTeamModel->insert($data);
        if ($teamId > 0) {
            $this->audit()->log('team.create', [
                'parish_id'      => (int) ($this->getOperationalParishId() ?? 0),
                'entity_type'    => 'team',
                'entity_id'      => $teamId,
                'affected_table' => 'team',
                'affected_id'    => $teamId,
                'new_values'     => [
                    'name'        => $data['name'],
                    'description' => $data['description'],
                    'leader_id'   => $data['leader_id'],
                ],
            ]);

            return redirect()->to('/volunteers')->with('success', lang('Volunteer.teamCreated'));
        }

        return redirect()->back()->withInput()->with('error', lang('Volunteer.teamCreateFailed'));
    }

    /**
     * View team details
     */
    public function viewTeam($id)
    {
        if ($redirect = $this->requirePermission('volunteer.manage')) {
            return $redirect;
        }

        if ($redirect = $this->requireParish()) {
            return $redirect;
        }

        $parishId = (int) ($this->getOperationalParishId() ?? 0);
        $team = $this->volunteerTeamModel->forParish($parishId)->find($id);

        if (!$team || (int) ($team['parish_id'] ?? 0) !== $parishId) {
            return redirect()->to('/volunteers')->with('error', lang('Volunteer.teamNotFound'));
        }

        $members = $this->teamMemberModel->getTeamMembers($id);
        $schedules = $this->volunteerScheduleModel->getTeamSchedules($id, 10);

        $data = [
            'team' => $team,
            'members' => $members,
            'schedules' => $schedules,
        ];

        return view('Volunteer\Views\Volunteers/view_team', array_merge($this->getCommonViewData(lang('Volunteer.pageTitleTeamDetails')), $data));
    }

    /**
     * Add member to team
     */
    public function addMember()
    {
        if ($redirect = $this->requirePermission('volunteer.assign')) {
            return $redirect;
        }

        if ($redirect = $this->requireParish()) {
            return $this->jsonResponse(['success' => false, 'message' => lang('Volunteer.noParishScope')], 403);
        }

        $rules = [
            'team_id' => 'required|integer',
            'user_id' => 'required|integer',
            'role'    => 'permit_empty|in_list[member,coordinator,leader]|max_length[100]',
        ];

        if (!$this->validate($rules)) {
            if (!$this->request->isAJAX()) {
                return redirect()->back()->withInput()->with('error', lang('Volunteer.invalidMemberSelection'));
            }
            return $this->jsonResponse($this->apiErrorPayload(lang('Volunteer.invalidMemberSelection'), 422, 'VOLUNTEER_MEMBER_SELECTION_INVALID', $this->validator->getErrors()), 422);
        }

        $teamId = (int) $this->request->getPost('team_id');
        $userId = (int) $this->request->getPost('user_id');
        $role = (string) ($this->request->getPost('role') ?: 'member');

        $parishId = (int) ($this->getOperationalParishId() ?? 0);

        // Verify team belongs to parish
        $team = $this->volunteerTeamModel->forParish($parishId)->find($teamId);
        if (!$team || (int) ($team['parish_id'] ?? 0) !== $parishId) {
            return $this->jsonResponse($this->apiErrorPayload(lang('Volunteer.invalidTeam'), 403, 'TEAM_NOT_FOUND_IN_SCOPE'), 403);
        }

        $isAffiliated = $this->getMemberParishAffiliationModel()
            ->isUserAffiliatedWithParish($userId, $parishId, true);
        if (!$isAffiliated) {
            return $this->jsonResponse($this->apiErrorPayload(lang('Volunteer.memberOutsideScope'), 403, 'MEMBER_OUTSIDE_SCOPE'), 403);
        }

        if ($this->teamMemberModel->isUserOnTeam($teamId, $userId)) {
            if (!$this->request->isAJAX()) {
                return redirect()->back()->withInput()->with('error', lang('Volunteer.memberAlreadyOnTeam'));
            }
            return $this->jsonResponse($this->apiErrorPayload(lang('Volunteer.memberAlreadyOnTeam'), 409, 'TEAM_MEMBER_ALREADY_EXISTS'), 409);
        }

        $personId = $this->resolvePersonIdForUser($userId);

        $data = [
            'team_id'   => $teamId,
            'user_id'   => $userId,
            'person_id' => $personId,
            'role'      => $role,
        ];

        if ($this->teamMemberModel->insert($data)) {
            $teamMemberId = (int) $this->teamMemberModel->getInsertID();
            $this->recomputePathwayStage($personId);
            $this->audit()->log('team_member.add', [
                'parish_id' => (int) ($this->getOperationalParishId() ?? 0),
                'entity_type' => 'team_member',
                'entity_id' => $teamMemberId,
                'new_values' => [
                    'team_id' => (int) $teamId,
                    'user_id' => (int) $userId,
                    'role' => $role,
                ],
            ]);

            if (!$this->request->isAJAX()) {
                return redirect()->to('/volunteers/viewTeam/' . (int) $teamId)->with('success', lang('Volunteer.memberAdded'));
            }
            return $this->jsonResponse(['success' => true, 'message' => lang('Volunteer.memberAdded')]);
        }

        if (!$this->request->isAJAX()) {
            return redirect()->back()->with('error', lang('Volunteer.memberAddFailed'));
        }
        return $this->jsonResponse($this->apiErrorPayload(lang('Volunteer.memberAddFailed'), 500, 'REQUEST_FAILED'), 500);
    }

    /**
     * Remove member from team
     */
    public function removeMember($id)
    {
        if ($redirect = $this->requirePermission('volunteer.assign')) {
            return $redirect;
        }

        if ($redirect = $this->requireParish()) {
            return $this->jsonResponse(['success' => false, 'message' => lang('Volunteer.noParishScope')], 403);
        }

        $member = $this->teamMemberModel->find($id);
        if (!$member) {
            if (!$this->request->isAJAX()) {
                return redirect()->back()->with('error', lang('Volunteer.memberNotFound'));
            }
            return $this->jsonResponse($this->apiErrorPayload(lang('Volunteer.memberNotFound'), 404, 'TEAM_MEMBER_NOT_FOUND'), 404);
        }

        $parishId = (int) ($this->getOperationalParishId() ?? 0);

        // Verify team belongs to parish
        $team = $this->volunteerTeamModel->forParish($parishId)->find($member['team_id']);
        if (!$team || (int) ($team['parish_id'] ?? 0) !== $parishId) {
            if (!$this->request->isAJAX()) {
                return redirect()->back()->with('error', lang('App.errorUnauthorized'));
            }
            return $this->jsonResponse($this->apiErrorPayload(lang('Volunteer.memberNotFound'), 404, 'TEAM_NOT_FOUND_IN_SCOPE'), 404);
        }

        if ($this->teamMemberModel->delete($id)) {
            $memberPersonId = (int) ($member['person_id'] ?? 0);
            $this->recomputePathwayStage($memberPersonId > 0 ? $memberPersonId : $this->resolvePersonIdForUser((int) ($member['user_id'] ?? 0)));
            $this->audit()->log('team_member.remove', [
                'parish_id' => (int) ($this->getOperationalParishId() ?? 0),
                'entity_type' => 'team_member',
                'entity_id' => (int) $id,
                'old_values' => [
                    'team_id' => (int) ($member['team_id'] ?? 0),
                    'user_id' => (int) ($member['user_id'] ?? 0),
                    'role' => (string) ($member['role'] ?? 'member'),
                ],
            ]);

            if (!$this->request->isAJAX()) {
                return redirect()->to('/volunteers/viewTeam/' . (int) $team['id'])->with('success', lang('Volunteer.memberRemoved'));
            }
            return $this->jsonResponse(['success' => true, 'message' => lang('Volunteer.memberRemoved')]);
        }

        if (!$this->request->isAJAX()) {
            return redirect()->back()->with('error', lang('Volunteer.memberRemoveFailed'));
        }
        return $this->jsonResponse($this->apiErrorPayload(lang('Volunteer.memberRemoveFailed'), 500, 'REQUEST_FAILED'), 500);
    }
}
