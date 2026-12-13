<?php

declare(strict_types=1);

namespace App\Controllers\Diocese;

use App\Controllers\BaseController;
use App\Services\ClergyAuthorizationService;
use App\Services\ClergyReviewService;
use CodeIgniter\HTTP\ResponseInterface;

class ClergyReview extends BaseController
{
    private function authorized(string $permission, int $dioceseId): bool
    {
        return $dioceseId > 0 && ! $this->requirePermission($permission)
            && (new ClergyAuthorizationService())->allows((int) auth()->id(), $permission, 'diocese', $dioceseId);
    }

    public function candidates(int $dioceseId): ResponseInterface
    {
        if (! $this->authorized('clergy.appointment.manage', $dioceseId)) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403);
        }
        // Group-only candidates are visible only through an existing diocesan
        // profile/parish link; a group by itself never establishes jurisdiction.
        $rows = db_connect()->table('clergy_transition_candidate c')
            ->distinct()
            ->select('c.id, c.source_type, c.source_id, c.user_id, c.person_id, c.proposed_order, c.proposed_office, c.scope_type, c.scope_id, c.review_status')
            ->join('parish p', "c.scope_type = 'parish' AND p.id = c.scope_id", 'left')
            ->join('profile pr', 'pr.user_id = c.user_id', 'left')
            ->join('parish pp', 'pp.id = pr.parish_id', 'left')
            ->where('c.review_status', 'pending')
            ->groupStart()
                ->groupStart()->where('c.scope_type', 'diocese')->where('c.scope_id', $dioceseId)->groupEnd()
                ->orGroupStart()->where('c.scope_type', 'parish')->where('p.diocese_id', $dioceseId)->groupEnd()
                ->orGroupStart()->where('c.scope_type', null)
                    ->groupStart()->where('pr.diocese_id', $dioceseId)->orWhere('pp.diocese_id', $dioceseId)->groupEnd()
                ->groupEnd()
            ->groupEnd()->orderBy('c.id', 'ASC')->get()->getResultArray();
        return $this->jsonResponse(['success' => true, 'message' => 'Review candidates loaded.', 'data' => $rows]);
    }

    /**
     * Parish-initiated appointment requests in this diocese's review queue.
     * Jurisdiction is read from the row's own diocese_id — the request
     * body can never move a request across dioceses.
     */
    public function appointmentRequests(int $dioceseId): ResponseInterface
    {
        if (! $this->authorized('clergy.appointment.manage', $dioceseId)) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403);
        }
        if (! db_connect()->tableExists('clergy_appointment_request')) {
            return $this->jsonResponse(['success' => true, 'message' => 'Appointment requests loaded.', 'data' => []]);
        }
        $rows = db_connect()->table('clergy_appointment_request r')
            ->select('r.id, r.person_id, r.parish_id, r.proposed_office, r.review_status, r.created_at, r.reviewed_at,
                p.first_name, p.last_name, pa.name AS parish_name')
            ->join('person p', 'p.id = r.person_id', 'left')
            ->join('parish pa', 'pa.id = r.parish_id', 'left')
            ->where('r.diocese_id', $dioceseId)
            ->orderBy('r.id', 'ASC')->get()->getResultArray();
        return $this->jsonResponse(['success' => true, 'message' => 'Appointment requests loaded.', 'data' => $rows]);
    }

    public function reviewAppointmentRequest(int $dioceseId, int $requestId): ResponseInterface
    {
        if (! $this->authorized('clergy.appointment.manage', $dioceseId)) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403);
        }
        if (! $this->validate([
            'decision' => 'required|in_list[approved,rejected]',
            'reason_code' => 'permit_empty|max_length[32]',
        ])) {
            return $this->jsonResponse($this->apiErrorPayload('Invalid appointment decision.', 422, 'VALIDATION_FAILED', $this->validator->getErrors()), 422);
        }
        $result = (new ClergyReviewService())->reviewAppointmentRequest(
            $requestId, $dioceseId, (string) $this->request->getPost('decision'),
            $this->request->getPost('reason_code') ?: null, (int) auth()->id()
        );
        if ($result === null) {
            return $this->jsonResponse($this->apiErrorPayload('Request is out of scope, already reviewed or ineligible.', 409, 'REQUEST_CONFLICT'), 409);
        }
        $this->audit()->log('clergy.appointment_request.review', [
            'entity_type' => 'clergy_appointment_request', 'entity_id' => $requestId,
            'diocese_id' => $dioceseId,
        ]);
        return $this->jsonResponse([
            'success' => true,
            'message' => $result > 0 ? 'Appointment request approved; position activated.' : 'Appointment request rejected.',
            'data' => $result > 0 ? ['position_id' => $result] : null,
        ]);
    }

    public function reviewCandidate(int $candidateId, int $dioceseId): ResponseInterface
    {
        if (! $this->authorized('clergy.ordination.verify', $dioceseId)) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403);
        }
        if (! $this->validate([
            'decision' => 'required|in_list[approved,rejected]',
            'confirmed_order' => 'permit_empty|in_list[deacon,priest,bishop]',
            'reason_code' => 'permit_empty|in_list[wrong_person,invalid_order,not_in_diocese,duplicate]',
        ])) {
            return $this->jsonResponse($this->apiErrorPayload('Invalid candidate decision.', 422, 'VALIDATION_FAILED', $this->validator->getErrors()), 422);
        }
        if (! (new ClergyReviewService())->reviewCandidate(
            $candidateId, $dioceseId, (string) $this->request->getPost('decision'),
            $this->request->getPost('confirmed_order') ?: null,
            $this->request->getPost('reason_code') ?: null, (int) auth()->id()
        )) {
            return $this->jsonResponse($this->apiErrorPayload('Candidate has conflicting, missing or out-of-scope evidence.', 409, 'CANDIDATE_CONFLICT'), 409);
        }
        $this->audit()->log('clergy.transition_candidate.review', [
            'entity_type' => 'clergy_transition_candidate', 'entity_id' => $candidateId,
            'diocese_id' => $dioceseId,
        ]);
        return $this->jsonResponse(['success' => true, 'message' => 'Candidate reviewed; no access was granted.']);
    }

    public function verifyOrdination(int $dioceseId): ResponseInterface
    {
        if (! $this->authorized('clergy.ordination.verify', $dioceseId)) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403);
        }
        $order = (string) $this->request->getPost('order_code');
        if (! $this->validate([
            'person_id' => 'required|is_natural_no_zero|is_not_unique[person.id]',
            'order_code' => 'required|in_list[deacon,priest,bishop]',
            'deacon_track' => $order === 'deacon' ? 'required|in_list[vocational,transitional]' : 'permit_empty|in_list[vocational,transitional]',
            'ordained_on' => 'required|valid_date',
            'evidence_reference' => 'required|max_length[255]',
        ])) {
            return $this->jsonResponse($this->apiErrorPayload('Invalid ordination evidence.', 422, 'VALIDATION_FAILED', $this->validator->getErrors()), 422);
        }
        if ($order !== 'deacon' && trim((string) $this->request->getPost('deacon_track')) !== '') {
            return $this->jsonResponse($this->apiErrorPayload('Invalid ordination evidence.', 422, 'VALIDATION_FAILED', [
                'deacon_track' => 'Deacon track applies only to deacon ordinations.',
            ]), 422);
        }
        $personId = (int) $this->request->getPost('person_id');
        $review = new ClergyReviewService();
        $missingOrder = $review->missingOrdinationPrerequisite($personId, $order);
        if ($missingOrder !== null) {
            $message = $missingOrder === 'deacon'
                ? 'Priest ordination requires a verified deacon ordination first.'
                : 'Bishop ordination requires a verified priest ordination first.';
            return $this->jsonResponse($this->apiErrorPayload(
                $message,
                409,
                'ORDINATION_PREREQUISITE_MISSING',
                ['required_order' => $missingOrder]
            ), 409);
        }
        if (in_array($order, ['priest', 'bishop'], true) && ! $review->ordinationDateIsAfterRequiredPriorOrder(
            $personId,
            $order,
            (string) $this->request->getPost('ordained_on')
        )) {
            $requiredOrder = $order === 'priest' ? 'deacon' : 'priest';
            $message = $order === 'priest'
                ? 'Priest ordination date must be later than the verified deacon ordination date.'
                : 'Bishop ordination date must be later than the verified priest ordination date.';
            return $this->jsonResponse($this->apiErrorPayload(
                $message,
                409,
                'ORDINATION_DATE_SEQUENCE',
                ['required_order' => $requiredOrder]
            ), 409);
        }
        $id = $review->verifyOrdination(
            $personId, $dioceseId, (string) $this->request->getPost('order_code'),
            $this->request->getPost('deacon_track') ?: null,
            $this->request->getPost('ordained_on') ?: null,
            (string) $this->request->getPost('evidence_reference'), (int) auth()->id()
        );
        if ($id === null) {
            return $this->jsonResponse($this->apiErrorPayload('Verification conflicts with eligibility or existing evidence.', 409, 'ORDINATION_CONFLICT'), 409);
        }
        $this->audit()->log('clergy.ordination.verify', [
            'entity_type' => 'clergy_ordination', 'entity_id' => $id, 'diocese_id' => $dioceseId,
        ]);
        return $this->jsonResponse(['success' => true, 'message' => 'Ordination verified.', 'data' => ['id' => $id]], 201);
    }

    public function completeOrdinationDate(int $dioceseId): ResponseInterface
    {
        if (! $this->authorized('clergy.ordination.verify', $dioceseId)) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403);
        }
        if (! $this->validate([
            'person_id' => 'required|is_natural_no_zero|is_not_unique[person.id]',
            'order_code' => 'required|in_list[deacon,priest,bishop]',
            'ordained_on' => 'required|valid_date',
            'evidence_reference' => 'required|max_length[255]',
        ])) {
            return $this->jsonResponse($this->apiErrorPayload('Invalid ordination date evidence.', 422, 'VALIDATION_FAILED', $this->validator->getErrors()), 422);
        }

        $order = (string) $this->request->getPost('order_code');
        $id = (new ClergyReviewService())->completeOrdinationDate(
            (int) $this->request->getPost('person_id'),
            $dioceseId,
            $order,
            (string) $this->request->getPost('ordained_on'),
            (string) $this->request->getPost('evidence_reference'),
            (int) auth()->id()
        );
        if ($id === null) {
            return $this->jsonResponse($this->apiErrorPayload('No undated verified ordination can accept this date.', 409, 'ORDINATION_DATE_COMPLETION_CONFLICT'), 409);
        }
        $this->audit()->log('clergy.ordination.complete_date', [
            'entity_type' => 'clergy_ordination',
            'entity_id' => $id,
            'old_values' => ['ordained_on' => null],
            'new_values' => ['ordained_on' => (string) $this->request->getPost('ordained_on')],
            'meta' => [
                'diocese_id' => $dioceseId,
                'order_code' => $order,
            ],
        ]);

        return $this->jsonResponse(['success' => true, 'message' => 'Ordination date completed.', 'data' => ['id' => $id]]);
    }

    /**
     * Dismiss an evidence-less pending ordination expectation, e.g. when
     * intake staged the wrong order. Never automatic: the reviewer verifies
     * the correct order first, then explicitly clears the wrong expectation.
     */
    public function dismissOrdinationExpectation(int $dioceseId): ResponseInterface
    {
        if (! $this->authorized('clergy.ordination.verify', $dioceseId)) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403);
        }
        if (! $this->validate([
            'person_id' => 'required|is_natural_no_zero|is_not_unique[person.id]',
            'order_code' => 'required|in_list[deacon,priest,bishop]',
            'reason_code' => 'required|in_list[' . implode(',', ClergyReviewService::EXPECTATION_DISMISSAL_REASONS) . ']',
        ])) {
            return $this->jsonResponse($this->apiErrorPayload('Invalid expectation dismissal.', 422, 'VALIDATION_FAILED', $this->validator->getErrors()), 422);
        }

        $order = (string) $this->request->getPost('order_code');
        $personId = (int) $this->request->getPost('person_id');
        $reasonCode = (string) $this->request->getPost('reason_code');
        $id = (new ClergyReviewService())->dismissOrdinationExpectation(
            $personId,
            $dioceseId,
            $order,
            $reasonCode,
            (int) auth()->id()
        );
        if ($id === null) {
            return $this->jsonResponse($this->apiErrorPayload('No evidence-less pending expectation can be dismissed for this order.', 409, 'ORDINATION_EXPECTATION_CONFLICT'), 409);
        }
        // The dismissed row no longer exists, so the database audit entry
        // must itself carry what was dismissed: the person, order, and scope
        // ride in old_values and the allowlisted reason code in new_values.
        // Free-form notes never enter application or audit logs.
        $this->audit()->log('clergy.ordination.dismiss_expectation', [
            'entity_type' => 'clergy_ordination',
            'entity_id' => $id,
            'old_values' => [
                'person_id' => $personId,
                'order_code' => $order,
                'verification_status' => 'pending',
                'diocese_id' => $dioceseId,
            ],
            'new_values' => [
                'dismissed' => true,
                'reason_code' => $reasonCode,
            ],
        ]);

        return $this->jsonResponse(['success' => true, 'message' => 'Ordination expectation dismissed.', 'data' => ['id' => $id]]);
    }

    public function standing(int $dioceseId): ResponseInterface
    {
        if (! $this->authorized('clergy.ordination.verify', $dioceseId)) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403);
        }
        if (! $this->validate([
            'person_id' => 'required|is_natural_no_zero|is_not_unique[person.id]',
            'status_code' => 'required|in_list[resident,licensed,transferred,retired,suspended,inhibited]',
            'effective_from' => 'required|valid_date',
            'effective_to' => 'permit_empty|valid_date',
            'evidence_reference' => 'required|max_length[255]',
        ])) {
            return $this->jsonResponse($this->apiErrorPayload('Invalid canonical standing.', 422, 'VALIDATION_FAILED', $this->validator->getErrors()), 422);
        }
        $id = (new ClergyReviewService())->recordStanding(
            (int) $this->request->getPost('person_id'), $dioceseId,
            (string) $this->request->getPost('status_code'),
            (string) $this->request->getPost('effective_from'),
            $this->request->getPost('effective_to') ?: null,
            (string) $this->request->getPost('evidence_reference'), (int) auth()->id()
        );
        if ($id === null) {
            return $this->jsonResponse($this->apiErrorPayload('Standing could not be recorded.', 409, 'STANDING_CONFLICT'), 409);
        }
        $this->audit()->log('clergy.standing.verify', [
            'entity_type' => 'clergy_canonical_status', 'entity_id' => $id, 'diocese_id' => $dioceseId,
        ]);
        return $this->jsonResponse(['success' => true, 'message' => 'Canonical standing recorded.', 'data' => ['id' => $id]], 201);
    }

    /**
     * Lift an active suspension/inhibition by closing its effective window.
     * Jurisdiction is read from the standing row's own diocese_id — the
     * request body can never move a lift across dioceses.
     */
    public function liftStanding(int $statusId): ResponseInterface
    {
        $row = db_connect()->table('clergy_canonical_status')->where('id', $statusId)->get()->getRowArray();
        if ($row === null) {
            return $this->jsonResponse($this->apiErrorPayload('Canonical standing not found.', 404, 'STANDING_NOT_FOUND'), 404);
        }
        $dioceseId = (int) $row['diocese_id'];
        if (! $this->authorized('clergy.ordination.verify', $dioceseId)) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403);
        }
        if (! $this->validate([
            'lifted_on' => 'required|valid_date',
            'evidence_reference' => 'required|max_length[255]',
        ])) {
            return $this->jsonResponse($this->apiErrorPayload('Invalid lift evidence.', 422, 'VALIDATION_FAILED', $this->validator->getErrors()), 422);
        }
        $service = new ClergyReviewService();
        $result = $service->liftStanding(
            $statusId,
            (string) $this->request->getPost('lifted_on'),
            (string) $this->request->getPost('evidence_reference'),
            (int) auth()->id()
        );
        if ($result === null) {
            return $this->jsonResponse($this->apiErrorPayload('Standing cannot be lifted.', 409, 'STANDING_LIFT_CONFLICT'), 409);
        }
        $this->audit()->log('clergy.standing.lift', [
            'entity_type' => 'clergy_canonical_status', 'entity_id' => $statusId,
            'diocese_id' => $dioceseId,
        ]);
        $hasActiveStanding = $service->activePositiveStandingCount((int) $row['person_id'], $dioceseId) > 0;
        return $this->jsonResponse([
            'success' => true,
            'message' => 'Canonical standing lifted.',
            'data' => ['id' => $statusId, 'has_active_standing' => $hasActiveStanding],
        ]);
    }

    public function approveOffice(int $positionId): ResponseInterface
    {
        if ($this->requirePermission('clergy.appointment.manage')) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'FORBIDDEN'), 403);
        }
        if (! $this->validate(['evidence_reference' => 'required|max_length[255]'])) {
            return $this->jsonResponse($this->apiErrorPayload('Invalid approval evidence.', 422, 'VALIDATION_FAILED', $this->validator->getErrors()), 422);
        }
        // Notice offices (canon_to_ordinary, diocesan_secretary, archdeacon)
        // approve without grant provisioning; permission-bearing offices go
        // through approveOffice(). One endpoint keeps the queue UI uniform.
        $position = model('LeadershipPositionModel')->find($positionId);
        $noticeOffice = is_array($position)
            && in_array((string) ($position['role_code'] ?? ''), ClergyReviewService::NOTICE_OFFICES, true);
        $review = new ClergyReviewService();
        $evidence = (string) $this->request->getPost('evidence_reference');
        $approved = $noticeOffice
            ? $review->approveDiocesanNoticeOffice($positionId, (int) auth()->id(), $evidence)
            : $review->approveOffice($positionId, (int) auth()->id(), $evidence);
        if (! $approved) {
            return $this->jsonResponse($this->apiErrorPayload('Appointment is out of scope, ineligible or conflicts with a current incumbent.', 409, 'OFFICE_CONFLICT'), 409);
        }
        $this->audit()->log($noticeOffice ? 'clergy.notice_office.approve' : 'clergy.appointment.approve', [
            'entity_type' => 'leadership_position', 'entity_id' => $positionId,
        ]);
        return $this->jsonResponse(['success' => true, 'message' => 'Clergy office approved.']);
    }

    public function revokeOffice(int $positionId): ResponseInterface
    {
        if ($this->requirePermission('clergy.appointment.manage')) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'FORBIDDEN'), 403);
        }
        if (! service('validation')->setRules(['position_id' => 'required|is_natural_no_zero'])->run(['position_id' => $positionId])) {
            return $this->jsonResponse($this->apiErrorPayload('Invalid office ID.', 422, 'VALIDATION_FAILED'), 422);
        }
        if (! (new ClergyReviewService())->revokeOffice($positionId, (int) auth()->id())) {
            return $this->jsonResponse($this->apiErrorPayload('Appointment is not available for revocation.', 404, 'OFFICE_NOT_FOUND'), 404);
        }
        $this->audit()->log('clergy.appointment.revoke', [
            'entity_type' => 'leadership_position', 'entity_id' => $positionId,
        ]);
        return $this->jsonResponse(['success' => true, 'message' => 'Clergy office revoked.']);
    }

    public function approveMissionOffice(int $positionId): ResponseInterface
    {
        if ($this->requirePermission('clergy.appointment.manage')) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'FORBIDDEN'), 403);
        }
        if (! $this->validate(['evidence_reference' => 'required|max_length[255]'])) {
            return $this->jsonResponse($this->apiErrorPayload('Invalid mission appointment evidence.', 422, 'VALIDATION_FAILED', $this->validator->getErrors()), 422);
        }
        $position = model('LeadershipPositionModel')->find($positionId);
        if (! is_array($position) || $position['scope_type'] !== 'parish') {
            return $this->jsonResponse($this->apiErrorPayload('Mission office not found.', 404, 'OFFICE_NOT_FOUND'), 404);
        }
        if (! (new ClergyReviewService())->approveLayOffice($positionId, (int) auth()->id(),
            (string) $this->request->getPost('evidence_reference'), (int) $position['parish_id'], true)) {
            return $this->jsonResponse($this->apiErrorPayload('Mission office is out of scope or ineligible.', 409, 'OFFICE_CONFLICT'), 409);
        }
        $this->audit()->log('governance.mission_office.approve', [
            'entity_type' => 'leadership_position', 'entity_id' => $positionId,
            'parish_id' => (int) $position['parish_id'],
        ]);
        return $this->jsonResponse(['success' => true, 'message' => 'Mission governance appointment approved.']);
    }

    public function delegate(int $dioceseId): ResponseInterface
    {
        if (! $this->authorized('governance.diocese.approve', $dioceseId)) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403);
        }
        if (! $this->validate([
            'user_id' => 'required|is_natural_no_zero|is_not_unique[users.id]',
            'permission' => 'required|in_list[governance.diocese.approve,clergy.ordination.verify,clergy.appointment.manage,clergy.transfer.sign,clergy.transfer.process]',
            'ends_on' => 'required|valid_date',
            'evidence_reference' => 'required|max_length[255]',
        ])) {
            return $this->jsonResponse($this->apiErrorPayload('Invalid delegation.', 422, 'VALIDATION_FAILED', $this->validator->getErrors()), 422);
        }
        $id = (new ClergyReviewService())->issueDelegation(
            (int) auth()->id(), (int) $this->request->getPost('user_id'), $dioceseId,
            (string) $this->request->getPost('permission'),
            (string) $this->request->getPost('ends_on'),
            (string) $this->request->getPost('evidence_reference')
        );
        if ($id === null) {
            return $this->jsonResponse($this->apiErrorPayload('Delegation is out of scope or ineligible.', 409, 'DELEGATION_CONFLICT'), 409);
        }
        $this->audit()->log('clergy.delegation.create', [
            'entity_type' => 'clergy_access_grant', 'entity_id' => $id, 'diocese_id' => $dioceseId,
        ]);
        return $this->jsonResponse(['success' => true, 'message' => 'Diocesan delegation recorded.', 'data' => ['id' => $id]], 201);
    }

    public function delegateVacancy(int $parishId): ResponseInterface
    {
        if ($this->requirePermission('governance.diocese.approve')) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'FORBIDDEN'), 403);
        }
        if (! $this->validate([
            'user_id' => 'required|is_natural_no_zero|is_not_unique[users.id]',
            'ends_on' => 'required|valid_date',
            'evidence_reference' => 'required|max_length[255]',
        ])) {
            return $this->jsonResponse($this->apiErrorPayload('Invalid vacancy delegation.', 422, 'VALIDATION_FAILED', $this->validator->getErrors()), 422);
        }
        $id = (new ClergyReviewService())->issueParishVacancyDelegation(
            (int) auth()->id(), (int) $this->request->getPost('user_id'), $parishId,
            (string) $this->request->getPost('ends_on'),
            (string) $this->request->getPost('evidence_reference')
        );
        if ($id === null) {
            return $this->jsonResponse($this->apiErrorPayload('Vacancy delegation is out of scope or ineligible.', 409, 'VACANCY_DELEGATION_CONFLICT'), 409);
        }
        $this->audit()->log('clergy.vacancy_delegation.create', [
            'entity_type' => 'clergy_access_grant', 'entity_id' => $id, 'parish_id' => $parishId,
        ]);
        return $this->jsonResponse(['success' => true, 'message' => 'Parish vacancy delegation recorded.', 'data' => ['id' => $id]], 201);
    }

    public function reportPolicy(int $dioceseId): ResponseInterface
    {
        if ($this->requirePermission('governance.diocese.approve')) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'FORBIDDEN'), 403);
        }
        if (! $this->validate([
            'enabled' => 'required|in_list[0,1]',
            'evidence_reference' => 'required|max_length[255]',
        ])) {
            return $this->jsonResponse($this->apiErrorPayload('Invalid diocesan report policy.', 422, 'VALIDATION_FAILED', $this->validator->getErrors()), 422);
        }
        $enabled = $this->request->getPost('enabled') === '1';
        if (! (new ClergyReviewService())->setReportSignaturePolicy((int) auth()->id(), $dioceseId,
            $enabled, (string) $this->request->getPost('evidence_reference'))) {
            return $this->jsonResponse($this->apiErrorPayload('Report policy requires the verified diocesan ordinary.', 403, 'SCOPE_FORBIDDEN'), 403);
        }
        $this->audit()->log('governance.report.policy', [
            'entity_type' => 'diocese', 'entity_id' => $dioceseId, 'enabled' => $enabled,
        ]);
        return $this->jsonResponse(['success' => true, 'message' => 'Diocesan report-signature policy updated.']);
    }

    public function revokeDelegation(int $grantId): ResponseInterface
    {
        if ($this->requirePermission('governance.diocese.approve')) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'FORBIDDEN'), 403);
        }
        $validation = service('validation');
        if (! $validation->setRules(['grant_id' => 'required|is_natural_no_zero'])->run(['grant_id' => $grantId])) {
            return $this->jsonResponse($this->apiErrorPayload('Invalid delegation ID.', 422, 'VALIDATION_FAILED', $validation->getErrors()), 422);
        }
        if (! (new ClergyReviewService())->revokeDelegation($grantId, (int) auth()->id())) {
            return $this->jsonResponse($this->apiErrorPayload('Delegation not found in your ordinary jurisdiction.', 404, 'DELEGATION_NOT_FOUND'), 404);
        }
        $this->audit()->log('clergy.delegation.revoke', [
            'entity_type' => 'clergy_access_grant', 'entity_id' => $grantId,
        ]);
        return $this->jsonResponse(['success' => true, 'message' => 'Diocesan delegation revoked.']);
    }
}
