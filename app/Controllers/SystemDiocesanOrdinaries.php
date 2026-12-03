<?php

namespace App\Controllers;

use App\Services\ClergyReviewService;
use App\Services\ClergyAuthorizationService;
use App\Services\DiocesanOrdinaryReviewService;
use App\Services\LeadershipPositionService;

class SystemDiocesanOrdinaries extends BaseController
{
    public function index()
    {
        if ($redirect = $this->requirePermission('system.admin')) {
            return $redirect;
        }
        if (! $this->isSystemAdmin()) {
            return $this->forbiddenResponse(lang('App.errorForbidden'));
        }

        $db = db_connect();
        $dioceses = $db->table('diocese d')
            ->select('d.id, d.name AS diocese_name, province.name AS province_name')
            ->join('province', 'province.id = d.province_id', 'left')
            ->orderBy('province.name')->orderBy('d.name')->get()->getResultArray();
        $today = date('Y-m-d');
        $ordinaryRows = $db->table('leadership_position lp')
            ->select('lp.id AS position_id, lp.user_id, lp.diocese_id, lp.started_at, lp.ended_at, profile.first_name, profile.last_name')
            ->join('profile', 'profile.user_id = lp.user_id', 'left')
            ->where('lp.scope_type', 'diocese')->where('lp.role_code', 'diocesan_bishop')
            ->where('lp.active', 1)->where('lp.approved_at IS NOT NULL', null, false)
            ->where('lp.revoked_at', null)->where('lp.started_at <=', $today)
            ->groupStart()->where('lp.ended_at', null)->orWhere('lp.ended_at >=', $today)->groupEnd()
            ->orderBy('lp.started_at', 'DESC')->orderBy('lp.id', 'DESC')
            ->get()->getResultArray();
        $ordinaryByDiocese = [];
        $authorization = new ClergyAuthorizationService();
        $positions = new LeadershipPositionService();
        foreach ($ordinaryRows as $ordinary) {
            $ordinary['effective'] = $authorization->isCurrentOrdinary((int) $ordinary['user_id'],
                (int) $ordinary['diocese_id']);
            $ordinaryByDiocese[(int) $ordinary['diocese_id']] ??= $ordinary;
        }

        $successionCandidates = $db->table('leadership_position')
            ->select('diocese_id, role_code, ended_at')
            ->where('scope_type', 'diocese')->whereIn('role_code', ['diocesan_bishop', 'coadjutor_bishop'])
            ->where('active', 1)->where('approved_at IS NOT NULL', null, false)
            ->where('revoked_at', null)->get()->getResultArray();
        $successionDioceseIds = [];
        foreach ($successionCandidates as $row) {
            $isExpiredOrdinary = $row['role_code'] === 'diocesan_bishop'
                && ! empty($row['ended_at']) && (string) $row['ended_at'] < $today;
            if ($row['role_code'] === 'coadjutor_bishop' || $isExpiredOrdinary) {
                $successionDioceseIds[(int) $row['diocese_id']] = true;
            }
        }

        $reviewService = new ClergyReviewService();
        $successionByDiocese = [];
        $profileUserIds = [];
        foreach (array_keys($successionDioceseIds) as $dioceseId) {
            $state = $reviewService->successionEligibility($dioceseId);
            $successionByDiocese[$dioceseId] = $state;
            foreach (['ordinary', 'coadjutor'] as $participant) {
                if (($state[$participant]['user_id'] ?? 0) > 0) {
                    $profileUserIds[] = (int) $state[$participant]['user_id'];
                }
            }
        }
        $profilesByUser = [];
        if ($profileUserIds !== []) {
            foreach ($db->table('profile')->select('user_id, first_name, last_name')
                ->whereIn('user_id', array_unique($profileUserIds))->get()->getResultArray() as $profile) {
                $profilesByUser[(int) $profile['user_id']] = $profile;
            }
        }
        foreach ($successionByDiocese as &$state) {
            foreach (['ordinary', 'coadjutor'] as $participant) {
                if ($state[$participant] === null) {
                    continue;
                }
                $profile = $profilesByUser[(int) $state[$participant]['user_id']] ?? [];
                $state[$participant]['position_id'] = (int) $state[$participant]['id'];
                $state[$participant]['first_name'] = $profile['first_name'] ?? null;
                $state[$participant]['last_name'] = $profile['last_name'] ?? null;
            }
        }
        unset($state);

        $candidatesByDiocese = [];
        foreach ($this->eligibleCandidates() as $candidate) {
            $candidatesByDiocese[(int) $candidate['diocese_id']][] = $candidate;
        }
        $reviewsByDiocese = (new DiocesanOrdinaryReviewService())->latestByDiocese();

        return view('System/diocesan_ordinaries', array_merge(
            $this->getCommonViewData(lang('System.diocesanOrdinariesTitle')),
            [
                'dioceses' => $dioceses,
                'ordinary_by_diocese' => $ordinaryByDiocese,
                'succession_by_diocese' => $successionByDiocese,
                'candidates_by_diocese' => $candidatesByDiocese,
                'reviews_by_diocese' => $reviewsByDiocese,
            ]
        ));
    }

