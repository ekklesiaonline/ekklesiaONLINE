<?php

namespace MemberPortal\Controllers;

use App\Controllers\BaseController;
use App\Libraries\PhoneHelper;
use App\Libraries\SchemaResolver;
use App\Services\HierarchyService;
use App\Services\MembershipStatusService;
use App\Services\RegistrationNotificationService;
use App\Services\TrustedDeviceService;
use App\Services\UploadValidationService;
use CodeIgniter\HTTP\Files\UploadedFile;

class Profile extends BaseController
{
    private const PROFILE_PICTURE_MAX_BYTES = 2048 * 1024;
    private const PROFILE_PICTURE_ALLOWED_MIMES = ['image/jpeg', 'image/jpg', 'image/png', 'image/gif'];

    protected $profileModel;
    protected $userModel;
    protected ?array $profileColumnsCache = null;
    protected HierarchyService $hierarchyService;
    protected RegistrationNotificationService $registrationNotifications;
    protected SchemaResolver $schemaResolver;

    public function __construct()
    {
        $this->userModel = model('UserModel');
        $this->hierarchyService = new HierarchyService();
        $this->registrationNotifications = new RegistrationNotificationService();
        $this->schemaResolver = new SchemaResolver();
    }

    protected function getProfileModel()
    {
        if ($this->profileModel === null) {
            $this->profileModel = model('ProfileModel');
        }

        return $this->profileModel;
    }

    /**
     * Display current user's profile
     */
    public function index()
    {
        if (!auth()->loggedIn()) {
            return redirect()->to('login');
        }

        $user = auth()->user();
        $state = $this->resolveCurrentUserProfileState($user);

        if ($state['requires_completion']) {
            return redirect()->to('/profile/complete')->with('error', lang('Profile.pendingProfileRedirectNotice'));
        }

        $profile = $state['profile'];

        if (!$profile) {
            $fallbackPath = $this->canAccessMyDashboard($user)
                ? '/me'
                : $this->resolveDashboardScope($user)['route'];

            return redirect()->to($fallbackPath)->with('error', lang('Profile.missingProfileIntegrityNotice'));
        }

        $isElevatedAdmin = $this->isElevatedAdmin($user);

        $data = array_merge($this->getCommonViewData(lang('App.navProfileSettings')), [
            'user' => $user,
        ]);
        // Override profile with the one we just fetched
        $data['profile'] = $profile;
        $storedPicturePath = trim((string) ($profile['profile_picture'] ?? ''));
        $data['hasProfilePicture'] = $storedPicturePath !== ''
            && $this->resolveStoredUploadAbsolutePath($storedPicturePath, (int) $user->id) !== null;
        $data['isElevatedAdmin'] = $isElevatedAdmin;
        $data['isClergy'] = $user->inGroup('clergy');
        $data['isClergyAwaitingAppointment'] = $this->isClergyAwaitingAppointment($user, $profile);
        $data['adminScope'] = $isElevatedAdmin ? $this->resolveElevatedAdminScopeLabel($user) : null;
        $data['parishAffiliation'] = $this->resolveParishAffiliation($profile);
        $data['otherAffiliations'] = $this->resolveAllParishAffiliations((int) $user->id, (int) ($profile['parish_id'] ?? 0));
        $data['completionPct'] = $this->calculateCompletionPct($profile);
        $data['completionChecklist'] = $this->resolveCompletionChecklist($profile);
        $data['baptismRecordStatus'] = $this->resolveBaptismRecordStatus($profile, $user);
        $data['hasHomeParish'] = ((int) ($this->getHomeparishId() ?? 0)) > 0;
        $data['registrationStatus'] = $state['status'];
        $data['userGroups'] = $this->resolveLoggedInGroups($user);
        $data['securityStatus'] = $this->resolveTrustedDeviceStatus((int) $user->id);

        return view('MemberPortal\Views\Profile/view', $data);
    }

