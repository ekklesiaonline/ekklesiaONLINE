<?php

declare(strict_types=1);

namespace Diocese\Controllers;

use App\Controllers\BaseController;
use App\Models\ClergyTransferAttestationModel;
use App\Models\ClergyTransferModel;
use App\Services\ClergyTransferService;
use App\Services\EcclesiasticalAuthorityService;
use App\Services\StandingCommitteeService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Diocesan Letters Dimissory transfer queue, dossier, intake, and canonical action endpoints.
 *
 * Authorization is resolved server-side via EcclesiasticalAuthorityService:
 * - Elevated admins (systemadmin, provinceadmin) are hard-excluded
 * - Installed Ordinary / active diocesan delegate (clergy.transfer.sign / clergy.transfer.process)
 * - Active Standing Committee member during a vacant see (attestation path)
 * - Scoped diocesan admin may view the queue read-only and process non-signing intake/delivery.
 */
class ClergyTransfers extends BaseController
{
    public function landing(): ResponseInterface
    {
        $result = $this->index(null);

        return $result instanceof ResponseInterface
            ? $result
            : $this->response->setBody((string) $result);
    }

    public function index(?int $dioceseId = null)
    {
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

        $userId = (int) auth()->id();
        if ($dioceseId === null || $dioceseId <= 0) {
            $dioceseId = $this->resolveUserDioceseId($userId);
            if ($dioceseId <= 0) {
                return $this->wantsJson()
                    ? $this->jsonResponse($this->apiErrorPayload(lang('Clergy.dioceseScopeRequired'), 403, 'SCOPE_FORBIDDEN'), 403)
                    : redirect()->to('/me')->with('error', lang('Clergy.dioceseScopeRequired'));
            }
        }

        if (! $this->canViewDioceseQueue($userId, $dioceseId)) {
            return $this->wantsJson()
                ? $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403)
                : redirect()->to('/me')->with('error', lang('Clergy.transferScopeForbidden'));
        }

        $direction = (string) ($this->request->getGet('direction') ?? 'all');
        if (! in_array($direction, ['all', 'outgoing', 'incoming'], true)) {
            $direction = 'all';
        }
        $status = trim((string) ($this->request->getGet('status') ?? ''));
        $search = trim((string) ($this->request->getGet('q') ?? ''));
        $page = max(1, (int) ($this->request->getGet('page') ?? 1));
        $perPageRaw = (int) ($this->request->getGet('per_page') ?? 10);
        $perPage = in_array($perPageRaw, [10, 25, 50, 100], true) ? $perPageRaw : 10;

        $authorityService = new EcclesiasticalAuthorityService();
        $committeeService = new StandingCommitteeService();
        $transferService = new ClergyTransferService(null, null, $authorityService, $committeeService);
        $transferModel = new ClergyTransferModel();
        $attestationModel = new ClergyTransferAttestationModel();

        $authority = $authorityService->authorityFor($dioceseId);
        $summary = $transferModel->countSummaryForDiocese($dioceseId);
        $paginated = $transferService->listForDiocesePaginated(
            $dioceseId,
            $direction,
            $status !== '' ? $status : null,
            $search !== '' ? $search : null,
            $page,
            $perPage
        );
        $transfers = $paginated['rows'];

        $canActDirectly = $authorityService->canActDirectly($userId, $dioceseId);
        $committeeSeat = $authorityService->canActAsCommitteeMember($userId, $dioceseId);
        $canProcess = $authorityService->canProcessTransfers($userId, $dioceseId);

        $transferIds = array_values(array_filter(array_map(
            static fn (array $r): int => (int) ($r['id'] ?? 0),
            $transfers
        )));
        $attestationsByTransfer = $attestationModel->listGroupedByTransferIds($transferIds);