    public function reviewPage(int $dioceseId)
    {
        if ($redirect = $this->requirePermission('system.admin')) {
            return $redirect;
        }
        if (! $this->isSystemAdmin()) {
            return $this->forbiddenResponse(lang('App.errorForbidden'));
        }

        $diocese = db_connect()->table('diocese d')
            ->select('d.id, d.name AS diocese_name, province.name AS province_name')
            ->join('province', 'province.id = d.province_id', 'left')
            ->where('d.id', $dioceseId)->get()->getRowArray();
        if ($diocese === null) {
            return redirect()->to(base_url('system/diocesan-ordinaries'))
                ->with('error', lang('System.diocesanOrdinaryReviewNotFound'));
        }

        $candidates = array_values(array_filter($this->eligibleCandidates(),
            static fn (array $candidate): bool => (int) $candidate['diocese_id'] === $dioceseId));
        $reviewService = new DiocesanOrdinaryReviewService();

        return view('System/ordinary_review', array_merge(
            $this->getCommonViewData(lang('System.diocesanOrdinaryReviewTitle')),
            [
                'diocese' => $diocese,
                'candidates' => $candidates,
                'review' => $reviewService->latestForDiocese($dioceseId),
                'review_items' => DiocesanOrdinaryReviewService::REVIEW_ITEMS,
            ]
        ));
    }