    /**
     * Edit current user's profile
     */
    public function edit()
    {
        if (!auth()->loggedIn()) {
            return redirect()->to('login');
        }

        if ($redirect = $this->requirePermission('profile.edit')) {
            return $redirect;
        }

        $user = auth()->user();
        $state = $this->resolveCurrentUserProfileState($user);

        if ($state['requires_completion']) {
            return redirect()->to('/profile/complete')->with('error', lang('Profile.pendingProfileRedirectNotice'));
        }

        $profile = $state['profile'];

        if (!$profile) {
            $fallbackPath = $this->canAccessMyDashboard($user)
                ? '/me'
                : $this->resolveDashboardScope($user)['route'];

            return redirect()->to($fallbackPath)->with('error', lang('Profile.missingProfileIntegrityNotice'));
        }

        $isElevatedAdmin = $this->isElevatedAdmin($user);

        $data = array_merge($this->getCommonViewData(lang('Profile.pageTitleEdit')), [
            'user' => $user,
        ]);
        // Override profile with the one we just fetched
        $data['profile'] = $profile;
        $storedPicturePath = trim((string) ($profile['profile_picture'] ?? ''));
        $data['hasProfilePicture'] = $storedPicturePath !== ''
            && $this->resolveStoredUploadAbsolutePath($storedPicturePath, (int) $user->id) !== null;
        $data['isElevatedAdmin'] = $isElevatedAdmin;
        $data['isClergy'] = $user->inGroup('clergy');
        $data['isClergyAwaitingAppointment'] = $this->isClergyAwaitingAppointment($user, $profile);
        $data['adminScope'] = $isElevatedAdmin ? $this->resolveElevatedAdminScopeLabel($user) : null;
        $data['parishAffiliation'] = $this->resolveParishAffiliation($profile);
        $data['otherAffiliations'] = $this->resolveAllParishAffiliations((int) $user->id, (int) ($profile['parish_id'] ?? 0));
        $data['provinces'] = $this->hierarchyService->provincesList();
        $data['diocesesByProvince'] = $this->hierarchyService->diocesesByProvince();
        $data['parishesByDiocese'] = $this->hierarchyService->parishesByDiocese();
        $statusOptions = [];
        foreach (MembershipStatusService::affiliationStatuses() as $status) {
            $statusOptions[$status] = MembershipStatusService::label($status);
        }
        $data['membershipStatusOptions'] = $statusOptions;
        $data['baptismRecordStatus'] = $this->resolveBaptismRecordStatus($profile, $user);
        $data['hasHomeParish'] = ((int) ($this->getHomeparishId() ?? 0)) > 0;
        $data['registrationStatus'] = $state['status'];
        $data['primaryParishId'] = (int) ($profile['parish_id'] ?? 0);
        $data['pendingParishId'] = (int) ($state['registration_request']['parish_id'] ?? 0);
        $returnToCandidate = $this->request->getGet('return_to');
        if (!is_string($returnToCandidate)) {
            $oldReturnToCandidate = $this->request->getOldInput('return_to');
            $returnToCandidate = is_string($oldReturnToCandidate) ? $oldReturnToCandidate : null;
        }
        $data['returnTo'] = $this->resolveSafeReturnTo($returnToCandidate);

        return view('MemberPortal\Views\Profile/edit', $data);
    }

