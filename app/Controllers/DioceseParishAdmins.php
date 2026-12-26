<?php

namespace App\Controllers;

use App\Libraries\DataEncryption;

class DioceseParishAdmins extends BaseController
{
    use AdminHierarchyGuard;
    public function index()
    {
        $scope = $this->requirePrimaryDiocese();
        if ($scope instanceof \CodeIgniter\HTTP\ResponseInterface) {
            return $scope;
        }

        $db = db_connect();
        $search = trim((string) ($this->request->getGet('q') ?? ''));
        $status = (string) ($this->request->getGet('status') ?? 'all');
        if (!in_array($status, ['all', 'active', 'disabled', 'pending'], true)) {
            $status = 'all';
        }

        $assignedParishSql = $db->fieldExists('administrative_parish_id', 'profile')
            ? 'COALESCE(p.administrative_parish_id, p.parish_id)'
            : 'p.parish_id';

        $builder = $db->table('auth_groups_users agu')
            ->select('agu.user_id, u.active, ai.secret AS email, ai.force_reset, p.first_name, p.last_name, p.phone, ' . $assignedParishSql . ' AS parish_id, c.name AS parish_name, pap.user_id AS primary_user_id')
            ->join('users u', 'u.id = agu.user_id')
            ->join('profile p', 'p.user_id = agu.user_id', 'left')
            ->join('parish c', 'c.id = ' . $assignedParishSql, 'inner')
            ->join('auth_identities ai', 'ai.user_id = agu.user_id AND ai.type = "email_password"', 'left')
            ->join('parish_admin_primary pap', 'pap.user_id = agu.user_id', 'left')
            ->where('agu.group', 'parishadmin')
            ->where('c.diocese_id', $scope['diocese_id'])
            ->when($search !== '', static fn($query) => $query->groupStart()->like('p.first_name', $search)->orLike('p.last_name', $search)->orLike('ai.secret', $search)->groupEnd())
            ->when($status === 'active', static fn($query) => $query->where('u.active', 1))
            ->when($status === 'disabled', static fn($query) => $query->where('u.active', 0))
            ->when($status === 'pending', static fn($query) => $query->where('u.active', 1)->where('ai.force_reset', 1))
            ->orderBy('c.name', 'ASC')
            ->orderBy('p.last_name', 'ASC')
            ->orderBy('p.first_name', 'ASC');

        $admins = $builder->get()->getResultArray();
        $admins = array_map(static function (array $admin): array {
            $admin['phone'] = DataEncryption::decrypt((string) ($admin['phone'] ?? '')) ?? '';
            return $admin;
        }, $admins);

        $parishes = $db->table('parish')
            ->select('id, name')
            ->where('diocese_id', $scope['diocese_id'])
            ->where('deleted_at', null)
            ->orderBy('name', 'ASC')
            ->get()
            ->getResultArray();

        $requestedParishId = max(0, (int) ($this->request->getGet('parish_id') ?? 0));
        $validParishIds = array_map(static fn (array $p): int => (int) ($p['id'] ?? 0), $parishes);
        $preselectParishId = ($requestedParishId > 0 && in_array($requestedParishId, $validParishIds, true))
            ? $requestedParishId
            : 0;

        return view('Diocese\Views\parish_admins', array_merge(
            $this->getCommonViewData(lang('System.sectionParishAdmins')),
            [
                'admins'              => $admins,
                'parishes'            => $parishes,
                'search'              => $search,
                'status'              => $status,
                'diocese_id'          => $scope['diocese_id'],
                'preselect_parish_id' => $preselectParishId,
            ]
        ));
    }

    public function store()
    {
        $scope = $this->requirePrimaryDiocese();
        if ($scope instanceof \CodeIgniter\HTTP\ResponseInterface) {
            return $scope;
        }

        if (!$this->validate([
            'first_name' => 'required|min_length[2]|max_length[100]',
            'last_name'  => 'required|min_length[2]|max_length[100]',
            'email'      => 'required|valid_email',
            'parish_id'  => 'required|integer',
            'phone'      => 'permit_empty|max_length[50]',
        ])) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $email = $this->normalizeEmail((string) $this->request->getPost('email'));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return redirect()->back()->withInput()->with('error', lang('System.invalidEmailAddress'));
        }

