<?php

use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;
use Tests\Support\Database\CanonicalTestSchema;

/**
 * Route-level regression coverage for approved members whose parish-life
 * context becomes unavailable after onboarding.
 *
 * @internal
 */
final class MyDashboardRedirectLoopRegressionTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        helper(['auth', 'url']);
        Services::reset(true);
        CanonicalTestSchema::ensure($this->db);

        foreach ([
            'users',
            'person',
            'profile',
            'parish',
            'parish_affiliation',
            'user_person',
            'user_registration_request',
            'auth_groups_users',
            'auth_permissions_users',
            'settings',
            'audit_log',
        ] as $table) {
            CanonicalTestSchema::reset($this->db, $table);
        }

        $this->withRoutes([
            ['GET', 'me', '\\MemberPortal\\Controllers\\MyDashboard::index'],
            ['GET', 'me/statement', '\\MemberPortal\\Controllers\\MyDashboard::statement'],
            ['GET', 'me/receipt/(:num)', '\\MemberPortal\\Controllers\\MyDashboard::receipt/$1'],
            ['GET', 'dashboard', '\\MemberPortal\\Controllers\\Dashboard::index'],
            ['GET', 'profile', '\\MemberPortal\\Controllers\\Profile::index'],
            ['GET', 'profile/edit', '\\MemberPortal\\Controllers\\Profile::edit'],
            ['GET', 'profile/complete', '\\MemberPortal\\Controllers\\ProfileOnboarding::complete'],
            ['GET', 'profile/join-parish', '\\MemberPortal\\Controllers\\ProfileOnboarding::joinParish'],
        ]);
    }

    protected function tearDown(): void
    {
        Services::reset(true);
        parent::tearDown();
    }

    public function testApprovedMemberWithEndedSoleAffiliationRendersTerminalNoParishEmptyStateOnMe(): void
    {
        $parishId = $this->insertParish('Closed Parish');
        $userId = $this->insertUser('ended.member');
        $personId = $this->insertPerson('Ended', 'Member');
        $this->insertProfile($userId, $personId, $parishId);
        $this->insertAffiliation($personId, $parishId, $userId, date('Y-m-d', strtotime('-1 day')));
        $this->insertRegistrationRequest($userId, 'approved');
        $this->injectAuthUser($userId, ['member']);

        $dashboard = $this->get('dashboard');
        $dashboard->assertRedirectTo('/me');

        $me = $this->get('me');
        $me->assertOK();
        $me->assertSee(lang('Dashboard.meNoParishBody'));
        $me->assertSee('profile/join-parish');

        $joinParish = $this->get('profile/join-parish');
        $joinParish->assertOK();

        $profile = $this->get('profile');
        $profile->assertOK();
        $profile->assertSee('profile/join-parish');

        $complete = $this->get('profile/complete');
        $complete->assertRedirectTo('/dashboard');
    }

    public function testElevatedAdminWithoutParishSeesJoinParishCtaOnProfile(): void
    {
        $userId = $this->insertUser('unaffiliated.dioceseadmin');
        $personId = $this->insertPerson('Diocesan', 'Admin');
        $this->insertProfile($userId, $personId, 0);
        $this->insertRegistrationRequest($userId, 'approved');
        $this->injectAuthUser($userId, ['dioceseadmin'], ['profile.edit']);

        $profile = $this->get('profile');
        $profile->assertOK();
        $profile->assertSee('profile/join-parish');

        $profileEdit = $this->get('profile/edit');
        $profileEdit->assertOK();
        $profileEdit->assertSee('profile/join-parish');

        $joinParish = $this->get('profile/join-parish');
        $joinParish->assertOK();
    }

    public function testApprovedMemberWithConflictingIdentityLinksRendersTerminalIdentityStateWithoutJoinCta(): void
    {
        $parishId = $this->insertParish('Conflict Parish');
        $userId = $this->insertUser('conflicted.member');
        $bridgePersonId = $this->insertPerson('Bridge', 'Person');
        $profilePersonId = $this->insertPerson('Profile', 'Person');
        $this->insertProfile($userId, $profilePersonId, $parishId);
        $this->insertUserPerson($userId, $bridgePersonId);
        $this->insertAffiliation($bridgePersonId, $parishId, $userId, null);
        $this->insertRegistrationRequest($userId, 'approved');
        $this->injectAuthUser($userId, ['member']);

        $response = $this->get('me');

        $response->assertOK();
        $response->assertSee(lang('Dashboard.meIdentityUnavailableBody'));
        $response->assertDontSee('profile/join-parish');
        $response->assertDontSee('profile/complete');
    }

    public function testApprovedMemberWithMissingProfileRendersIntegrityEmptyStateAndNeverLoopsToComplete(): void
    {
        $userId = $this->insertUser('missing.profile.member');
        $this->insertRegistrationRequest($userId, 'approved');
        $this->injectAuthUser($userId, ['member']);

        $dashboard = $this->get('dashboard');
        $dashboard->assertRedirectTo('/me');

        $me = $this->get('me');
        $me->assertOK();
        $me->assertSee(lang('Dashboard.meMissingProfileBody'));
        $me->assertDontSee('profile/complete');
        $me->assertDontSee('profile/join-parish');

        $profile = $this->get('profile');
        $profile->assertRedirectTo('/me');

        $statement = $this->get('me/statement');
        $statement->assertRedirectTo('/me');
        $this->assertSame(0, $this->db->table('audit_log')->where('action', 'donation.statement_pdf')->countAllResults());
    }

    public function testIdentityUnavailableWinsWhenBothPersonAndParishAreInvalid(): void
    {
        $parishId = $this->insertParish('Both Invalid Parish');
        $userId = $this->insertUser('both.invalid.member');
        $bridgePersonId = $this->insertPerson('Bridge', 'Invalid');
        $profilePersonId = $this->insertPerson('Profile', 'Invalid');
        $this->insertProfile($userId, $profilePersonId, $parishId);
        $this->insertUserPerson($userId, $bridgePersonId);
        $this->insertAffiliation($bridgePersonId, $parishId, $userId, date('Y-m-d', strtotime('-1 day')));
        $this->insertRegistrationRequest($userId, 'approved');
        $this->injectAuthUser($userId, ['member']);

        $me = $this->get('me');
        $me->assertOK();
        $me->assertSee(lang('Dashboard.meIdentityUnavailableBody'));
        $me->assertDontSee('profile/join-parish');
    }

    public function testApprovedClergyWithoutParishSeesDiocesanMessageWithoutJoinCta(): void
    {
        $userId = $this->insertUser('unassigned.clergy');
        $personId = $this->insertPerson('Clergy', 'Member');
        $this->insertProfile($userId, $personId, 0);
        $this->insertRegistrationRequest($userId, 'approved');
        $this->injectAuthUser($userId, ['clergy']);

        $me = $this->get('me');
        $me->assertOK();
        $me->assertSee(lang('Profile.clergyJoinParishManagedByDiocese'));
        $me->assertDontSee('profile/join-parish');
    }

    public function testPendingProfileMemberStillUsesCompletionFlow(): void
    {
        $parishId = $this->insertParish('Pending Parish');
        $userId = $this->insertUser('pending.member');
        $personId = $this->insertPerson('Pending', 'Member');
        $this->insertProfile($userId, $personId, $parishId);
        $this->insertAffiliation($personId, $parishId, $userId, date('Y-m-d', strtotime('-1 day')));
        $this->insertRegistrationRequest($userId, 'pending_profile');
        $this->injectAuthUser($userId, ['member']);

        $response = $this->get('me');

        $response->assertRedirectTo('/profile/complete');
    }

    private function insertUser(string $username): int
    {
        $this->db->table('users')->insert([
            'username'   => $username,
            'email'      => $username . '@example.org',
            'active'     => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertPerson(string $firstName, string $lastName): int
    {
        $this->db->table('person')->insert([
            'first_name' => $firstName,
            'last_name'  => $lastName,
            'is_active'  => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertProfile(int $userId, int $personId, int $parishId): int
    {
        $this->db->table('profile')->insert([
            'user_id'       => $userId,
            'person_id'     => $personId,
            'parish_id'     => $parishId,
            'first_name'    => 'Redirect',
            'last_name'     => 'Regression',
            'locale'        => 'en',
            'portal_access' => 'enabled',
            'created_at'    => date('Y-m-d H:i:s'),
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertParish(string $name): int
    {
        $this->db->table('parish')->insert([
            'name'       => $name,
            'is_active'  => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertAffiliation(int $personId, int $parishId, int $userId, ?string $endDate): void
    {
        $this->db->table('parish_affiliation')->insert([
            'person_id'         => $personId,
            'parish_id'         => $parishId,
            'linked_user_id'    => $userId,
            'membership_status' => 'member',
            'is_primary'        => 1,
            'start_date'        => date('Y-m-d', strtotime('-1 year')),
            'end_date'          => $endDate,
            'created_at'        => date('Y-m-d H:i:s'),
            'updated_at'        => date('Y-m-d H:i:s'),
        ]);
    }

    private function insertUserPerson(int $userId, int $personId): void
    {
        $this->db->table('user_person')->insert([
            'user_id'    => $userId,
            'person_id'  => $personId,
            'is_primary' => 1,
            'linked_at'  => date('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function insertRegistrationRequest(int $userId, string $status): void
    {
        $table = $this->db->tableExists('user_registration_requests')
            ? 'user_registration_requests'
            : 'user_registration_request';
        $fields = array_flip(array_map('strtolower', $this->db->getFieldNames($table)));
        $payload = array_intersect_key([
            'user_id'             => $userId,
            'province_id'         => 1,
            'diocese_id'          => 1,
            'parish_id'           => 1,
            'requested_parish_id' => 1,
            'status'              => $status,
            'requested_role'      => 'member',
            'created_at'          => date('Y-m-d H:i:s'),
            'updated_at'          => date('Y-m-d H:i:s'),
        ], $fields);

        $this->db->table($table)->insert($payload);
    }

    /**
     * @param array<int,string> $groups
     * @param array<int,string> $permissions
     */
    private function injectAuthUser(int $userId, array $groups, array $permissions = []): void
    {
        $fakeUser = new class($userId, $groups, $permissions) extends User {
            /**
             * @param array<int,string> $testGroups
             * @param array<int,string> $testPermissions
             */
            public function __construct(private int $testUserId, private array $testGroups, private array $testPermissions)
            {
                parent::__construct([
                    'id'       => $testUserId,
                    'username' => 'redirect.regression.' . $testUserId,
                    'email'    => 'redirect.regression.' . $testUserId . '@example.org',
                ]);
            }

            public function can(string ...$permissions): bool
            {
                foreach ($permissions as $permission) {
                    if (in_array($permission, $this->testPermissions, true)) {
                        return true;
                    }
                }

                return false;
            }

            public function inGroup(string ...$groups): bool
            {
                foreach ($groups as $group) {
                    if (in_array($group, $this->testGroups, true)) {
                        return true;
                    }
                }

                return false;
            }

            public function getGroups(): array
            {
                return $this->testGroups;
            }
        };

        $auth = new class(config('Auth'), $fakeUser, $userId) extends Auth {
            public function __construct($config, private User $fakeUser, private int $testUserId)
            {
                parent::__construct($config);
            }

            public function setAuthenticator(?string $alias = null): self
            {
                return $this;
            }

            public function loggedIn(): bool
            {
                return true;
            }

            public function id(): int
            {
                return $this->testUserId;
            }

            public function user(): User
            {
                return $this->fakeUser;
            }
        };

        Services::injectMock('auth', $auth);
    }
}