    /**
     * Update current user's profile
     */
    public function update()
    {
        if (!auth()->loggedIn()) {
            return redirect()->to('login');
        }

        if ($redirect = $this->requirePermission('profile.edit')) {
            return $redirect;
        }

        $user = auth()->user();
        $state = $this->resolveCurrentUserProfileState($user);

        if ($state['requires_completion']) {
            return redirect()->to('/profile/complete')->with('error', lang('Profile.pendingProfileRedirectNotice'));
        }

        $profile = $state['profile'];

        if (!$profile) {
            $fallbackPath = $this->canAccessMyDashboard($user)
                ? '/me'
                : $this->resolveDashboardScope($user)['route'];

            return redirect()->to($fallbackPath)->with('error', lang('Profile.missingProfileIntegrityNotice'));
        }

        $rules = [
            'first_name' => 'permit_empty|string|max_length[255]',
            'middle_name' => 'permit_empty|string|max_length[255]',
            'last_name' => 'permit_empty|string|max_length[255]',
            'phone_country_code' => 'permit_empty|valid_calling_code',
            'phone' => 'permit_empty|valid_phone_e164',
            'address' => 'permit_empty|string',
            'address_line_2' => 'permit_empty|string',
            'city' => 'permit_empty|string|max_length[255]',
            'state' => 'permit_empty|string|max_length[50]',
            'zip' => 'permit_empty|string|max_length[20]',
            'country' => 'permit_empty|valid_country',
            'birth_date' => 'permit_empty|valid_date',
            'spiritual_gifts' => 'permit_empty|string',
            'locale' => 'permit_empty|in_list[en,es,fr]',
        ];

        $file = $this->request->getFile('profile_picture');
        $profilePictureError = $this->profilePictureValidationError($file);

        if (!$this->validate($rules) || $profilePictureError !== null) {
            $errors = $this->validator->getErrors();
            if ($profilePictureError !== null) {
                $errors['profile_picture'] = $profilePictureError;
            }

            return redirect()->back()->withInput()->with('errors', $errors);
        }

        $callingCode = $this->request->getPost('phone_country_code');
        $localPhone = $this->request->getPost('phone');
        $e164Phone = PhoneHelper::toE164($callingCode, $localPhone);

        $updateData = [
            'first_name' => $this->request->getPost('first_name'),
            'middle_name' => $this->request->getPost('middle_name'),
            'last_name' => $this->request->getPost('last_name'),
            'phone' => $e164Phone,
            'phone_country_code' => $callingCode ?: null,
            'address' => $this->request->getPost('address'),
            'address_line_2' => $this->request->getPost('address_line_2') ?: null,
            'city' => $this->request->getPost('city'),
            'state' => $this->request->getPost('state'),
            'zip' => $this->request->getPost('zip'),
            'country' => $this->request->getPost('country') ?: null,
            'birth_date' => $this->request->getPost('birth_date') ?: null,
            'spiritual_gifts' => $this->request->getPost('spiritual_gifts'),
            'locale' => $this->request->getPost('locale') ?: 'en',
        ];

        foreach (array_keys($updateData) as $field) {
            if (!$this->profileColumnExists($field)) {
                unset($updateData[$field]);
            }
        }

        // Handle profile picture upload
        if ($file && $file->isValid() && !$file->hasMoved()) {
            try {
                $storedPath = $this->storeProfilePictureForUser($file, (int) $user->id);
            } catch (\Throwable $e) {
                log_message('error', 'Profile picture storage failed for user {user}: {message}', [
                    'user' => (int) $user->id,
                    'message' => $e->getMessage(),
                ]);
                $storedPath = null;
            }

            if ($storedPath === null || !$this->profileColumnExists('profile_picture')) {
                return redirect()->back()->withInput()->with('errors', [
                    'profile_picture' => lang('Upload.fileNotStored'),
                ]);
            }

            if (!empty($profile['profile_picture'])) {
                $oldFile = $this->resolveStoredUploadAbsolutePath((string) $profile['profile_picture'], (int) $user->id);
                if ($oldFile !== null && is_file($oldFile)) {
                    @unlink($oldFile);
                }
            }

            $updateData['profile_picture'] = $storedPath;
        }

        $this->getProfileModel()->update($profile['id'], $updateData);

        // Sync the canonical person record with the updated profile data.
        (new \App\Services\PersonProfileSyncService())->syncFromProfile((int) $profile['id']);

        // Refresh cached locale in session so the change takes effect immediately
        $effectiveLocale = (string) ($updateData['locale'] ?? 'en');
        session()->set('user_locale', $effectiveLocale);
        service('request')->setLocale($effectiveLocale);

        // Sync primary parish and save any additional parish affiliations
        // against the canonical parish_affiliation table.
        $primaryParishId = (int) ($profile['parish_id'] ?? 0);
        $pendingParishId = (int) ($state['registration_request']['parish_id'] ?? 0);
        $affiliations = $this->request->getPost('affiliations') ?? [];

        // Resolve the member's existing live affiliations and permitted
        // dioceses up front: a posted parish the member is not already
        // affiliated with is only acceptable inside a diocese the member
        // already belongs to (registered, pending, primary, or existing
        // secondary). Anything else must go through the reviewed
        // join-parish flow — otherwise self-service could inject a live
        // parish_affiliation row into any parish (cross-tenant IDOR).
        $db = db_connect();
        $existingParishIds = array_map('intval', array_column(
            $db->table('parish_affiliation')
                ->select('parish_id')
                ->where('linked_user_id', (int) $user->id)
                ->where('deleted_at', null)
                ->get()
                ->getResultArray(),
            'parish_id'
        ));

        $postedParishIds = [];
        foreach ($affiliations as $affiliation) {
            $postedId = (int) ($affiliation['parish_id'] ?? 0);
            if ($postedId > 0) {
                $postedParishIds[] = $postedId;
            }
        }

        $lookupParishIds = array_values(array_filter(array_unique(array_merge(
            $postedParishIds,
            $existingParishIds,
            [$primaryParishId, $pendingParishId]
        ))));

        $dioceseByParish = [];
        if ($lookupParishIds !== []) {
            foreach ($db->table('parish')
                ->select('id, diocese_id')
                ->whereIn('id', $lookupParishIds)
                ->where('deleted_at', null)
                ->get()
                ->getResultArray() as $parishRow) {
                $dioceseByParish[(int) $parishRow['id']] = (int) ($parishRow['diocese_id'] ?? 0);
            }
        }

        $allowedDioceses = array_values(array_unique(array_filter(array_merge(
            [
                (int) ($profile['diocese_id'] ?? 0),
                (int) ($state['registration_request']['diocese_id'] ?? 0),
            ],
            array_map(
                static fn(int $parishId): int => $dioceseByParish[$parishId] ?? 0,
                array_merge($existingParishIds, [$primaryParishId, $pendingParishId])
            )
        ))));

        $filteredAffiliations = [];
        foreach ($affiliations as $affiliation) {
            $affParishId = (int) ($affiliation['parish_id'] ?? 0);
            if ($affParishId === $primaryParishId || $affParishId === $pendingParishId) {
                return redirect()->back()->withInput()->with('error', lang('Profile.cannotAddDuplicateParish'));
            }
            if ($affParishId > 0) {
                // Reject parish ids that do not resolve to a real parish.
                if (!isset($dioceseByParish[$affParishId])) {
                    return redirect()->back()->withInput()->with('error', lang('App.parishNotFound'));
                }
                if (!in_array($affParishId, $existingParishIds, true)
                    && !in_array($dioceseByParish[$affParishId], $allowedDioceses, true)) {
                    return redirect()->back()->withInput()->with('error', lang('Profile.affiliationOutsideDiocese'));
                }
                $filteredAffiliations[] = [
                    'parish_id' => $affParishId,
                ];
            }
        }

        $personId = (int) ($profile['person_id'] ?? 0) ?: null;
        $affiliationService = new \App\Services\MemberAffiliationService();
        $affiliationService->ensurePrimaryAffiliationForUser((int) $user->id, $primaryParishId, $personId);
        // Self-service reconciliation only creates missing rows as 'visitor';
        // existing affiliations keep whatever status operators/pathways set,
        // so this save can never undo a revocation (CWE-367).
        $affiliationService->replaceSecondaryAffiliationsForUser(
            (int) $user->id,
            $primaryParishId,
            $filteredAffiliations,
            $personId,
            true
        );

        $returnToCandidate = $this->request->getPost('return_to');
        $returnTo = is_string($returnToCandidate) ? $this->resolveSafeReturnTo($returnToCandidate) : null;

        return redirect()->to($returnTo ?? 'profile')->with('success', lang('App.successUpdated'));
    }

