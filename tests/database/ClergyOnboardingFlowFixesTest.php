<?php

declare(strict_types=1);

namespace Tests;

use App\Models\ParishModel;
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

        // Simulate diocesan approval of the office
        $this->db->table('leadership_position')->where('id', (int) $pos['id'])->update([
            'approved_by_user_id' => $ordinaryId,
            'approved_at' => date('Y-m-d H:i:s'),
            'approval_evidence_reference' => 'letter-of-institution-1',
        ]);

        // Appointed cleric without parish_affiliation now resolves their operational parish
        $this->injectAuth($priestId, ['dashboard.view'], ['clergy']);
        $controller = new class extends \App\Controllers\BaseController {
            public function resolvedParish(): ?int
            {
                return $this->getOperationalParishId();
            }
        };
        $controller->initController(service('request'), service('response'), service('logger'));
        self::assertSame($parishId, $controller->resolvedParish());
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