        $sanitizedPhone = trim((string) preg_replace('/[^0-9+\s-]/', '', (string) ($this->request->getPost('phone') ?? '')));
        if (strlen($sanitizedPhone) > 25) {
            return redirect()->back()->withInput()->with('error', lang('App.errorInvalidInput'));
        }

        $parishId = (int) $this->request->getPost('parish_id');
        $parish = model('ParishModel')->findWithHierarchy($parishId);
        if (!$parish || (int) ($parish['diocese_id'] ?? 0) !== $scope['diocese_id']) {
            return redirect()->back()->withInput()->with('error', lang('App.errorInvalidInput'));
        }

        $db = db_connect();
        $existingIdentity = $db->table('auth_identities')
            ->where('type', 'email_password')
            ->where('secret', $email)
            ->limit(1)
            ->get()
            ->getRowArray();

        if ($existingIdentity !== null) {
            return $this->convertExistingUserToParishAdmin(
                $db,
                $existingIdentity,
                $parish,
                $scope,
                $email
            );
        }

        $db->resetTransStatus();
        $db->transStart();
        try {
            $users = auth()->getProvider();
            $user = new \CodeIgniter\Shield\Entities\User([
                'username' => $email,
                'email'    => $email,
                'password' => bin2hex(random_bytes(32)),
            ]);
            $users->save($user);
            $created = $users->findById($users->getInsertID());
            if (!$created) {
                throw new \RuntimeException('User creation failed');
            }
            $created->activate();

            $db->table('auth_groups_users')->insert([
                'user_id' => (int) $created->id,
                'group' => 'parishadmin',
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $db->table('auth_identities')->where('user_id', (int) $created->id)->where('type', 'email_password')->update([
                'force_reset' => 1,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            $existingPrimary = $db->table('parish_admin_primary')
                ->where('parish_id', $parishId)
                ->get()
                ->getRow();

            $profileData = [
                'user_id'     => (int) $created->id,
                'parish_id'   => $parishId,
                'diocese_id'  => (int) $parish['diocese_id'],
                'province_id' => ! empty($parish['province_id']) ? (int) $parish['province_id'] : null,
                'first_name'  => trim((string) $this->request->getPost('first_name')),
                'last_name'   => trim((string) $this->request->getPost('last_name')),
                'phone'       => $sanitizedPhone,
            ];
            if ($db->fieldExists('portal_access', 'profile')) {
                $profileData['portal_access'] = 'invited';
            }
            $profileId = (int) model('ProfileModel')->insert($profileData, true);
            if ($profileId <= 0) {
                throw new \RuntimeException('Failed to create parish admin profile');
            }
            if (! (new \App\Services\ParishAdminAssignmentService($db))->assign((int) $created->id, $parishId)) {
                throw new \RuntimeException('Failed to assign parish admin scope');
            }

            $personId = (new \App\Services\PersonProfileSyncService())->syncFromProfile($profileId);

            if (! $this->ensureParishAdminAffiliation((int) $created->id, $parishId, $personId)) {
                throw new \RuntimeException('Failed to attach parish admin affiliation');
            }

            if (! $existingPrimary && ! model('ParishAdminPrimaryModel')->setPrimary($parishId, (int) $created->id, (int) auth()->id())) {
                throw new \RuntimeException('Failed to set parish primary admin');
            }

            $db->transComplete();
            if (!$db->transStatus()) {
                throw new \RuntimeException('Transaction failed');
            }

            (new \App\Services\AdminInvitationService())->send($email, (int) $created->id);

            $this->audit()->log('diocese.parish_admin.created', [
                'user_id'     => (int) auth()->id(),
                'entity_type' => 'admin_user',
                'entity_id'   => (int) $created->id,
                'new_values'  => ['role_group' => 'parishadmin', 'parish_id' => $parishId, 'diocese_id' => $scope['diocese_id']],
            ]);

            return redirect()->to(base_url('diocese/parish-admins'))->with('success', lang('System.adminUserCreated'));
        } catch (\Throwable $e) {
            $db->transRollback();
            return $this->safeRedirectError(lang('System.adminUserCreateFailed'), $e);
        }
    }

    /**
     * Ensure an operator has an affiliation row for their assigned parish
     * without making a canonical membership decision. Existing lifecycle
     * state is preserved exactly; a new row starts as a non-primary visitor.
     */
    private function ensureParishAdminAffiliation(int $userId, int $parishId, ?int $personId): bool
    {
        $db = db_connect();
        $builder = $db->table('parish_affiliation')
            ->where('parish_id', $parishId)
            ->where('deleted_at', null)
            ->groupStart()
                ->where('linked_user_id', $userId);
        if ((int) ($personId ?? 0) > 0) {
            $builder->orWhere('person_id', (int) $personId);
        }
        $builder->groupEnd();

        $existing = $builder->get()->getRowArray();
        if (is_array($existing)) {
            $status = \App\Services\MembershipStatusService::normalizeAffiliationStatus((string) ($existing['membership_status'] ?? 'visitor'));
            if (in_array($status, ['transferred', 'deceased'], true)) {
                return false;
            }
            if (in_array($status, ['member', 'inactive'], true)
                && (string) ($existing['end_date'] ?? '') !== ''
                && (string) $existing['end_date'] <= date('Y-m-d')) {
                return false;
            }

            $updates = [];
            if ((string) ($existing['end_date'] ?? '') !== ''
                && (string) $existing['end_date'] <= date('Y-m-d')) {
                $updates['end_date'] = null;
            }
            if ((int) ($existing['linked_user_id'] ?? 0) <= 0) {
                $updates['linked_user_id'] = $userId;
            }
            if ((int) ($existing['person_id'] ?? 0) <= 0 && (int) ($personId ?? 0) > 0) {
                $updates['person_id'] = (int) $personId;
            }
            if ($updates === []) {
                return true;
            }

            $updates['updated_at'] = date('Y-m-d H:i:s');

            return $db->table('parish_affiliation')
                ->where('id', (int) $existing['id'])
                ->update($updates) !== false;
        }

        return model('MemberParishAffiliationModel')->attachToParish($userId, $parishId, false, 'visitor', $personId);
    }

    /**
     * Convert an existing pending-registration (or unaffiliated lay) account
     * into the parish administrator for $parish without duplicating the user.
     *
     * @param array<string, mixed> $existingIdentity
     * @param array<string, mixed> $parish
     * @param array<string, mixed> $scope
     */
    private function convertExistingUserToParishAdmin(
        \CodeIgniter\Database\BaseConnection $db,
        array $existingIdentity,
        array $parish,
        array $scope,
        string $email
    ) {
        $existingUserId = (int) ($existingIdentity['user_id'] ?? 0);
        $parishId = (int) ($parish['id'] ?? 0);
        $actorId = (int) auth()->id();

        if ($existingUserId <= 0) {
            return redirect()->back()->withInput()->with('error', lang('System.adminUserCreateFailed'));
        }

        if ($code = $this->guardTargetUserMutation($existingUserId, false, $actorId)) {
            return redirect()->back()->withInput()->with('error', $this->hierarchyGuardMessage($code));
        }

        $blockedGroups = ['parishadmin', 'clergy', 'systemadmin', 'provinceadmin', 'dioceseadmin'];
        $hasBlockedGroup = $db->table('auth_groups_users')
            ->where('user_id', $existingUserId)
            ->whereIn('group', $blockedGroups)
            ->countAllResults() > 0;
        if ($hasBlockedGroup) {
            return redirect()->back()->withInput()->with('error', lang('System.parishAdminConvertAlreadyAdmin'));
        }

        try {
            $latestReg = model('UserRegistrationRequestModel')
                ->where('user_id', $existingUserId)
                ->orderBy('id', 'DESC')
                ->first();
            if (is_array($latestReg) && in_array((string) ($latestReg['status'] ?? ''), ['banned', 'dismissed'], true)) {
                return redirect()->back()->withInput()->with('error', lang('System.parishAdminConvertBlockedStatus'));
            }

            $openRegs = model('UserRegistrationRequestModel')
                ->where('user_id', $existingUserId)
                ->whereIn('status', ['pending_profile', 'pending_review'])
                ->findAll();
            $hasOpenForParish = false;
            foreach ($openRegs as $reg) {
                $regParishId = (int) ($reg['requested_parish_id'] ?? $reg['parish_id'] ?? 0);
                if ($regParishId > 0 && $regParishId !== $parishId) {
                    return redirect()->back()->withInput()->with('error', lang('System.parishAdminConvertOutOfScope'));
                }
                if ($regParishId === $parishId) {
                    $hasOpenForParish = true;
                }
            }
        } catch (\Throwable $e) {
            $hasOpenForParish = false;
        }

        $existingProfile = model('ProfileModel')->where('user_id', $existingUserId)->first();
        if (is_array($existingProfile) && ! empty($existingProfile['parish_id']) && (int) $existingProfile['parish_id'] !== $parishId) {
            return redirect()->back()->withInput()->with('error', lang('System.parishAdminConvertOutOfScope'));
        }

        $today = date('Y-m-d');
        $otherAffiliations = $db->table('parish_affiliation')
            ->where('linked_user_id', $existingUserId)
            ->where('parish_id !=', $parishId)
            ->where('deleted_at', null)
            ->whereNotIn('membership_status', ['transferred', 'deceased'])
            ->groupStart()->where('end_date', null)->orWhere('end_date >=', $today)->groupEnd()
            ->countAllResults();
        if ($otherAffiliations > 0 && ! $hasOpenForParish) {
            return redirect()->back()->withInput()->with('error', lang('System.parishAdminConvertOutOfScope'));
        }

        $needsPasswordSetup = (int) ($existingIdentity['force_reset'] ?? 0) === 1;
        $now = date('Y-m-d H:i:s');

        $db->resetTransStatus();
        $db->transStart();
        try {
            $db->table('users')->where('id', $existingUserId)->update([
                'active'     => 1,
                'updated_at' => $now,
            ]);

            $profilePayload = [
                'parish_id'   => $parishId,
                'diocese_id'  => (int) $parish['diocese_id'],
                'province_id' => ! empty($parish['province_id']) ? (int) $parish['province_id'] : null,
                'first_name'  => trim((string) $this->request->getPost('first_name')),
                'last_name'   => trim((string) $this->request->getPost('last_name')),
            ];
            $postedPhone = trim((string) preg_replace('/[^0-9+\s-]/', '', (string) ($this->request->getPost('phone') ?? '')));
            if ($postedPhone !== '') {
                $profilePayload['phone'] = $postedPhone;
            }
            if ($db->fieldExists('portal_access', 'profile')) {
                $profilePayload['portal_access'] = $needsPasswordSetup ? 'invited' : 'enabled';
            }

            if (is_array($existingProfile)) {
                if (! model('ProfileModel')->update((int) $existingProfile['id'], $profilePayload)) {
                    throw new \RuntimeException('Failed to update parish admin profile');
                }
                $profileId = (int) $existingProfile['id'];
            } else {
                $profilePayload['user_id'] = $existingUserId;
                $profileId = (int) model('ProfileModel')->insert($profilePayload, true);
                if ($profileId <= 0) {
                    throw new \RuntimeException('Failed to create parish admin profile');
                }
            }

            if ($db->table('auth_groups_users')->where('user_id', $existingUserId)->where('group', 'parishadmin')->countAllResults() === 0) {
                $db->table('auth_groups_users')->insert([
                    'user_id'    => $existingUserId,
                    'group'      => 'parishadmin',
                    'created_at' => $now,
                ]);
            }

            if (! (new \App\Services\ParishAdminAssignmentService($db))->assign($existingUserId, $parishId)) {
                throw new \RuntimeException('Failed to assign parish admin scope');
            }

            $personId = (new \App\Services\PersonProfileSyncService())->syncFromProfile($profileId);

            if (! $this->ensureParishAdminAffiliation($existingUserId, $parishId, $personId)) {
                throw new \RuntimeException('Failed to attach parish admin affiliation');
            }

            $conversionError = (new \App\Services\RegistrationApprovalService())->completePendingForDiocesanConversion(
                $actorId,
                $existingUserId,
                (int) $scope['diocese_id'],
                $parishId,
                'parishadmin'
            );
            if ($conversionError !== null) {
                $db->transRollback();
                return redirect()->back()->withInput()->with('error', $conversionError);
            }

            $existingPrimary = $db->table('parish_admin_primary')
                ->where('parish_id', $parishId)
                ->get()
                ->getRow();
            if (! $existingPrimary && ! model('ParishAdminPrimaryModel')->setPrimary($parishId, $existingUserId, $actorId)) {
                throw new \RuntimeException('Failed to set parish primary admin');
            }

            $db->transComplete();
            if (! $db->transStatus()) {
                throw new \RuntimeException('Transaction failed');
            }

            if ($needsPasswordSetup) {
                (new \App\Services\AdminInvitationService())->send($email, $existingUserId);
            }

            $this->audit()->log('diocese.parish_admin.converted_from_registration', [
                'user_id'     => $actorId,
                'entity_type' => 'admin_user',
                'entity_id'   => $existingUserId,
                'new_values'  => ['role_group' => 'parishadmin', 'parish_id' => $parishId, 'diocese_id' => $scope['diocese_id']],
            ]);

            return redirect()->to(base_url('diocese/parish-admins'))->with('success', lang('System.parishAdminConvertedFromRegistration'));
        } catch (\Throwable $e) {
            $db->transRollback();
            return $this->safeRedirectError(lang('System.adminUserCreateFailed'), $e);
        }
    }

    public function update(int $userId)
    {
        $scope = $this->requirePrimaryDiocese();
        if ($scope instanceof \CodeIgniter\HTTP\ResponseInterface) {
            return $scope;
        }

        if (! $this->targetIsInDiocese($userId, $scope['diocese_id'])) {
            return redirect()->to(base_url('diocese/parish-admins'))->with('error', lang('App.errorForbidden'));
        }

        if ($code = $this->guardTargetUserMutation($userId)) {
            return redirect()->to(base_url('diocese/parish-admins'))->with('error', $this->hierarchyGuardMessage($code));
        }

        if (!$this->validate([
            'first_name' => 'required|min_length[2]|max_length[100]',
            'last_name'  => 'required|min_length[2]|max_length[100]',
            'parish_id'  => 'required|integer',
            'phone'      => 'permit_empty|max_length[50]',
        ])) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $sanitizedPhone = trim((string) preg_replace('/[^0-9+\s-]/', '', (string) ($this->request->getPost('phone') ?? '')));
        if (strlen($sanitizedPhone) > 25) {
            return redirect()->back()->withInput()->with('error', lang('App.errorInvalidInput'));
        }

        $parishId = (int) $this->request->getPost('parish_id');
        $parish = db_connect()->table('parish')->select('id, diocese_id')->where('id', $parishId)->get()->getRowArray();
        if (!$parish || (int) $parish['diocese_id'] !== $scope['diocese_id']) {
            return redirect()->back()->withInput()->with('error', lang('App.errorInvalidInput'));
        }

        $db = db_connect();
        $db->transStart();
        try {
            if (! model('ProfileModel')->where('user_id', $userId)->update(null, [
                'first_name'  => trim((string) $this->request->getPost('first_name')),
                'last_name'   => trim((string) $this->request->getPost('last_name')),
                'phone'       => $sanitizedPhone,
            ])) {
                throw new \RuntimeException('Failed to update parish admin profile');
            }

            if (! (new \App\Services\ParishAdminAssignmentService($db))->assign($userId, $parishId)) {
                throw new \RuntimeException('Failed to assign parish admin scope');
            }

            $primaryModel = model('ParishAdminPrimaryModel');
            $primaryModel->removeUserPrimariesExcept($userId, $parishId);

            $targetIsActive = (int) ($db->table('users')->select('active')->where('id', $userId)->get()->getRowArray()['active'] ?? 0) === 1;
            if ($targetIsActive
                && $primaryModel->getByParish($parishId) === null
                && ! $primaryModel->setPrimary($parishId, $userId, (int) auth()->id())) {
                throw new \RuntimeException('Failed to assign parish primary admin');
            }

            $db->transComplete();
            if (! $db->transStatus()) {
                throw new \RuntimeException('Transaction failed');
            }
        } catch (\Throwable $e) {
            $db->transRollback();
            return $this->safeRedirectError(lang('System.adminUserUpdateFailed'), $e);
        }

        $this->audit()->log('diocese.parish_admin.updated', [
            'user_id'     => (int) auth()->id(),
            'entity_type' => 'admin_user',
            'entity_id'   => $userId,
        ]);

        return redirect()->to(base_url('diocese/parish-admins'))->with('success', lang('System.adminUserUpdated'));
    }

    public function resetPassword(int $userId)
    {
        $scope = $this->requirePrimaryDiocese();
        if ($scope instanceof \CodeIgniter\HTTP\ResponseInterface) {
            return $scope;
        }

        if (! $this->targetIsInDiocese($userId, $scope['diocese_id']) || (int) auth()->id() === $userId) {
            return redirect()->to(base_url('diocese/parish-admins'))->with('error', lang('App.errorForbidden'));
        }

        if ($this->targetIsPrimaryParishAdmin($userId)) {
            return redirect()->to(base_url('diocese/parish-admins'))->with('error', lang('Diocesan.cannotResetPrimaryParishAdminPassword'));
        }

        $minPasswordLength = service('systemSettings')->get('password_policy.min_length', 12);
        if (!$this->validate([
            'new_password'         => 'required|min_length[' . $minPasswordLength . ']',
            'new_password_confirm' => 'required|matches[new_password]',
        ])) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $password = (string) $this->request->getPost('new_password');
        $validation = $this->validateAdminPassword($password, $userId);
        if (!$validation['ok']) {
            return redirect()->back()->withInput()->with('errors', ['new_password' => implode(' ', $validation['errors'])]);
        }

        $identity = db_connect()->table('auth_identities')
            ->select('secret')
            ->where('user_id', $userId)
            ->where('type', 'email_password')
            ->get()
            ->getRowArray();

        db_connect()->table('auth_identities')->where('user_id', $userId)->where('type', 'email_password')->update([
            'secret2'     => service('passwords')->hash($password),
            'force_reset' => 1,
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);

        // Operator-chosen passwords must be rotated on first login, and any
        // existing sessions/devices for the target are invalidated so a
        // reset cannot leave stale access behind.
        try {
            (new \App\Services\TrustedDeviceService())->revokeAll($userId, null, (int) auth()->id());
            model('UserSessionModel')->removeAllForUser($userId);
        } catch (\Throwable $e) {
            log_message('warning', 'Post-reset session/trust cleanup failed: {error}', ['error' => $e->getMessage()]);
        }

        if ($identity !== null) {
            (new \App\Services\SecurityNotificationService())
                ->sendPasswordChangedNotice($userId, (string) $identity['secret']);
        }

        $this->audit()->log('diocese.parish_admin.password_reset', [
            'user_id'     => (int) auth()->id(),
            'entity_type' => 'admin_user',
            'entity_id'   => $userId,
        ]);

        return redirect()->to(base_url('diocese/parish-admins'))->with('success', lang('System.passwordResetSuccess'));
    }

    public function delete(int $userId)
    {
        $scope = $this->requirePrimaryDiocese();
        if ($scope instanceof \CodeIgniter\HTTP\ResponseInterface) {
            return $scope;
        }

        if (! $this->targetIsInDiocese($userId, $scope['diocese_id']) || (int) auth()->id() === $userId) {
            return redirect()->to(base_url('diocese/parish-admins'))->with('error', lang('App.errorForbidden'));
        }

        if ($this->targetIsPrimaryParishAdmin($userId)) {
            return redirect()->to(base_url('diocese/parish-admins'))->with('error', lang('Diocesan.cannotDeletePrimaryParishAdmin'));
        }

        $reason = trim((string) $this->request->getPost('delete_reason'));
        if (strlen($reason) < 10) {
            return redirect()->to(base_url('diocese/parish-admins'))->with('error', lang('System.adminDeleteReasonRequired'));
        }

        $db = db_connect();
        $db->transStart();

        $db->table('parish_admin_primary')->where('user_id', $userId)->delete();
        $db->table('auth_permissions_users')->where('user_id', $userId)->delete();
        $db->table('auth_groups_users')->where('user_id', $userId)->delete();
        $db->table('auth_identities')->where('user_id', $userId)->delete();
        $db->table('profile')->where('user_id', $userId)->delete();
        $db->table('users')->where('id', $userId)->delete();

        $db->transComplete();

        $this->audit()->log('diocese.parish_admin.deleted', [
            'user_id'     => (int) auth()->id(),
            'entity_type' => 'admin_user',
            'entity_id'   => $userId,
            'meta'        => ['reason' => $reason],
        ]);

        return redirect()->to(base_url('diocese/parish-admins'))->with('success', lang('System.adminUserDeleted'));
    }

    public function deactivate(int $userId)
    {
        $scope = $this->requirePrimaryDiocese();
        if ($scope instanceof \CodeIgniter\HTTP\ResponseInterface) {
            return $scope;
        }

        if (! $this->targetIsInDiocese($userId, $scope['diocese_id']) || (int) auth()->id() === $userId) {
            return redirect()->to(base_url('diocese/parish-admins'))->with('error', lang('App.errorForbidden'));
        }

        if ($this->targetIsPrimaryParishAdmin($userId)) {
            return redirect()->to(base_url('diocese/parish-admins'))->with('error', lang('Diocesan.cannotDeactivatePrimaryParishAdmin'));
        }

        db_connect()->table('users')->where('id', $userId)->update(['active' => 0, 'updated_at' => date('Y-m-d H:i:s')]);

        $this->audit()->log('diocese.parish_admin.deactivated', [
            'user_id'     => (int) auth()->id(),
            'entity_type' => 'admin_user',
            'entity_id'   => $userId,
        ]);

        return redirect()->to(base_url('diocese/parish-admins'))->with('success', lang('System.adminUserDeactivated'));
    }

    public function reactivate(int $userId)
    {
        $scope = $this->requirePrimaryDiocese();
        if ($scope instanceof \CodeIgniter\HTTP\ResponseInterface) {
            return $scope;
        }

        if (! $this->targetIsInDiocese($userId, $scope['diocese_id'])) {
            return redirect()->to(base_url('diocese/parish-admins'))->with('error', lang('App.errorForbidden'));
        }

        db_connect()->table('users')->where('id', $userId)->update(['active' => 1, 'updated_at' => date('Y-m-d H:i:s')]);

        $this->audit()->log('diocese.parish_admin.reactivated', [
            'user_id'     => (int) auth()->id(),
            'entity_type' => 'admin_user',
            'entity_id'   => $userId,
        ]);

        return redirect()->to(base_url('diocese/parish-admins'))->with('success', lang('System.adminUserReactivated'));
    }

    /**
     * Require the current user to be a primary diocesan admin and return their diocese scope.
     *
     * @return array<string,mixed>|\CodeIgniter\HTTP\ResponseInterface
     */
    private function requirePrimaryDiocese(): array|\CodeIgniter\HTTP\ResponseInterface
    {
        $user = auth()->user();
        if (!$user || ! $user->inGroup('dioceseadmin') || ! $user->can('diocese.primary')) {
            return $this->forbiddenResponse(lang('App.errorForbidden'));
        }

        $userId    = (int) auth()->id();
        $dioceseId = $this->resolveDiocesanScopeId();
        if ($dioceseId <= 0) {
            return $this->forbiddenResponse(lang('Diocesan.accountDiocesanScopeFailed'));
        }

        if (! $this->isPrimaryDioceseUser($userId, $dioceseId)) {
            return $this->forbiddenResponse(lang('App.errorForbidden'));
        }

        return ['user_id' => $userId, 'diocese_id' => $dioceseId];
    }

    private function isPrimaryDioceseUser(int $userId, int $dioceseId): bool
    {
        $primary = model('DioceseAdminPrimaryModel')->getByDiocese($dioceseId);

        return $primary && (int) $primary['user_id'] === $userId;
    }

    /**
     * The primary parish admin of a parish cannot be mutated here — the
     * dedicated transfer flow must run first (mirrors DioceseAdminUsers).
     * Named "target" to avoid colliding with BaseController::isPrimaryParishAdmin(),
     * which takes a parish id and checks the *current* user instead.
     */
    private function targetIsPrimaryParishAdmin(int $userId): bool
    {
        return model('ParishAdminPrimaryModel')->getByUser($userId) !== null;
    }

    private function targetIsInDiocese(int $userId, int $dioceseId): bool
    {
        $db = db_connect();
        $assignedParishSql = $db->fieldExists('administrative_parish_id', 'profile')
            ? 'COALESCE(p.administrative_parish_id, p.parish_id)'
            : 'p.parish_id';

        return $db->table('auth_groups_users agu')
            ->join('profile p', 'p.user_id = agu.user_id', 'inner')
            ->join('parish c', 'c.id = ' . $assignedParishSql, 'inner')
            ->where('agu.user_id', $userId)
            ->where('agu.group', 'parishadmin')
            ->where('c.diocese_id', $dioceseId)
            ->limit(1)
            ->get()
            ->getRow() !== null;
    }
}