    /**
     * @return array{profile: array<string,mixed>|null, registration_request: array<string,mixed>|null, status: string, requires_completion: bool}
     */
    protected function resolveCurrentUserProfileState(object $user): array
    {
        $profileModel = $this->getProfileModel();
        $profile = $profileModel->where('user_id', $user->id)->first();

        // profile.membership_status no longer exists as a column — decorate the
        // array with the canonical status from the user's parish affiliation so
        // views keep reading $profile['membership_status'].
        if (is_array($profile)) {
            $affiliationStatus = model(\App\Models\MemberParishAffiliationModel::class)
                ->statusForUser((int) $user->id);
            if ($affiliationStatus !== null) {
                $profile['membership_status'] = $affiliationStatus;
            }
        }

        $registrationRequest = $this->getCurrentRegistrationRequest();
        $status = $this->getRegistrationStatus($registrationRequest);

        $isStaffAdmin = $user->inGroup('systemadmin')
            || $user->inGroup('provinceadmin')
            || $user->inGroup('dioceseadmin')
            || $user->inGroup('parishadmin');

        $isLegacyMissingProfile = $registrationRequest === null && !$profile;

        return [
            'profile' => $profile,
            'registration_request' => $registrationRequest,
            'status' => $status,
            'requires_completion' => !$isStaffAdmin
                && ($status === 'pending_profile' || $isLegacyMissingProfile),
        ];
    }

