<?php

declare(strict_types=1);

namespace MemberPortal\Controllers;

use App\Controllers\BaseController;
use App\Services\ClergyTransferService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Cleric self-service Letters Dimissory portal (Canons III.9.4 / III.7.6.b).
 *
 * Route stays session-gated; canonical eligibility (verified priest/deacon order,
 * single canonical residence, no suspension/inhibition, no elevated admin group,
 * no episcopal office) is enforced server-side by ClergyTransferService.
 */
class ClergyTransfer extends BaseController
{
    public function index()
    {
        if (! auth()->loggedIn()) {
            return redirect()->to('/login');
        }

        $userId = (int) auth()->id();
        $service = new ClergyTransferService();
        $eligibility = $service->resolveEligibility($userId, null, false);
        $personId = (int) ($eligibility['person_id'] ?? 0);
        $transfers = $personId > 0 ? $service->listForPerson($personId) : [];

        foreach ($transfers as &$row) {
            $row['letters_text'] = in_array($row['status_code'], ['issued', 'on_hold', 'accepted'], true)
                ? $service->renderLettersDimissoryText($row)
                : null;
            $row['certificate_text'] = $row['status_code'] === 'accepted' && ! empty($row['certificate_issued_on'])
                ? $service->renderTransferCertificateText($row)
                : null;
        }
        unset($row);

        $fromDioceseId = (int) ($eligibility['from_diocese_id'] ?? 0);
        $db = db_connect();
        $dioceses = $db->table('diocese')
            ->select('id, name')
            ->orderBy('name', 'ASC')
            ->get()
            ->getResultArray();
        $fromDiocese = $fromDioceseId > 0
            ? $db->table('diocese')->select('id, name')->where('id', $fromDioceseId)->get()->getRowArray()
            : null;

        return view('MemberPortal\Views\ClergyTransfer/index', array_merge(
            $this->getCommonViewData(lang('Clergy.myTransferTitle')),
            [
                'eligibility'  => $eligibility,
                'from_diocese' => $fromDiocese,
                'dioceses'     => $dioceses,
                'transfers'    => $transfers,
            ]
        ));
    }

    public function parishesForDiocese(int $dioceseId): ResponseInterface
    {
        if (! auth()->loggedIn()) {
            return $this->jsonResponse($this->apiErrorPayload('Authentication required.', 401, 'UNAUTHENTICATED'), 401);
        }
        if ($dioceseId <= 0) {
            return $this->jsonResponse(['success' => true, 'data' => []]);
        }

        $parishes = db_connect()->table('parish')
            ->select('id, name')
            ->where('diocese_id', $dioceseId)
            ->where('deleted_at', null)
            ->orderBy('name', 'ASC')
            ->get()
            ->getResultArray();

        return $this->jsonResponse(['success' => true, 'data' => $parishes]);
    }

    public function store(): ResponseInterface
    {
        if (! auth()->loggedIn()) {
            return $this->jsonResponse($this->apiErrorPayload('Authentication required.', 401, 'UNAUTHENTICATED'), 401);
        }

        if (! $this->validate([
            'to_diocese_id'              => 'required|is_natural_no_zero|is_not_unique[diocese.id]',
            'to_parish_id'               => 'permit_empty|is_natural_no_zero',
            'called_to_cure'             => 'permit_empty|in_list[0,1,true,false,yes,on]',
            'request_evidence_reference' => 'permit_empty|max_length[255]',
        ])) {
            return $this->jsonResponse(
                $this->apiErrorPayload(lang('Clergy.transferValidationFailed'), 422, 'VALIDATION_FAILED', $this->validator->getErrors()),
                422
            );
        }

        $toDioceseId = (int) $this->request->getPost('to_diocese_id');
        $toParishRaw = trim((string) ($this->request->getPost('to_parish_id') ?? ''));
        $toParishId = $toParishRaw !== '' ? (int) $toParishRaw : null;
        $calledToCure = in_array((string) ($this->request->getPost('called_to_cure') ?? ''), ['1', 'true', 'yes', 'on'], true);
        $evidence = trim((string) ($this->request->getPost('request_evidence_reference') ?? ''));

        $service = new ClergyTransferService();
        $transferId = $service->requestTransfer(
            (int) auth()->id(),
            $toDioceseId,
            $calledToCure,
            $toParishId,
            $evidence !== '' ? $evidence : null
        );

        if ($transferId === null) {
            $code = $service->lastErrorCode() ?? 'TRANSFER_CONFLICT';
            $status = in_array($code, ['INVALID_TARGET_DIOCESE', 'SAME_DIOCESE_TRANSFER', 'INVALID_TARGET_PARISH', 'INVALID_EVIDENCE_REFERENCE'], true) ? 422 : 409;
            return $this->jsonResponse(
                $this->apiErrorPayload($service->lastErrorMessage() ?? lang('Clergy.transferRequestFailed'), $status, $code),
                $status
            );
        }

        $this->audit()->log('clergy.transfer.requested', [
            'entity_type'    => 'clergy_transfer',
            'entity_id'      => $transferId,
            'to_diocese_id'  => $toDioceseId,
            'called_to_cure' => $calledToCure,
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Clergy.transferRequestedSuccess'),
            'data'    => ['transfer_id' => $transferId, 'status_code' => 'requested'],
        ], 201);
    }

    public function withdraw(int $transferId): ResponseInterface
    {
        if (! auth()->loggedIn()) {
            return $this->jsonResponse($this->apiErrorPayload('Authentication required.', 401, 'UNAUTHENTICATED'), 401);
        }

        $service = new ClergyTransferService();
        if (! $service->withdraw($transferId, (int) auth()->id())) {
            $code = $service->lastErrorCode() ?? 'TRANSFER_CONFLICT';
            $status = match ($code) {
                'NOT_FOUND' => 404,
                'FORBIDDEN' => 403,
                default     => 409,
            };
            return $this->jsonResponse(
                $this->apiErrorPayload($service->lastErrorMessage() ?? lang('Clergy.transferActionFailed'), $status, $code),
                $status
            );
        }

        $this->audit()->log('clergy.transfer.withdrawn', [
            'entity_type' => 'clergy_transfer',
            'entity_id'   => $transferId,
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Clergy.transferWithdrawnSuccess'),
            'data'    => ['transfer_id' => $transferId, 'status_code' => 'withdrawn'],
        ]);
    }
}