        foreach ($transfers as &$row) {
            $tid = (int) ($row['id'] ?? 0);
            $personId = (int) ($row['person_id'] ?? 0);
            $statusCode = (string) ($row['status_code'] ?? '');
            $isOutgoing = (int) ($row['from_diocese_id'] ?? 0) === $dioceseId;
            $isIncoming = (int) ($row['to_diocese_id'] ?? 0) === $dioceseId;
            $canProcessRow = $authorityService->canProcessTransfers($userId, $dioceseId, $personId);

            $row['attestations'] = $attestationsByTransfer[$tid] ?? [];
            $row['is_outgoing'] = $isOutgoing;
            $row['is_incoming'] = $isIncoming;
            $row['can_prepare'] = $isOutgoing && $statusCode === 'requested' && $canProcessRow;
            $row['can_deliver'] = $isOutgoing && $statusCode === 'issued' && $canProcessRow;
            $row['can_withdraw'] = $isOutgoing && $statusCode === 'requested' && $canProcessRow;
            $row['can_record_receipt'] = $isIncoming && $statusCode === 'issued'
                && $authorityService->canRecordTransferReceipt($userId, $dioceseId, $personId);
            $row['can_acknowledge_intent'] = $isIncoming && $statusCode === 'requested'
                && empty($row['intent_acknowledged_at'])
                && ($authorityService->canActDirectly($userId, $dioceseId, $personId)
                    || $canProcessRow
                    || $authorityService->canActAsCommitteeMember($userId, $dioceseId, $personId) !== null);

            $row['recent_discipline'] = ($isOutgoing && $statusCode === 'requested')
                ? $transferService->recentDisciplinaryHistory($personId)
                : [];

            $row['sending_consequences'] = ($isIncoming && in_array($statusCode, ['issued', 'on_hold'], true))
                ? $transferService->sendingConsequences(
                    $personId,
                    (int) ($row['user_id'] ?? 0),
                    (int) ($row['from_diocese_id'] ?? 0)
                )
                : ['clergy_offices' => [], 'committee_seats' => [], 'parish_staff_roles' => []];

            $row['letters_text'] = in_array($statusCode, ['issued', 'on_hold', 'accepted'], true)
                ? $transferService->renderLettersDimissoryText($row)
                : null;
            $row['certificate_text'] = $statusCode === 'accepted' && ! empty($row['certificate_issued_on'])
                ? $transferService->renderTransferCertificateText($row)
                : null;
        }
        unset($row);

        $pagination = [
            'total'       => $paginated['total'],
            'page'        => $paginated['page'],
            'per_page'    => $paginated['per_page'],
            'total_pages' => $paginated['total_pages'],
        ];

        if ($this->wantsJson()) {
            return $this->jsonResponse([
                'success' => true,
                'message' => lang('Clergy.transfersLoaded'),
                'data'    => [
                    'diocese_id'       => $dioceseId,
                    'authority'        => $authority,
                    'can_act_directly' => $canActDirectly,
                    'can_process'      => $canProcess,
                    'committee_seat'   => $committeeSeat,
                    'summary'          => $summary,
                    'pagination'       => $pagination,
                    'transfers'        => $transfers,
                ],
            ]);
        }

        $db = db_connect();
        $diocese = $db->table('diocese')->where('id', $dioceseId)->get()->getRowArray();

        $hasDioceseDeletedAt = $db->fieldExists('deleted_at', 'diocese');
        $dioceseBuilder = $db->table('diocese')->select('id, name')->where('id !=', $dioceseId);
        if ($hasDioceseDeletedAt) {
            $dioceseBuilder->where('deleted_at IS NULL', null, false);
        }
        $dioceses = $dioceseBuilder->orderBy('name', 'ASC')->get()->getResultArray();