    /**
     * Summarize trusted-device state without exposing device metadata.
     *
     * @return array{trusted_device_count: int, current_device_trusted: bool}
     */
    private function resolveTrustedDeviceStatus(int $userId): array
    {
        $service = new TrustedDeviceService();
        $devices = $service->listForUser($userId);
        $current = $service->resolveFromRequest($this->request, $userId);

        return [
            'trusted_device_count'   => count($devices),
            'current_device_trusted' => $current !== null,
        ];
    }

    /**
     * Delete profile picture
     */
    public function deletePicture()
    {
        if (!auth()->loggedIn()) {
            return $this->jsonResponse(['success' => false, 'message' => lang('MemberPortal.notAuthenticated')], 401);
        }

        $user = auth()->user();
        $profile = $this->getProfileModel()->where('user_id', $user->id)->first();

        if (!$profile || empty($profile['profile_picture'])) {
            return $this->jsonResponse(['success' => false, 'message' => lang('MemberPortal.noPictureTodelete')], 404);
        }

        // Delete file from disk
        $filePath = $this->resolveStoredUploadAbsolutePath((string) $profile['profile_picture'], (int) $user->id);
        if ($filePath !== null && is_file($filePath)) {
            @unlink($filePath);
        }

        // Update database
        if ($this->profileColumnExists('profile_picture')) {
            $this->getProfileModel()->update($profile['id'], ['profile_picture' => null]);
        }

        return $this->jsonResponse(['success' => true, 'message' => lang('MemberPortal.picturDeletedSuccess')]);
    }

    /**
     * @return array<int,string>
     */
    protected function getProfileColumns(): array
    {
        if ($this->profileColumnsCache !== null) {
            return $this->profileColumnsCache;
        }

        $db = db_connect();
        $table = $this->resolveExistingProfileTable();
        if ($table === null) {
            $this->profileColumnsCache = [];
            return [];
        }

        try {
            $columns = $db->getFieldNames($table);
            if ($columns !== []) {
                $this->profileColumnsCache = $columns;
                return $columns;
            }
        } catch (\Throwable $e) {
            // Fall through to empty result.
        }

        $this->profileColumnsCache = [];
        return [];
    }

    protected function resolveExistingProfileTable(): ?string
    {
        return $this->schemaResolver->resolveExistingProfileTable();
    }

    private function profileColumnExists(string $column): bool
    {
        $columns = array_map('strtolower', $this->getProfileColumns());
        return $columns === [] || in_array(strtolower($column), $columns, true);
    }

    protected function profilePictureValidationError(?UploadedFile $file): ?string
    {
        $validation = UploadValidationService::validateFile($file, [
            'max_bytes' => self::PROFILE_PICTURE_MAX_BYTES,
            'allowed_mime_types' => self::PROFILE_PICTURE_ALLOWED_MIMES,
            'type_label' => 'JPG, PNG, GIF',
        ]);

        return $validation['ok'] ? null : (string) $validation['message'];
    }

    private function storeProfilePictureForUser($file, int $userId): ?string
    {
        if ($userId <= 0 || !$file || !$file->isValid() || $file->hasMoved()) {
            return null;
        }

        $folder = \App\Services\UploadPathService::profileAvatarRelativeDir($userId);
        $targetDir = \App\Services\UploadPathService::absoluteUploadDir($folder);
        if ($targetDir === null) {
            return null;
        }

        if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            return null;
        }

        // Normalize the extension to a safe whitelist based on the detected MIME type.
        // Never trust the client-supplied extension — a file named evil.php with image
        // MIME headers could otherwise be stored with a .php extension.
        $safeExtension = $this->resolveSafeImageExtension($file);
        if ($safeExtension === null) {
            return null;
        }

        $newName = bin2hex(random_bytes(16)) . '.' . $safeExtension;
        $file->move($targetDir, $newName);

