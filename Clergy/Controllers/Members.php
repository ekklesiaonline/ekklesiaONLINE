<?php

namespace Clergy\Controllers;

use App\Controllers\AdminHierarchyGuard;
use App\Controllers\BaseController;
use App\Libraries\DataEncryption;
use App\Libraries\PhoneHelper;
use App\Libraries\SchemaResolver;
use App\Services\HierarchyService;
use App\Services\MemberAffiliationService;
use App\Services\NonPortalMemberProvisioningService;
use App\Services\MembershipStatusService;
use App\Services\ProvinceStaffDirectoryService;
use App\Services\UploadPathService;
use App\Services\UploadValidationService;

class Members extends BaseController
{
    use AdminHierarchyGuard;

    private const PROFILE_PICTURE_MAX_BYTES = 2048 * 1024;
    private const PROFILE_PICTURE_ALLOWED_MIMES = ['image/jpeg', 'image/jpg', 'image/png', 'image/gif'];

    protected $profileModel;
    protected $parishModel;
    protected $memberParishAffiliationModel;
    protected $nonPortalProvisioningService;
    protected MemberAffiliationService $memberAffiliations;
    private ProvinceStaffDirectoryService $provinceStaffDirectory;
    private HierarchyService $hierarchyService;

    public function __construct()
    {
        $this->parishModel = model('ParishModel');
        $this->memberAffiliations = new MemberAffiliationService();
        $this->provinceStaffDirectory = new ProvinceStaffDirectoryService();
        $this->hierarchyService = new HierarchyService();
    }

    protected function getProfileModel()
    {
        if ($this->profileModel === null) {
            $this->profileModel = model('ProfileModel');
        }

        return $this->profileModel;
    }

    protected function getMemberParishAffiliationModel()
    {
        if ($this->memberParishAffiliationModel === null) {
            $this->memberParishAffiliationModel = model('MemberParishAffiliationModel');
        }

        return $this->memberParishAffiliationModel;
    }

    protected function getNonPortalProvisioningService(): NonPortalMemberProvisioningService
    {
        if ($this->nonPortalProvisioningService === null) {
            $this->nonPortalProvisioningService = new NonPortalMemberProvisioningService();
        }

        return $this->nonPortalProvisioningService;
    }

    /**
     * Redirect to members index with a de-duplicated flash error.
     * Prevents duplicate alerts when the same message is already in flash/session.
     */
    protected function redirectMembersError(string $message)
    {
        $existingFlash = session()->getFlashdata('error');
        $existing = $existingFlash !== null ? (string) $existingFlash : (string) session('error');

        if ($existing === $message) {
            return redirect()->to('/members');
        }

        return redirect()->to('/members')->with('error', $message);
    }

