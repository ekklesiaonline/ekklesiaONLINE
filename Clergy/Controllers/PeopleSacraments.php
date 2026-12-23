<?php

namespace Clergy\Controllers;

use App\Controllers\AdminHierarchyGuard;
use App\Controllers\BaseController;
use App\Services\PeopleViewDataService;
use App\Services\SacramentalRecordService;

/**
 * Sacramental-record endpoints extracted from People (fat-controller split).
 * Route handlers under /people/sacrament* are repointed here; URLs are
 * unchanged. Authorization is the parish.sacrament.edit dual path
 * (parishadmin or four-axis-verified clergy-in-charge) — never bare
 * member.edit. sacramental_record stays the canonical source of truth for
 * baptism/confirmation — every mutation re-runs
 * SacramentalRecordService::syncFlags() to keep person_membership_details
 * flags and profile dates in sync.
 */
class PeopleSacraments extends BaseController
{
    use AdminHierarchyGuard;

    private PeopleViewDataService $peopleViewDataService;
    private SacramentalRecordService $sacramentalRecordService;

    public function __construct()
    {
        $this->peopleViewDataService = service('peopleViewData');
        $this->sacramentalRecordService = new SacramentalRecordService();
    }

    /**
     * Merge parish-context metadata with dual-path actor provenance so every
     * sacramental-register audit row records whether the actor used the
     * parishadmin path or a verified clergy office (and which office).
     *
     * @param array{path: string, source_position_id: int|null} $authority
     * @return array<string, mixed>
     */
    private function buildSacramentAuditMeta(int $parishId, array $authority): array
    {
        return array_merge(
            $this->buildParishContextMeta($parishId, self::ATTRIBUTION_POLICY_OPERATIONAL_DEFAULT),
            [
                'actor_path' => (string) $authority['path'],
                'source_position_id' => $authority['source_position_id'],
            ]
        );
    }

    /**
     * Apply AdminHierarchyGuard when the sacrament subject is linked to a
     * portal user account. Returns a 403 response when the mutation must be
     * blocked, null when it may proceed.
     */
    private function guardSacramentSubjectMutation(int $personId): ?\CodeIgniter\HTTP\ResponseInterface
    {
        $linkedUserId = $this->linkedUserIdForPerson($personId);
        if ($linkedUserId > 0 && ($code = $this->guardTargetUserMutation($linkedUserId))) {
            return $this->jsonResponse($this->apiErrorPayload($this->hierarchyGuardMessage($code), 403, 'TARGET_OUTRANKS_ACTOR'), 403);
        }

        return null;
    }