        return $folder . '/' . $newName;
    }

    /**
     * Resolve a safe image extension from the uploaded file's detected MIME type.
     * Returns null if the MIME type is not in the whitelist.
     *
     * @return string|null
     */
    private function resolveSafeImageExtension($file): ?string
    {
        $mimeType = strtolower((string) $file->getMimeType());

        return match ($mimeType) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png'              => 'png',
            'image/gif'              => 'gif',
            'image/webp'             => 'webp',
            default                  => null,
        };
    }

    /**
     * Resolves a stored upload path under WRITEPATH/uploads with traversal protection.
     * Supports legacy flat filenames by scoping to the profile user's folder.
     */
    private function resolveStoredUploadAbsolutePath(string $storedPath, int $userId): ?string
    {
        $storedPath = trim($storedPath);
        if ($storedPath === '') {
            return null;
        }

        $uploadsRoot = rtrim((string) realpath(rtrim(WRITEPATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'uploads'), DIRECTORY_SEPARATOR);
        if ($uploadsRoot === '') {
            return null;
        }

        $normalized = ltrim(str_replace('\\', '/', $storedPath), '/');
        $segments = array_values(array_filter(explode('/', $normalized), static fn(string $segment): bool => $segment !== '' && $segment !== '.'));
        foreach ($segments as $segment) {
            if ($segment === '..') {
                return null;
            }
        }

        $scopedPath = implode(DIRECTORY_SEPARATOR, $segments);
        if ($scopedPath === '') {
            return null;
        }

        $candidate = $uploadsRoot . DIRECTORY_SEPARATOR . $scopedPath;
        $candidateReal = realpath($candidate);
        if (is_string($candidateReal) && str_starts_with($candidateReal, $uploadsRoot . DIRECTORY_SEPARATOR)) {
            return $candidateReal;
        }

        $basename = basename($scopedPath);
        if ($basename === '' || $userId <= 0) {
            return null;
        }

        $legacyCandidates = [
            $uploadsRoot . DIRECTORY_SEPARATOR . 'profile' . DIRECTORY_SEPARATOR . $userId . DIRECTORY_SEPARATOR . $basename,
            $uploadsRoot . DIRECTORY_SEPARATOR . 'profile' . DIRECTORY_SEPARATOR . $userId . DIRECTORY_SEPARATOR . 'avatar' . DIRECTORY_SEPARATOR . $basename,
        ];

        foreach ($legacyCandidates as $legacy) {
            $legacyReal = realpath($legacy);
            if (is_string($legacyReal) && str_starts_with($legacyReal, $uploadsRoot . DIRECTORY_SEPARATOR)) {
                return $legacyReal;
            }
        }

        return null;
    }

    /**
     * A cleric is "awaiting parish appointment" only while they hold no
     * current office. profile.parish_id is never populated by the clergy
     * appointment flow, so the canonical leadership_position state —
     * not the member-registration parish mirror — decides the badge.
     */
    private function isClergyAwaitingAppointment(object $user, ?array $profile): bool
    {
        return $user->inGroup('clergy')
            && empty($profile['parish_id'])
            && ! (new \App\Services\ClergyReviewService())->hasAppointedOffice((int) $user->id);
    }

    /**
     * Resolve province/diocese/parish names for the user's profile.
     *
     * @return array{province: string, diocese: string, parish: string}
     */
    private function resolveParishAffiliation(?array $profile): array
    {
        $result = ['province' => '', 'diocese' => '', 'parish' => ''];

        if (!$profile) {
            return $result;
        }

        $result['province'] = $this->hierarchyService->nameFor('province', (int) ($profile['province_id'] ?? 0));
        $result['diocese'] = $this->hierarchyService->nameFor('diocese', (int) ($profile['diocese_id'] ?? 0));
        $result['parish'] = $this->hierarchyService->nameFor('parish', (int) ($profile['parish_id'] ?? 0));

        return $result;
    }

    /**
     * Resolve all parish affiliations for a user, including the primary one.
     *
     * @return array<int, array<string, mixed>>
     */
    private function resolveAllParishAffiliations(int $userId, int $primaryParishId): array
    {
        return $this->hierarchyService->parishAffiliationsForUser($userId, $primaryParishId);
    }

    /**
     * Resolve the member-facing completion checklist shown on the profile overview.
     * Optional address lines and region-specific postal fields are intentionally not required.
     *
     * @return array{name: bool, phone: bool, address: bool, birth_date: bool, spiritual_gifts: bool, profile_picture: bool}
     */
    protected function resolveCompletionChecklist(?array $profile): array
    {
        $checklist = [
            'name' => false,
            'phone' => false,
            'address' => false,
            'birth_date' => false,
            'spiritual_gifts' => false,
            'profile_picture' => false,
        ];

        if (!$profile) {
            return $checklist;
        }

        $filled = static function (string $field) use ($profile): bool {
            $value = trim((string) ($profile[$field] ?? ''));

            return $value !== '' && $value !== '0000-00-00';
        };

        $checklist['name'] = $filled('first_name') && $filled('last_name');
        $checklist['phone'] = $filled('phone');
        $checklist['address'] = $filled('address')
            && $filled('city')
            && $filled('country');
        $checklist['birth_date'] = $filled('birth_date');
        $checklist['spiritual_gifts'] = $filled('spiritual_gifts');
        $checklist['profile_picture'] = $filled('profile_picture');

        return $checklist;
    }

    /**
     * Calculate profile completion percentage from the same checklist the
     * member sees, rather than an unrelated field-weighted score.
     */
    protected function calculateCompletionPct(?array $profile): int
    {
        $checklist = $this->resolveCompletionChecklist($profile);
        $filled = count(array_filter($checklist));

        return (int) round(($filled / count($checklist)) * 100);
    }

    /**
     * Resolve canonical parish-recorded baptism status from sacramental_record
     * without falling back to raw profile.baptism_date.
     *
     * @return array{is_recorded: bool, baptism_date: ?string}
     */
    protected function resolveBaptismRecordStatus(?array $profile, $user = null): array
    {
        $status = [
            'is_recorded' => false,
            'baptism_date' => null,
        ];

        $personId = (int) ($profile['person_id'] ?? 0);
        if ($personId <= 0) {
            return $status;
        }

        $parishId = $this->getHomeparishId();
        if ($parishId <= 0) {
            $parishId = (int) ($profile['parish_id'] ?? 0);
        }
        if ($parishId <= 0) {
            return $status;
        }

        $db = db_connect();
        if (!$db->tableExists('sacramental_record') || !$db->tableExists('person')) {
            return $status;
        }

        $computed = (new \App\Services\SacramentFlagSyncService())->recomputeForPerson($personId, $parishId);

        return [
            'is_recorded' => (bool) ($computed['is_baptized'] ?? false),
            'baptism_date' => $computed['baptism_date'] ?? null,
        ];
    }

    /**
     * Allow only local Personal Hub destinations as post-edit return targets.
     * External URLs, protocol-relative URLs, and non-personal actions are ignored.
     */
    protected function resolveSafeReturnTo(?string $candidate): ?string
    {
        if ($candidate === null) {
            return null;
        }

        $candidate = trim($candidate);
        if ($candidate === '' || strlen($candidate) > 500 || preg_match('/\s/', $candidate) === 1 || preg_match('/[\x00-\x1F\x7F]/', $candidate) === 1) {
            return null;
        }

        if ($candidate[0] !== '/' || str_starts_with($candidate, '//') || str_contains($candidate, '\\')) {
            return null;
        }

        $parts = parse_url($candidate);
        if ($parts === false) {
            return null;
        }
        foreach (['scheme', 'host', 'user', 'pass', 'port'] as $urlPart) {
            if (isset($parts[$urlPart])) {
                return null;
            }
        }

        $path = '/' . ltrim((string) ($parts['path'] ?? '/'), '/');
        $allowedPaths = [
            '/me',
            '/profile',
            '/session/devices',
            '/me/clergy-transfer',
        ];
        if (!in_array($path, $allowedPaths, true) || isset($parts['query'])) {
            return null;
        }

        $fragment = '';
        if (isset($parts['fragment']) && $parts['fragment'] !== '') {
            if (preg_match('/\A[A-Za-z0-9_-]+\z/', $parts['fragment']) !== 1) {
                return null;
            }
            $fragment = '#' . $parts['fragment'];
        }

        return $path . $fragment;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    protected function filterPayloadByTableColumns(string $baseTable, array $payload): array
    {
        return $this->schemaResolver->filterPayloadByTableColumns($baseTable, $payload);
    }
}