    /**
     * Display list of members (or admin staff for province admin)
     */
    public function index()
    {
        if ($redirect = $this->requirePermission('member.view')) {
            return $redirect;
        }

        $isProvinceAdmin = $this->isProvinceAdmin();

        // Province admin: split view — province-level CRUD + diocesan read-only section.
        if ($isProvinceAdmin) {
            $db = \Config\Database::connect();
            $profileTable = $this->resolveExistingProfileTable($db);
            if ($profileTable === null) {
                return redirect()->to('/province/dashboard')->with('error', lang('App.errorGeneric'));
            }

            $scope = $this->resolveProvinceScopeForStaffManagement();
            $provinceId = (int) ($scope['province_id'] ?? 0);
            if ($provinceId <= 0) {
                return redirect()->to('/province/dashboard')->with('error', lang('Members.unableResolveProvince'));
            }

            // Diocese filter for the diocesan section: GET param takes precedence over session.
            $requestedDioceseId = (int) $this->request->getGet('diocese_scope_id');
            if ($requestedDioceseId > 0) {
                $selectedDioceseId = $this->hierarchyService->dioceseInProvince($requestedDioceseId, $provinceId) ? $requestedDioceseId : null;
            } else {
                $selectedDioceseId = $this->resolveSelectedDioceseForProvince($provinceId);
            }

            // --- Province staff: provinceadmin group users scoped to this province ---
            $provinceStaff = $this->provinceStaffDirectory->provinceStaff($profileTable, $provinceId);
            $provinceStaff = array_map(static function (array $row): array {
                $row['phone'] = DataEncryption::decrypt($row['phone'] ?? null);
                return $row;
            }, $provinceStaff);
            $provinceStaff = $this->annotateRowsWithProfilePending($provinceStaff, 'user_id', 'profile_id');

            // --- Diocesan staff: diocesanadmin, parishadmin, clergy — read-only for province admin ---
            $diocesanStaff = $this->provinceStaffDirectory->diocesanStaff($profileTable, $provinceId, $selectedDioceseId);
            $diocesanStaff = array_map(static function (array $row): array {
                $row['phone'] = DataEncryption::decrypt($row['phone'] ?? null);
                return $row;
            }, $diocesanStaff);
            $diocesanStaff = $this->annotateRowsWithProfilePending($diocesanStaff, 'user_id', 'profile_id');

            // Dioceses list for the diocesan section filter dropdown.
            $diocesesInProvince = $this->hierarchyService->diocesesInProvince($provinceId);

            $data = array_merge($this->getCommonViewData('Staff Management'), [
                'is_admin_management' => true,
                'province_staff'      => $provinceStaff,
                'diocesan_staff'      => $diocesanStaff,
                'canManageProvinceStaff' => false,
                'dioceses_in_province' => $diocesesInProvince,
                'staff_roles' => [
                    'provinceadmin'        => 'Province Admin',
                    'dioceseadmin'         => 'Diocesan Admin',
                    'parishadmin'          => 'Parish Admin',
                    'clergy'               => 'Clergy',
                    'finance'              => 'Finance Officer',
                    'vestry_secretary'     => 'Vestry Secretary',
                    'volunteer_coordinator' => 'Volunteer Coordinator',
                    'followup_coordinator' => 'Follow-up Coordinator',
                    'followup_volunteer'   => 'Follow-up Volunteer',
                    'worship_coordinator'  => 'Worship Coordinator',
                    'worship_volunteer'    => 'Worship Volunteer',
                    'member'               => 'Member',
                ],
                'isProvinceAdmin'  => true,
                'scope_province_id' => $provinceId,
                'scope_diocese_id'  => $selectedDioceseId,
            ]);

            return view('Clergy\Views\Members/admin-management', $data);
        }

        // Non-ProvinceAdmin: delegated to unified People directory with members scope.
        $parishId = (int) ($this->getOperationalParishId() ?? 0);

        if ($parishId <= 0) {
            return redirect()->to('/dashboard')->with('error', lang('Members.noParishSelected'));
        }

        $status = $this->request->getGet('status');
        $page = max(1, (int) ($this->request->getGet('page') ?? 1));
        $perPage = (int) ($this->request->getGet('per_page') ?? 25);
        if ($perPage < 10 || $perPage > 100) {
            $perPage = 25;
        }

        $query = [
            'scope'    => 'members',
            'page'     => $page,
            'per_page' => $perPage,
        ];
        if (is_string($status) && $status !== '') {
            $query['status'] = $status;
        }

        return redirect()->to('/people?' . http_build_query($query));
    }

    /**
     * Show member details.
     *
     * The dedicated Members detail view has been unified into the People
     * directory (see People::view()), the same way index()/search() already
     * delegate their listing to /people. This keeps a single canonical
     * "view person" page instead of two independently-maintained templates.
     */
    public function view($id)
    {
        if ($redirect = $this->requirePermission('member.view')) {
            return $redirect;
        }

        return redirect()->to('/people/view/' . (int) $id);
    }

    /**
     * Show create admin account form
     */
    public function create()
    {
        if ($redirect = $this->requirePermission('member.create')) {
            return $redirect;
        }

        // Province admins must use Quick Create Admin from dashboard for explicit parish selection
        if ($this->isProvinceAdmin()) {
            return redirect()->to('/province/dashboard')
                ->with('error', lang('Members.provinceAdminRestriction'));
        }

        if ($redirect = $this->requireParish()) {
            return $redirect;
        }

        $allowedRoles = $this->getCreatableRoles();
        if (empty($allowedRoles)) {
            return redirect()->to('/members')->with('error', lang('Members.notAllowed'));
        }

        return view('Clergy\Views\Members/create', array_merge(
            $this->getCommonViewData('Create Account'),
            ['allowedRoles' => $allowedRoles]
        ));
    }