    public function storeReview(int $dioceseId)
    {
        if ($redirect = $this->requirePermission('system.admin')) {
            return $redirect;
        }
        if (! $this->isSystemAdmin()) {
            return $this->forbiddenResponse(lang('App.errorForbidden'));
        }

        $rules = [
            'candidate_user_id' => ['label' => lang('System.diocesanOrdinaryUser'), 'rules' => 'required|is_natural_no_zero'],
            'office_started_on' => ['label' => lang('System.diocesanOrdinaryOfficeStartedOn'), 'rules' => 'required|valid_date[Y-m-d]'],
            'ordained_on' => ['label' => lang('System.diocesanOrdinaryOrdainedOn'), 'rules' => 'permit_empty|valid_date[Y-m-d]'],
            'documents_reference' => ['label' => lang('System.ordinaryReviewDocumentsReference'), 'rules' => 'required|max_length[255]'],
            'reviewer_one_name' => ['label' => lang('System.ordinaryReviewReviewerOne'), 'rules' => 'required|max_length[191]'],
            'reviewer_two_name' => ['label' => lang('System.ordinaryReviewReviewerTwo'), 'rules' => 'required|max_length[191]'],
            'review_notes' => ['label' => lang('System.ordinaryReviewNotes'), 'rules' => 'permit_empty|max_length[2000]'],
        ];
        if (! $this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $ordainedOn = trim((string) $this->request->getPost('ordained_on'));
        $reviewNotes = trim((string) $this->request->getPost('review_notes'));
        $reviewId = (new DiocesanOrdinaryReviewService())->createReview(
            (int) auth()->id(),
            $dioceseId,
            (int) $this->request->getPost('candidate_user_id'),
            (string) $this->request->getPost('office_started_on'),
            $ordainedOn === '' ? null : $ordainedOn,
            (string) $this->request->getPost('documents_reference'),
            (string) $this->request->getPost('reviewer_one_name'),
            (string) $this->request->getPost('reviewer_two_name'),
            $reviewNotes === '' ? null : $reviewNotes
        );
        if ($reviewId === null) {
            return redirect()->back()->withInput()
                ->with('error', lang('System.ordinaryReviewCreateFailed'));
        }

        $this->audit()->log('diocesan_ordinary_review.created', [
            'user_id' => (int) auth()->id(),
            'entity_type' => 'diocese',
            'entity_id' => $dioceseId,
            'ip_address' => $this->request->getIPAddress(),
            'user_agent' => esc($this->request->getUserAgent()->getAgentString()),
            'timestamp' => date('Y-m-d H:i:s'),
            'new_values' => [
                'review_id' => $reviewId,
                'candidate_user_id' => (int) $this->request->getPost('candidate_user_id'),
            ],
        ]);

        return redirect()->to(base_url('system/diocesan-ordinaries/review/' . $dioceseId))
            ->with('success', lang('System.ordinaryReviewCreated'));
    }

    public function confirmReview(int $dioceseId)
    {
        if ($redirect = $this->requirePermission('system.admin')) {
            return $redirect;
        }
        if (! $this->isSystemAdmin()) {
            return $this->forbiddenResponse(lang('App.errorForbidden'));
        }

        $rules = [
            'review_id' => ['label' => lang('System.ordinaryReviewTitle'), 'rules' => 'required|is_natural_no_zero'],
            'slot' => ['label' => lang('System.ordinaryReviewReviewer'), 'rules' => 'required|in_list[1,2]'],
            'items' => ['label' => lang('System.ordinaryReviewItems'), 'rules' => 'required'],
        ];
        if (! $this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $items = $this->request->getPost('items');
        $reviewId = (int) $this->request->getPost('review_id');
        $slot = (int) $this->request->getPost('slot');
        $service = new DiocesanOrdinaryReviewService();
        $review = $service->find($reviewId);
        if ($review === null || (int) $review['diocese_id'] !== $dioceseId) {
            return redirect()->to(base_url('system/diocesan-ordinaries/review/' . $dioceseId))
                ->with('error', lang('System.ordinaryReviewConfirmFailed'));
        }

        if (! $service->recordConfirmation($reviewId, $slot, (int) auth()->id(), is_array($items) ? $items : [])) {
            return redirect()->back()->withInput()
                ->with('error', lang('System.ordinaryReviewConfirmFailed'));
        }

        $this->audit()->log('diocesan_ordinary_review.confirmed', [
            'user_id' => (int) auth()->id(),
            'entity_type' => 'diocese',
            'entity_id' => $dioceseId,
            'ip_address' => $this->request->getIPAddress(),
            'user_agent' => esc($this->request->getUserAgent()->getAgentString()),
            'timestamp' => date('Y-m-d H:i:s'),
            'new_values' => ['review_id' => $reviewId, 'slot' => $slot],
        ]);

        $review = $service->find($reviewId);
        if (($review['status'] ?? '') === 'approved') {
            $this->audit()->log('diocesan_ordinary_review.approved', [
                'user_id' => (int) auth()->id(),
                'entity_type' => 'diocese',
                'entity_id' => $dioceseId,
                'ip_address' => $this->request->getIPAddress(),
                'user_agent' => esc($this->request->getUserAgent()->getAgentString()),
                'timestamp' => date('Y-m-d H:i:s'),
                'new_values' => ['review_id' => $reviewId],
            ]);
        }

        return redirect()->to(base_url('system/diocesan-ordinaries/review/' . $dioceseId))
            ->with('success', lang('System.ordinaryReviewConfirmed'));
    }

    public function rejectReview(int $dioceseId)
    {
        return $this->transitionReview($dioceseId, 'rejected');
    }

    public function cancelReview(int $dioceseId)
    {
        return $this->transitionReview($dioceseId, 'cancelled');
    }

    public function install(int $dioceseId)
    {
        if ($redirect = $this->requirePermission('system.admin')) {
            return $redirect;
        }
        if (! $this->isSystemAdmin()) {
            return $this->forbiddenResponse(lang('App.errorForbidden'));
        }

        $rules = [
            'review_id' => [
                'label' => lang('System.ordinaryReviewTitle'),
                'rules' => 'required|is_natural_no_zero',
            ],
        ];
        if (! $this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $reviewService = new DiocesanOrdinaryReviewService();
        $review = $reviewService->approvedInstallReview($dioceseId, (int) $this->request->getPost('review_id'));
        if ($review === null) {
            return redirect()->back()->withInput()
                ->with('error', lang('System.diocesanOrdinaryReviewRequired'));
        }

        $positionId = (new ClergyReviewService())->installOrdinary(
            (int) auth()->id(),
            $dioceseId,
            (int) $review['candidate_user_id'],
            $review['ordained_on'] !== null ? (string) $review['ordained_on'] : null,
            (string) $review['office_started_on'],
            'ordinary-review:' . (int) $review['id'],
            (int) $review['id']
        );
        if ($positionId === null) {
            return redirect()->back()->withInput()->with('error', lang('System.diocesanOrdinaryInstallFailed'));
        }

        $this->audit()->log('system.diocesan_ordinary.installed', [
            'user_id' => (int) auth()->id(),
            'entity_type' => 'diocese',
            'entity_id' => $dioceseId,
            'ip_address' => $this->request->getIPAddress(),
            'user_agent' => esc($this->request->getUserAgent()->getAgentString()),
            'timestamp' => date('Y-m-d H:i:s'),
            'new_values' => [
                'user_id' => (int) $review['candidate_user_id'],
                'position_id' => $positionId,
                'review_id' => (int) $review['id'],
            ],
        ]);

        return redirect()->to(base_url('system/diocesan-ordinaries'))
            ->with('success', lang('System.diocesanOrdinaryInstalled'));
    }

    public function endOffice(int $positionId)
    {
        if ($redirect = $this->requirePermission('system.admin')) {
            return $redirect;
        }
        if (! $this->isSystemAdmin()) {
            return $this->forbiddenResponse(lang('App.errorForbidden'));
        }

        $position = db_connect()->table('leadership_position')->select('id, diocese_id, user_id')
            ->where('id', $positionId)->get()->getRowArray();
        $dioceseId = (int) ($position['diocese_id'] ?? 0);
        if ($position === null || $dioceseId <= 0) {
            return redirect()->to(base_url('system/diocesan-ordinaries'))
                ->with('error', lang('System.diocesanOrdinaryEndFailed'));
        }

        $rules = [
            'ended_on' => [
                'label' => lang('System.diocesanOrdinaryEndOn'),
                'rules' => 'required|valid_date[Y-m-d]',
            ],
            'reason' => [
                'label' => lang('System.diocesanOrdinaryEndReason'),
                'rules' => 'required|max_length[255]',
            ],
        ];
        if (! $this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors())
                ->with('open_modal', 'endOfficeModal' . $dioceseId);
        }

        $endedOn = (string) $this->request->getPost('ended_on');
        $service = new ClergyReviewService();
        $success = $service->endOrdinaryOffice(
            (int) auth()->id(),
            $positionId,
            $endedOn,
            (string) $this->request->getPost('reason')
        );
        if (! $success) {
            return redirect()->back()->withInput()->with('error', lang('System.diocesanOrdinaryEndFailed'))
                ->with('open_modal', 'endOfficeModal' . $dioceseId);
        }

        $this->audit()->log('system.diocesan_ordinary.ended', [
            'user_id' => (int) auth()->id(),
            'entity_type' => 'diocese',
            'entity_id' => $dioceseId,
            'ip_address' => $this->request->getIPAddress(),
            'user_agent' => esc($this->request->getUserAgent()->getAgentString()),
            'timestamp' => date('Y-m-d H:i:s'),
            'new_values' => [
                'user_id' => (int) $position['user_id'],
                'position_id' => $positionId,
                'ended_on' => $endedOn,
                'delegations_revoked' => count($service->lastRevokedDelegationIds()),
            ],
        ]);

        return redirect()->to(base_url('system/diocesan-ordinaries'))
            ->with('success', lang('System.diocesanOrdinaryEnded'));
    }

    public function scheduleRetirement(int $positionId)
    {
        if ($redirect = $this->requirePermission('system.admin')) {
            return $redirect;
        }
        if (! $this->isSystemAdmin()) {
            return $this->forbiddenResponse(lang('App.errorForbidden'));
        }

        $position = db_connect()->table('leadership_position')->select('id, diocese_id, user_id, ended_at')
            ->where('id', $positionId)->get()->getRowArray();
        $dioceseId = (int) ($position['diocese_id'] ?? 0);
        if ($position === null || $dioceseId <= 0) {
            return redirect()->to(base_url('system/diocesan-ordinaries'))
                ->with('error', lang('System.diocesanOrdinaryRetirementFailed'));
        }

        $rules = [
            'retirement_on' => [
                'label' => lang('System.diocesanOrdinaryRetirementOn'),
                'rules' => 'required|valid_date[Y-m-d]',
            ],
            'evidence_reference' => [
                'label' => lang('System.diocesanOrdinaryEvidenceReference'),
                'rules' => 'required|max_length[255]',
            ],
        ];
        if (! $this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors())
                ->with('open_modal', 'retirementModal' . $dioceseId);
        }

        $retirementOn = (string) $this->request->getPost('retirement_on');
        $success = (new ClergyReviewService())->scheduleOrdinaryRetirement(
            (int) auth()->id(),
            $positionId,
            $retirementOn,
            (string) $this->request->getPost('evidence_reference')
        );
        if (! $success) {
            return redirect()->back()->withInput()->with('error', lang('System.diocesanOrdinaryRetirementFailed'))
                ->with('open_modal', 'retirementModal' . $dioceseId);
        }

        $this->audit()->log('system.diocesan_ordinary.retirement_scheduled', [
            'user_id' => (int) auth()->id(),
            'entity_type' => 'diocese',
            'entity_id' => $dioceseId,
            'ip_address' => $this->request->getIPAddress(),
            'user_agent' => esc($this->request->getUserAgent()->getAgentString()),
            'timestamp' => date('Y-m-d H:i:s'),
            'new_values' => [
                'user_id' => (int) $position['user_id'],
                'position_id' => $positionId,
                'retirement_on' => $retirementOn,
                'previous_retirement_on' => $position['ended_at'] !== null ? (string) $position['ended_at'] : null,
            ],
        ]);

        return redirect()->to(base_url('system/diocesan-ordinaries'))
            ->with('success', lang('System.diocesanOrdinaryRetirementScheduled'));
    }

    public function succession(int $dioceseId)
    {
        if ($redirect = $this->requirePermission('system.admin')) {
            return $redirect;
        }
        if (! $this->isSystemAdmin()) {
            return $this->forbiddenResponse(lang('App.errorForbidden'));
        }

        $rules = [
            'ended_on' => [
                'label' => lang('System.diocesanOrdinaryEndOn'),
                'rules' => 'required|valid_date[Y-m-d]',
            ],
            'evidence_reference' => [
                'label' => lang('System.diocesanOrdinaryEvidenceReference'),
                'rules' => 'required|max_length[255]',
            ],
        ];
        if (! $this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors())
                ->with('open_modal', 'successionModal' . $dioceseId);
        }

        $endedOn = (string) $this->request->getPost('ended_on');
        $service = new ClergyReviewService();
        $positionId = $service->executeSuccession(
            (int) auth()->id(),
            $dioceseId,
            $endedOn,
            (string) $this->request->getPost('evidence_reference')
        );
        if ($positionId === null) {
            return redirect()->back()->withInput()->with('error', lang('System.diocesanOrdinarySuccessionFailed'))
                ->with('open_modal', 'successionModal' . $dioceseId);
        }

        $this->audit()->log('system.diocesan_ordinary.succession', [
            'user_id' => (int) auth()->id(),
            'entity_type' => 'diocese',
            'entity_id' => $dioceseId,
            'ip_address' => $this->request->getIPAddress(),
            'user_agent' => esc($this->request->getUserAgent()->getAgentString()),
            'timestamp' => date('Y-m-d H:i:s'),
            'new_values' => [
                'position_id' => $positionId,
                'ended_on' => $endedOn,
                'delegations_revoked' => count($service->lastRevokedDelegationIds()),
            ],
        ]);

        return redirect()->to(base_url('system/diocesan-ordinaries'))
            ->with('success', lang('System.diocesanOrdinarySuccessionDone'));
    }

