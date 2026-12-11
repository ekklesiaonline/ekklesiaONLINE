<?php

declare(strict_types=1);

namespace App\Controllers\Diocese;

use App\Controllers\BaseController;
use App\Services\ClergyAuthorizationService;
use App\Services\ClergyTransferService;
use App\Services\EcclesiasticalAuthorityService;
use App\Services\StandingCommitteeService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Diocesan Letters Dimissory transfer queue and canonical action endpoints.
 *
 * Authorization is resolved server-side via EcclesiasticalAuthorityService:
 * - Installed Ordinary / active diocesan delegate (clergy.transfer.sign)
 * - Active Standing Committee member during a vacant see (attestation path)
 * - Scoped diocesan admin may view the queue read-only.
 */
class ClergyTransfers extends BaseController
{
    public function landing(): ResponseInterface
    {
        if (! auth()->loggedIn()) {
            return redirect()->to('/login');
        }

        $dioceseId = $this->resolveUserDioceseId((int) auth()->id());
        if ($dioceseId <= 0) {
            return redirect()->to('/me')->with('error', lang('Clergy.dioceseScopeRequired'));
        }

        return redirect()->to('/diocese/clergy-review/transfers/' . $dioceseId);
    }

    public function index(int $dioceseId)
    {
        if (! auth()->loggedIn()) {
            return $this->wantsJson()
                ? $this->jsonResponse($this->apiErrorPayload('Authentication required.', 401, 'UNAUTHENTICATED'), 401)
                : redirect()->to('/login');
        }

        $userId = (int) auth()->id();
        if ($dioceseId <= 0 || ! $this->canViewDioceseQueue($userId, $dioceseId)) {
            return $this->wantsJson()
                ? $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403)
                : redirect()->to('/me')->with('error', lang('Clergy.transferScopeForbidden'));
        }

        $direction = (string) ($this->request->getGet('direction') ?? 'all');
        if (! in_array($direction, ['all', 'outgoing', 'incoming'], true)) {
            $direction = 'all';
        }
        $status = trim((string) ($this->request->getGet('status') ?? ''));

        $authorityService = new EcclesiasticalAuthorityService();
        $committeeService = new StandingCommitteeService();
        $transferService = new ClergyTransferService(null, null, $authorityService, $committeeService);

        $authority = $authorityService->authorityFor($dioceseId);
        $transfers = $transferService->listForDiocese($dioceseId, $direction, $status !== '' ? $status : null);
        $canActDirectly = $authorityService->canActDirectly($userId, $dioceseId);
        $committeeSeat = $authorityService->canActAsCommitteeMember($userId, $dioceseId);
        $canProcess = $authorityService->canProcessTransfers($userId, $dioceseId);

        // Enrich open rows with attestations, disciplinary history (for outgoing requested),
        // and sending consequences (for incoming issued).
        foreach ($transfers as &$row) {
            $row['attestations'] = $transferService->listAttestations((int) $row['id']);
            $row['is_outgoing'] = (int) $row['from_diocese_id'] === $dioceseId;
            $row['is_incoming'] = (int) $row['to_diocese_id'] === $dioceseId;
            $row['can_record_receipt'] = $row['is_incoming'] && $row['status_code'] === 'issued'
                && $authorityService->canRecordTransferReceipt($userId, $dioceseId, (int) $row['person_id']);
            $row['can_acknowledge_intent'] = $row['is_incoming'] && $row['status_code'] === 'requested'
                && empty($row['intent_acknowledged_at'])
                && ($authorityService->canActDirectly($userId, $dioceseId, (int) $row['person_id'])
                    || $authorityService->canProcessTransfers($userId, $dioceseId, (int) $row['person_id'])
                    || $authorityService->canActAsCommitteeMember($userId, $dioceseId, (int) $row['person_id']) !== null);
            if ($row['is_outgoing'] && $row['status_code'] === 'requested') {
                $row['recent_discipline'] = $transferService->recentDisciplinaryHistory((int) $row['person_id']);
            } else {
                $row['recent_discipline'] = [];
            }
            if ($row['is_incoming'] && in_array($row['status_code'], ['issued', 'on_hold'], true)) {
                $row['sending_consequences'] = $transferService->sendingConsequences(
                    (int) $row['person_id'],
                    (int) $row['user_id'],
                    (int) $row['from_diocese_id']
                );
            } else {
                $row['sending_consequences'] = ['clergy_offices' => [], 'committee_seats' => [], 'parish_staff_roles' => []];
            }
            $row['letters_text'] = in_array($row['status_code'], ['issued', 'on_hold', 'accepted'], true)
                ? $transferService->renderLettersDimissoryText($row)
                : null;
            $row['certificate_text'] = $row['status_code'] === 'accepted' && ! empty($row['certificate_issued_on'])
                ? $transferService->renderTransferCertificateText($row)
                : null;
        }
        unset($row);

