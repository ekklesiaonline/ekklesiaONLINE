<?php

declare(strict_types=1);

use App\Services\ParishOperatorVacancyService;
use App\Services\RegistrationApprovalService;
use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Result;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;
use Tests\Support\Database\CanonicalTestSchema;

/**
 * Coverage for vacant-parish pending triage, registration self-approval block,
 * and pending-applicant conversion via /diocese/parish-admins/store.
 *
 * @internal
 */
final class VacantParishOperatorConversionTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    private int $seq = 1;

    protected function setUp(): void
    {
        parent::setUp();
        if (isset($_SESSION)) {
            $_SESSION = [];
        }
        CanonicalTestSchema::ensure($this->db);
        foreach (['users', 'person', 'profile', 'parish_affiliation', 'parish', 'diocese', 'province'] as $tbl) {
            CanonicalTestSchema::reset($this->db, $tbl);
        }
        $regTable = model('UserRegistrationRequestModel')->getTableName();
        if ($this->db->tableExists($regTable)) {
            $this->db->table($regTable)->where('id >', 0)->delete();
        }
        helper(['auth', 'form', 'security']);
        $this->db->resetTransStatus();
        Services::reset(true);
    }

    protected function tearDown(): void
    {
        if (isset($_SESSION)) {
            $_SESSION = [];
        }
        Services::reset(true);
        parent::tearDown();
    }

    public function testMembershipBootstrapShowsCountOnlyPendingNoticeAndGatesPrimaryCta(): void
    {
        $dioceseId = $this->seedDiocese('Triage Diocese');
        $parishId = $this->seedParish($dioceseId, 'Vacant Triage Parish');
        $primaryAdminId = $this->seedDioceseAdmin($dioceseId, 'primary.triage', true);
        $secondaryAdminId = $this->seedDioceseAdmin($dioceseId, 'secondary.triage', false);
        $applicantId = $this->seedPendingApplicant($dioceseId, $parishId, 'Hidden', 'Applicant', 'hidden.applicant@example.test');

        $this->injectAuth($primaryAdminId, ['dioceseadmin'], ['diocese.admin', 'diocese.primary', 'member.edit', 'clergy.manage']);
        $primaryPage = $this->get('diocese/parishes/' . $parishId . '/membership-bootstrap');
        $primaryPage->assertStatus(200);
        $primaryBody = (string) $primaryPage->response()->getBody();

        self::assertStringContainsString('1 registration request(s) are pending local moderation', $primaryBody);
        self::assertStringContainsString('diocese/parish-admins?parish_id=' . $parishId, $primaryBody);
        self::assertStringContainsString('diocese/clergy/create', $primaryBody);
        self::assertStringNotContainsString('Hidden', $primaryBody);
        self::assertStringNotContainsString('Applicant', $primaryBody);
        self::assertStringNotContainsString('hidden.applicant@example.test', $primaryBody);

        $this->injectAuth($secondaryAdminId, ['dioceseadmin'], ['diocese.admin', 'member.edit']);
        $secondaryPage = $this->get('diocese/parishes/' . $parishId . '/membership-bootstrap');
        $secondaryPage->assertStatus(200);
        $secondaryBody = (string) $secondaryPage->response()->getBody();

        self::assertStringContainsString('1 registration request(s) are pending local moderation', $secondaryBody);
        self::assertStringNotContainsString('diocese/parish-admins?parish_id=' . $parishId, $secondaryBody);
        self::assertStringContainsString('Contact your Primary Diocesan Administrator', $secondaryBody);
        self::assertGreaterThan(0, $applicantId);
    }

    public function testNonElevatedSelfApprovalIsBlockedWhileElevatedSelfApprovalSucceeds(): void
    {
        $dioceseId = $this->seedDiocese('Self Approval Diocese');
        $parishId = $this->seedParish($dioceseId, 'Self Approval Parish');

        $parishAdminId = $this->seedPendingApplicant($dioceseId, $parishId, 'Self', 'Admin', 'self.parish@example.test');
        $this->db->table('auth_groups_users')->insert([
            'user_id'    => $parishAdminId,
            'group'      => 'parishadmin',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $regTable = model('UserRegistrationRequestModel')->getTableName();
        $reqRow = $this->db->table($regTable)->where('user_id', $parishAdminId)->get()->getRowArray();

        $service = new RegistrationApprovalService();
        $error = $service->approve($parishAdminId, (int) $reqRow['id']);
        self::assertSame(lang('Diocesan.registrationSelfApprovalDenied'), $error);

        $dioceseAdminId = $this->seedDioceseAdmin($dioceseId, 'elevated.self', true);
        $elevatedRow = [
            'user_id'    => $dioceseAdminId,
            'diocese_id' => $dioceseId,
            'parish_id'  => $parishId,
            'status'     => 'pending_review',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        if ($this->db->fieldExists('requested_parish_id', $regTable)) {
            $elevatedRow['requested_parish_id'] = $parishId;
        }
        if ($this->db->fieldExists('province_id', $regTable)) {
            $elevatedRow['province_id'] = (int) ($this->db->table('diocese')->where('id', $dioceseId)->get()->getRowArray()['province_id'] ?? 1);
        }
        $this->db->table($regTable)->insert($elevatedRow);
        $elevatedReqId = (int) $this->db->insertID();

        self::assertNull($service->autoApproveForElevatedAdmin($dioceseAdminId, $elevatedReqId));
    }

    public function testDioceseParishAdminStoreProvisionsPersonForNewEmailAndConvertsPendingApplicant(): void
    {
        $dioceseId = $this->seedDiocese('Conversion Diocese');
        $parishNewId = $this->seedParish($dioceseId, 'Brand New Admin Parish');
        $parishConvertId = $this->seedParish($dioceseId, 'Convert Pending Parish');
        $primaryAdminId = $this->seedDioceseAdmin($dioceseId, 'primary.conv', true);

        $this->injectAuth($primaryAdminId, ['dioceseadmin'], ['diocese.admin', 'diocese.primary']);

        // 1. New email gets canonical person + portal_access='invited' + affiliation.
        $newResp = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('diocese/parish-admins/store', [
                'first_name' => 'New',
                'last_name'  => 'Operator',
                'email'      => 'new.operator@example.test',
                'parish_id'  => (string) $parishNewId,
                'phone'      => '   +1 202 555 0101   ',
            ]);
        $newResp->assertRedirect();
        self::assertNull(session('error'), 'Store error: ' . (string) session('error') . ' | errors: ' . json_encode(session('errors')) . ' | redirect: ' . (string) $newResp->getRedirectUrl());

        $newIdentity = $this->db->table('auth_identities')->where('secret', 'new.operator@example.test')->get()->getRowArray();
        self::assertNotNull($newIdentity);
        $newUserId = (int) $newIdentity['user_id'];
        $newProfile = $this->db->table('profile')->where('user_id', $newUserId)->get()->getRowArray();
        self::assertSame('invited', $newProfile['portal_access']);
        self::assertGreaterThan(0, (int) ($newProfile['person_id'] ?? 0));
        $newAffiliation = $this->db->table('parish_affiliation')->where('linked_user_id', $newUserId)->where('parish_id', $parishNewId)->get()->getRowArray();
        self::assertNotNull($newAffiliation);
        self::assertSame('visitor', $newAffiliation['membership_status'], 'Operator provisioning must not make a canonical membership decision.');
        self::assertSame(0, (int) $newAffiliation['is_primary']);
    }

    public function testDioceseParishAdminStoreConvertsPendingApplicantWithoutPasswordClobbering(): void
    {
        $dioceseId = $this->seedDiocese('Conversion Pending Diocese');
        $parishConvertId = $this->seedParish($dioceseId, 'Convert Pending Parish');
        $primaryAdminId = $this->seedDioceseAdmin($dioceseId, 'primary.conv2', true);

        $this->injectAuth($primaryAdminId, ['dioceseadmin'], ['diocese.admin', 'diocese.primary']);

        // Existing pending_review applicant is converted without clobbering password or leaving pending_review.
        $applicantId = $this->seedPendingApplicant($dioceseId, $parishConvertId, 'Pending', 'Warden', 'pending.warden@example.test');
        $applicantProfile = $this->db->table('profile')->where('user_id', $applicantId)->get()->getRowArray();
        $applicantPersonId = (new \App\Services\PersonProfileSyncService())->syncFromProfile((int) $applicantProfile['id']);
        self::assertNotNull($applicantPersonId);
        $this->db->table('parish_affiliation')->insert([
            'person_id' => $applicantPersonId,
            'parish_id' => $parishConvertId,
            'linked_user_id' => $applicantId,
            'membership_status' => 'regular_attender',
            'is_primary' => 0,
            'start_date' => date('Y-m-d', strtotime('-3 months')),
            'end_date' => date('Y-m-d', strtotime('-1 day')),
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $originalSecret2 = $this->db->table('auth_identities')->where('user_id', $applicantId)->where('type', 'email_password')->get()->getRowArray()['secret2'];
        self::assertTrue((new ParishOperatorVacancyService($this->db))->isUnstaffed($parishConvertId));

        $convResp = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('diocese/parish-admins/store', [
                'first_name' => 'Pending',
                'last_name'  => 'Warden',
                'email'      => 'pending.warden@example.test',
                'parish_id'  => (string) $parishConvertId,
                'phone'      => '',
            ]);
        $convResp->assertRedirect();
        self::assertNull(session('error'), 'Convert error: ' . (string) session('error'));

        $afterIdentity = $this->db->table('auth_identities')->where('user_id', $applicantId)->where('type', 'email_password')->get()->getRowArray();
        self::assertSame($originalSecret2, $afterIdentity['secret2']);
        self::assertSame(0, (int) $afterIdentity['force_reset']);

        $regTable = model('UserRegistrationRequestModel')->getTableName();
        $regAfter = $this->db->table($regTable)->where('user_id', $applicantId)->get()->getRowArray();
        self::assertSame('approved', $regAfter['status']);

        $hasGroup = $this->db->table('auth_groups_users')->where('user_id', $applicantId)->where('group', 'parishadmin')->countAllResults() > 0;
        self::assertTrue($hasGroup);
        $preservedAffiliation = $this->db->table('parish_affiliation')->where('linked_user_id', $applicantId)->where('parish_id', $parishConvertId)->get()->getRowArray();
        self::assertSame('regular_attender', $preservedAffiliation['membership_status'], 'Operator conversion must preserve the existing lifecycle state.');
        self::assertNull($preservedAffiliation['end_date'], 'Operator conversion must reopen an ended non-register affiliation so profile parish scope is usable.');
        self::assertSame(0, (int) $preservedAffiliation['is_primary']);
        self::assertFalse((new ParishOperatorVacancyService($this->db))->isUnstaffed($parishConvertId));

        $this->injectAuth($applicantId, ['parishadmin'], ['dashboard.view']);
        $scopeProbe = new class () extends \App\Controllers\BaseController {
            public function homeId(): ?int
            {
                return $this->getHomeparishId();
            }

            public function operationalId(): ?int
            {
                return $this->getOperationalParishId();
            }
        };
        $scopeProbe->initController(\Config\Services::request(), \Config\Services::response(), \Config\Services::logger());
        self::assertSame($parishConvertId, $scopeProbe->homeId());
        self::assertSame($parishConvertId, $scopeProbe->operationalId());
    }

    public function testParishAdminOperationalScopeFollowsAdministrativeAssignmentAfterReassignment(): void
    {
        $dioceseId = $this->seedDiocese('Reassignment Scope Diocese');
        $oldParishId = $this->seedParish($dioceseId, 'Former Parish');
        $newParishId = $this->seedParish($dioceseId, 'Reassigned Parish');
        $now = date('Y-m-d H:i:s');

        $userId = $this->seedPendingApplicant($dioceseId, $oldParishId, 'Reassigned', 'Operator', 'reassigned.operator@example.test');
        $profile = $this->db->table('profile')->where('user_id', $userId)->get()->getRowArray();
        $personId = (new \App\Services\PersonProfileSyncService())->syncFromProfile((int) $profile['id']);
        self::assertNotNull($personId);
        $this->db->table('profile')->where('user_id', $userId)->update([
            'parish_id' => $oldParishId,
            'administrative_parish_id' => $oldParishId,
        ]);
        $this->db->table('auth_groups_users')->insert([
            'user_id' => $userId,
            'group' => 'parishadmin',
            'created_at' => $now,
        ]);
        $this->db->table('parish_affiliation')->insert([
            'person_id' => $personId,
            'parish_id' => $oldParishId,
            'linked_user_id' => $userId,
            'membership_status' => 'member',
            'is_primary' => 1,
            'start_date' => date('Y-m-d', strtotime('-2 years')),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->db->table('parish_admin_primary')->insert([
            'parish_id' => $oldParishId,
            'user_id' => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $primaryAdminId = $this->seedDioceseAdmin($dioceseId, 'reassignment.primary', true);
        $this->injectAuth($primaryAdminId, ['dioceseadmin'], ['diocese.admin', 'diocese.primary']);
        $updateResp = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('diocese/parish-admins/update/' . $userId, [
                'first_name' => 'Reassigned',
                'last_name' => 'Operator',
                'parish_id' => (string) $newParishId,
                'phone' => '',
            ]);
        $updateResp->assertRedirect();
        self::assertNull(session('error'), 'Reassignment error: ' . (string) session('error'));

        $reassignedProfile = $this->db->table('profile')->where('user_id', $userId)->get()->getRowArray();
        self::assertSame($oldParishId, (int) $reassignedProfile['parish_id'], 'Reassignment must not rewrite the canonical/home parish mirror.');
        self::assertSame($newParishId, (int) $reassignedProfile['administrative_parish_id']);
        self::assertSame(
            [$newParishId],
            array_map('intval', array_column($this->db->table('parish_admin_primary')->where('user_id', $userId)->get()->getResultArray(), 'parish_id')),
            'Reassignment must move the primary-admin record off the former parish.'
        );

        session()->set('operational_parish_id', $oldParishId);

        $this->injectAuth($userId, ['parishadmin'], ['dashboard.view', 'member.view', 'finance.view']);
        $scopeProbe = new class () extends \App\Controllers\BaseController {
            public function homeId(): ?int
            {
                return $this->getHomeparishId();
            }

            public function operationalId(): ?int
            {
                return $this->getOperationalParishId();
            }

            public function authorizedIds(): array
            {
                return array_keys($this->authorizedOperationalParishes());
            }

            public function canUseFinanceHere(): bool
            {
                return $this->canUsePermissionInOperationalParish('finance.view');
            }

            public function financeOversightPath(): ?string
            {
                return $this->resolveFinanceOversightPath('finance.view');
            }
        };
        $scopeProbe->initController(\Config\Services::request(), \Config\Services::response(), \Config\Services::logger());

        self::assertSame($oldParishId, $scopeProbe->homeId(), 'The fixture must retain canonical membership in the former parish.');
        self::assertSame($newParishId, $scopeProbe->operationalId(), 'Parish-admin operational scope must follow the reassigned administrative parish.');
        self::assertSame([$newParishId], $scopeProbe->authorizedIds(), 'The former parish must not remain selectable through membership or a stale primary row.');
        self::assertTrue($scopeProbe->canUseFinanceHere(), 'Parish-admin finance authority must follow the administrative assignment, not home membership.');
        self::assertSame('finance', $scopeProbe->financeOversightPath(), 'Finance oversight must remain available in the assigned operational parish.');

        $tenantProbe = new class () extends \App\Models\BaseTenantModel {
            protected $table = 'parish';
            protected $primaryKey = 'id';
            protected $returnType = 'array';
            protected $allowedFields = ['name'];

            public function exposedCurrentParishId(): int
            {
                return $this->currentParishId();
            }
        };
        self::assertSame($newParishId, $tenantProbe->exposedCurrentParishId(), 'Tenant-scoped models must use the same administrative assignment boundary.');

        $newStaffRows = model('ParishModel')->getParishStaff($newParishId);
        $oldStaffRows = model('ParishModel')->getParishStaff($oldParishId);
        self::assertTrue(
            count(array_filter($newStaffRows, static fn(array $row): bool => (int) $row['user_id'] === $userId && $row['role'] === 'parishadmin')) === 1,
            'The assigned parish must list the reassigned parish administrator as staff.'
        );
        self::assertFalse(
            (bool) array_filter($oldStaffRows, static fn(array $row): bool => (int) $row['user_id'] === $userId && $row['role'] === 'parishadmin'),
            'The former parish must not retain the reassigned parish administrator as operational staff merely through canonical membership.'
        );

        $this->injectAuth($primaryAdminId, ['dioceseadmin'], ['diocese.admin', 'diocese.primary', 'parish.edit', 'staff.manage']);
        $removeResp = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('parish_list/' . $newParishId . '/staff/remove-role', [
                'role' => 'parishadmin',
                'user_id' => (string) $userId,
            ]);
        $removeResp->assertRedirect();
        self::assertNull(session('error'), 'Assigned-parish staff removal error: ' . (string) session('error'));
        self::assertSame(0, $this->db->table('auth_groups_users')->where('user_id', $userId)->where('group', 'parishadmin')->countAllResults());
        self::assertSame(0, $this->db->table('parish_admin_primary')->where('user_id', $userId)->countAllResults(), 'Removing the parishadmin role must free the parish primary-admin slot.');
        self::assertSame(0, $this->db->table('auth_permissions_users')->where('user_id', $userId)->where('permission', 'parish.primary')->countAllResults(), 'Removing the final primary-admin slot must revoke direct primary permissions.');
        $primaryRevocationAudit = $this->db->table('audit_log')
            ->where('action', 'parish.primary_admin.revoked')
            ->where('entity_type', 'admin_user')
            ->where('entity_id', $userId)
            ->where('parish_id', $newParishId)
            ->get()
            ->getRowArray();
        self::assertNotNull($primaryRevocationAudit, 'Removing a primary administrator must write a central audit event.');
        $clearedProfile = $this->db->table('profile')->where('user_id', $userId)->get()->getRowArray();
        self::assertNull($clearedProfile['administrative_parish_id'], 'Removing the parishadmin role from the assigned parish must clear its administrative assignment.');
    }

    public function testInactiveParishAdminDoesNotFillVacantPrimarySlotOnUpdate(): void
    {
        $dioceseId = $this->seedDiocese('Inactive Primary Diocese');
        $oldParishId = $this->seedParish($dioceseId, 'Inactive Former Parish');
        $newParishId = $this->seedParish($dioceseId, 'Inactive Target Parish');
        $now = date('Y-m-d H:i:s');

        $targetId = $this->seedPendingApplicant($dioceseId, $oldParishId, 'Inactive', 'Operator', 'inactive.operator@example.test');
        $this->db->table('users')->where('id', $targetId)->update(['active' => 0]);
        $this->db->table('profile')->where('user_id', $targetId)->update([
            'parish_id' => $oldParishId,
            'administrative_parish_id' => $oldParishId,
        ]);
        $this->db->table('auth_groups_users')->insert([
            'user_id' => $targetId,
            'group' => 'parishadmin',
            'created_at' => $now,
        ]);

        $actorId = $this->seedDioceseAdmin($dioceseId, 'inactive.primary', true);
        $this->injectAuth($actorId, ['dioceseadmin'], ['diocese.admin', 'diocese.primary']);
        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('diocese/parish-admins/update/' . $targetId, [
                'first_name' => 'Inactive',
                'last_name' => 'Operator',
                'parish_id' => (string) $newParishId,
                'phone' => '',
            ]);

        $response->assertRedirect();
        self::assertNull(session('error'), 'Inactive admin update error: ' . (string) session('error'));
        self::assertSame(0, $this->db->table('parish_admin_primary')->where('parish_id', $newParishId)->where('user_id', $targetId)->countAllResults(), 'An inactive account must not be placed in the vacant primary-admin slot.');
    }

    public function testParishAdminReassignmentCannotMutateHigherTierAdminAccount(): void
    {
        $dioceseId = $this->seedDiocese('Hierarchy Reassignment Diocese');
        $oldParishId = $this->seedParish($dioceseId, 'Hierarchy Former Parish');
        $newParishId = $this->seedParish($dioceseId, 'Hierarchy Target Parish');
        $now = date('Y-m-d H:i:s');

        $targetId = $this->seedPendingApplicant($dioceseId, $oldParishId, 'Dual', 'Admin', 'dual.admin@example.test');
        $this->db->table('profile')->where('user_id', $targetId)->update([
            'parish_id' => $oldParishId,
            'administrative_parish_id' => $oldParishId,
        ]);
        foreach (['parishadmin', 'systemadmin'] as $group) {
            $this->db->table('auth_groups_users')->insert([
                'user_id' => $targetId,
                'group' => $group,
                'created_at' => $now,
            ]);
        }

        $actorId = $this->seedDioceseAdmin($dioceseId, 'hierarchy.reassignment', true);
        $this->injectAuth($actorId, ['dioceseadmin'], ['diocese.admin', 'diocese.primary']);
        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('diocese/parish-admins/update/' . $targetId, [
                'first_name' => 'Dual',
                'last_name' => 'Admin',
                'parish_id' => (string) $newParishId,
                'phone' => '',
            ]);

        $response->assertRedirect();
        self::assertSame(lang('App.errorCannotModifyHigherAdmin'), session('error'));
        $profile = $this->db->table('profile')->where('user_id', $targetId)->get()->getRowArray();
        self::assertSame($oldParishId, (int) $profile['administrative_parish_id'], 'A diocesan admin must not reassign an account that also holds a higher admin rank.');
    }

    public function testParishStaffPromotionCannotOverwriteParishAdminAssignmentInAnotherDiocese(): void
    {
        $localDioceseId = $this->seedDiocese('Local Promotion Diocese');
        $localParishId = $this->seedParish($localDioceseId, 'Local Promotion Parish');
        $otherDioceseId = $this->seedDiocese('Other Assignment Diocese');
        $otherParishId = $this->seedParish($otherDioceseId, 'Other Assignment Parish');
        $now = date('Y-m-d H:i:s');

        $targetId = $this->seedPendingApplicant($localDioceseId, $localParishId, 'Cross', 'Diocese', 'cross.diocese@example.test');
        $profile = $this->db->table('profile')->where('user_id', $targetId)->get()->getRowArray();
        $personId = (new \App\Services\PersonProfileSyncService())->syncFromProfile((int) $profile['id']);
        self::assertNotNull($personId);
        $this->db->table('profile')->where('user_id', $targetId)->update(['administrative_parish_id' => $otherParishId]);
        $this->db->table('auth_groups_users')->insert([
            'user_id' => $targetId,
            'group' => 'parishadmin',
            'created_at' => $now,
        ]);
        $this->db->table('parish_affiliation')->insert([
            'person_id' => $personId,
            'parish_id' => $localParishId,
            'linked_user_id' => $targetId,
            'membership_status' => 'member',
            'is_primary' => 1,
            'start_date' => date('Y-m-d'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        self::assertSame(1, $this->db->table('parish_affiliation')
            ->where('linked_user_id', $targetId)
            ->where('parish_id', $localParishId)
            ->where('is_member', 1)
            ->countAllResults(), 'Fixture must contain an active local affiliation.');

        $actorId = $this->seedDioceseAdmin($localDioceseId, 'promotion.boundary', true);
        $this->injectAuth($actorId, ['dioceseadmin'], ['diocese.admin', 'diocese.primary', 'parish.edit', 'staff.manage']);
        session()->set('selected_parish_id', $localParishId);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('parish_list/' . $localParishId . '/staff/promote', [
                'role' => 'parishadmin',
                'user_id' => (string) $targetId,
            ]);

        $response->assertRedirect();
        self::assertSame(lang('App.errorForbidden'), session('error'));
        $assignment = $this->db->table('profile')->where('user_id', $targetId)->get()->getRowArray();
        self::assertSame($otherParishId, (int) $assignment['administrative_parish_id'], 'A local staff promotion must not overwrite an administrative assignment in another diocese.');

        session()->remove('error');
        $removeResp = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('parish_list/' . $localParishId . '/staff/remove-role', [
                'role' => 'parishadmin',
                'user_id' => (string) $targetId,
            ]);
        $removeResp->assertRedirect();
        self::assertSame(lang('App.errorForbidden'), session('error'));
        self::assertSame(1, $this->db->table('auth_groups_users')->where('user_id', $targetId)->where('group', 'parishadmin')->countAllResults(), 'Local membership must not authorize removal of a parish-admin role explicitly assigned in another diocese.');

        session()->remove('error');
        $addResp = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('parish_list/' . $localParishId . '/staff/add', [
                'role' => 'parishadmin',
                'email' => 'cross.diocese@example.test',
                'first_name' => 'Cross',
                'last_name' => 'Diocese',
            ]);
        $addResp->assertRedirect();
        self::assertSame(lang('App.errorForbidden'), session('error'), 'Adding an existing local member as staff must not overwrite a parish-admin assignment in another diocese.');

        $assignment = $this->db->table('profile')->where('user_id', $targetId)->get()->getRowArray();
        self::assertSame($otherParishId, (int) $assignment['administrative_parish_id']);
    }

    public function testMissingParishAdminAssignmentDoesNotBlockLocalStaffProvisioning(): void
    {
        $dioceseId = $this->seedDiocese('Missing Assignment Diocese');
        $parishId = $this->seedParish($dioceseId, 'Missing Assignment Parish');
        $now = date('Y-m-d H:i:s');

        $addTargetId = $this->seedPendingApplicant($dioceseId, $parishId, 'Missing', 'Assignment', 'missing.assignment@example.test');
        $this->db->table('profile')->where('user_id', $addTargetId)->update([
            'parish_id' => $parishId,
            'administrative_parish_id' => null,
        ]);
        $this->db->table('auth_groups_users')->insert([
            'user_id' => $addTargetId,
            'group' => 'parishadmin',
            'created_at' => $now,
        ]);

        $actorId = $this->seedDioceseAdmin($dioceseId, 'missing.assignment', true);
        $this->injectAuth($actorId, ['dioceseadmin'], ['diocese.admin', 'diocese.primary', 'parish.edit', 'staff.manage']);
        session()->set('selected_parish_id', $parishId);

        $addResp = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('parish_list/' . $parishId . '/staff/add', [
                'role' => 'parishadmin',
                'email' => 'missing.assignment@example.test',
                'first_name' => 'Missing',
                'last_name' => 'Assignment',
            ]);
        $addResp->assertRedirect();
        self::assertSame(lang('Diocesan.staffExistingUserAssigned'), session('success'), 'An unset assignment in the administrator\'s own parish must be provisioned rather than treated as a foreign assignment conflict.');
        $assignment = $this->db->table('profile')->where('user_id', $addTargetId)->get()->getRowArray();
        self::assertSame($parishId, (int) $assignment['administrative_parish_id']);

        $promoteTargetId = $this->seedPendingApplicant($dioceseId, $parishId, 'Promote', 'Missing', 'promote.missing@example.test');
        $profile = $this->db->table('profile')->where('user_id', $promoteTargetId)->get()->getRowArray();
        $personId = (new \App\Services\PersonProfileSyncService())->syncFromProfile((int) $profile['id']);
        self::assertNotNull($personId);
        $this->db->table('profile')->where('user_id', $promoteTargetId)->update([
            'parish_id' => $parishId,
            'administrative_parish_id' => null,
        ]);
        $this->db->table('auth_groups_users')->insert([
            'user_id' => $promoteTargetId,
            'group' => 'parishadmin',
            'created_at' => $now,
        ]);
        $this->db->table('parish_affiliation')->insert([
            'person_id' => $personId,
            'parish_id' => $parishId,
            'linked_user_id' => $promoteTargetId,
            'membership_status' => 'member',
            'is_primary' => 1,
            'start_date' => date('Y-m-d'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        session()->remove('success');
        $promoteResp = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('parish_list/' . $parishId . '/staff/promote', [
                'role' => 'parishadmin',
                'user_id' => (string) $promoteTargetId,
            ]);
        $promoteResp->assertRedirect();
        self::assertSame(lang('Diocesan.roleAssigned'), session('success'));
        $assignment = $this->db->table('profile')->where('user_id', $promoteTargetId)->get()->getRowArray();
        self::assertSame($parishId, (int) $assignment['administrative_parish_id']);

        $foreignDioceseId = $this->seedDiocese('Missing Foreign Assignment Diocese');
        $foreignParishId = $this->seedParish($foreignDioceseId, 'Missing Foreign Assignment Parish');
        $foreignTargetId = $this->seedPendingApplicant($dioceseId, $parishId, 'Foreign', 'Missing', 'foreign.missing@example.test');
        $profile = $this->db->table('profile')->where('user_id', $foreignTargetId)->get()->getRowArray();
        $personId = (new \App\Services\PersonProfileSyncService())->syncFromProfile((int) $profile['id']);
        self::assertNotNull($personId);
        $this->db->table('profile')->where('user_id', $foreignTargetId)->update([
            'parish_id' => $foreignParishId,
            'administrative_parish_id' => null,
        ]);
        $this->db->table('auth_groups_users')->insert([
            'user_id' => $foreignTargetId,
            'group' => 'parishadmin',
            'created_at' => $now,
        ]);
        $this->db->table('parish_affiliation')->insert([
            'person_id' => $personId,
            'parish_id' => $foreignParishId,
            'linked_user_id' => $foreignTargetId,
            'membership_status' => 'member',
            'is_primary' => 1,
            'start_date' => date('Y-m-d'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->db->table('parish_affiliation')->insert([
            'person_id' => $personId,
            'parish_id' => $parishId,
            'linked_user_id' => $foreignTargetId,
            'membership_status' => 'member',
            'is_primary' => 0,
            'start_date' => date('Y-m-d'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        session()->remove('success');
        session()->remove('error');
        $foreignResp = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('parish_list/' . $parishId . '/staff/promote', [
                'role' => 'parishadmin',
                'user_id' => (string) $foreignTargetId,
            ]);
        $foreignResp->assertRedirect();
        self::assertSame(lang('App.errorForbidden'), session('error'), 'Local membership must not let promotion replace the legacy operational scope of a parish administrator whose home parish is elsewhere.');
        $assignment = $this->db->table('profile')->where('user_id', $foreignTargetId)->get()->getRowArray();
        self::assertSame(0, (int) ($assignment['administrative_parish_id'] ?? 0));

        session()->remove('error');
        $removeResp = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('parish_list/' . $parishId . '/staff/remove-role', [
                'role' => 'parishadmin',
                'user_id' => (string) $foreignTargetId,
            ]);
        $removeResp->assertRedirect();
        self::assertSame(lang('App.errorForbidden'), session('error'));
        self::assertSame(1, $this->db->table('auth_groups_users')
            ->where('user_id', $foreignTargetId)
            ->where('group', 'parishadmin')
            ->countAllResults(), 'Local membership must not authorize removal of a parish-admin role whose legacy operational scope is foreign.');
    }

    public function testAssignmentOnlyDemotionRemovesOnlyParishAdminAuthorityAndFreesPrimarySlot(): void
    {
        $dioceseId = $this->seedDiocese('Assignment Only Demotion Diocese');
        $homeParishId = $this->seedParish($dioceseId, 'Assignment Home Parish');
        $assignedParishId = $this->seedParish($dioceseId, 'Assignment Operational Parish');
        $now = date('Y-m-d H:i:s');

        $targetId = $this->seedPendingApplicant($dioceseId, $homeParishId, 'Assigned', 'Only', 'assigned.only@example.test');
        $profile = $this->db->table('profile')->where('user_id', $targetId)->get()->getRowArray();
        $personId = (new \App\Services\PersonProfileSyncService())->syncFromProfile((int) $profile['id']);
        self::assertNotNull($personId);
        $this->db->table('profile')->where('user_id', $targetId)->update([
            'parish_id' => $homeParishId,
            'administrative_parish_id' => $assignedParishId,
        ]);
        foreach (['parishadmin', 'volunteer_coordinator'] as $group) {
            $this->db->table('auth_groups_users')->insert([
                'user_id' => $targetId,
                'group' => $group,
                'created_at' => $now,
            ]);
        }
        $this->db->table('parish_affiliation')->insert([
            'person_id' => $personId,
            'parish_id' => $homeParishId,
            'linked_user_id' => $targetId,
            'membership_status' => 'member',
            'is_primary' => 1,
            'start_date' => date('Y-m-d'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->db->table('parish_admin_primary')->insert([
            'parish_id' => $assignedParishId,
            'user_id' => $targetId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->db->table('auth_permissions_users')->insert([
            'user_id' => $targetId,
            'permission' => 'parish.primary',
            'created_at' => $now,
        ]);

        $peerId = $this->seedPendingApplicant($dioceseId, $assignedParishId, 'Peer', 'Admin', 'peer.admin@example.test');
        $this->db->table('profile')->where('user_id', $peerId)->update([
            'parish_id' => $assignedParishId,
            'administrative_parish_id' => $assignedParishId,
        ]);
        $this->db->table('auth_groups_users')->insert([
            'user_id' => $peerId,
            'group' => 'parishadmin',
            'created_at' => $now,
        ]);
        $this->injectAuth($peerId, ['parishadmin'], ['parish.edit', 'staff.manage']);
        session()->set('selected_parish_id', $assignedParishId);
        $peerResp = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('parish_list/' . $assignedParishId . '/staff/demote', [
                'user_id' => (string) $targetId,
            ]);
        $peerResp->assertRedirect();
        self::assertSame(lang('App.errorForbidden'), session('error'));
        self::assertSame(1, $this->db->table('auth_groups_users')->where('user_id', $targetId)->where('group', 'parishadmin')->countAllResults(), 'A parish administrator must not demote a peer through the assignment-only path.');

        $actorId = $this->seedDioceseAdmin($dioceseId, 'assignment.only.actor', true);
        $this->injectAuth($actorId, ['dioceseadmin'], ['diocese.admin', 'diocese.primary', 'parish.edit', 'staff.manage']);
        session()->set('selected_parish_id', $assignedParishId);

        $blockedResp = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('parish_list/' . $assignedParishId . '/staff/remove-role', [
                'role' => 'volunteer_coordinator',
                'user_id' => (string) $targetId,
            ]);
        $blockedResp->assertRedirect();
        self::assertSame(lang('App.errorForbidden'), session('error'));
        self::assertSame(1, $this->db->table('auth_groups_users')->where('user_id', $targetId)->where('group', 'volunteer_coordinator')->countAllResults(), 'An assignment-only parish presence must not authorize removal of roles belonging elsewhere.');
        self::assertSame(1, $this->db->table('auth_groups_users')->where('user_id', $targetId)->where('group', 'parishadmin')->countAllResults());

        session()->remove('error');
        $demoteResp = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('parish_list/' . $assignedParishId . '/staff/demote', [
                'user_id' => (string) $targetId,
            ]);
        $demoteResp->assertRedirect();
        self::assertNull(session('error'), 'Assignment-only demotion error: ' . (string) session('error'));
        self::assertSame(0, $this->db->table('auth_groups_users')->where('user_id', $targetId)->where('group', 'parishadmin')->countAllResults(), 'Demotion must remove the parish-admin authority exercised in the assigned parish.');
        self::assertSame(1, $this->db->table('auth_groups_users')->where('user_id', $targetId)->where('group', 'volunteer_coordinator')->countAllResults(), 'Assignment-only demotion must not remove roles that are not scoped to the assigned parish.');
        self::assertSame(0, $this->db->table('parish_admin_primary')->where('parish_id', $assignedParishId)->where('user_id', $targetId)->countAllResults(), 'Demotion must free the assigned parish primary slot.');
        self::assertSame(0, $this->db->table('auth_permissions_users')->where('user_id', $targetId)->where('permission', 'parish.primary')->countAllResults());
        $clearedProfile = $this->db->table('profile')->where('user_id', $targetId)->get()->getRowArray();
        self::assertNull($clearedProfile['administrative_parish_id']);
    }

    public function testParishStaffAddStaffBlocksParishAdminOnPendingApplicantAndAllowsDioceseAdminConversion(): void
    {
        $dioceseId = $this->seedDiocese('Staff Gate Diocese');
        $parishId = $this->seedParish($dioceseId, 'Staff Gate Parish');
        $parishAdminId = $this->seedDioceseAdmin($dioceseId, 'local.parishadmin', false);
        $this->db->table('auth_groups_users')->where('user_id', $parishAdminId)->update(['group' => 'parishadmin']);
        $this->db->table('profile')->where('user_id', $parishAdminId)->update(['parish_id' => $parishId]);

        $dioceseAdminId = $this->seedDioceseAdmin($dioceseId, 'diocese.staffconv', true);
        $pendingId = $this->seedPendingApplicant($dioceseId, $parishId, 'Pending', 'Staffer', 'pending.staffer@example.test');

        $this->injectAuth($parishAdminId, ['parishadmin'], ['parish.edit', 'parish.admin.create', 'staff.manage']);
        $blockedResp = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('parish_list/' . $parishId . '/staff/add', [
                'role'       => 'volunteer_coordinator',
                'email'      => 'pending.staffer@example.test',
                'first_name' => 'Pending',
                'last_name'  => 'Staffer',
            ]);
        $blockedResp->assertRedirect();
        self::assertSame(lang('Diocesan.approvePendingRegistrationFirst'), session('error'));

        $regTable = model('UserRegistrationRequestModel')->getTableName();
        $stillPending = $this->db->table($regTable)->where('user_id', $pendingId)->get()->getRowArray();
        self::assertSame('pending_review', $stillPending['status']);

        $this->injectAuth($dioceseAdminId, ['dioceseadmin'], ['diocese.admin', 'diocese.primary', 'parish.edit', 'parish.admin.create', 'staff.manage']);
        $allowedResp = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('parish_list/' . $parishId . '/staff/add', [
                'role'       => 'volunteer_coordinator',
                'email'      => 'pending.staffer@example.test',
                'first_name' => 'Pending',
                'last_name'  => 'Staffer',
            ]);
        $allowedResp->assertRedirect();
        self::assertNull(session('error'), 'Unexpected error on diocese staff add: ' . (string) session('error'));

        $approvedRow = $this->db->table($regTable)->where('user_id', $pendingId)->get()->getRowArray();
        self::assertSame('approved', $approvedRow['status']);
        self::assertGreaterThan(
            0,
            $this->db->table('auth_groups_users')->where('user_id', $pendingId)->where('group', 'volunteer_coordinator')->countAllResults()
        );
    }

    private function seedDiocese(string $name): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('province')->insert([
            'province_number' => $this->seq++,
            'name'            => $name . ' Province',
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
        $provinceId = (int) $this->db->insertID();

        $this->db->table('diocese')->insert([
            'name'        => $name,
            'province_id' => $provinceId,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);

        return (int) $this->db->insertID();
    }

    private function seedParish(int $dioceseId, string $name): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('parish')->insert([
            'name'       => $name,
            'diocese_id' => $dioceseId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $this->db->insertID();
    }

    private function seedDioceseAdmin(int $dioceseId, string $prefix, bool $primary): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('users')->insert([
            'username'   => $prefix . '.' . $this->seq++,
            'active'     => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $userId = (int) $this->db->insertID();

        $this->db->table('auth_identities')->insert([
            'user_id'     => $userId,
            'type'        => 'email_password',
            'secret'      => $prefix . '.' . $userId . '@example.test',
            'secret2'     => 'hashed',
            'force_reset' => 0,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $this->db->table('auth_groups_users')->insert([
            'user_id'    => $userId,
            'group'      => 'dioceseadmin',
            'created_at' => $now,
        ]);
        $this->db->table('profile')->insert([
            'user_id'       => $userId,
            'diocese_id'    => $dioceseId,
            'first_name'    => $prefix,
            'last_name'     => 'Admin',
            'portal_access' => 'enabled',
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);

        if ($primary) {
            $this->db->table('diocese_admin_primary')->insert([
                'diocese_id' => $dioceseId,
                'user_id'    => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $userId;
    }

    private function seedPendingApplicant(int $dioceseId, int $parishId, string $first, string $last, string $email): int
    {
        $now = date('Y-m-d H:i:s');
        $provinceId = (int) $this->db->table('diocese')->where('id', $dioceseId)->get()->getRowArray()['province_id'];

        $this->db->table('users')->insert([
            'username'   => $email,
            'active'     => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $userId = (int) $this->db->insertID();

        $this->db->table('auth_identities')->insert([
            'user_id'     => $userId,
            'type'        => 'email_password',
            'secret'      => $email,
            'secret2'     => 'existing-password-hash-xyz',
            'force_reset' => 0,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $this->db->table('auth_groups_users')->insert([
            'user_id'    => $userId,
            'group'      => 'member',
            'created_at' => $now,
        ]);
        $this->db->table('profile')->insert([
            'user_id'       => $userId,
            'province_id'   => $provinceId,
            'diocese_id'    => $dioceseId,
            'parish_id'     => null,
            'first_name'    => $first,
            'last_name'     => $last,
            'portal_access' => 'enabled',
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
        $regTable = model('UserRegistrationRequestModel')->getTableName();
        $regRow = [
            'user_id'    => $userId,
            'diocese_id' => $dioceseId,
            'parish_id'  => $parishId,
            'status'     => 'pending_review',
            'created_at' => $now,
            'updated_at' => $now,
        ];
        if ($this->db->fieldExists('requested_parish_id', $regTable)) {
            $regRow['requested_parish_id'] = $parishId;
        }
        if ($this->db->fieldExists('province_id', $regTable)) {
            $regRow['province_id'] = $provinceId;
        }
        $this->db->table($regTable)->insert($regRow);

        return $userId;
    }

    /**
     * @param list<string> $groups
     * @param list<string> $permissions
     */
    private function injectAuth(int $userId, array $groups, array $permissions): void
    {
        $now = date('Y-m-d H:i:s');
        foreach ($permissions as $perm) {
            if ($this->db->table('auth_permissions_users')->where('user_id', $userId)->where('permission', $perm)->countAllResults() === 0) {
                $this->db->table('auth_permissions_users')->insert([
                    'user_id'    => $userId,
                    'permission' => $perm,
                    'created_at' => $now,
                ]);
            }
        }

        $user = new class ($userId, $groups, $permissions) extends User {
            /** @param list<string> $grp @param list<string> $perms */
            public function __construct(int $id, private array $grp, private array $perms)
            {
                parent::__construct([
                    'id'       => $id,
                    'username' => 'actor.' . $id,
                    'email'    => 'actor.' . $id . '@example.test',
                    'active'   => 1,
                ]);
            }

            public function can(string ...$permissions): bool
            {
                foreach ($permissions as $permission) {
                    if (in_array($permission, $this->perms, true)) {
                        return true;
                    }
                }

                return false;
            }

            public function inGroup(string ...$groups): bool
            {
                foreach ($groups as $group) {
                    if (in_array($group, $this->grp, true)) {
                        return true;
                    }
                }

                return false;
            }
        };

        $auth = new class ($user) extends Auth {
            private User $injectedUser;

            public function __construct(User $user)
            {
                parent::__construct(config('Auth'));
                $this->injectedUser = $user;
            }

            public function loggedIn(): bool
            {
                return true;
            }

            public function user(): ?User
            {
                return $this->injectedUser;
            }

            public function id(): int|string|null
            {
                return $this->injectedUser->id;
            }

            public function setAuthenticator(?string $alias = null): static
            {
                return $this;
            }

            public function getAuthenticator(): \CodeIgniter\Shield\Authentication\AuthenticatorInterface
            {
                return new class ($this->injectedUser) implements \CodeIgniter\Shield\Authentication\AuthenticatorInterface {
                    public function __construct(private User $u)
                    {
                    }
                    public function attempt(array $credentials): Result { return new Result(['success' => true, 'extraInfo' => $this->u]); }
                    public function check(array $credentials): Result { return new Result(['success' => true, 'extraInfo' => $this->u]); }
                    public function checkAction(\CodeIgniter\Shield\Entities\UserIdentity $identity, string $token): bool { return true; }
                    public function loggedIn(): bool { return true; }
                    public function login(User $user): void {}
                    public function loginById($userId): void {}
                    public function logout(): void {}
                    public function getUser(): ?User { return $this->u; }
                    public function forget(?User $user = null): void {}
                    public function remember(bool $remember = true): static { return $this; }
                    public function hasAction(?int $userId = null): bool { return false; }
                    public function startLogin(User $user): void {}
                    public function completeLogin(User $user): void {}
                    public function getLoggable(): bool { return false; }
                    public function recordActiveDate(): void {}
                };
            }
        };

        Services::injectMock('auth', $auth);
    }
}