    private function transitionReview(int $dioceseId, string $target)
    {
        if ($redirect = $this->requirePermission('system.admin')) {
            return $redirect;
        }
        if (! $this->isSystemAdmin()) {
            return $this->forbiddenResponse(lang('App.errorForbidden'));
        }

        $rules = ['review_id' => ['label' => lang('System.ordinaryReviewTitle'), 'rules' => 'required|is_natural_no_zero']];
        if ($target === 'rejected') {
            $rules['reason'] = ['label' => lang('System.ordinaryReviewRejectReason'), 'rules' => 'required|max_length[500]'];
        }
        if (! $this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $service = new DiocesanOrdinaryReviewService();
        $reviewId = (int) $this->request->getPost('review_id');
        $review = $service->find($reviewId);
        if ($review === null || (int) $review['diocese_id'] !== $dioceseId) {
            return redirect()->to(base_url('system/diocesan-ordinaries/review/' . $dioceseId))
                ->with('error', lang('System.ordinaryReviewTransitionFailed'));
        }

        $ok = $target === 'rejected'
            ? $service->rejectReview($reviewId, (int) auth()->id(), (string) $this->request->getPost('reason'))
            : ((string) $review['status'] === 'approved'
                ? $service->supersedeApprovedReview($reviewId, (int) auth()->id())
                : $service->cancelReview($reviewId, (int) auth()->id()));
        if (! $ok) {
            return redirect()->back()->withInput()
                ->with('error', lang('System.ordinaryReviewTransitionFailed'));
        }

        $this->audit()->log('diocesan_ordinary_review.' . $target, [
            'user_id' => (int) auth()->id(),
            'entity_type' => 'diocese',
            'entity_id' => $dioceseId,
            'ip_address' => $this->request->getIPAddress(),
            'user_agent' => esc($this->request->getUserAgent()->getAgentString()),
            'timestamp' => date('Y-m-d H:i:s'),
            'new_values' => ['review_id' => $reviewId],
        ]);

        return redirect()->to(base_url('system/diocesan-ordinaries/review/' . $dioceseId))
            ->with('success', lang($target === 'rejected' ? 'System.ordinaryReviewRejected' : 'System.ordinaryReviewCancelled'));
    }

    /**
     * Eligible first-ordinary candidates: active diocesan admins with portal
     * access, no system-wide suspension, grouped later by profile diocese.
     *
     * @return list<array<string, mixed>>
     */
    private function eligibleCandidates(): array
    {
        $db = db_connect();
        $authorization = new ClergyAuthorizationService();
        $positions = new LeadershipPositionService();
        $candidateRows = $db->table('users u')
            ->select('u.id AS user_id, profile.diocese_id, profile.first_name, profile.last_name')
            ->distinct()
            ->join('profile', 'profile.user_id = u.id')
            ->join('auth_groups_users agu', 'agu.user_id = u.id')
            ->join('auth_identities ai', "ai.user_id = u.id AND ai.type = 'email_password'")
            ->where('agu.group', 'dioceseadmin')->where('u.active', 1)
            ->where('profile.portal_access', 'enabled')
            ->orderBy('profile.first_name')->orderBy('profile.last_name')
            ->get()->getResultArray();
        $candidates = [];
        foreach ($candidateRows as $candidate) {
            $personId = $positions->resolvePersonIdForUser((int) $candidate['user_id']);
            if (($personId ?? 0) > 0 && $authorization->hasSystemWideSuspension($personId)) {
                continue;
            }
            $candidates[] = $candidate;
        }

        return $candidates;
    }
}