        if ($this->wantsJson()) {
            return $this->jsonResponse([
                'success' => true,
                'message' => lang('Clergy.transfersLoaded'),
                'data'    => [
                    'diocese_id'       => $dioceseId,
                    'authority'        => $authority,
                    'can_act_directly' => $canActDirectly,
                    'committee_seat'   => $committeeSeat,
                    'transfers'        => $transfers,
                ],
            ]);
        }

        $diocese = db_connect()->table('diocese')->where('id', $dioceseId)->get()->getRowArray();

        return view('Diocese\Views\ClergyTransfer/index', array_merge(
            $this->getCommonViewData(lang('Clergy.transfersTitle')),
            [
                'diocese'          => $diocese,
                'diocese_id'       => $dioceseId,
                'authority'        => $authority,
                'can_act_directly' => $canActDirectly,
                'can_process'      => $canProcess,
                'committee_seat'   => $committeeSeat,
                'transfers'        => $transfers,
                'filter_direction' => $direction,
                'filter_status'    => $status,
                'refuse_reasons'   => ClergyTransferService::REFUSE_REASONS,
                'decline_reasons'  => ClergyTransferService::DECLINE_REASONS,
            ]
        ));
    }

    public function acknowledgeIntent(int $transferId): ResponseInterface
    {
        $service = new ClergyTransferService();
        if (! $service->acknowledgeIntent($transferId, (int) auth()->id())) {
            return $this->serviceFailureResponse($service);
        }

        $this->audit()->log('clergy.transfer.intent_acknowledged', [
            'entity_type' => 'clergy_transfer',
            'entity_id'   => $transferId,
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Clergy.transferIntentAcknowledged'),
            'data'    => ['transfer_id' => $transferId],
        ]);
    }

    public function issue(int $transferId): ResponseInterface
    {
        if (! $this->validate([
            'letters_evidence_reference'  => 'required|max_length[255]',
            'pension_statement_reference' => 'required|max_length[255]',
            'good_standing_certified'     => 'required|in_list[1,true,yes,on]',
        ])) {
            return $this->jsonResponse(
                $this->apiErrorPayload(lang('Clergy.transferValidationFailed'), 422, 'VALIDATION_FAILED', $this->validator->getErrors()),
                422
            );
        }

        $service = new ClergyTransferService();
        $ok = $service->issueLetters(
            $transferId,
            (int) auth()->id(),
            (string) $this->request->getPost('letters_evidence_reference'),
            (string) $this->request->getPost('pension_statement_reference'),
            true
        );

        if (! $ok) {
            return $this->serviceFailureResponse($service);
        }

        $transfer = $service->findDetailed($transferId);
        $this->audit()->log('clergy.transfer.issued', [
            'entity_type'    => 'clergy_transfer',
            'entity_id'      => $transferId,
            'authority_type' => EcclesiasticalAuthorityService::TYPE_ORDINARY,
            'from_diocese'   => (int) ($transfer['from_diocese_id'] ?? 0),
            'to_diocese'     => (int) ($transfer['to_diocese_id'] ?? 0),
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Clergy.transferIssuedSuccess'),
            'data'    => ['transfer_id' => $transferId, 'status_code' => 'issued'],
        ]);
    }

    public function refuse(int $transferId): ResponseInterface
    {
        if (! $this->validate([
            'reason_code'        => 'required|in_list[' . implode(',', ClergyTransferService::REFUSE_REASONS) . ']',
            'evidence_reference' => 'required|max_length[255]',
        ])) {
            return $this->jsonResponse(
                $this->apiErrorPayload(lang('Clergy.transferValidationFailed'), 422, 'VALIDATION_FAILED', $this->validator->getErrors()),
                422
            );
        }

        $reasonCode = (string) $this->request->getPost('reason_code');
        $service = new ClergyTransferService();
        if (! $service->refuseIssuance(
            $transferId,
            (int) auth()->id(),
            $reasonCode,
            (string) $this->request->getPost('evidence_reference')
        )) {
            return $this->serviceFailureResponse($service);
        }

        $this->audit()->log('clergy.transfer.refused', [
            'entity_type' => 'clergy_transfer',
            'entity_id'   => $transferId,
            'reason_code' => $reasonCode,
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Clergy.transferRefusedSuccess'),
            'data'    => ['transfer_id' => $transferId, 'status_code' => 'refused'],
        ]);
    }

    public function receive(int $transferId): ResponseInterface
    {
        if (! $this->validate([
            'received_on' => 'required|valid_date[Y-m-d]',
        ])) {
            return $this->jsonResponse(
                $this->apiErrorPayload(lang('Clergy.transferValidationFailed'), 422, 'VALIDATION_FAILED', $this->validator->getErrors()),
                422
            );
        }

        $receivedOn = (string) $this->request->getPost('received_on');
        $service = new ClergyTransferService();
        if (! $service->markReceived($transferId, (int) auth()->id(), $receivedOn)) {
            return $this->serviceFailureResponse($service);
        }

        $this->audit()->log('clergy.transfer.received', [
            'entity_type' => 'clergy_transfer',
            'entity_id'   => $transferId,
            'received_on' => $receivedOn,
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Clergy.transferReceivedSuccess'),
            'data'    => ['transfer_id' => $transferId, 'received_on' => $receivedOn],
        ]);
    }

    public function hold(int $transferId): ResponseInterface
    {
        if (! $this->validate([
            'evidence_reference' => 'required|max_length[255]',
        ])) {
            return $this->jsonResponse(
                $this->apiErrorPayload(lang('Clergy.transferValidationFailed'), 422, 'VALIDATION_FAILED', $this->validator->getErrors()),
                422
            );
        }

        $service = new ClergyTransferService();
        if (! $service->placeOnHold($transferId, (int) auth()->id(), (string) $this->request->getPost('evidence_reference'))) {
            return $this->serviceFailureResponse($service);
        }

        $this->audit()->log('clergy.transfer.held', [
            'entity_type'                 => 'clergy_transfer',
            'entity_id'                   => $transferId,
            'reason_code'                 => 'credible_information',
            'cleared_accept_attestations' => $service->lastClearedAttestationCount(),
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Clergy.transferHeldSuccess'),
            'data'    => ['transfer_id' => $transferId, 'status_code' => 'on_hold'],
        ]);
    }

    public function resume(int $transferId): ResponseInterface
    {
        if (! $this->validate([
            'evidence_reference' => 'required|max_length[255]',
        ])) {
            return $this->jsonResponse(
                $this->apiErrorPayload(lang('Clergy.transferValidationFailed'), 422, 'VALIDATION_FAILED', $this->validator->getErrors()),
                422
            );
        }

        $service = new ClergyTransferService();
        if (! $service->resumeFromHold($transferId, (int) auth()->id(), (string) $this->request->getPost('evidence_reference'))) {
            return $this->serviceFailureResponse($service);
        }

        $this->audit()->log('clergy.transfer.resumed', [
            'entity_type' => 'clergy_transfer',
            'entity_id'   => $transferId,
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Clergy.transferResumedSuccess'),
            'data'    => ['transfer_id' => $transferId, 'status_code' => 'issued'],
        ]);
    }

    public function accept(int $transferId): ResponseInterface
    {
        if (! $this->validate([
            'acceptance_evidence_reference' => 'required|max_length[255]',
            'prior_refusal_cleared'         => 'required|in_list[1,true,yes,on]',
            'received_on'                   => 'permit_empty|valid_date[Y-m-d]',
        ])) {
            return $this->jsonResponse(
                $this->apiErrorPayload(lang('Clergy.transferValidationFailed'), 422, 'VALIDATION_FAILED', $this->validator->getErrors()),
                422
            );
        }

        $receivedOn = trim((string) ($this->request->getPost('received_on') ?? ''));
        $service = new ClergyTransferService();
        $ok = $service->acceptLetters(
            $transferId,
            (int) auth()->id(),
            (string) $this->request->getPost('acceptance_evidence_reference'),
            true,
            $receivedOn !== '' ? $receivedOn : null
        );

        if (! $ok) {
            return $this->serviceFailureResponse($service);
        }

        $this->audit()->log('clergy.transfer.accepted', [
            'entity_type'     => 'clergy_transfer',
            'entity_id'       => $transferId,
            'authority_type'  => EcclesiasticalAuthorityService::TYPE_ORDINARY,
            'ended_positions' => count($service->lastEndedPositionIds()),
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Clergy.transferAcceptedSuccess'),
            'data'    => [
                'transfer_id'     => $transferId,
                'status_code'     => 'accepted',
                'ended_positions' => $service->lastEndedPositionIds(),
            ],
        ]);
    }

    public function decline(int $transferId): ResponseInterface
    {
        if (! $this->validate([
            'reason_code'        => 'required|in_list[' . implode(',', ClergyTransferService::DECLINE_REASONS) . ']',
            'evidence_reference' => 'required|max_length[255]',
        ])) {
            return $this->jsonResponse(
                $this->apiErrorPayload(lang('Clergy.transferValidationFailed'), 422, 'VALIDATION_FAILED', $this->validator->getErrors()),
                422
            );
        }

        $reasonCode = (string) $this->request->getPost('reason_code');
        $service = new ClergyTransferService();
        if (! $service->declineLetters(
            $transferId,
            (int) auth()->id(),
            $reasonCode,
            (string) $this->request->getPost('evidence_reference')
        )) {
            return $this->serviceFailureResponse($service);
        }

        $this->audit()->log('clergy.transfer.declined', [
            'entity_type' => 'clergy_transfer',
            'entity_id'   => $transferId,
            'reason_code' => $reasonCode,
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Clergy.transferDeclinedSuccess'),
            'data'    => ['transfer_id' => $transferId, 'status_code' => 'declined'],
        ]);
    }

    public function attest(int $transferId): ResponseInterface
    {
        if (! $this->validate([
            'action'                      => 'required|in_list[issue,refuse,accept,decline,resume]',
            'meeting_date'                => 'required|valid_date[Y-m-d]',
            'minutes_reference'           => 'required|max_length[255]',
            'evidence_reference'          => 'required|max_length[255]',
            'pension_statement_reference' => 'permit_empty|max_length[255]',
            'good_standing_certified'     => 'permit_empty|in_list[0,1,true,false,yes,on]',
            'prior_refusal_cleared'       => 'permit_empty|in_list[0,1,true,false,yes,on]',
            'received_on'                 => 'permit_empty|valid_date[Y-m-d]',
            'reason_code'                 => 'permit_empty|max_length[32]',
        ])) {
            return $this->jsonResponse(
                $this->apiErrorPayload(lang('Clergy.transferValidationFailed'), 422, 'VALIDATION_FAILED', $this->validator->getErrors()),
                422
            );
        }

        $action = (string) $this->request->getPost('action');
        $extra = [
            'pension_statement_reference' => trim((string) ($this->request->getPost('pension_statement_reference') ?? '')),
            'good_standing_certified'     => in_array((string) ($this->request->getPost('good_standing_certified') ?? ''), ['1', 'true', 'yes', 'on'], true),
            'prior_refusal_cleared'       => in_array((string) ($this->request->getPost('prior_refusal_cleared') ?? ''), ['1', 'true', 'yes', 'on'], true),
            'received_on'                 => trim((string) ($this->request->getPost('received_on') ?? '')),
            'reason_code'                 => trim((string) ($this->request->getPost('reason_code') ?? '')),
        ];

        $service = new ClergyTransferService();
        $result = $service->attest(
            $transferId,
            $action,
            (int) auth()->id(),
            (string) $this->request->getPost('meeting_date'),
            (string) $this->request->getPost('minutes_reference'),
            (string) $this->request->getPost('evidence_reference'),
            $extra
        );

        if (! $result['ok']) {
            return $this->serviceFailureResponse($service, $result['code'], $result['message']);
        }

        $this->audit()->log('clergy.transfer.attested', [
            'entity_type'       => 'clergy_transfer',
            'entity_id'         => $transferId,
            'action'            => $action,
            'attestation_count' => $result['attestation_count'],
            'threshold'         => $result['threshold'],
            'executed'          => $result['executed'],
        ]);

        if ($result['executed']) {
            $auditEvent = match ($action) {
                'issue'   => 'clergy.transfer.issued',
                'refuse'  => 'clergy.transfer.refused',
                'accept'  => 'clergy.transfer.accepted',
                'decline' => 'clergy.transfer.declined',
                'resume'  => 'clergy.transfer.resumed',
            };
            $this->audit()->log($auditEvent, [
                'entity_type'       => 'clergy_transfer',
                'entity_id'         => $transferId,
                'authority_type'    => EcclesiasticalAuthorityService::TYPE_STANDING_COMMITTEE,
                'attestation_count' => $result['attestation_count'],
            ]);
        }

        $executedMessage = match ($action) {
            'issue'   => lang('Clergy.transferIssuedSuccess'),
            'refuse'  => lang('Clergy.transferRefusedSuccess'),
            'accept'  => lang('Clergy.transferAcceptedSuccess'),
            'decline' => lang('Clergy.transferDeclinedSuccess'),
            'resume'  => lang('Clergy.transferResumedSuccess'),
        };

        return $this->jsonResponse([
            'success' => true,
            'message' => $result['executed'] ? $executedMessage : lang('Clergy.transferAttestationRecorded'),
            'data'    => [
                'transfer_id'       => $transferId,
                'action'            => $action,
                'executed'          => $result['executed'],
                'attestation_count' => $result['attestation_count'],
                'threshold'         => $result['threshold'],
                'snapshot_size'     => $result['snapshot_size'],
                'status_code'       => $result['status_code'],
            ],
        ]);
    }

    public function issueCertificate(int $transferId): ResponseInterface
    {
        if (! $this->validate([
            'certificate_issued_on' => 'permit_empty|valid_date[Y-m-d]',
        ])) {
            return $this->jsonResponse(
                $this->apiErrorPayload(lang('Clergy.transferValidationFailed'), 422, 'VALIDATION_FAILED', $this->validator->getErrors()),
                422
            );
        }

        $issuedOn = trim((string) ($this->request->getPost('certificate_issued_on') ?? ''));
        $service = new ClergyTransferService();
        if (! $service->issueTransferCertificate($transferId, (int) auth()->id(), $issuedOn !== '' ? $issuedOn : null)) {
            return $this->serviceFailureResponse($service);
        }

        $detailed = $service->findDetailed($transferId);
        $certDate = (string) ($detailed['certificate_issued_on'] ?? ($issuedOn !== '' ? $issuedOn : date('Y-m-d')));

        $this->audit()->log('clergy.transfer.certificate_issued', [
            'entity_type'           => 'clergy_transfer',
            'entity_id'             => $transferId,
            'certificate_issued_on' => $certDate,
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Clergy.transferCertificateIssuedSuccess'),
            'data'    => [
                'transfer_id'           => $transferId,
                'certificate_issued_on' => $certDate,
            ],
        ]);
    }

    private function canViewDioceseQueue(int $userId, int $dioceseId): bool
    {
        $authority = new EcclesiasticalAuthorityService();
        if ($authority->isExcludedElevatedAdmin($userId)) {
            return false;
        }
        if ($authority->canViewTransfers($userId, $dioceseId)) {
            return true;
        }

        $user = auth()->user();
        if ($user !== null && $user->can('diocese.admin') && $this->resolveAdminDioceseId($userId) === $dioceseId) {
            return true;
        }

        return false;
    }

    private function resolveUserDioceseId(int $userId): int
    {
        $db = db_connect();
        $today = date('Y-m-d');

        // 1. Installed Ordinary or active Standing Committee seat.
        $seat = $db->table('leadership_position')
            ->select('diocese_id')
            ->where('user_id', $userId)
            ->where('scope_type', 'diocese')
            ->where('diocese_id IS NOT NULL', null, false)
            ->where('active', 1)
            ->where('revoked_at IS NULL', null, false)
            ->whereIn('role_code', array_merge(['diocesan_bishop'], StandingCommitteeService::ROLE_CODES))
            ->groupStart()->where('started_at IS NULL', null, false)->orWhere('started_at <=', $today)->groupEnd()
            ->groupStart()->where('ended_at IS NULL', null, false)->orWhere('ended_at >=', $today)->groupEnd()
            ->orderBy('id', 'ASC')
            ->get()
            ->getRowArray();

        if (is_array($seat) && (int) ($seat['diocese_id'] ?? 0) > 0) {
            return (int) $seat['diocese_id'];
        }

        // 2. Effective diocesan transfer or verification grant.
        if ($db->tableExists('clergy_access_grant')) {
            $now = date('Y-m-d H:i:s');
            $grants = $db->table('clergy_access_grant')
                ->select('scope_id')
                ->where('user_id', $userId)
                ->where('scope_type', 'diocese')
                ->whereIn('permission', ['clergy.transfer.process', 'clergy.transfer.sign', 'clergy.ordination.verify'])
                ->where('starts_at <=', $now)
                ->groupStart()->where('ends_at', null)->orWhere('ends_at >=', $now)->groupEnd()
                ->where('revoked_at', null)
                ->orderBy('id', 'ASC')
                ->get()
                ->getResultArray();
            $authority = new EcclesiasticalAuthorityService();
            foreach ($grants as $grant) {
                $dioceseId = (int) ($grant['scope_id'] ?? 0);
                if ($dioceseId > 0 && $authority->canViewTransfers($userId, $dioceseId)) {
                    return $dioceseId;
                }
            }
        }

        return $this->resolveAdminDioceseId($userId);
    }

    private function resolveAdminDioceseId(int $userId): int
    {
        try {
            $row = model('DioceseAdminPrimaryModel')->getByUser($userId);
            if (! empty($row['diocese_id'])) {
                return (int) $row['diocese_id'];
            }
        } catch (\Throwable $e) {
            // Fall through to profile lookup.
        }

        $profile = db_connect()->table('profile')->select('diocese_id')->where('user_id', $userId)->get()->getRowArray();

        return (int) ($profile['diocese_id'] ?? 0);
    }

    private function wantsJson(): bool
    {
        return $this->request->isAJAX()
            || str_contains(strtolower((string) $this->request->getHeaderLine('Accept')), 'application/json');
    }

    private function serviceFailureResponse(ClergyTransferService $service, ?string $code = null, ?string $message = null): ResponseInterface
    {
        $errorCode = $code ?? $service->lastErrorCode() ?? 'TRANSFER_CONFLICT';
        $errorMessage = $message ?? $service->lastErrorMessage() ?? lang('Clergy.transferActionFailed');

        $status = match ($errorCode) {
            'NOT_FOUND' => 404,
            'AUTHORITY_REQUIRED', 'FORBIDDEN', 'COMMITTEE_SEAT_REQUIRED', 'STANDING_COMMITTEE_NOT_AUTHORITY' => 403,
            'INVALID_DATE', 'INVALID_REASON_CODE', 'INVALID_ACTION', 'INVALID_MEETING_DATE',
            'LETTERS_EVIDENCE_REQUIRED', 'PENSION_STATEMENT_REQUIRED', 'GOOD_STANDING_CERTIFICATION_REQUIRED',
            'ACCEPTANCE_EVIDENCE_REQUIRED', 'PRIOR_REFUSAL_CLEARANCE_REQUIRED', 'EVIDENCE_REQUIRED',
            'MINUTES_REFERENCE_REQUIRED', 'CURE_DECLINE_DISALLOWED' => 422,
            default => 409,
        };

        return $this->jsonResponse($this->apiErrorPayload($errorMessage, $status, $errorCode), $status);
    }
}