        return view('Diocese\Views\ClergyTransfer/index', array_merge(
            $this->getCommonViewData(lang('Clergy.transfersTitle')),
            [
                'diocese'               => $diocese,
                'diocese_id'            => $dioceseId,
                'dioceses'              => $dioceses,
                'authority'             => $authority,
                'can_act_directly'      => $canActDirectly,
                'can_process'           => $canProcess,
                'committee_seat'        => $committeeSeat,
                'summary'               => $summary,
                'pagination'            => $pagination,
                'transfers'             => $transfers,
                'filter_direction'      => $direction,
                'filter_status'         => $status,
                'filter_q'              => $search,
                'refuse_reasons'        => ClergyTransferService::REFUSE_REASONS,
                'decline_reasons'       => ClergyTransferService::DECLINE_REASONS,
                'signification_methods' => ClergyTransferModel::SIGNIFICATION_METHODS,
                'delivery_methods'      => ClergyTransferModel::DELIVERY_METHODS,
            ]
        ));
    }

    public function clergySearch(): ResponseInterface
    {
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

        $userId = (int) auth()->id();
        $dioceseId = (int) ($this->request->getGet('diocese_id') ?? 0);
        if ($dioceseId <= 0) {
            $dioceseId = $this->resolveUserDioceseId($userId);
        }

        $authority = new EcclesiasticalAuthorityService();
        if ($dioceseId <= 0 || ! $authority->canProcessTransfers($userId, $dioceseId)) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403);
        }

        $query = trim((string) ($this->request->getGet('q') ?? ''));
        $limit = max(1, min(50, (int) ($this->request->getGet('limit') ?? 20)));

        $service = new ClergyTransferService(null, null, $authority);
        $items = $service->searchEligibleClergyForDiocese($dioceseId, $query, $limit);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Clergy.transfersLoaded'),
            'data'    => [
                'diocese_id' => $dioceseId,
                'items'      => $items,
            ],
        ]);
    }

    public function parishes(int $targetDioceseId): ResponseInterface
    {
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

        $userId = (int) auth()->id();
        $actorDioceseId = $this->resolveUserDioceseId($userId);
        $authority = new EcclesiasticalAuthorityService();
        if ($actorDioceseId <= 0 || ! $authority->canProcessTransfers($userId, $actorDioceseId)) {
            return $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403);
        }

        $db = db_connect();
        if ($targetDioceseId <= 0 || $db->table('diocese')->where('id', $targetDioceseId)->countAllResults() === 0) {
            return $this->jsonResponse($this->apiErrorPayload('Target diocese not found.', 404, 'NOT_FOUND'), 404);
        }

        $hasParishDeletedAt = $db->fieldExists('deleted_at', 'parish');
        $hasParishStatus = $db->fieldExists('status', 'parish');

        $builder = $db->table('parish')
            ->select('id, name, city, state')
            ->where('diocese_id', $targetDioceseId);
        if ($hasParishDeletedAt) {
            $builder->where('deleted_at IS NULL', null, false);
        }
        if ($hasParishStatus) {
            $builder->where('status !=', 'closed');
        }
        $parishes = $builder->orderBy('name', 'ASC')->get()->getResultArray();

        return $this->jsonResponse([
            'success' => true,
            'message' => 'Parishes loaded.',
            'data'    => [
                'diocese_id' => $targetDioceseId,
                'parishes'   => $parishes,
            ],
        ]);
    }

    public function store(): ResponseInterface
    {
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

        if (! $this->validate([
            'from_diocese_id'             => 'permit_empty|is_natural_no_zero',
            'person_id'                   => 'required|is_natural_no_zero',
            'to_diocese_id'               => 'required|is_natural_no_zero',
            'signified_on'                => 'required|valid_date[Y-m-d]',
            'signification_method'        => 'required|in_list[' . implode(',', ClergyTransferModel::SIGNIFICATION_METHODS) . ']',
            'request_evidence_reference'  => 'required|max_length[255]',
            'called_to_cure'              => 'permit_empty|in_list[0,1,true,false,yes,on]',
            'to_parish_id'                => 'permit_empty|is_natural_no_zero',
            'pension_statement_reference' => 'permit_empty|max_length[255]',
            'letters_evidence_reference'  => 'permit_empty|max_length[255]',
        ])) {
            return $this->jsonResponse(
                $this->apiErrorPayload(lang('Clergy.transferValidationFailed'), 422, 'VALIDATION_FAILED', $this->validator->getErrors()),
                422
            );
        }

        $userId = (int) auth()->id();
        $fromDioceseId = (int) ($this->request->getPost('from_diocese_id') ?? 0);
        if ($fromDioceseId <= 0) {
            $fromDioceseId = $this->resolveUserDioceseId($userId);
        }

        $toParishRaw = (int) ($this->request->getPost('to_parish_id') ?? 0);
        $calledToCure = in_array((string) ($this->request->getPost('called_to_cure') ?? ''), ['1', 'true', 'yes', 'on'], true);
        $pensionRef = trim((string) ($this->request->getPost('pension_statement_reference') ?? ''));
        $lettersRef = trim((string) ($this->request->getPost('letters_evidence_reference') ?? ''));

        $service = new ClergyTransferService();
        $transferId = $service->initiateByDiocese(
            $userId,
            $fromDioceseId,
            (int) $this->request->getPost('person_id'),
            (int) $this->request->getPost('to_diocese_id'),
            (string) $this->request->getPost('signified_on'),
            (string) $this->request->getPost('signification_method'),
            (string) $this->request->getPost('request_evidence_reference'),
            $calledToCure,
            $toParishRaw > 0 ? $toParishRaw : null,
            $pensionRef !== '' ? $pensionRef : null,
            $lettersRef !== '' ? $lettersRef : null
        );

        if ($transferId === null) {
            return $this->serviceFailureResponse($service);
        }

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Clergy.transferRequestedSuccess'),
            'data'    => [
                'transfer_id' => $transferId,
                'status_code' => 'requested',
            ],
        ], 201);
    }

    public function show(int $transferId)
    {
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

        $userId = (int) auth()->id();
        $authorityService = new EcclesiasticalAuthorityService();
        $committeeService = new StandingCommitteeService();
        $transferService = new ClergyTransferService(null, null, $authorityService, $committeeService);

        $transfer = $transferService->findDetailed($transferId);
        if ($transfer === null) {
            return $this->wantsJson()
                ? $this->jsonResponse($this->apiErrorPayload('Transfer not found.', 404, 'NOT_FOUND'), 404)
                : redirect()->to('/diocese/clergy-transfers')->with('error', lang('Clergy.transfersEmpty'));
        }

        $fromDioceseId = (int) ($transfer['from_diocese_id'] ?? 0);
        $toDioceseId = (int) ($transfer['to_diocese_id'] ?? 0);
        $canViewFrom = $authorityService->canViewTransfers($userId, $fromDioceseId);
        $canViewTo = $authorityService->canViewTransfers($userId, $toDioceseId);

        if (! $canViewFrom && ! $canViewTo) {
            return $this->wantsJson()
                ? $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403)
                : redirect()->to('/me')->with('error', lang('Clergy.transferScopeForbidden'));
        }

        $personId = (int) ($transfer['person_id'] ?? 0);
        $statusCode = (string) ($transfer['status_code'] ?? '');
        $attestations = $transferService->listAttestations($transferId);
        $auditTimeline = $transferService->getAuditTimeline($transferId);

        $recentDiscipline = ($canViewFrom && $statusCode === 'requested')
            ? $transferService->recentDisciplinaryHistory($personId)
            : [];
        $sendingConsequences = ($canViewTo && in_array($statusCode, ['issued', 'on_hold'], true))
            ? $transferService->sendingConsequences($personId, (int) ($transfer['user_id'] ?? 0), $fromDioceseId)
            : ['clergy_offices' => [], 'committee_seats' => [], 'parish_staff_roles' => []];
        $lettersText = in_array($statusCode, ['issued', 'on_hold', 'accepted'], true)
            ? $transferService->renderLettersDimissoryText($transfer)
            : null;
        $certificateText = $statusCode === 'accepted' && ! empty($transfer['certificate_issued_on'])
            ? $transferService->renderTransferCertificateText($transfer)
            : null;

        $canProcessFrom = $canViewFrom && $authorityService->canProcessTransfers($userId, $fromDioceseId, $personId);
        $canProcessTo = $canViewTo && $authorityService->canProcessTransfers($userId, $toDioceseId, $personId);
        $canSignFrom = $canViewFrom && $authorityService->canActDirectly($userId, $fromDioceseId, $personId);
        $canSignTo = $canViewTo && $authorityService->canActDirectly($userId, $toDioceseId, $personId);
        $committeeFrom = $canViewFrom ? $authorityService->canActAsCommitteeMember($userId, $fromDioceseId, $personId) : null;
        $committeeTo = $canViewTo ? $authorityService->canActAsCommitteeMember($userId, $toDioceseId, $personId) : null;

        if ($this->wantsJson()) {
            return $this->jsonResponse([
                'success' => true,
                'message' => lang('Clergy.transfersLoaded'),
                'data'    => [
                    'transfer'             => $transfer,
                    'attestations'         => $attestations,
                    'recent_discipline'    => $recentDiscipline,
                    'sending_consequences' => $sendingConsequences,
                    'letters_text'         => $lettersText,
                    'certificate_text'     => $certificateText,
                    'audit_timeline'       => $auditTimeline,
                ],
            ]);
        }

        return view('Diocese\Views\ClergyTransfer/show', array_merge(
            $this->getCommonViewData(lang('Clergy.transfersTitle') . ' #' . $transferId),
            [
                'transfer'             => $transfer,
                'attestations'         => $attestations,
                'recent_discipline'    => $recentDiscipline,
                'sending_consequences' => $sendingConsequences,
                'letters_text'         => $lettersText,
                'certificate_text'     => $certificateText,
                'audit_timeline'       => $auditTimeline,
                'can_view_from'        => $canViewFrom,
                'can_view_to'          => $canViewTo,
                'can_process_from'     => $canProcessFrom,
                'can_process_to'       => $canProcessTo,
                'can_sign_from'        => $canSignFrom,
                'can_sign_to'          => $canSignTo,
                'committee_from'       => $committeeFrom,
                'committee_to'         => $committeeTo,
                'refuse_reasons'       => ClergyTransferService::REFUSE_REASONS,
                'decline_reasons'      => ClergyTransferService::DECLINE_REASONS,
                'delivery_methods'     => ClergyTransferModel::DELIVERY_METHODS,
            ]
        ));
    }

    public function printDocument(int $transferId, string $docType)
    {
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

        $userId = (int) auth()->id();
        $authorityService = new EcclesiasticalAuthorityService();
        $transferService = new ClergyTransferService(null, null, $authorityService);

        $transfer = $transferService->findDetailed($transferId);
        if ($transfer === null) {
            return $this->wantsJson()
                ? $this->jsonResponse($this->apiErrorPayload('Transfer not found.', 404, 'NOT_FOUND'), 404)
                : redirect()->to('/diocese/clergy-transfers')->with('error', lang('Clergy.transfersEmpty'));
        }

        $fromDioceseId = (int) ($transfer['from_diocese_id'] ?? 0);
        $toDioceseId = (int) ($transfer['to_diocese_id'] ?? 0);
        if (! $authorityService->canViewTransfers($userId, $fromDioceseId) && ! $authorityService->canViewTransfers($userId, $toDioceseId)) {
            return $this->wantsJson()
                ? $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403)
                : redirect()->to('/me')->with('error', lang('Clergy.transferScopeForbidden'));
        }

        if (! in_array($docType, ['letters', 'certificate'], true)) {
            return $this->wantsJson()
                ? $this->jsonResponse($this->apiErrorPayload('Invalid document type.', 404, 'NOT_FOUND'), 404)
                : redirect()->to('/diocese/clergy-transfers/' . $transferId);
        }

        $statusCode = (string) ($transfer['status_code'] ?? '');
        if ($docType === 'letters') {
            if (! in_array($statusCode, ['issued', 'on_hold', 'accepted'], true)) {
                return $this->wantsJson()
                    ? $this->jsonResponse($this->apiErrorPayload('Letters Dimissory have not been issued yet.', 409, 'INVALID_STATE'), 409)
                    : redirect()->to('/diocese/clergy-transfers/' . $transferId)->with('error', 'Letters Dimissory have not been issued yet.');
            }
            $documentText = $transferService->renderLettersDimissoryText($transfer);
            $documentTitle = 'Letters Dimissory #' . $transferId;
        } else {
            if ($statusCode !== 'accepted' || empty($transfer['certificate_issued_on'])) {
                return $this->wantsJson()
                    ? $this->jsonResponse($this->apiErrorPayload('Certificate of Canonical Transfer has not been issued yet.', 409, 'INVALID_STATE'), 409)
                    : redirect()->to('/diocese/clergy-transfers/' . $transferId)->with('error', 'Certificate of Canonical Transfer has not been issued yet.');
            }
            $documentText = $transferService->renderTransferCertificateText($transfer);
            $documentTitle = 'Certificate of Canonical Transfer #' . $transferId;
        }

        return view('Diocese\Views\ClergyTransfer/print_document', [
            'transfer'       => $transfer,
            'doc_type'       => $docType,
            'document_title' => $documentTitle,
            'document_text'  => $documentText,
        ]);
    }

    public function prepare(int $transferId): ResponseInterface
    {
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

        if (! $this->validate([
            'pension_statement_reference' => 'permit_empty|max_length[255]',
            'letters_evidence_reference'  => 'permit_empty|max_length[255]',
        ])) {
            return $this->jsonResponse(
                $this->apiErrorPayload(lang('Clergy.transferValidationFailed'), 422, 'VALIDATION_FAILED', $this->validator->getErrors()),
                422
            );
        }

        $pension = trim((string) ($this->request->getPost('pension_statement_reference') ?? ''));
        $letters = trim((string) ($this->request->getPost('letters_evidence_reference') ?? ''));
        if ($pension === '' && $letters === '') {
            return $this->jsonResponse(
                $this->apiErrorPayload(lang('Clergy.transferValidationFailed'), 422, 'VALIDATION_FAILED', [
                    'pension_statement_reference' => 'Provide at least one draft reference to save.',
                ]),
                422
            );
        }

        $service = new ClergyTransferService();
        if (! $service->saveDraftPreparation(
            $transferId,
            (int) auth()->id(),
            $pension !== '' ? $pension : null,
            $letters !== '' ? $letters : null
        )) {
            return $this->serviceFailureResponse($service);
        }

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Clergy.transferDraftSavedSuccess'),
            'data'    => ['transfer_id' => $transferId],
        ]);
    }

    public function deliver(int $transferId): ResponseInterface
    {
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

        if (! $this->validate([
            'delivery_method'    => 'required|in_list[' . implode(',', ClergyTransferModel::DELIVERY_METHODS) . ']',
            'delivery_reference' => 'permit_empty|max_length[255]',
            'delivered_at'       => 'permit_empty|valid_date[Y-m-d]',
            'resend_notice'      => 'permit_empty|in_list[0,1,true,false,yes,on]',
        ])) {
            return $this->jsonResponse(
                $this->apiErrorPayload(lang('Clergy.transferValidationFailed'), 422, 'VALIDATION_FAILED', $this->validator->getErrors()),
                422
            );
        }

        $method = (string) $this->request->getPost('delivery_method');
        $ref = trim((string) ($this->request->getPost('delivery_reference') ?? ''));
        $deliveredAt = trim((string) ($this->request->getPost('delivered_at') ?? ''));
        $resend = in_array((string) ($this->request->getPost('resend_notice') ?? ''), ['1', 'true', 'yes', 'on'], true);

        $service = new ClergyTransferService();
        if (! $service->recordDelivery(
            $transferId,
            (int) auth()->id(),
            $method,
            $ref !== '' ? $ref : null,
            $deliveredAt !== '' ? $deliveredAt : null,
            $resend
        )) {
            return $this->serviceFailureResponse($service);
        }

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Clergy.transferDeliveryRecordedSuccess'),
            'data'    => [
                'transfer_id'     => $transferId,
                'delivery_method' => $method,
            ],
        ]);
    }

    public function withdraw(int $transferId): ResponseInterface
    {
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

        if (! $this->validate([
            'evidence_reference' => 'permit_empty|max_length[255]',
        ])) {
            return $this->jsonResponse(
                $this->apiErrorPayload(lang('Clergy.transferValidationFailed'), 422, 'VALIDATION_FAILED', $this->validator->getErrors()),
                422
            );
        }

        $evidence = trim((string) ($this->request->getPost('evidence_reference') ?? ''));
        $service = new ClergyTransferService();
        if (! $service->withdraw($transferId, (int) auth()->id(), $evidence !== '' ? $evidence : null)) {
            return $this->serviceFailureResponse($service);
        }

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Clergy.transferWithdrawnSuccess'),
            'data'    => [
                'transfer_id' => $transferId,
                'status_code' => 'withdrawn',
            ],
        ]);
    }

    public function acknowledgeIntent(int $transferId): ResponseInterface
    {
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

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
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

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
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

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
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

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
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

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
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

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
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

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
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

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
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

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
        $guard = $this->guardActor();
        if ($guard !== null) {
            return $guard;
        }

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

    private function guardActor(): ?ResponseInterface
    {
        if (! auth()->loggedIn()) {
            return $this->wantsJson()
                ? $this->jsonResponse($this->apiErrorPayload('Authentication required.', 401, 'UNAUTHENTICATED'), 401)
                : redirect()->to('/login');
        }

        $userId = (int) auth()->id();
        $authority = new EcclesiasticalAuthorityService();
        if ($authority->isExcludedElevatedAdmin($userId)) {
            return $this->wantsJson()
                ? $this->jsonResponse($this->apiErrorPayload('Forbidden', 403, 'SCOPE_FORBIDDEN'), 403)
                : redirect()->to('/me')->with('error', lang('Clergy.transferScopeForbidden'));
        }

        return null;
    }

    private function canViewDioceseQueue(int $userId, int $dioceseId): bool
    {
        return (new EcclesiasticalAuthorityService())->canViewTransfers($userId, $dioceseId);
    }

    private function resolveUserDioceseId(int $userId): int
    {
        $authority = new EcclesiasticalAuthorityService();
        if ($userId <= 0 || $authority->isExcludedElevatedAdmin($userId)) {
            return 0;
        }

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

        $db = db_connect();
        $hasDeletedAt = $db->fieldExists('deleted_at', 'profile');
        $builder = $db->table('profile')->select('diocese_id')->where('user_id', $userId);
        if ($hasDeletedAt) {
            $builder->where('deleted_at IS NULL', null, false);
        }
        $profile = $builder->get()->getRowArray();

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
            'AUTHORITY_REQUIRED', 'FORBIDDEN', 'COMMITTEE_SEAT_REQUIRED', 'STANDING_COMMITTEE_NOT_AUTHORITY', 'CLERIC_OUT_OF_SCOPE' => 403,
            'INVALID_DATE', 'INVALID_REASON_CODE', 'INVALID_ACTION', 'INVALID_MEETING_DATE',
            'INVALID_SIGNIFICATION_METHOD', 'INVALID_DELIVERY_METHOD', 'INVALID_TARGET_DIOCESE',
            'SAME_DIOCESE_TRANSFER', 'INVALID_TARGET_PARISH', 'REQUEST_EVIDENCE_REQUIRED',
            'DELIVERY_REFERENCE_REQUIRED', 'PERSON_IDENTITY_MISSING', 'NOT_ORDAINED',
            'ORDINATION_UNVERIFIED', 'EPISCOPAL_TRANSFER_OUT_OF_SCOPE', 'CANONICAL_STANDING_BLOCKED',
            'LETTERS_EVIDENCE_REQUIRED', 'PENSION_STATEMENT_REQUIRED', 'GOOD_STANDING_CERTIFICATION_REQUIRED',
            'ACCEPTANCE_EVIDENCE_REQUIRED', 'PRIOR_REFUSAL_CLEARANCE_REQUIRED', 'EVIDENCE_REQUIRED',
            'MINUTES_REFERENCE_REQUIRED', 'CURE_DECLINE_DISALLOWED', 'PORTAL_REQUIRED_FOR_DELIVERY' => 422,
            default => 409,
        };

        return $this->jsonResponse($this->apiErrorPayload($errorMessage, $status, $errorCode), $status);
    }
}