    /**
     * Store new admin account
     */
    public function store()
    {
        if ($redirect = $this->requirePermission('member.create')) {
            return $redirect;
        }

        // Province admins must use Quick Create Admin from dashboard for explicit parish selection
        if ($this->isProvinceAdmin()) {
            return redirect()->to('/province/dashboard')
                ->with('error', lang('Members.provinceAdminRestriction'));
        }

        if ($redirect = $this->requireParish()) {
            return $redirect;
        }

        $allowedRoles = $this->getCreatableRoles();
        if (empty($allowedRoles)) {
            return redirect()->to('/members')->with('error', lang('Members.notAllowed'));
        }

        $roleValidation = implode(',', $allowedRoles);

        $rules = [
            'email' => 'required|valid_email',
            'password' => 'required|min_length[8]',
            'role' => 'required|in_list[' . $roleValidation . ']',
            'first_name' => 'required|min_length[2]',
            'last_name' => 'required|min_length[2]',
            'nickname'   => 'permit_empty|max_length[100]',
            'phone_country_code' => 'permit_empty|valid_calling_code',
            'phone' => 'permit_empty|valid_phone_e164',
            'country' => 'permit_empty|valid_country',
        ];

        $profilePictureFile = $this->request->getFile('profile_picture');
        $profilePictureValidation = $this->validateProfilePictureUpload($profilePictureFile);

        if (!$this->validate($rules) || !$profilePictureValidation['ok']) {
            $errors = $this->validator->getErrors();
            if (!$profilePictureValidation['ok']) {
                $errors['profile_picture'] = $profilePictureValidation['message'];
            }

            return redirect()->back()->withInput()->with('errors', $errors);
        }

        $email = $this->normalizeEmail((string) $this->request->getPost('email'));

        $emailExists = $this->emailIdentityExists($email);

        if ($emailExists) {
            return redirect()->back()->withInput()->with('errors', ['email' => 'Email is already in use.']);
        }

        $assignedParishId = (int) ($this->getOperationalParishId() ?? 0);
        $assignedParish = $assignedParishId > 0 ? $this->parishModel->findWithHierarchy($assignedParishId) : null;

        $callingCode = $this->request->getPost('phone_country_code');
        $localPhone = $this->request->getPost('phone');
        $e164Phone = PhoneHelper::toE164($callingCode, $localPhone);

        $profileFields = [
            'first_name' => $this->request->getPost('first_name'),
            'middle_name' => $this->request->getPost('middle_name'),
            'last_name' => $this->request->getPost('last_name'),
            'nickname' => $this->request->getPost('nickname') ?: null,
            'phone' => $e164Phone,
            'phone_country_code' => $callingCode ?: null,
            'address' => $this->request->getPost('address'),
            'address_line_2' => $this->request->getPost('address_line_2') ?: null,
            'city' => $this->request->getPost('city'),
            'state' => $this->request->getPost('state'),
            'zip' => $this->request->getPost('zip'),
            'country' => $this->request->getPost('country') ?: null,
            'birth_date' => $this->request->getPost('birth_date') ?: null,
            'baptism_date' => $this->request->getPost('baptism_date') ?: null,
            'is_confirmed' => $this->request->getPost('is_confirmed') ? 1 : 0,
            'confirmation_date' => $this->request->getPost('confirmation_date') ?: null,
            'spiritual_gifts' => $this->request->getPost('spiritual_gifts'),
        ];

        try {
            $created = (new \App\Services\AccountCreationService())->createAccount([
                'email' => $email,
                'role' => (string) $this->request->getPost('role'),
                'password' => (string) $this->request->getPost('password'),
                'parish_id' => $assignedParishId > 0 ? $assignedParishId : null,
                'province_id' => isset($assignedParish['province_id']) ? (int) $assignedParish['province_id'] : null,
                'diocese_id' => isset($assignedParish['diocese_id']) ? (int) $assignedParish['diocese_id'] : null,
                'create_person' => $assignedParishId > 0,
                'attach_parish_status' => 'member',
                'profile' => $profileFields,
            ]);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'Failed to attach the account to its parish.') {
                return redirect()->back()->withInput()->with('error', lang('Members.affiliationFailed'));
            }
            return redirect()->back()->withInput()->with('error', lang('App.errorFailedCreate'));
        } catch (\Exception $e) {
            return $this->safeRedirectError('An error occurred while creating the account. Please try again.', $e);
        }

        $userId = (int) $created['user_id'];

