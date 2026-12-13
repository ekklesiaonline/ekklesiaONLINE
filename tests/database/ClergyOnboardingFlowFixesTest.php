<?php

declare(strict_types=1);

namespace Tests;

use App\Filters\ClergyScopeFilter;
use App\Filters\ParishScopeFilter;
use App\Models\LeadershipPositionModel;
use App\Models\ParishModel;
use App\Services\ClergyReviewService;
use App\Services\DioceseDashboardDataService;
use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Authentication\AuthenticatorInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Result;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;

/**
 * End-to-end regression coverage for the clergy creation, onboarding,
 * diocesan dashboard warning, member dropdowns, and parish appointment fixes.
 *
 * @internal
 */
final class ClergyOnboardingFlowFixesTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    protected function setUp(): void
    {
        parent::setUp();

        helper(['auth', 'form']);
        Services::reset(true);
    }

    protected function tearDown(): void
    {
        foreach ([
            'permission_role_sync_managed',
            'auth_permissions_users',
            'clergy_access_grant',
            'clergy_canonical_status',
            'clergy_ordination',
            'leadership_position',
            'family_member',
            'family',
            'parish_affiliation',
            'user_person',
            'profile',
            'auth_groups_users',
            'auth_identities',
            'users',
            'person',
            'parish',
            'diocese',
            'province',
        ] as $table) {
            if ($this->db->tableExists($table)) {
                $this->db->table($table)->emptyTable();
            }
        }

        Services::reset(true);

        parent::tearDown();
    }

    public function testClergyAwaitingAppointmentCannotAccessJoinParishAndProfileHidesButton(): void
    {
        $provinceId = $this->insertProvince('Onboarding Province');
        $dioceseId = $this->insertDiocese($provinceId, 'Onboarding Diocese');

        $clergyUserId = $this->insertUser('clergy.awaiting.join');
        $this->db->table('auth_groups_users')->insert(['user_id' => $clergyUserId, 'group' => 'clergy']);
        $this->db->table('person')->insert(['first_name' => 'Juan', 'last_name' => 'Rosario']);
        $personId = (int) $this->db->insertID();
        $this->db->table('user_person')->insert(['user_id' => $clergyUserId, 'person_id' => $personId, 'is_primary' => 1]);
        $this->db->table('profile')->insert([
            'user_id' => $clergyUserId,
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'parish_id' => null,
            'first_name' => 'Juan',
            'last_name' => 'Rosario',
            'portal_access' => 'enabled',
        ]);

        $this->injectAuth($clergyUserId, ['profile.edit', 'dashboard.view'], ['clergy']);

        $profileResp = $this->get('profile');
        $profileResp->assertOK();
        $profileResp->assertDontSee('profile/join-parish');
        $profileResp->assertSee(lang('ClergyPortal.awaitingAppointmentTitle'));

        $joinResp = $this->get('profile/join-parish');
        $joinResp->assertRedirect();
        self::assertSame('/profile', parse_url((string) $joinResp->getRedirectUrl(), PHP_URL_PATH));
        $joinResp->assertSessionHas('error');
    }

    public function testAppointedClergyProfileHidesAwaitingBadge(): void
    {
        $provinceId = $this->insertProvince('Badge Province');
        $dioceseId = $this->insertDiocese($provinceId, 'Badge Diocese');
        $parishId = $this->insertParish($dioceseId, 'Badge Parish');

        // Approved parish office but profile.parish_id stays NULL — the
        // canonical office state, not the member parish mirror, clears the badge.
        $clericId = $this->insertAppointedCleric($dioceseId, $parishId, 'badge.appointed.cleric');

        $this->injectAuth($clericId, ['profile.edit', 'dashboard.view'], ['clergy']);

        $resp = $this->get('profile');
        $resp->assertOK();
        $resp->assertDontSee(lang('ClergyPortal.awaitingAppointmentTitle'));
    }

    public function testPendingOfficeClergyProfileStillShowsAwaitingBadge(): void
    {
        $provinceId = $this->insertProvince('PendingBadge Province');
        $dioceseId = $this->insertDiocese($provinceId, 'PendingBadge Diocese');
        $parishId = $this->insertParish($dioceseId, 'PendingBadge Parish');

        $clericId = $this->insertClergyAccount($dioceseId, 'badge.pending.cleric');
        $this->db->table('profile')->where('user_id', $clericId)->update(['portal_access' => 'enabled']);
        $personId = (int) $this->db->table('user_person')->where('user_id', $clericId)->get()->getRow('person_id');

        // Staged but unapproved permission-bearing office: appointment is
        // recorded yet not effective, so the cleric is still awaiting it.
        $this->db->table('leadership_position')->insert([
            'user_id' => $clericId,
            'person_id' => $personId,
            'scope_type' => 'parish',
            'parish_id' => $parishId,
            'title' => 'Rector',
            'role_code' => 'rector',
            'role_category' => 'clergy',
            'clergy_order' => 'priest',
            'active' => 1,
            'started_at' => date('Y-m-d'),
        ]);

        $this->injectAuth($clericId, ['profile.edit', 'dashboard.view'], ['clergy']);

        $resp = $this->get('profile');
        $resp->assertOK();
        $resp->assertSee(lang('ClergyPortal.awaitingAppointmentTitle'));
    }

    public function testDiocesanOfficeClergyProfileHidesAwaitingBadge(): void
    {
        $provinceId = $this->insertProvince('DioceseBadge Province');
        $dioceseId = $this->insertDiocese($provinceId, 'DioceseBadge Diocese');

        // Approved diocesan office (no parish at all) still counts as appointed.
        $clericId = $this->insertOrdinary($dioceseId, 'badge.diocesan.cleric');

        $this->injectAuth($clericId, ['profile.edit', 'dashboard.view'], ['clergy']);

        $resp = $this->get('profile');
        $resp->assertOK();
        $resp->assertDontSee(lang('ClergyPortal.awaitingAppointmentTitle'));
    }

    public function testTitleOnlyOfficeClergyProfileHidesAwaitingBadge(): void
    {
        $provinceId = $this->insertProvince('TitleBadge Province');
        $dioceseId = $this->insertDiocese($provinceId, 'TitleBadge Diocese');
        $parishId = $this->insertParish($dioceseId, 'TitleBadge Parish');

        $clericId = $this->insertClergyAccount($dioceseId, 'badge.curate.cleric');
        $this->db->table('profile')->where('user_id', $clericId)->update(['portal_access' => 'enabled']);
        $personId = (int) $this->db->table('user_person')->where('user_id', $clericId)->get()->getRow('person_id');

        // curate never passes through approveOffice(), so approved_at stays
        // NULL forever — an active title-only office is still an appointment.
        $this->db->table('leadership_position')->insert([
            'user_id' => $clericId,
            'person_id' => $personId,
            'scope_type' => 'parish',
            'parish_id' => $parishId,
            'title' => 'Curate',
            'role_code' => 'curate',
            'role_category' => 'clergy',
            'clergy_order' => 'priest',
            'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-1 month')),
        ]);

        $this->injectAuth($clericId, ['profile.edit', 'dashboard.view'], ['clergy']);

        $resp = $this->get('profile');
        $resp->assertOK();
        $resp->assertDontSee(lang('ClergyPortal.awaitingAppointmentTitle'));
    }

    public function testLayOnlyOfficeClergyProfileStillShowsAwaitingBadge(): void
    {
        $provinceId = $this->insertProvince('LayBadge Province');
        $dioceseId = $this->insertDiocese($provinceId, 'LayBadge Diocese');
        $parishId = $this->insertParish($dioceseId, 'LayBadge Parish');

        $clericId = $this->insertClergyAccount($dioceseId, 'badge.warden.cleric');
        $this->db->table('profile')->where('user_id', $clericId)->update(['portal_access' => 'enabled']);
        $personId = (int) $this->db->table('user_person')->where('user_id', $clericId)->get()->getRow('person_id');

        // A lay_staff office is not a clergy appointment.
        $this->db->table('leadership_position')->insert([
            'user_id' => $clericId,
            'person_id' => $personId,
            'scope_type' => 'parish',
            'parish_id' => $parishId,
            'title' => 'Warden',
            'role_code' => 'warden',
            'role_category' => 'lay_staff',
            'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-1 month')),
            'approved_by_user_id' => 999,
            'approved_at' => date('Y-m-d H:i:s'),
            'approval_evidence_reference' => 'vestry-minutes-1',
        ]);

        $this->injectAuth($clericId, ['profile.edit', 'dashboard.view'], ['clergy']);

        $resp = $this->get('profile');
        $resp->assertOK();
        $resp->assertSee(lang('ClergyPortal.awaitingAppointmentTitle'));
    }

    public function testEndedOfficeClergyProfileShowsAwaitingBadgeAgain(): void
    {
        $provinceId = $this->insertProvince('EndedBadge Province');
        $dioceseId = $this->insertDiocese($provinceId, 'EndedBadge Diocese');
        $parishId = $this->insertParish($dioceseId, 'EndedBadge Parish');

        $clericId = $this->insertClergyAccount($dioceseId, 'badge.ended.cleric');
        $this->db->table('profile')->where('user_id', $clericId)->update(['portal_access' => 'enabled']);
        $personId = (int) $this->db->table('user_person')->where('user_id', $clericId)->get()->getRow('person_id');

        // Approved office whose term already ended: the appointment is over.
        $this->db->table('leadership_position')->insert([
            'user_id' => $clericId,
            'person_id' => $personId,
            'scope_type' => 'parish',
            'parish_id' => $parishId,
            'title' => 'Supply Priest',
            'role_code' => 'priest_in_charge',
            'role_category' => 'clergy',
            'clergy_order' => 'priest',
            'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-2 years')),
            'ended_at' => date('Y-m-d', strtotime('-1 day')),
            'approved_by_user_id' => 999,
            'approved_at' => date('Y-m-d H:i:s', strtotime('-2 years')),
            'approval_evidence_reference' => 'old-appointment-letter',
        ]);

        $this->injectAuth($clericId, ['profile.edit', 'dashboard.view'], ['clergy']);

        $resp = $this->get('profile');
        $resp->assertOK();
        $resp->assertSee(lang('ClergyPortal.awaitingAppointmentTitle'));
    }

    public function testMemberSearchWithDioceseScopeIncludesUnappointedDiocesanClergy(): void
    {
        $provinceId = $this->insertProvince('Search Province');
        $dioceseId = $this->insertDiocese($provinceId, 'Search Diocese');
        $otherDioceseId = $this->insertDiocese($provinceId, 'Other Search Diocese');

        $adminId = $this->insertUser('search.diocese.admin');
        $this->db->table('auth_groups_users')->insert(['user_id' => $adminId, 'group' => 'dioceseadmin']);
        $this->db->table('profile')->insert([
            'user_id' => $adminId,
            'diocese_id' => $dioceseId,
            'parish_id' => null,
            'first_name' => 'Diocese',
            'last_name' => 'Admin',
            'portal_access' => 'enabled',
        ]);

        $clergyId = $this->insertUser('search.clergy.member');
        $this->db->table('auth_groups_users')->insert(['user_id' => $clergyId, 'group' => 'clergy']);
        $this->db->table('profile')->insert([
            'user_id' => $clergyId,
            'diocese_id' => $dioceseId,
            'parish_id' => null,
            'first_name' => 'Juan',
            'last_name' => 'Rosario',
            'portal_access' => 'enabled',
        ]);

        $foreignId = $this->insertUser('search.foreign.clergy');
        $this->db->table('auth_groups_users')->insert(['user_id' => $foreignId, 'group' => 'clergy']);
        $this->db->table('profile')->insert([
            'user_id' => $foreignId,
            'diocese_id' => $otherDioceseId,
            'parish_id' => null,
            'first_name' => 'Foreign',
            'last_name' => 'Cleric',
            'portal_access' => 'enabled',
        ]);

        $this->injectAuth($adminId, ['member.view'], ['dioceseadmin']);

        $resp = $this->get('member-search?scope=diocese&q=Juan');
        $resp->assertOK();
        $json = json_decode((string) $resp->getJSON(), true);
        self::assertTrue($json['success'] ?? false);
        $ids = array_column($json['members'] ?? [], 'id');
        self::assertContains($clergyId, $ids);
        self::assertNotContains($foreignId, $ids);
    }

    public function testParishMembersWithGroupsReturnsAffiliatedParishMembers(): void
    {
        $provinceId = $this->insertProvince('Staff Province');
        $dioceseId = $this->insertDiocese($provinceId, 'Staff Diocese');
        $parishId = $this->insertParish($dioceseId, 'Staff Parish');

        $memberId = $this->insertUser('staff.list.member');
        $this->db->table('auth_groups_users')->insert(['user_id' => $memberId, 'group' => 'member']);
        $this->db->table('person')->insert(['first_name' => 'Maria', 'last_name' => 'Cruz']);
        $personId = (int) $this->db->insertID();
        $this->db->table('user_person')->insert(['user_id' => $memberId, 'person_id' => $personId, 'is_primary' => 1]);
        $this->db->table('profile')->insert([
            'user_id' => $memberId,
            'person_id' => $personId,
            'parish_id' => null,
            'diocese_id' => $dioceseId,
            'first_name' => 'Maria',
            'last_name' => 'Cruz',
            'portal_access' => 'enabled',
        ]);
        $this->db->table('parish_affiliation')->insert([
            'person_id' => $personId,
            'linked_user_id' => $memberId,
            'parish_id' => $parishId,
            'membership_status' => 'member',
            'is_primary' => 1,
        ]);

        $rows = (new ParishModel())->getParishMembersWithGroups($parishId);
        self::assertCount(1, $rows);
        self::assertSame($memberId, (int) $rows[0]['user_id']);
        self::assertSame('Maria', $rows[0]['first_name']);
        self::assertSame('Cruz', $rows[0]['last_name']);
    }

    public function testOrdinaryCanAppointFirstClergyToVacantParishAndOperationalParishResolves(): void
    {
        $provinceId = $this->insertProvince('Ordinary Province');
        $dioceseId = $this->insertDiocese($provinceId, 'Ordinary Diocese');
        $parishId = $this->insertParish($dioceseId, 'Vacant Parish');

        // Installed Ordinary (dioceseadmin + verified bishop + diocesan_bishop office + grant)
        $ordinaryId = $this->insertUser('ordinary.bishop');
        $this->db->table('auth_groups_users')->insert(['user_id' => $ordinaryId, 'group' => 'dioceseadmin']);
        $this->db->table('person')->insert(['first_name' => 'Bishop', 'last_name' => 'Ordinary']);
        $ordPersonId = (int) $this->db->insertID();
        $this->db->table('user_person')->insert(['user_id' => $ordinaryId, 'person_id' => $ordPersonId, 'is_primary' => 1]);
        $this->db->table('profile')->insert([
            'user_id' => $ordinaryId,
            'person_id' => $ordPersonId,
            'diocese_id' => $dioceseId,
            'portal_access' => 'enabled',
        ]);
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $ordPersonId,
            'order_code' => 'bishop',
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('clergy_canonical_status')->insert([
            'person_id' => $ordPersonId,
            'diocese_id' => $dioceseId,
            'status_code' => 'licensed',
            'effective_from' => date('Y-m-d', strtotime('-1 year')),
        ]);
        $this->db->table('leadership_position')->insert([
            'user_id' => $ordinaryId,
            'person_id' => $ordPersonId,
            'scope_type' => 'diocese',
            'diocese_id' => $dioceseId,
            'title' => 'Diocesan Bishop',
            'role_code' => 'diocesan_bishop',
            'role_category' => 'clergy',
            'clergy_order' => 'bishop',
            'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-1 year')),
            'approved_by_user_id' => 999,
            'approved_at' => date('Y-m-d H:i:s'),
            'approval_evidence_reference' => 'ordinary-install-ref',
        ]);
        $ordPosId = (int) $this->db->insertID();
        $this->db->table('clergy_access_grant')->insert([
            'user_id' => $ordinaryId,
            'permission' => 'clergy.appointment.manage',
            'scope_type' => 'diocese',
            'scope_id' => $dioceseId,
            'source_position_id' => $ordPosId,
            'grant_type' => 'office',
            'granted_by_user_id' => 999,
            'starts_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
        ]);

        // Verified priest awaiting parish appointment (no parish_affiliation)
        $priestId = $this->insertUser('first.parish.priest');
        $this->db->table('auth_groups_users')->insert(['user_id' => $priestId, 'group' => 'clergy']);
        $this->db->table('person')->insert(['first_name' => 'First', 'last_name' => 'Rector']);
        $priestPersonId = (int) $this->db->insertID();
        $this->db->table('user_person')->insert(['user_id' => $priestId, 'person_id' => $priestPersonId, 'is_primary' => 1]);
        $this->db->table('profile')->insert([
            'user_id' => $priestId,
            'person_id' => $priestPersonId,
            'diocese_id' => $dioceseId,
            'parish_id' => null,
            'portal_access' => 'enabled',
        ]);
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $priestPersonId,
            'order_code' => 'priest',
            'verification_status' => 'verified',
            'verified_by_user_id' => $ordinaryId,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('clergy_canonical_status')->insert([
            'person_id' => $priestPersonId,
            'diocese_id' => $dioceseId,
            'status_code' => 'resident',
            'effective_from' => date('Y-m-d', strtotime('-1 month')),
        ]);

        $this->injectAuth($ordinaryId, ['leadership_position.manage', 'clergy.appointment.manage'], ['dioceseadmin']);

        $storeResp = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('leadership/store', [
                'user_id' => $priestId,
                'scope_type' => 'parish',
                'parish_id' => $parishId,
                'title' => 'Rector',
                'role_code' => 'rector',
                'role_category' => 'clergy',
                'clergy_order' => 'priest',
                'active' => '1',
                'started_at' => date('Y-m-d'),
            ]);

        $storeResp->assertRedirect();
        self::assertNull(session('error'), (string) (session('error') ?? ''));

        $pos = $this->db->table('leadership_position')->where('user_id', $priestId)->get()->getRowArray();
        self::assertIsArray($pos);
        self::assertSame($parishId, (int) $pos['parish_id']);

        // Approve the office via ClergyReviewService so canonical grants are provisioned
        $approved = (new ClergyReviewService())->approveOffice((int) $pos['id'], $ordinaryId, 'letter-of-institution-1');
        self::assertTrue($approved);

        // Appointed cleric without parish_affiliation now resolves their operational parish
        // and passes ParishScopeFilter without caching selected_parish_id in session.
        $this->injectAuth($priestId, ['dashboard.view', 'pastoral.parish.view'], ['clergy']);
        session()->remove('selected_parish_id');
        $controller = new class extends \App\Controllers\BaseController {
            public function resolvedParish(): ?int
            {
                return $this->getOperationalParishId();
            }
        };
        $controller->initController(service('request'), service('response'), service('logger'));
        self::assertSame($parishId, $controller->resolvedParish());
        self::assertNull((new ParishScopeFilter())->before(service('request')));
        self::assertNull(session('selected_parish_id'));
    }

    public function testLayOfficeDoesNotUnlockOperationalParishOrPassParishScopeFilter(): void
    {
        $provinceId = $this->insertProvince('LayBlock Province');
        $dioceseId = $this->insertDiocese($provinceId, 'LayBlock Diocese');
        $parishId = $this->insertParish($dioceseId, 'LayBlock Parish');

        $clergyId = $this->insertUser('clergy.with.lay.office');
        $this->db->table('auth_groups_users')->insert(['user_id' => $clergyId, 'group' => 'clergy']);
        $this->db->table('person')->insert(['first_name' => 'Lay', 'last_name' => 'Holder']);
        $personId = (int) $this->db->insertID();
        $this->db->table('user_person')->insert(['user_id' => $clergyId, 'person_id' => $personId, 'is_primary' => 1]);
        $this->db->table('profile')->insert([
            'user_id' => $clergyId,
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'parish_id' => null,
            'portal_access' => 'enabled',
        ]);
        $this->db->table('leadership_position')->insert([
            'user_id' => $clergyId,
            'person_id' => $personId,
            'scope_type' => 'parish',
            'parish_id' => $parishId,
            'title' => 'Warden',
            'role_code' => 'warden',
            'role_category' => 'lay_staff',
            'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-1 month')),
            'approved_by_user_id' => 999,
            'approved_at' => date('Y-m-d H:i:s'),
            'approval_evidence_reference' => 'vestry-minutes-1',
        ]);

        $this->injectAuth($clergyId, ['dashboard.view', 'pastoral.parish.view'], ['clergy']);
        session()->remove('selected_parish_id');
        $controller = new class extends \App\Controllers\BaseController {
            public function resolvedParish(): ?int
            {
                return $this->getOperationalParishId();
            }
        };
        $controller->initController(service('request'), service('response'), service('logger'));
        self::assertNull($controller->resolvedParish());
        self::assertNotNull((new ParishScopeFilter())->before(service('request')));
    }

    public function testRevokedParishTermCannotRegainFollowupEligibilityViaDateExtension(): void
    {
        $provinceId = $this->insertProvince('RevokedTerm Province');
        $dioceseId = $this->insertDiocese($provinceId, 'RevokedTerm Diocese');
        $parishId = $this->insertParish($dioceseId, 'RevokedTerm Parish');

        $adminId = $this->insertUser('revoked.term.admin');
        $this->db->table('auth_groups_users')->insert(['user_id' => $adminId, 'group' => 'parishadmin']);
        $this->db->table('auth_groups_users')->insert(['user_id' => $adminId, 'group' => 'clergy']);
        $this->db->table('person')->insert(['first_name' => 'Rector', 'last_name' => 'Admin']);
        $adminPersonId = (int) $this->db->insertID();
        $this->db->table('user_person')->insert(['user_id' => $adminId, 'person_id' => $adminPersonId, 'is_primary' => 1]);
        $this->db->table('profile')->insert([
            'user_id' => $adminId,
            'person_id' => $adminPersonId,
            'diocese_id' => $dioceseId,
            'parish_id' => $parishId,
            'portal_access' => 'enabled',
        ]);
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $adminPersonId,
            'order_code' => 'priest',
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('clergy_canonical_status')->insert([
            'person_id' => $adminPersonId,
            'diocese_id' => $dioceseId,
            'status_code' => 'licensed',
            'effective_from' => date('Y-m-d', strtotime('-1 year')),
        ]);
        $this->db->table('leadership_position')->insert([
            'user_id' => $adminId,
            'person_id' => $adminPersonId,
            'scope_type' => 'parish',
            'parish_id' => $parishId,
            'title' => 'Rector',
            'role_code' => 'rector',
            'role_category' => 'clergy',
            'clergy_order' => 'priest',
            'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-1 month')),
            'approved_by_user_id' => 999,
            'approved_at' => date('Y-m-d H:i:s'),
            'approval_evidence_reference' => 'diocesan-appointment-register',
        ]);
        $adminPosId = (int) $this->db->insertID();
        $this->db->table('clergy_access_grant')->insert([
            'user_id' => $adminId,
            'permission' => 'pastoral.parish.manage',
            'scope_type' => 'parish',
            'scope_id' => $parishId,
            'source_position_id' => $adminPosId,
            'grant_type' => 'office',
            'granted_by_user_id' => 999,
            'starts_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
        ]);

        $holderId = $this->insertUser('revoked.term.holder');
        $this->db->table('person')->insert(['first_name' => 'Revoked', 'last_name' => 'Holder']);
        $holderPersonId = (int) $this->db->insertID();
        $this->db->table('user_person')->insert(['user_id' => $holderId, 'person_id' => $holderPersonId, 'is_primary' => 1]);
        $this->db->table('profile')->insert([
            'user_id' => $holderId,
            'person_id' => $holderPersonId,
            'diocese_id' => $dioceseId,
            'parish_id' => $parishId,
            'first_name' => 'Revoked',
            'last_name' => 'Holder',
            'portal_access' => 'enabled',
        ]);

        $expiredEndedAt = date('Y-m-d', strtotime('-3 days'));
        $this->db->table('leadership_position')->insert([
            'user_id' => $holderId,
            'person_id' => $holderPersonId,
            'scope_type' => 'parish',
            'parish_id' => $parishId,
            'title' => 'Senior Warden',
            'role_code' => 'warden',
            'role_category' => 'lay_staff',
            'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-30 days')),
            'ended_at' => $expiredEndedAt,
            'revoked_at' => date('Y-m-d H:i:s', strtotime('-2 days')),
            'notes' => 'Original note',
        ]);
        $expiredRevokedId = (int) $this->db->insertID();

        // Another revoked row whose dates cover today must still be excluded from assignable leaders.
        $this->db->table('leadership_position')->insert([
            'user_id' => $holderId,
            'person_id' => $holderPersonId,
            'scope_type' => 'parish',
            'parish_id' => $parishId,
            'title' => 'Vestry Clerk',
            'role_code' => 'vestry_clerk',
            'role_category' => 'lay_staff',
            'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-10 days')),
            'ended_at' => date('Y-m-d', strtotime('+10 days')),
            'revoked_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
        ]);

        $lpModel = new LeadershipPositionModel();
        self::assertFalse($lpModel->isActiveParishLeader($holderId, $parishId));
        self::assertNotContains(
            $holderId,
            array_map('intval', array_column($lpModel->getAssignableParishLeaders($parishId), 'user_id'))
        );

        $this->injectAuth($adminId, ['leadership_position.manage', 'pastoral.parish.manage'], ['parishadmin', 'clergy']);

        // Extending ended_at with Active left checked must be rejected on a revoked term.
        $extendResp = $this->withSession(['selected_parish_id' => $parishId])
            ->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('leadership/update/' . $expiredRevokedId, [
                'title' => 'Senior Warden',
                'role_code' => 'warden',
                'role_category' => 'lay_staff',
                'active' => '1',
                'started_at' => date('Y-m-d', strtotime('-30 days')),
                'ended_at' => date('Y-m-d', strtotime('+7 days')),
                'notes' => 'Attempted extension',
            ]);
        $extendResp->assertRedirect();
        $extendResp->assertSessionHas('error', lang('Leadership.revokedOfficeCannotReactivate'));

        $afterFailed = $this->db->table('leadership_position')->where('id', $expiredRevokedId)->get()->getRowArray();
        self::assertSame($expiredEndedAt, $afterFailed['ended_at'] ?? null);

        // Editing non-restoring fields while preserving the elapsed term remains allowed.
        $noteResp = $this->withSession(['selected_parish_id' => $parishId])
            ->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('leadership/update/' . $expiredRevokedId, [
                'title' => 'Senior Warden',
                'role_code' => 'warden',
                'role_category' => 'lay_staff',
                'active' => '1',
                'started_at' => date('Y-m-d', strtotime('-30 days')),
                'ended_at' => $expiredEndedAt,
                'notes' => 'Archival correction',
            ]);
        $noteResp->assertRedirect();
        self::assertNull(session('error'), (string) (session('error') ?? ''));

        $afterNote = $this->db->table('leadership_position')->where('id', $expiredRevokedId)->get()->getRowArray();
        self::assertSame('Archival correction', $afterNote['notes'] ?? null);
    }

    public function testMemberSearchRespectsInDioceseParishIdAndBlocksForeignParishId(): void
    {
        $provinceId = $this->insertProvince('ParishFilter Province');
        $dioceseId = $this->insertDiocese($provinceId, 'ParishFilter Diocese');
        $otherDioceseId = $this->insertDiocese($provinceId, 'Foreign ParishFilter Diocese');
        $parishA = $this->insertParish($dioceseId, 'Parish Alpha');
        $parishB = $this->insertParish($dioceseId, 'Parish Beta');
        $foreignParish = $this->insertParish($otherDioceseId, 'Parish Foreign');

        $adminId = $this->insertUser('parishfilter.admin');
        $this->db->table('auth_groups_users')->insert(['user_id' => $adminId, 'group' => 'dioceseadmin']);
        $this->db->table('profile')->insert([
            'user_id' => $adminId,
            'diocese_id' => $dioceseId,
            'parish_id' => $parishA,
            'portal_access' => 'enabled',
        ]);

        $betaMemberId = $this->insertUser('beta.member');
        $this->db->table('person')->insert(['first_name' => 'Beta', 'last_name' => 'Parishioner']);
        $betaPersonId = (int) $this->db->insertID();
        $this->db->table('user_person')->insert(['user_id' => $betaMemberId, 'person_id' => $betaPersonId, 'is_primary' => 1]);
        $this->db->table('profile')->insert([
            'user_id' => $betaMemberId,
            'person_id' => $betaPersonId,
            'diocese_id' => $dioceseId,
            'parish_id' => $parishB,
            'first_name' => 'Beta',
            'last_name' => 'Parishioner',
            'portal_access' => 'enabled',
        ]);
        $this->db->table('parish_affiliation')->insert([
            'person_id' => $betaPersonId,
            'linked_user_id' => $betaMemberId,
            'parish_id' => $parishB,
            'membership_status' => 'member',
            'is_primary' => 1,
        ]);

        $this->injectAuth($adminId, ['member.view'], ['dioceseadmin']);

        $inDioceseResp = $this->withSession(['selected_parish_id' => $parishA])
            ->get('member-search?scope=parish&parish_id=' . $parishB . '&q=Beta');
        $inDioceseResp->assertOK();
        $json = json_decode((string) $inDioceseResp->getJSON(), true);
        self::assertTrue($json['success'] ?? false);
        self::assertContains($betaMemberId, array_column($json['members'] ?? [], 'id'));

        $foreignResp = $this->withSession(['selected_parish_id' => $parishA])
            ->get('member-search?scope=parish&parish_id=' . $foreignParish . '&q=Beta');
        $foreignResp->assertStatus(403);
        $foreignJson = json_decode((string) $foreignResp->getJSON(), true);
        self::assertSame('SCOPE_FORBIDDEN', $foreignJson['error']['code'] ?? null);

        // Soft-deleted parishes in the same diocese must not expose surviving affiliations.
        $this->db->table('parish')->where('id', $parishB)->update(['deleted_at' => date('Y-m-d H:i:s')]);
        $archivedResp = $this->withSession(['selected_parish_id' => $parishA])
            ->get('member-search?scope=parish&parish_id=' . $parishB . '&q=Beta');
        $archivedResp->assertStatus(403);
        $archivedJson = json_decode((string) $archivedResp->getJSON(), true);
        self::assertSame('SCOPE_FORBIDDEN', $archivedJson['error']['code'] ?? null);
    }

    public function testAppointedClergyCanViewOwnParishFamilyDetailAndIsBlockedFromOtherParish(): void
    {
        $prefix = $this->db->getPrefix();
        if (! $this->db->tableExists('family')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'family (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                parish_id INTEGER NOT NULL,
                family_name TEXT NOT NULL,
                head_of_household_id INTEGER NULL,
                address TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }
        if (! $this->db->tableExists('family_member')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'family_member (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                family_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                relationship TEXT NULL,
                created_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }

        $provinceId = $this->insertProvince('FamilyScope Province');
        $dioceseId = $this->insertDiocese($provinceId, 'FamilyScope Diocese');
        $ownParishId = $this->insertParish($dioceseId, 'Own Appointed Parish');
        $otherParishId = $this->insertParish($dioceseId, 'Other Parish');

        $rectorId = $this->insertAppointedCleric($dioceseId, $ownParishId, 'appointed.family.rector');

        $this->db->table('family')->insert([
            'parish_id' => $ownParishId,
            'family_name' => 'Rivera Family',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $ownFamilyId = (int) $this->db->insertID();

        $this->db->table('family')->insert([
            'parish_id' => $otherParishId,
            'family_name' => 'Other Parish Family',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $otherFamilyId = (int) $this->db->insertID();

        $this->injectAuth($rectorId, ['family.view', 'pastoral.parish.view', 'pastoral.parish.manage'], ['clergy']);
        session()->remove('selected_parish_id');

        $ownResp = $this->get('families/view/' . $ownFamilyId);
        $ownResp->assertOK();
        $ownResp->assertSee('Rivera Family');
        self::assertNull(session('selected_parish_id'));

        $otherResp = $this->get('families/view/' . $otherFamilyId);
        $otherResp->assertRedirect();
        $otherResp->assertSessionHas('error', lang('Families.notFoundError'));
    }

    public function testClergyScopeFilterAllowsAppointedRectorAndDeniesViewOnlyClericOnManageRoutes(): void
    {
        $provinceId = $this->insertProvince('ClergyFilter Province');
        $dioceseId = $this->insertDiocese($provinceId, 'ClergyFilter Diocese');
        $parishId = $this->insertParish($dioceseId, 'Parish Standard');
        $cathedralId = $this->insertParish($dioceseId, 'Cathedral Parish');
        $this->db->table('parish')->where('id', $cathedralId)->update(['congregation_type' => 'cathedral']);

        $rectorId = $this->insertAppointedCleric($dioceseId, $parishId, 'filter.appointed.rector', 'rector', 1);
        $this->injectAuth($rectorId, ['member.export', 'pastoral.parish.view', 'pastoral.parish.manage'], ['clergy']);
        session()->remove('selected_parish_id');
        self::assertNull((new ClergyScopeFilter())->before(service('request'), ['pastoral.parish.manage', 'parish']));

        $deanId = $this->insertAppointedCleric($dioceseId, $cathedralId, 'filter.viewonly.dean', 'cathedral_dean', 0);
        $this->injectAuth($deanId, ['member.export', 'pastoral.parish.view'], ['clergy']);
        session()->remove('selected_parish_id');
        self::assertNull((new ClergyScopeFilter())->before(service('request'), ['pastoral.parish.view', 'parish']));
        self::assertNotNull((new ClergyScopeFilter())->before(service('request'), ['pastoral.parish.manage', 'parish']));
    }

    public function testDioceseDashboardSummaryCountsClergyAwaitingAppointment(): void
    {
        $provinceId = $this->insertProvince('Summary Province');
        $dioceseId = $this->insertDiocese($provinceId, 'Summary Diocese');

        $clergyId = $this->insertUser('summary.awaiting.clergy');
        $this->db->table('auth_groups_users')->insert(['user_id' => $clergyId, 'group' => 'clergy']);
        $this->db->table('person')->insert(['first_name' => 'Awaiting', 'last_name' => 'Cleric']);
        $personId = (int) $this->db->insertID();
        $this->db->table('user_person')->insert(['user_id' => $clergyId, 'person_id' => $personId, 'is_primary' => 1]);
        $this->db->table('profile')->insert([
            'user_id' => $clergyId,
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'parish_id' => null,
            'portal_access' => 'enabled',
        ]);

        $summary = (new DioceseDashboardDataService())->getClergyAttentionSummary($dioceseId);
        self::assertSame(1, $summary['awaiting_appointment']);
        self::assertSame(1, $summary['unverified_ordinations']);
        self::assertGreaterThanOrEqual(2, $summary['total_attention']);
    }

    public function testHasInstalledOrdinaryReflectsVerifiedApprovedOffice(): void
    {
        $provinceId = $this->insertProvince('Vacancy Province');
        $dioceseId = $this->insertDiocese($provinceId, 'Vacancy Diocese');
        $otherDioceseId = $this->insertDiocese($provinceId, 'Other Vacancy Diocese');
        $service = new \App\Services\ClergyAuthorizationService();

        self::assertFalse($service->hasInstalledOrdinary($dioceseId));
        self::assertFalse($service->hasInstalledOrdinary(0));

        $this->insertOrdinary($dioceseId, 'vacancy.ordinary');

        self::assertTrue($service->hasInstalledOrdinary($dioceseId));
        self::assertFalse($service->hasInstalledOrdinary($otherDioceseId));

        $this->db->table('leadership_position')
            ->where('diocese_id', $dioceseId)->where('role_code', 'diocesan_bishop')
            ->update(['revoked_at' => date('Y-m-d H:i:s')]);
        self::assertFalse($service->hasInstalledOrdinary($dioceseId));
    }

    public function testClergyIndexShowsVacancyBannerAndNoWorkQueuesWhenNoOrdinary(): void
    {
        $provinceId = $this->insertProvince('Banner Province');
        $dioceseId = $this->insertDiocese($provinceId, 'Banner Diocese');
        $this->insertParish($dioceseId, 'Banner Parish');
        $adminId = $this->insertDioceseAdmin($dioceseId, 'banner.admin');
        $clericId = $this->insertClergyAccount($dioceseId, 'banner.cleric');

        $this->injectAuth($adminId, ['clergy.manage', 'diocese.admin'], ['dioceseadmin']);
        $resp = $this->get('diocese/clergy');
        $resp->assertOK();
        $resp->assertSee(lang('Clergy.ordinaryVacantTitle'));
        $resp->assertDontSee(lang('Clergy.queueWorkQueues'));

        $detail = $this->get('diocese/clergy/' . $clericId);
        $detail->assertOK();
        $detail->assertSee(lang('Clergy.ordinaryVacantTitle'));

        $dash = $this->get('diocese/dashboard');
        $dash->assertOK();
        $dash->assertSee(lang('Dashboard.dioceseOrdinaryVacantWarning'));

        // Once an Ordinary is installed, the vacancy banners disappear.
        $this->insertOrdinary($dioceseId, 'banner.ordinary');
        $respInstalled = $this->get('diocese/clergy');
        $respInstalled->assertOK();
        $respInstalled->assertDontSee(lang('Clergy.ordinaryVacantTitle'));

        $dashInstalled = $this->get('diocese/dashboard');
        $dashInstalled->assertOK();
        $dashInstalled->assertDontSee(lang('Dashboard.dioceseOrdinaryVacantWarning'));
    }

    public function testDisableAndEnablePortalAccessAreScopedAndRevokeMagicLink(): void
    {
        $provinceId = $this->insertProvince('Portal Province');
        $dioceseId = $this->insertDiocese($provinceId, 'Portal Diocese');
        $otherDioceseId = $this->insertDiocese($provinceId, 'Portal Other Diocese');
        $adminId = $this->insertDioceseAdmin($dioceseId, 'portal.admin');
        $clericId = $this->insertClergyAccount($dioceseId, 'portal.cleric');
        $foreignId = $this->insertClergyAccount($otherDioceseId, 'portal.foreign');

        $this->db->table('auth_identities')->insert([
            'user_id' => $clericId,
            'type' => 'magic-link',
            'secret' => 'tok-' . $clericId,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->injectAuth($adminId, ['clergy.manage'], ['dioceseadmin']);

        $this->withHeaders([csrf_header() => csrf_hash()])->withBodyFormat('form')
            ->post('diocese/clergy/' . $clericId . '/deactivate');
        self::assertSame(0, (int) $this->db->table('users')->where('id', $clericId)->get()->getRow('active'));
        self::assertSame(0, $this->db->table('auth_identities')
            ->where('user_id', $clericId)->where('type', 'magic-link')->countAllResults());

        $this->withHeaders([csrf_header() => csrf_hash()])->withBodyFormat('form')
            ->post('diocese/clergy/' . $clericId . '/reactivate');
        self::assertSame(1, (int) $this->db->table('users')->where('id', $clericId)->get()->getRow('active'));

        // A cleric of another diocese can be neither disabled nor re-enabled.
        $this->withHeaders([csrf_header() => csrf_hash()])->withBodyFormat('form')
            ->post('diocese/clergy/' . $foreignId . '/deactivate');
        self::assertSame(1, (int) $this->db->table('users')->where('id', $foreignId)->get()->getRow('active'));
        $this->db->table('users')->where('id', $foreignId)->update(['active' => 0]);
        $this->withHeaders([csrf_header() => csrf_hash()])->withBodyFormat('form')
            ->post('diocese/clergy/' . $foreignId . '/reactivate');
        self::assertSame(0, (int) $this->db->table('users')->where('id', $foreignId)->get()->getRow('active'));
    }

    public function testResendInvitationHasCooldownAndRejectsDisabledAccounts(): void
    {
        $provinceId = $this->insertProvince('Resend Province');
        $dioceseId = $this->insertDiocese($provinceId, 'Resend Diocese');
        $adminId = $this->insertDioceseAdmin($dioceseId, 'resend.admin');
        $clericId = $this->insertClergyAccount($dioceseId, 'resend.cleric');

        $this->injectAuth($adminId, ['clergy.manage'], ['dioceseadmin']);

        $this->db->table('auth_identities')->where('user_id', $clericId)->where('type', 'email_password')
            ->update(['invitation_sent_at' => date('Y-m-d H:i:s')]);
        $cool = $this->withHeaders([csrf_header() => csrf_hash()])->withBodyFormat('form')
            ->post('diocese/clergy/' . $clericId . '/resend-invitation');
        $cool->assertRedirect();
        $cool->assertSessionHas('error', lang('Clergy.invitationResendCooldown'));

        $this->db->table('auth_identities')->where('user_id', $clericId)->where('type', 'email_password')
            ->update(['invitation_sent_at' => date('Y-m-d H:i:s', strtotime('-10 minutes'))]);
        $this->db->table('users')->where('id', $clericId)->update(['active' => 0]);
        $disabled = $this->withHeaders([csrf_header() => csrf_hash()])->withBodyFormat('form')
            ->post('diocese/clergy/' . $clericId . '/resend-invitation');
        $disabled->assertRedirect();
        $disabled->assertSessionHas('error');
    }

    public function testAwaitingAppointmentQueueListsClergyWithoutOfficeOrPendingWork(): void
    {
        $provinceId = $this->insertProvince('AwaitQ Province');
        $dioceseId = $this->insertDiocese($provinceId, 'AwaitQ Diocese');
        $parishId = $this->insertParish($dioceseId, 'AwaitQ Parish');
        $ordinaryId = $this->insertOrdinaryWithGrant($dioceseId, 'awaitq.ordinary');

        // No office at all → awaiting appointment.
        $waitingId = $this->insertClergyAccount($dioceseId, 'awaitq.waiting');
        $this->db->table('profile')->where('user_id', $waitingId)->update(['portal_access' => 'enabled']);

        // Approved parish office → appointed, not awaiting.
        $this->insertAppointedCleric($dioceseId, $parishId, 'awaitq.appointed');

        // Pending hire request → listed in the requests queue, not awaiting.
        $requestedId = $this->insertClergyAccount($dioceseId, 'awaitq.requested');
        $this->db->table('profile')->where('user_id', $requestedId)->update(['portal_access' => 'enabled']);
        $requestedPersonId = (int) $this->db->table('user_person')->where('user_id', $requestedId)->get()->getRow('person_id');
        $this->db->table('clergy_appointment_request')->insert([
            'person_id' => $requestedPersonId,
            'parish_id' => $parishId,
            'diocese_id' => $dioceseId,
            'proposed_office' => 'rector',
            'review_status' => 'pending',
            'requested_by_user_id' => $ordinaryId,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->injectAuth($ordinaryId, ['clergy.manage', 'clergy.appointment.manage'], ['dioceseadmin', 'clergy']);

        $resp = $this->get('diocese/clergy');
        $resp->assertOK();
        $html = (string) $resp->getBody();
        $start = strpos($html, 'id="queue-awaiting-appointment"');
        $end = strpos($html, 'id="queue-appointment-requests"');
        self::assertNotFalse($start);
        self::assertNotFalse($end);
        $section = substr($html, $start, $end - $start);
        self::assertStringContainsString('Awaitq.waiting', $section);
        self::assertStringNotContainsString('Awaitq.appointed', $section);
        self::assertStringNotContainsString('Awaitq.requested', $section);
    }

    public function testNoticeOfficeAppearsInPendingQueueAndApprovesViaEndpoint(): void
    {
        $provinceId = $this->insertProvince('NoticeQ Province');
        $dioceseId = $this->insertDiocese($provinceId, 'NoticeQ Diocese');
        $ordinaryId = $this->insertOrdinaryWithGrant($dioceseId, 'noticeq.ordinary');

        $clericId = $this->insertClergyAccount($dioceseId, 'noticeq.canon');
        $this->db->table('profile')->where('user_id', $clericId)->update(['portal_access' => 'enabled']);
        $personId = (int) $this->db->table('user_person')->where('user_id', $clericId)->get()->getRow('person_id');
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $personId,
            'order_code' => 'priest',
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('clergy_canonical_status')->insert([
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'status_code' => 'licensed',
            'effective_from' => date('Y-m-d', strtotime('-1 year')),
        ]);
        $this->db->table('leadership_position')->insert([
            'user_id' => $clericId,
            'person_id' => $personId,
            'scope_type' => 'diocese',
            'diocese_id' => $dioceseId,
            'title' => 'Canon to the Ordinary',
            'role_code' => 'canon_to_ordinary',
            'role_category' => 'clergy',
            'clergy_order' => 'priest',
            'active' => 1,
            'started_at' => date('Y-m-d'),
        ]);
        $canonPosId = (int) $this->db->insertID();

        // Lay diocesan secretary notice office — revocable through the same queue.
        $secId = $this->insertClergyAccount($dioceseId, 'noticeq.secretary');
        $this->db->table('profile')->where('user_id', $secId)->update(['portal_access' => 'enabled']);
        $secPersonId = (int) $this->db->table('user_person')->where('user_id', $secId)->get()->getRow('person_id');
        $this->db->table('leadership_position')->insert([
            'user_id' => $secId,
            'person_id' => $secPersonId,
            'scope_type' => 'diocese',
            'diocese_id' => $dioceseId,
            'title' => 'Diocesan Secretary',
            'role_code' => 'diocesan_secretary',
            'role_category' => 'lay_staff',
            'active' => 1,
            'started_at' => date('Y-m-d'),
        ]);
        $secPosId = (int) $this->db->insertID();

        $this->injectAuth($ordinaryId, ['clergy.manage', 'clergy.appointment.manage'], ['dioceseadmin', 'clergy']);

        $resp = $this->get('diocese/clergy');
        $resp->assertOK();
        $resp->assertSee('canon_to_ordinary');
        $resp->assertSee('diocesan_secretary');

        // Neither holder is "awaiting appointment" — both have a staged office.
        $html = (string) $resp->getBody();
        $awaitStart = strpos($html, 'id="queue-awaiting-appointment"');
        $awaitEnd = strpos($html, 'id="queue-appointment-requests"');
        self::assertNotFalse($awaitStart);
        self::assertNotFalse($awaitEnd);
        $awaitSection = substr($html, $awaitStart, $awaitEnd - $awaitStart);
        self::assertStringNotContainsString('Noticeq.canon', $awaitSection);
        self::assertStringNotContainsString('Noticeq.secretary', $awaitSection);

        $approve = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('diocese/clergy-review/office/' . $canonPosId . '/approve', [
                'evidence_reference' => 'diocesan-notice-2026-014',
            ]);
        $approve->assertOK();
        $approveJson = json_decode((string) $approve->getJSON(), true);
        self::assertTrue($approveJson['success'] ?? false);
        self::assertNotNull($this->db->table('leadership_position')->where('id', $canonPosId)->get()->getRow('approved_at'));
        // Notice offices never provision grants.
        self::assertSame(0, $this->db->table('clergy_access_grant')->where('source_position_id', $canonPosId)->countAllResults());

        $revoke = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('diocese/clergy-review/office/' . $secPosId . '/revoke', []);
        $revoke->assertOK();
        $revokeJson = json_decode((string) $revoke->getJSON(), true);
        self::assertTrue($revokeJson['success'] ?? false);
        $secRow = $this->db->table('leadership_position')->where('id', $secPosId)->get()->getRowArray();
        self::assertSame(0, (int) $secRow['active']);
        self::assertNotNull($secRow['revoked_at']);
    }

    public function testUnapprovedNoticeOfficeStillShowsAwaitingBadge(): void
    {
        $provinceId = $this->insertProvince('NoticeBadge Province');
        $dioceseId = $this->insertDiocese($provinceId, 'NoticeBadge Diocese');

        $clericId = $this->insertClergyAccount($dioceseId, 'noticebadge.canon');
        $this->db->table('profile')->where('user_id', $clericId)->update(['portal_access' => 'enabled']);
        $personId = (int) $this->db->table('user_person')->where('user_id', $clericId)->get()->getRow('person_id');

        // A staged-but-unapproved notice office is pending, not appointed.
        $this->db->table('leadership_position')->insert([
            'user_id' => $clericId,
            'person_id' => $personId,
            'scope_type' => 'diocese',
            'diocese_id' => $dioceseId,
            'title' => 'Canon to the Ordinary',
            'role_code' => 'canon_to_ordinary',
            'role_category' => 'clergy',
            'clergy_order' => 'priest',
            'active' => 1,
            'started_at' => date('Y-m-d'),
        ]);
        $posId = (int) $this->db->insertID();

        $this->injectAuth($clericId, ['profile.edit', 'dashboard.view'], ['clergy']);

        $resp = $this->get('profile');
        $resp->assertOK();
        $resp->assertSee(lang('ClergyPortal.awaitingAppointmentTitle'));

        $this->db->table('leadership_position')->where('id', $posId)->update([
            'approved_at' => date('Y-m-d H:i:s'),
            'approved_by_user_id' => 999,
            'approval_evidence_reference' => 'diocesan-notice-1',
        ]);

        $respApproved = $this->get('profile');
        $respApproved->assertOK();
        $respApproved->assertDontSee(lang('ClergyPortal.awaitingAppointmentTitle'));
    }

    private function insertOrdinaryWithGrant(int $dioceseId, string $username): int
    {
        $userId = $this->insertOrdinary($dioceseId, $username);
        $posId = (int) $this->db->table('leadership_position')
            ->where('user_id', $userId)->where('role_code', 'diocesan_bishop')->get()->getRow('id');
        $this->db->table('clergy_access_grant')->insert([
            'user_id' => $userId,
            'permission' => 'clergy.appointment.manage',
            'scope_type' => 'diocese',
            'scope_id' => $dioceseId,
            'source_position_id' => $posId,
            'grant_type' => 'office',
            'granted_by_user_id' => 999,
            'starts_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
        ]);

        return $userId;
    }

    private function insertDioceseAdmin(int $dioceseId, string $username): int
    {
        $adminId = $this->insertUser($username);
        $this->db->table('auth_groups_users')->insert(['user_id' => $adminId, 'group' => 'dioceseadmin']);
        $this->db->table('profile')->insert([
            'user_id' => $adminId,
            'diocese_id' => $dioceseId,
            'portal_access' => 'enabled',
        ]);

        return $adminId;
    }

    private function insertClergyAccount(int $dioceseId, string $username): int
    {
        $userId = $this->insertUser($username);
        $this->db->table('auth_groups_users')->insert(['user_id' => $userId, 'group' => 'clergy']);
        $this->db->table('person')->insert(['first_name' => 'Clergy', 'last_name' => ucfirst($username)]);
        $personId = (int) $this->db->insertID();
        $this->db->table('user_person')->insert(['user_id' => $userId, 'person_id' => $personId, 'is_primary' => 1]);
        $this->db->table('profile')->insert([
            'user_id' => $userId,
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'first_name' => 'Clergy',
            'last_name' => ucfirst($username),
            'portal_access' => 'invited',
        ]);

        return $userId;
    }

    private function insertOrdinary(int $dioceseId, string $username): int
    {
        $userId = $this->insertClergyAccount($dioceseId, $username);
        $this->db->table('profile')->where('user_id', $userId)->update(['portal_access' => 'enabled']);
        $personId = (int) $this->db->table('user_person')->where('user_id', $userId)->get()->getRow('person_id');
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $personId,
            'order_code' => 'bishop',
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('clergy_canonical_status')->insert([
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'status_code' => 'licensed',
            'effective_from' => date('Y-m-d', strtotime('-1 year')),
        ]);
        $this->db->table('leadership_position')->insert([
            'user_id' => $userId,
            'person_id' => $personId,
            'scope_type' => 'diocese',
            'diocese_id' => $dioceseId,
            'title' => 'Diocesan Bishop',
            'role_code' => 'diocesan_bishop',
            'role_category' => 'clergy',
            'clergy_order' => 'bishop',
            'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-1 year')),
            'approved_by_user_id' => 999,
            'approved_at' => date('Y-m-d H:i:s'),
            'approval_evidence_reference' => 'ordinary-install-ref',
        ]);

        return $userId;
    }

    private function insertAppointedCleric(
        int $dioceseId,
        int $parishId,
        string $username,
        string $roleCode = 'rector',
        int $pastoralInCharge = 0
    ): int {
        $ordinaryId = $this->insertUser($username . '.ordinary');
        $this->db->table('person')->insert(['first_name' => 'Ord', 'last_name' => 'Reviewer']);
        $ordPersonId = (int) $this->db->insertID();
        $this->db->table('user_person')->insert(['user_id' => $ordinaryId, 'person_id' => $ordPersonId, 'is_primary' => 1]);

        $clericId = $this->insertUser($username);
        $this->db->table('auth_groups_users')->insert(['user_id' => $clericId, 'group' => 'clergy']);
        $this->db->table('person')->insert(['first_name' => 'Appointed', 'last_name' => 'Cleric']);
        $personId = (int) $this->db->insertID();
        $this->db->table('user_person')->insert(['user_id' => $clericId, 'person_id' => $personId, 'is_primary' => 1]);
        $this->db->table('profile')->insert([
            'user_id' => $clericId,
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'parish_id' => null,
            'portal_access' => 'enabled',
        ]);
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $personId,
            'order_code' => 'priest',
            'verification_status' => 'verified',
            'verified_by_user_id' => $ordinaryId,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('clergy_canonical_status')->insert([
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'status_code' => 'resident',
            'effective_from' => date('Y-m-d', strtotime('-1 year')),
        ]);
        $this->db->table('leadership_position')->insert([
            'user_id' => $clericId,
            'person_id' => $personId,
            'scope_type' => 'parish',
            'parish_id' => $parishId,
            'title' => ucfirst(str_replace('_', ' ', $roleCode)),
            'role_code' => $roleCode,
            'role_category' => 'clergy',
            'clergy_order' => 'priest',
            'pastoral_in_charge' => $pastoralInCharge,
            'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-1 month')),
            'approved_by_user_id' => $ordinaryId,
            'approved_at' => date('Y-m-d H:i:s'),
            'approval_evidence_reference' => 'diocesan-appointment-letter',
        ]);
        $posId = (int) $this->db->insertID();

        $permissions = ['pastoral.parish.view'];
        if ($roleCode !== 'cathedral_dean' || $pastoralInCharge === 1) {
            $permissions[] = 'pastoral.parish.manage';
        }
        foreach ($permissions as $permission) {
            $this->db->table('clergy_access_grant')->insert([
                'user_id' => $clericId,
                'permission' => $permission,
                'scope_type' => 'parish',
                'scope_id' => $parishId,
                'source_position_id' => $posId,
                'grant_type' => 'office',
                'granted_by_user_id' => $ordinaryId,
                'starts_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
            ]);
        }

        return $clericId;
    }

    private function insertProvince(string $name): int
    {
        $this->db->table('province')->insert(['name' => $name, 'province_number' => 'IX']);

        return (int) $this->db->insertID();
    }

    private function insertDiocese(int $provinceId, string $name): int
    {
        $this->db->table('diocese')->insert(['province_id' => $provinceId, 'name' => $name]);

        return (int) $this->db->insertID();
    }

    private function insertParish(int $dioceseId, string $name): int
    {
        $this->db->table('parish')->insert(['diocese_id' => $dioceseId, 'name' => $name]);

        return (int) $this->db->insertID();
    }

    private function insertUser(string $username): int
    {
        $this->db->table('users')->insert([
            'username' => $username,
            'active' => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $userId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert([
            'user_id' => $userId,
            'type' => 'email_password',
            'secret' => $username . '@example.test',
            'secret2' => password_hash('ValidPass123!@#', PASSWORD_DEFAULT),
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return $userId;
    }

    /**
     * @param list<string> $permissions
     * @param list<string> $groups
     */
    private function injectAuth(int $userId, array $permissions, array $groups): void
    {
        $user = new class($userId, $permissions, $groups) extends User {
            /** @var list<string> */
            private array $perms;
            /** @var list<string> */
            private array $grp;

            /** @param list<string> $perms @param list<string> $grp */
            public function __construct(int $id, array $perms, array $grp)
            {
                parent::__construct(['id' => $id, 'username' => 'user.' . $id, 'email' => 'user.' . $id . '@example.test', 'active' => 1]);
                $this->perms = $perms;
                $this->grp = $grp;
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

        $auth = new class(config('Auth'), $user, $userId) extends Auth {
            public function __construct($config, private User $fakeUser, private int $testUserId)
            {
                parent::__construct($config);
            }

            public function getAuthenticator(): AuthenticatorInterface
            {
                return new class($this->fakeUser) implements AuthenticatorInterface {
                    public function __construct(private User $fakeUser) {}

                    public function attempt(array $credentials): Result
                    {
                        return new Result(['success' => false, 'reason' => 'not-used-in-test']);
                    }

                    public function check(array $credentials): Result
                    {
                        return new Result(['success' => false, 'reason' => 'not-used-in-test']);
                    }

                    public function loggedIn(): bool
                    {
                        return true;
                    }

                    public function login(User $user): void {}

                    public function loginById($userId): void {}

                    public function logout(): void {}

                    public function getUser(): ?User
                    {
                        return $this->fakeUser;
                    }

                    public function recordActiveDate(): void {}

                    public function isPending(): bool
                    {
                        return false;
                    }

                    public function getPendingMessage(): string
                    {
                        return '';
                    }

                    public function startUpAction(string $type, User $user): bool
                    {
                        return false;
                    }
                };
            }

            public function setAuthenticator(?string $alias = null): self
            {
                return $this;
            }

            public function loggedIn(): bool
            {
                return true;
            }

            public function user(): ?User
            {
                return $this->fakeUser;
            }

            public function id(): ?int
            {
                return $this->testUserId;
            }
        };

        Services::injectMock('auth', $auth);
    }
}