    private function linkedUserIdForPerson(int $personId): int
    {
        if ($personId <= 0) {
            return 0;
        }

        try {
            $row = db_connect()->table('user_person')
                ->select('user_id')
                ->where('person_id', $personId)
                ->orderBy('is_primary', 'DESC')
                ->orderBy('user_id', 'ASC')
                ->get()
                ->getRowArray();

            return (int) ($row['user_id'] ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function resolveParticipantSubjectPersonId(array $participant, int $parishId): int
    {
        $recordPersonId = (int) ($participant['record_person_id'] ?? 0);
        if ($recordPersonId > 0) {
            return $recordPersonId;
        }

        $recordId = (int) ($participant['sacramental_record_id'] ?? 0);
        if ($recordId <= 0) {
            return 0;
        }

        $record = $this->sacramentalRecordService->findRecordInParish($recordId, $parishId);

        return (int) ($record['person_id'] ?? 0);
    }

    /**
     * Add a sacramental record for a person.
     */
    public function addSacrament(int $profileId): \CodeIgniter\HTTP\ResponseInterface
    {
        $parishId = (int) ($this->getOperationalParishId() ?? 0);
        if ($parishId <= 0) {
            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorNoParishScope'), 403, 'NO_PARISH'), 403);
        }

        // Sacramental register mutations require the exact dual path:
        // parishadmin with parish.sacrament.edit in their operational parish,
        // or a four-axis-verified clergy-in-charge with a live scoped office
        // grant. Province admins are hard-blocked inside the resolver, and
        // bare member.edit never unlocks sacramental register writes.
        $authority = $this->resolveParishSacramentEditAuthority($parishId);
        if ($authority === null) {
            $this->audit()->logAuthorizationDenial('permission.denied', 'PERMISSION_DENIED', [
                'permission' => 'parish.sacrament.edit',
                'parish_id' => $parishId,
            ]);

            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorUnauthorized'), 403, 'FORBIDDEN'), 403);
        }

        $profile = $this->peopleViewDataService->profileForPersonManagement($profileId, $parishId);
        if (!$profile) {
            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorNotFound'), 404, 'PROFILE_NOT_FOUND'), 404);
        }

        $personId = (int) ($profile['person_id'] ?? 0);
        if ($personId <= 0) {
            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorNotFound'), 404, 'PERSON_NOT_FOUND'), 404);
        }

        if ($guardResponse = $this->guardSacramentSubjectMutation($personId)) {
            return $guardResponse;
        }

        if (!$this->validate($this->sacramentalRecordService->recordValidationRules())) {
            return $this->jsonResponse([
                'success' => false,
                'code' => 'VALIDATION_FAILED',
                'message' => 'Validation failed.',
                'errors' => $this->validator->getErrors(),
            ], 422);
        }

        $officiantPersonId = $this->request->getPost('officiant_person_id');
        $officiantPersonId = ($officiantPersonId !== '' && $officiantPersonId !== null) ? (int) $officiantPersonId : null;

        if ($officiantPersonId !== null && ! $this->sacramentalRecordService->isPersonInParish($officiantPersonId, $parishId)) {
            return $this->jsonResponse([
                'success' => false,
                'code'    => 'PERSON_OUT_OF_SCOPE',
                'message' => lang('App.errorNotFound'),
                'errors'  => ['officiant_person_id' => lang('App.errorNotFound')],
            ], 422);
        }

        $payload = [
            'parish_id'           => $parishId,
            'person_id'           => $personId,
            'sacrament_type'      => trim((string) $this->request->getPost('sacrament_type')),
            'sacrament_date'      => (string) ($this->request->getPost('sacrament_date') ?? '') ?: null,
            'register_ref'        => trim((string) ($this->request->getPost('register_ref') ?? '')),
            'certificate_number'  => trim((string) ($this->request->getPost('certificate_number') ?? '')),
            'officiant_person_id' => $officiantPersonId,
            'location_notes'      => trim((string) ($this->request->getPost('location_notes') ?? '')),
            'notes'               => trim((string) ($this->request->getPost('notes') ?? '')),
        ];

        $recordId = $this->sacramentalRecordService->createRecord($payload);
        if ($recordId === null) {
            return $this->jsonResponse([
                'success' => false,
                'message' => implode(' ', array_values($this->sacramentalRecordService->recordErrors() ?: [lang('Sacraments.saveFailed')])),
            ], 500);
        }

        // Keep person_membership_details flags + profile dates in sync with
        // the canonical sacramental_record. sacramental_record is the source
        // of truth for baptism/confirmation status.
        $this->sacramentalRecordService->syncFlags(
            $personId,
            $parishId,
            auth()->loggedIn() ? (int) auth()->id() : null,
            'Sacrament record added'
        );

        $this->audit()->log('sacramental_record.create', [
            'parish_id' => $parishId,
            'entity_type' => 'sacramental_record',
            'entity_id' => $recordId,
            'new_values' => $payload,
            'meta' => $this->buildSacramentAuditMeta($parishId, $authority),
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Sacraments.saveSuccess'),
            'data' => ['id' => $recordId],
        ]);
    }

    /**
     * Update a sacramental record.
     */
    public function updateSacrament(int $recordId): \CodeIgniter\HTTP\ResponseInterface
    {
        $parishId = (int) ($this->getOperationalParishId() ?? 0);
        if ($parishId <= 0) {
            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorNoParishScope'), 403, 'NO_PARISH'), 403);
        }

        // Sacramental register mutations require the exact dual path:
        // parishadmin with parish.sacrament.edit in their operational parish,
        // or a four-axis-verified clergy-in-charge with a live scoped office
        // grant. Province admins are hard-blocked inside the resolver, and
        // bare member.edit never unlocks sacramental register writes.
        $authority = $this->resolveParishSacramentEditAuthority($parishId);
        if ($authority === null) {
            $this->audit()->logAuthorizationDenial('permission.denied', 'PERMISSION_DENIED', [
                'permission' => 'parish.sacrament.edit',
                'parish_id' => $parishId,
            ]);

            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorUnauthorized'), 403, 'FORBIDDEN'), 403);
        }

        $record = $this->sacramentalRecordService->findRecordInParish($recordId, $parishId);
        if ($record === null) {
            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorNotFound'), 404, 'SACRAMENT_NOT_FOUND'), 404);
        }

        if ($guardResponse = $this->guardSacramentSubjectMutation((int) ($record['person_id'] ?? 0))) {
            return $guardResponse;
        }

        if (!$this->validate($this->sacramentalRecordService->recordValidationRules())) {
            return $this->jsonResponse([
                'success' => false,
                'code' => 'VALIDATION_FAILED',
                'message' => 'Validation failed.',
                'errors' => $this->validator->getErrors(),
            ], 422);
        }

        $officiantPersonId = $this->request->getPost('officiant_person_id');
        $officiantPersonId = ($officiantPersonId !== '' && $officiantPersonId !== null) ? (int) $officiantPersonId : null;

        $existingOfficiantId = (int) ($record['officiant_person_id'] ?? 0);
        if ($officiantPersonId !== null
            && $officiantPersonId !== $existingOfficiantId
            && ! $this->sacramentalRecordService->isPersonInParish($officiantPersonId, $parishId)) {
            return $this->jsonResponse([
                'success' => false,
                'code'    => 'PERSON_OUT_OF_SCOPE',
                'message' => lang('App.errorNotFound'),
                'errors'  => ['officiant_person_id' => lang('App.errorNotFound')],
            ], 422);
        }

        $payload = [
            'sacrament_type'      => trim((string) $this->request->getPost('sacrament_type')),
            'sacrament_date'      => (string) ($this->request->getPost('sacrament_date') ?? '') ?: null,
            'register_ref'        => trim((string) ($this->request->getPost('register_ref') ?? '')),
            'certificate_number'  => trim((string) ($this->request->getPost('certificate_number') ?? '')),
            'officiant_person_id' => $officiantPersonId,
            'location_notes'      => trim((string) ($this->request->getPost('location_notes') ?? '')),
            'notes'               => trim((string) ($this->request->getPost('notes') ?? '')),
        ];

        if (!$this->sacramentalRecordService->updateRecord($recordId, $payload)) {
            return $this->jsonResponse([
                'success' => false,
                'message' => implode(' ', array_values($this->sacramentalRecordService->recordErrors() ?: [lang('Sacraments.updateFailed')])),
            ], 500);
        }

        // The sacrament_type or date may have changed (e.g. "other" -> "baptism"),
        // so recompute the derived flags + profile dates from all records.
        $this->sacramentalRecordService->syncFlags(
            (int) ($record['person_id'] ?? 0),
            $parishId,
            auth()->loggedIn() ? (int) auth()->id() : null,
            'Sacrament record updated'
        );

        $this->audit()->log('sacramental_record.update', [
            'parish_id' => $parishId,
            'entity_type' => 'sacramental_record',
            'entity_id' => $recordId,
            'old_values' => $record,
            'new_values' => $payload,
            'meta' => $this->buildSacramentAuditMeta($parishId, $authority),
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Sacraments.updateSuccess'),
        ]);
    }

    /**
     * Delete a sacramental record.
     */
    public function deleteSacrament(int $recordId): \CodeIgniter\HTTP\ResponseInterface
    {
        $parishId = (int) ($this->getOperationalParishId() ?? 0);
        if ($parishId <= 0) {
            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorNoParishScope'), 403, 'NO_PARISH'), 403);
        }

        // Sacramental register mutations require the exact dual path:
        // parishadmin with parish.sacrament.edit in their operational parish,
        // or a four-axis-verified clergy-in-charge with a live scoped office
        // grant. Province admins are hard-blocked inside the resolver, and
        // bare member.edit never unlocks sacramental register writes.
        $authority = $this->resolveParishSacramentEditAuthority($parishId);
        if ($authority === null) {
            $this->audit()->logAuthorizationDenial('permission.denied', 'PERMISSION_DENIED', [
                'permission' => 'parish.sacrament.edit',
                'parish_id' => $parishId,
            ]);

            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorUnauthorized'), 403, 'FORBIDDEN'), 403);
        }

        $record = $this->sacramentalRecordService->findRecordInParish($recordId, $parishId);
        if ($record === null) {
            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorNotFound'), 404, 'SACRAMENT_NOT_FOUND'), 404);
        }

        if ($guardResponse = $this->guardSacramentSubjectMutation((int) ($record['person_id'] ?? 0))) {
            return $guardResponse;
        }

        if (!$this->sacramentalRecordService->deleteRecord($recordId)) {
            return $this->jsonResponse([
                'success' => false,
                'message' => lang('Sacraments.deleteFailed') ?? 'Failed to delete sacramental record.',
            ], 500);
        }

        // Deleting the only baptism/confirmation record must clear the derived
        // flags + profile dates. Recompute from the remaining records.
        $this->sacramentalRecordService->syncFlags(
            (int) ($record['person_id'] ?? 0),
            $parishId,
            auth()->loggedIn() ? (int) auth()->id() : null,
            'Sacrament record deleted'
        );

        $this->audit()->log('sacramental_record.delete', [
            'parish_id' => $parishId,
            'entity_type' => 'sacramental_record',
            'entity_id' => $recordId,
            'old_values' => $record,
            'meta' => $this->buildSacramentAuditMeta($parishId, $authority),
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Sacraments.deleteSuccess') ?? 'Sacramental record deleted.',
        ]);
    }

    /**
     * Add a participant to a sacramental record.
     */
    public function addSacramentParticipant(int $recordId): \CodeIgniter\HTTP\ResponseInterface
    {
        $parishId = (int) ($this->getOperationalParishId() ?? 0);
        if ($parishId <= 0) {
            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorNoParishScope'), 403, 'NO_PARISH'), 403);
        }

        // Sacramental register mutations require the exact dual path:
        // parishadmin with parish.sacrament.edit in their operational parish,
        // or a four-axis-verified clergy-in-charge with a live scoped office
        // grant. Province admins are hard-blocked inside the resolver, and
        // bare member.edit never unlocks sacramental register writes.
        $authority = $this->resolveParishSacramentEditAuthority($parishId);
        if ($authority === null) {
            $this->audit()->logAuthorizationDenial('permission.denied', 'PERMISSION_DENIED', [
                'permission' => 'parish.sacrament.edit',
                'parish_id' => $parishId,
            ]);

            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorUnauthorized'), 403, 'FORBIDDEN'), 403);
        }

        $record = $this->sacramentalRecordService->findRecordInParish($recordId, $parishId);
        if ($record === null) {
            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorNotFound'), 404, 'SACRAMENT_NOT_FOUND'), 404);
        }

        if ($guardResponse = $this->guardSacramentSubjectMutation((int) ($record['person_id'] ?? 0))) {
            return $guardResponse;
        }

        if (!$this->validate($this->sacramentalRecordService->participantCreateRules())) {
            return $this->jsonResponse([
                'success' => false,
                'code' => 'VALIDATION_FAILED',
                'message' => 'Validation failed.',
                'errors' => $this->validator->getErrors(),
            ], 422);
        }

        $personId = (int) ($this->request->getPost('person_id') ?? 0);
        $role = trim((string) $this->request->getPost('participant_role'));

        if (! $this->sacramentalRecordService->isPersonInParish($personId, $parishId)) {
            return $this->jsonResponse([
                'success' => false,
                'code'    => 'PERSON_OUT_OF_SCOPE',
                'message' => lang('App.errorNotFound'),
                'errors'  => ['person_id' => lang('App.errorNotFound')],
            ], 422);
        }

        if ($this->sacramentalRecordService->participantExists($recordId, $personId, $role)) {
            return $this->jsonResponse([
                'success' => false,
                'message' => lang('Sacraments.participantAlreadyExists'),
            ], 409);
        }

        $payload = [
            'sacramental_record_id' => $recordId,
            'person_id' => $personId,
            'participant_role' => $role,
        ];

        $participantId = $this->sacramentalRecordService->createParticipant($payload);
        if ($participantId === null) {
            return $this->jsonResponse([
                'success' => false,
                'message' => implode(' ', array_values($this->sacramentalRecordService->participantErrors() ?: [lang('Sacraments.participantAddFailed')])),
            ], 500);
        }

        $this->audit()->log('sacramental_participant.create', [
            'parish_id' => $parishId,
            'entity_type' => 'sacramental_participant',
            'entity_id' => $participantId,
            'new_values' => $payload,
            'meta' => $this->buildSacramentAuditMeta($parishId, $authority),
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Sacraments.participantAddSuccess'),
            'data' => ['id' => $participantId],
        ]);
    }

    /**
     * Update a sacramental participant's role.
     */
    public function updateSacramentParticipant(int $participantId): \CodeIgniter\HTTP\ResponseInterface
    {
        $parishId = (int) ($this->getOperationalParishId() ?? 0);
        if ($parishId <= 0) {
            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorNoParishScope'), 403, 'NO_PARISH'), 403);
        }

        // Sacramental register mutations require the exact dual path:
        // parishadmin with parish.sacrament.edit in their operational parish,
        // or a four-axis-verified clergy-in-charge with a live scoped office
        // grant. Province admins are hard-blocked inside the resolver, and
        // bare member.edit never unlocks sacramental register writes.
        $authority = $this->resolveParishSacramentEditAuthority($parishId);
        if ($authority === null) {
            $this->audit()->logAuthorizationDenial('permission.denied', 'PERMISSION_DENIED', [
                'permission' => 'parish.sacrament.edit',
                'parish_id' => $parishId,
            ]);

            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorUnauthorized'), 403, 'FORBIDDEN'), 403);
        }

        $participant = $this->sacramentalRecordService->findParticipantInParish($participantId, $parishId);
        if ($participant === null) {
            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorNotFound'), 404, 'PARTICIPANT_NOT_FOUND'), 404);
        }

        if ($guardResponse = $this->guardSacramentSubjectMutation($this->resolveParticipantSubjectPersonId($participant, $parishId))) {
            return $guardResponse;
        }

        if (!$this->validate($this->sacramentalRecordService->participantUpdateRules())) {
            return $this->jsonResponse([
                'success' => false,
                'code' => 'VALIDATION_FAILED',
                'message' => 'Validation failed.',
                'errors' => $this->validator->getErrors(),
            ], 422);
        }

        $role = trim((string) $this->request->getPost('participant_role'));
        $recordId = (int) ($participant['sacramental_record_id'] ?? 0);
        $personId = (int) ($participant['person_id'] ?? 0);

        if ($this->sacramentalRecordService->participantExists($recordId, $personId, $role, $participantId)) {
            return $this->jsonResponse([
                'success' => false,
                'message' => lang('Sacraments.participantAlreadyExists'),
            ], 409);
        }

        if (!$this->sacramentalRecordService->updateParticipantRole($participantId, $role)) {
            return $this->jsonResponse([
                'success' => false,
                'message' => implode(' ', array_values($this->sacramentalRecordService->participantErrors() ?: [lang('Sacraments.participantUpdateFailed')])),
            ], 500);
        }

        $this->audit()->log('sacramental_participant.update', [
            'parish_id' => $parishId,
            'entity_type' => 'sacramental_participant',
            'entity_id' => $participantId,
            'old_values' => $participant,
            'new_values' => ['participant_role' => $role],
            'meta' => $this->buildSacramentAuditMeta($parishId, $authority),
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Sacraments.participantUpdateSuccess'),
        ]);
    }

    /**
     * Delete a sacramental participant.
     */
    public function deleteSacramentParticipant(int $participantId): \CodeIgniter\HTTP\ResponseInterface
    {
        $parishId = (int) ($this->getOperationalParishId() ?? 0);
        if ($parishId <= 0) {
            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorNoParishScope'), 403, 'NO_PARISH'), 403);
        }

        // Sacramental register mutations require the exact dual path:
        // parishadmin with parish.sacrament.edit in their operational parish,
        // or a four-axis-verified clergy-in-charge with a live scoped office
        // grant. Province admins are hard-blocked inside the resolver, and
        // bare member.edit never unlocks sacramental register writes.
        $authority = $this->resolveParishSacramentEditAuthority($parishId);
        if ($authority === null) {
            $this->audit()->logAuthorizationDenial('permission.denied', 'PERMISSION_DENIED', [
                'permission' => 'parish.sacrament.edit',
                'parish_id' => $parishId,
            ]);

            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorUnauthorized'), 403, 'FORBIDDEN'), 403);
        }

        $participant = $this->sacramentalRecordService->findParticipantInParish($participantId, $parishId);
        if ($participant === null) {
            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorNotFound'), 404, 'PARTICIPANT_NOT_FOUND'), 404);
        }

        if ($guardResponse = $this->guardSacramentSubjectMutation($this->resolveParticipantSubjectPersonId($participant, $parishId))) {
            return $guardResponse;
        }

        if (!$this->sacramentalRecordService->deleteParticipant($participantId)) {
            return $this->jsonResponse([
                'success' => false,
                'message' => lang('Sacraments.participantDeleteFailed') ?? 'Failed to delete participant.',
            ], 500);
        }

        $this->audit()->log('sacramental_participant.delete', [
            'parish_id' => $parishId,
            'entity_type' => 'sacramental_participant',
            'entity_id' => $participantId,
            'old_values' => $participant,
            'meta' => $this->buildSacramentAuditMeta($parishId, $authority),
        ]);

        return $this->jsonResponse([
            'success' => true,
            'message' => lang('Sacraments.participantDeleteSuccess') ?? 'Participant removed.',
        ]);
    }
}