        // Handle profile picture upload (post-creation so the user folder exists).
        if ($profilePictureFile && $profilePictureFile->isValid() && !$profilePictureFile->hasMoved()) {
            try {
                $storedPath = $this->storeProfilePictureForUser($profilePictureFile, $userId);
            } catch (\Throwable $e) {
                log_message('error', 'Member profile-picture storage failed for user {user}: {message}', [
                    'user' => $userId,
                    'message' => $e->getMessage(),
                ]);
                $storedPath = null;
            }

            if ($storedPath === null) {
                return redirect()->back()->withInput()->with('errors', [
                    'profile_picture' => lang('Upload.fileNotStored'),
                ]);
            }

            if ((int) $created['profile_id'] > 0) {
                $this->getProfileModel()->update((int) $created['profile_id'], ['profile_picture' => $storedPath]);
            }
        }

        $this->audit()->log('member.create', [
            'parish_id' => $assignedParishId > 0 ? $assignedParishId : null,
            'entity_type' => 'member',
            'entity_id' => (int) $created['profile_id'] > 0 ? (int) $created['profile_id'] : $userId,
            'new_values' => [
                'user_id' => $userId,
                'role' => (string) $this->request->getPost('role'),
                'membership_status' => 'member',
                'parish_id' => $assignedParishId > 0 ? $assignedParishId : null,
            ],
        ]);

        return redirect()->to('/members')->with('success', lang('App.successCreated'));
    }

    public function storeNonPortal()
    {
        $result = $this->storeNonPortalPerson(
            1,  // isMember: 1 — full members
            'members',
            'member.create_non_portal',
            [
                'user_id' => 0,  // Will be populated from result
                'family_id' => null,
                'family_linked' => false,
            ]
        );

        // Handle redirect result from shared method
        if (is_array($result)) {
            return redirect()->to($result['redirectPath'])->with('success', lang('Members.nonPortalCreateSuccess'));
        }

        return $result;  // Return early redirect if validation failed
    }

    /**
     * Role policy matrix (guardrail):
     * System-level, province-level, diocese-level, and parish-level admin
     * accounts are created through the dedicated primary-admin controllers.
     * This endpoint is reserved for non-admin roles.
     *
     * - ProvinceAdmin can create: none (clergy accounts are diocese-owned)
     * - DiocesanAdmin can create: clergy, treasurer, volunteer_coordinator, member
     * - ParishAdmin can create: treasurer, volunteer_coordinator, member
     * - Everyone else: none
     *
     * Clergy is a diocese-domain entity: only diocesan admins create clergy
     * accounts, and only through the invitation flow in
     * Diocese\Controllers\ClergyAccounts.
     *
     * Keep this matrix aligned with form options and store() validation.
     */
    protected function getCreatableRoles(): array
    {
        $userId = (int) (auth()->id() ?? 0);
        if ($userId > 0) {
            $roleScope = $this->isProvinceAdmin()
                ? 'provinceadmin'
                : ($this->isDioceseAdmin() ? 'diocesanadmin' : (($this->user && $this->user->inGroup('parishadmin')) ? 'parishadmin' : 'none'));
            $cacheKey = 'members_creatable_roles_v2_' . $userId . '_' . $roleScope;
            $cache = \Config\Services::cache();
            $cached = $cache->get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $roles = [];
        if ($this->isProvinceAdmin()) {
            $roles = [];
        } elseif ($this->isDioceseAdmin()) {
            $roles = ['clergy', 'finance', 'vestry_secretary', 'volunteer_coordinator', 'followup_coordinator', 'worship_coordinator', 'member'];
        } elseif ($this->user && $this->user->inGroup('parishadmin')) {
            $roles = ['finance', 'vestry_secretary', 'volunteer_coordinator', 'followup_coordinator', 'followup_volunteer', 'worship_coordinator', 'worship_volunteer', 'member'];
        }

        if (isset($cacheKey)) {
            \Config\Services::cache()->save($cacheKey, $roles, 3600);
        }

        return $roles;
    }

    /**
     * POST members/revoke-portal-access/:id
     * Removes the email_password auth identity so the member can no longer log in
     * and the non-portal badge logic evaluates correctly.
     */
    public function revokePortalAccess(int $id): \CodeIgniter\HTTP\ResponseInterface
    {
        if ($redirect = $this->requirePermission('member.edit')) {
            return $this->response->setJSON(['success' => false, 'message' => lang('App.notAuthorized')])->setStatusCode(403);
        }

        $operationalParishId = (int) ($this->getOperationalParishId() ?? 0);
        $profile = $this->getProfileModel()->getProfileWithUser($id, $operationalParishId ?: null);

        if (!$profile) {
            return $this->response->setJSON(['success' => false, 'message' => lang('App.notFound')])->setStatusCode(404);
        }

        // The service re-verifies profile.parish_id — pass the parish of the
        // already scope-verified profile, not the (possibly different or
        // unset) home parish property.
        $profileParishId = (int) ($profile['parish_id'] ?? 0);
        if ($profileParishId <= 0) {
            return $this->response->setJSON(['success' => false, 'message' => lang('App.notAuthorized')])->setStatusCode(403);
        }

        $userId = (int) ($profile['user_id'] ?? 0);
        if ($code = $this->guardTargetUserMutation($userId, true)) {
            return $this->response->setJSON(['success' => false, 'message' => $this->hierarchyGuardMessage($code)])->setStatusCode(403);
        }

        $result = $this->getNonPortalProvisioningService()->revokePortalAccess($userId, $profileParishId);

        if (!$result['ok']) {
            $httpStatus = $result['http_status'] ?? 500;
            return $this->response->setJSON([
                'success' => false,
                'message' => $result['message'],
                'error' => ['code' => $result['code'], 'message' => $result['message']],
            ])->setStatusCode($httpStatus);
        }

        $this->audit()->log('member.revoke_portal_access', array_merge(
            ['profile_id' => $id, 'user_id' => $userId],
            $this->buildParishContextMeta($profileParishId, self::ATTRIBUTION_POLICY_OPERATIONAL_DEFAULT)
        ));

        return $this->response->setJSON(['success' => true, 'message' => 'Portal access revoked successfully.']);
    }

    /**
     * Show edit member form
     */
    public function edit($id)
    {
        if ($redirect = $this->requirePermission('member.edit')) {
            return $redirect;
        }

        $operationalParishId = (int) ($this->getOperationalParishId() ?? 0);
        $profile = $this->getProfileModel()->getProfileWithUser($id, $operationalParishId ?: null, false);

        if (!$profile) {
            return $this->redirectMembersError('Member not found');
        }

        // Keep edit form status aligned to the current affiliation in operational parish.
        $parishId = (int) ($this->getOperationalParishId() ?? 0);
        if ($parishId > 0) {
            $affiliation = $this->getMemberParishAffiliationModel()
                ->where('linked_user_id', (int) ($profile['user_id'] ?? 0))
                ->where('parish_id', $parishId)
                ->orderBy('id', 'DESC')
                ->first();
            if (is_array($affiliation) && isset($affiliation['membership_status'])) {
                $profile['membership_status'] = (string) $affiliation['membership_status'];
            }
        }

        return view('Clergy\Views\Members/edit', array_merge($this->getCommonViewData('Edit Member'), [
            'profile' => $profile,
            'statusOptions' => \App\Services\MembershipStatusService::affiliationStatuses(),
        ]));
    }

    /**
     * Update member
     */
    public function update($id)
    {
        if ($redirect = $this->requirePermission('member.edit')) {
            return $redirect;
        }

        $operationalParishId = (int) ($this->getOperationalParishId() ?? 0);
        $profile = $this->getProfileModel()->getProfileWithUser($id, $operationalParishId ?: null, false);

        if (!$profile) {
            return $this->redirectMembersError('Member not found');
        }

        if ($code = $this->guardTargetUserMutation((int) ($profile['user_id'] ?? 0))) {
            return $this->redirectMembersError($this->hierarchyGuardMessage($code));
        }

        $rules = [
            'first_name' => 'required|min_length[2]',
            'last_name' => 'required|min_length[2]',
            'phone_country_code' => 'permit_empty|valid_calling_code',
            'phone' => 'permit_empty|valid_phone_e164',
            'country' => 'permit_empty|valid_country',
            'membership_status' => 'required|in_list[' . implode(',', \App\Services\MembershipStatusService::affiliationStatuses()) . ']',
            'status_reason' => 'permit_empty|max_length[500]',
        ];

        $profilePictureFile = $this->request->getFile('profile_picture');
        $profilePictureValidation = $this->validateProfilePictureUpload($profilePictureFile);

        if (!$this->validate($rules) || !$profilePictureValidation['ok']) {
            $errors = $this->validator->getErrors();
            if (!$profilePictureValidation['ok']) {
                $errors['profile_picture'] = $profilePictureValidation['message'];
            }

            return redirect()->back()->withInput()->with('errors', $errors);
        }

        $submittedStatus = (string) $this->request->getPost('membership_status');

        $callingCode = $this->request->getPost('phone_country_code');
        $localPhone = $this->request->getPost('phone');
        $e164Phone = PhoneHelper::toE164($callingCode, $localPhone);

        $profileData = [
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
            'baptism_date' => $this->request->getPost('baptism_date') ?: null,
            'is_confirmed' => $this->request->getPost('is_confirmed') ? 1 : 0,
            'confirmation_date' => $this->request->getPost('confirmation_date') ?: null,
            'spiritual_gifts' => $this->request->getPost('spiritual_gifts'),
        ];

        // Handle profile picture upload
        $oldProfilePictureFile = null;
        if ($profilePictureFile && $profilePictureFile->isValid() && !$profilePictureFile->hasMoved()) {
            try {
                $storedPath = $this->storeProfilePictureForUser($profilePictureFile, (int) ($profile['user_id'] ?? 0));
            } catch (\Throwable $e) {
                log_message('error', 'Member profile-picture storage failed for user {user}: {message}', [
                    'user' => (int) ($profile['user_id'] ?? 0),
                    'message' => $e->getMessage(),
                ]);
                $storedPath = null;
            }

            if ($storedPath === null) {
                return redirect()->back()->withInput()->with('errors', [
                    'profile_picture' => lang('Upload.fileNotStored'),
                ]);
            }

            if (!empty($profile['profile_picture'])) {
                $oldProfilePictureFile = $this->resolveStoredUploadAbsolutePath((string) $profile['profile_picture'], (int) ($profile['user_id'] ?? 0));
            }
            $profileData['profile_picture'] = $storedPath;
        }

        $this->getProfileModel()->update($id, $profileData);

        if ($oldProfilePictureFile !== null && is_file($oldProfilePictureFile)) {
            @unlink($oldProfilePictureFile);
        }

        // Sync the canonical person record with the updated profile data.
        (new \App\Services\PersonProfileSyncService())->syncFromProfile($id);

        // The affiliation row owns membership_status. Capture the current
        // status for the audit trail before the pathway transition.
        $parishId = (int) ($this->getOperationalParishId() ?? 0);
        $statusReason = trim((string) ($this->request->getPost('status_reason') ?? ''));
        $previousAffiliationStatus = null;

        // Sync affiliation status for current parish so /members, /people, and detail
        // views stay consistent with the status chosen in this edit form.
        if ($parishId > 0) {
            $previousAffiliation = $this->getMemberParishAffiliationModel()
                ->where('linked_user_id', (int) ($profile['user_id'] ?? 0))
                ->where('parish_id', $parishId)
                ->orderBy('id', 'DESC')
                ->first();
            $previousAffiliationStatus = (string) ($previousAffiliation['membership_status'] ?? '');

            $transition = (new \App\Services\MembershipPathwayService())->transitionForUser(
                (int) ($profile['user_id'] ?? 0),
                $parishId,
                $submittedStatus,
                auth()->loggedIn() ? (int) auth()->id() : null,
                $statusReason
            );

            if (! $transition['ok']) {
                $code = (string) ($transition['code'] ?? '');

                if ($code === 'reason_required') {
                    return redirect()->back()->withInput()->with('errors', [
                        'status_reason' => lang('Members.statusReasonRequired'),
                    ]);
                }

                if ($code === 'invalid_status') {
                    return redirect()->back()->withInput()->with('errors', [
                        'membership_status' => lang('App.errorInvalidInput'),
                    ]);
                }
                // affiliation_not_found / update_failed: the member may simply
                // not be affiliated with this parish; the profile update above
                // still stands.
            }
        }

        $this->audit()->log('member.update', [
            'parish_id' => (int) ($this->getOperationalParishId() ?? 0),
            'entity_type' => 'member',
            'entity_id' => (int) $id,
            'old_values' => [
                'membership_status' => $previousAffiliationStatus ?? '',
                'profile_picture' => !empty($profile['profile_picture']),
            ],
            'new_values' => [
                'membership_status' => $submittedStatus,
                'profile_picture' => array_key_exists('profile_picture', $profileData) ? true : !empty($profile['profile_picture']),
            ],
        ]);

        return redirect()->to('/members')->with('success', lang('App.successUpdated'));
    }

    /**
     * Delete member
     */
    public function delete($id)
    {
        if ($redirect = $this->requirePermission('member.delete')) {
            return $redirect;
        }

        $operationalParishId = (int) ($this->getOperationalParishId() ?? 0);
        $profile = $this->getProfileModel()->getProfileWithUser($id, $operationalParishId ?: null);

        if (!$profile) {
            return $this->jsonResponse(['success' => false, 'message' => lang('Clergy.memberNotFound')], 404);
        }

        if ($code = $this->guardTargetUserMutation((int) ($profile['user_id'] ?? 0), true)) {
            return $this->jsonResponse(['success' => false, 'message' => $this->hierarchyGuardMessage($code)], 403);
        }

        // Delete profile and user
        $this->audit()->log('member.delete', [
            'parish_id' => (int) ($this->getOperationalParishId() ?? 0),
            'entity_type' => 'member',
            'entity_id' => (int) $id,
            'old_values' => [
                'user_id' => (int) ($profile['user_id'] ?? 0),
                'membership_status' => (string) ($this->getMemberParishAffiliationModel()->statusForUser((int) ($profile['user_id'] ?? 0)) ?? ''),
            ],
        ]);

        $this->deactivateActiveAffiliationsForUser((int) ($profile['user_id'] ?? 0));

        if (!$this->getProfileModel()->delete($id)) {
            return $this->jsonResponse(['success' => false, 'message' => lang('Members.deleteError')], 500);
        }

        // If the person no longer has any active profiles, mark the canonical
        // person record as inactive.
        $this->deactivatePersonsForUser((int) ($profile['user_id'] ?? 0));

        // Note: User will be cascade deleted or you can handle separately

        return $this->jsonResponse(['success' => true, 'message' => lang('Clergy.memberDeletedSuccess')]);
    }

    public function bulkDelete()
    {
        if ($redirect = $this->requirePermission('member.delete')) {
            return $redirect;
        }

        $requested = (array) $this->request->getPost('member_ids');
        $memberIds = array_values(array_unique(array_filter(array_map('intval', $requested), static fn(int $id): bool => $id > 0)));
        $deleteReason = trim((string) $this->request->getPost('delete_reason'));

        if ($memberIds === []) {
            return $this->jsonResponse(['success' => false, 'message' => lang('Members.bulkDeleteSelectAtLeastOne')], 400);
        }

        if (strlen($deleteReason) < 8) {
            return $this->jsonResponse(['success' => false, 'message' => lang('App.bulkDeleteReasonRequired')], 400);
        }

        $deleted = 0;
        $skipped = 0;
        $operationalParishId = (int) ($this->getOperationalParishId() ?? 0);

        foreach ($memberIds as $memberId) {
            $profile = $this->getProfileModel()->getProfileWithUser($memberId, $operationalParishId ?: null);
            if (!$profile) {
                $skipped++;
                continue;
            }

            if ($this->guardTargetUserMutation((int) ($profile['user_id'] ?? 0), true) !== null) {
                $skipped++;
                continue;
            }

            $this->deactivateActiveAffiliationsForUser((int) ($profile['user_id'] ?? 0));

            $this->audit()->log('member.delete', [
                'parish_id' => (int) ($this->getOperationalParishId() ?? 0),
                'entity_type' => 'member',
                'entity_id' => (int) $memberId,
                'old_values' => [
                    'user_id' => (int) ($profile['user_id'] ?? 0),
                    'membership_status' => (string) ($this->getMemberParishAffiliationModel()->statusForUser((int) ($profile['user_id'] ?? 0)) ?? ''),
                ],
                'new_values' => [
                    'delete_reason' => $deleteReason,
                ],
                'meta' => [
                    'reason' => $deleteReason,
                    'bulk' => true,
                    'requested_count' => count($memberIds),
                ],
            ]);

            if ($this->getProfileModel()->delete($memberId)) {
                $this->deactivatePersonsForUser((int) ($profile['user_id'] ?? 0));

                $deleted++;
            } else {
                $skipped++;
            }
        }

        return $this->jsonResponse([
            'success' => $deleted > 0,
            'message' => lang('Members.bulkDeleteResult', [$deleted, $skipped]),
            'deleted' => $deleted,
            'skipped' => $skipped,
        ]);
    }

    /**
     * Deactivate all active affiliations for a user and return impacted parish IDs.
     *
     * @return array<int,int>
     */
    protected function deactivateActiveAffiliationsForUser(int $userId): array
    {
        return $this->memberAffiliations->deactivateActiveAffiliationsForUser($userId);
    }

    /**
     * Deactivate the canonical person records for a user if no active profiles
     * remain linked to them.
     */
    private function deactivatePersonsForUser(int $userId): void
    {
        $this->memberAffiliations->deactivatePersonsForUser($userId);
    }

    /**
     * AJAX search members
     */
    public function search()
    {
        if (!$this->checkPermission('member.view')) {
            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorUnauthorized'), 403, 'MEMBERS_VIEW_FORBIDDEN'), 403);
        }

        if ($redirect = $this->requireParish()) {
            return $this->jsonResponse($this->apiErrorPayload(lang('App.errorNoParishScope'), 403, 'PARISH_SCOPE_REQUIRED'), 403);
        }

        $keyword = $this->request->getGet('q');
        $parishId = $this->getOperationalParishId();

        $members = $this->getMemberParishAffiliationModel()->searchParishMembers((int) $parishId, (string) $keyword);

        return $this->jsonResponse($members);
    }

    protected function resolveProvinceScopeForStaffManagement(): array
    {
        $profile = $this->getProfile();

        $provinceId = !empty($profile['province_id']) ? (int) $profile['province_id'] : null;
        if ($provinceId === null && !empty($profile['diocese_id'])) {
            $provinceId = $this->hierarchyService->provinceIdForDiocese((int) $profile['diocese_id']);
        }

        if ($provinceId === null) {
            $parishId = (int) ($this->getOperationalParishId() ?? 0);
            if ($parishId > 0) {
                $parish = $this->parishModel->findWithHierarchy($parishId);
                if (!empty($parish['province_id'])) {
                    $provinceId = (int) $parish['province_id'];
                }
            }
        }

        return ['province_id' => $provinceId];
    }

    protected function isParishWithinCurrentDioceseScope(int $targetDioceseId): bool
    {
        if ($targetDioceseId <= 0) {
            return false;
        }

        $currentParishId = (int) ($this->getOperationalParishId() ?? 0);
        $currentParish = $currentParishId > 0 ? $this->parishModel->findWithHierarchy($currentParishId) : null;
        $currentDioceseId = (int) ($currentParish['diocese_id'] ?? 0);

        if ($currentDioceseId > 0) {
            return $currentDioceseId === $targetDioceseId;
        }

        if ($this->isDioceseAdmin()) {
            return $this->resolveDiocesanScopeId() === $targetDioceseId;
        }

        return false;
    }

    protected function resolveSelectedDioceseForProvince(int $provinceId): ?int
    {
        $sessionDioceseId = session()->get('province_selected_diocese_id');
        if ($sessionDioceseId === null || $sessionDioceseId === '') {
            return null;
        }

        $candidate = (int) $sessionDioceseId;
        if ($candidate <= 0) {
            return null;
        }

        if (!$this->hierarchyService->dioceseInProvince($candidate, $provinceId)) {
            return null;
        }

        return $candidate;
    }

    private function validateProfilePictureUpload($file): array
    {
        return UploadValidationService::validateFile($file, [
            'max_bytes' => self::PROFILE_PICTURE_MAX_BYTES,
            'allowed_mime_types' => self::PROFILE_PICTURE_ALLOWED_MIMES,
            'type_label' => 'JPG, PNG, GIF',
        ]);
    }

    private function storeProfilePictureForUser($file, int $userId): ?string
    {
        if ($userId <= 0 || !$file || !$file->isValid() || $file->hasMoved()) {
            return null;
        }

        $folder = UploadPathService::profileAvatarRelativeDir($userId);
        $targetDir = UploadPathService::absoluteUploadDir($folder);
        if ($targetDir === null) {
            return null;
        }

        if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            return null;
        }

        $newName = $file->getRandomName();
        $file->move($targetDir, $newName);

        return $folder . '/' . $newName;
    }

    /**
     * Resolves a stored upload path under WRITEPATH/uploads with traversal protection.
     * Supports legacy flat filenames by scoping to the member's user folder.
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

    private function resolveExistingProfileTable($db): ?string
    {
        return (new SchemaResolver($db))->resolveExistingProfileTable();
    }
}
