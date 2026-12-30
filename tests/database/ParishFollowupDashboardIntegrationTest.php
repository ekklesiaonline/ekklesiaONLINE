<?php

declare(strict_types=1);

namespace Tests\Database;

use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Authentication\AuthenticatorInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Result;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use Config\Services;
use Tests\Support\Database\CanonicalTestSchema;

/**
 * HTTP-layer regression tests for GET /parish/followup:
 *
 * - followup_coordinator lands on /parish/followup from / and receives HTTP 200
 *   (not redirected by the legacy parish/(:any) -> parish_list/$1 catch-all);
 * - dashboard metrics, pending tasks, and recent visitors are strictly scoped
 *   to the coordinator's operational parish;
 * - followup_volunteer (followup.view only) and plain member are denied;
 * - dioceseadmin holding clergy group is blocked by diocesanOperationalBoundary;
 * - unparished followup_coordinator redirects to /profile without looping.
 *
 * @internal
 */
final class ParishFollowupDashboardIntegrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = true;
    private string $previousDefaultGroup = 'default';

    /** @var array<string, list<int>> */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        $databaseConfig = config('Database');
        $this->previousDefaultGroup = (string) ($databaseConfig->defaultGroup ?? 'default');
        $databaseConfig->defaultGroup = 'tests';
        helper(['auth', 'form', 'security']);
        Services::reset(true);
        Services::injectMock('cache', new MockCache());
        session()->remove('operational_parish_id');
        session()->remove('selected_parish_id');
        CanonicalTestSchema::ensure($this->db);
    }

    protected function tearDown(): void
    {
        session()->remove('operational_parish_id');
        session()->remove('selected_parish_id');
        $databaseConfig = config('Database');
        $databaseConfig->defaultGroup = $this->previousDefaultGroup;

        if (! empty($this->created['users'])) {
            $this->db->table('parish_affiliation')->whereIn('linked_user_id', $this->created['users'])->delete();
            if ($this->db->tableExists('permission_role_sync_managed')) {
                $this->db->table('permission_role_sync_managed')->whereIn('user_id', $this->created['users'])->delete();
            }
            $this->db->table('auth_permissions_users')->whereIn('user_id', $this->created['users'])->delete();
            $this->db->table('auth_groups_users')->whereIn('user_id', $this->created['users'])->delete();
            $this->db->table('auth_identities')->whereIn('user_id', $this->created['users'])->delete();
            $this->db->table('profile')->whereIn('user_id', $this->created['users'])->delete();
            if ($this->db->tableExists('user_person')) {
                $this->db->table('user_person')->whereIn('user_id', $this->created['users'])->delete();
            }
            $this->db->table('users')->whereIn('id', $this->created['users'])->delete();
        }
        foreach (['call_task', 'followup_log', 'person_visit', 'parish_affiliation', 'person', 'parish', 'diocese', 'province'] as $table) {
            if (! empty($this->created[$table])) {
                $this->db->table($table)->whereIn('id', $this->created[$table])->delete();
            }
        }
        $this->created = [];

        Services::reset(true);
        parent::tearDown();
    }

    public function testFollowupCoordinatorReachesParishFollowupDashboardWithParishScopedMetrics(): void
    {
        [, $dioceseId, $parishA, $parishB] = $this->seedHierarchy();

        $coordinatorId = $this->createUserWithGroups(
            'coord.a',
            $dioceseId,
            $parishA,
            ['followup_coordinator']
        );

        $this->seedVisitorWithTask($parishA, 'Alice', 'ParishAlpha');
        $this->seedVisitorWithTask($parishB, 'Bob', 'ParishBeta');

        $this->injectRealAuth($coordinatorId);

        $homeResponse = $this->get('/');
        $homeResponse->assertRedirectTo('/parish/followup');
        session()->remove('selected_parish_id');

        $dashboardResponse = $this->get('parish/followup');
        self::assertSame(200, $dashboardResponse->response()->getStatusCode());
        self::assertSame($parishA, (int) session()->get('selected_parish_id'));

        $body = (string) $dashboardResponse->response()->getBody();
        self::assertStringContainsString(lang('Dashboard.parishFollowupDashboard'), $body);
        self::assertStringContainsString(lang('Visitors.noDefaultFollowupSequence'), $body);
        self::assertStringContainsString('Alice ParishAlpha', $body);
        self::assertStringNotContainsString('Bob ParishBeta', $body);
        self::assertStringNotContainsString('visitors/reports/followup-completion', $body);
    }

    public function testClergyFollowupCoordinatorWithRetainedAffiliationPassesScopeWithoutProfileParish(): void
    {
        [, $dioceseId, $parishA] = $this->seedHierarchy();

        $coordinatorId = $this->createUserWithGroups(
            'coord.clergy.retained',
            $dioceseId,
            $parishA,
            ['clergy', 'followup_coordinator']
        );
        $this->db->table('profile')->where('user_id', $coordinatorId)->update(['parish_id' => null]);

        $this->injectRealAuth($coordinatorId);
        session()->remove('selected_parish_id');

        $response = $this->get('parish/followup');
        self::assertSame(200, $response->response()->getStatusCode());
        self::assertSame($parishA, (int) session()->get('selected_parish_id'));
    }

    public function testFollowupVolunteerAndPlainMemberAreDeniedFromParishFollowupDashboard(): void
    {
        [, $dioceseId, $parishA] = $this->seedHierarchy();

        $volunteerId = $this->createUserWithGroups(
            'followup.vol',
            $dioceseId,
            $parishA,
            ['followup_volunteer']
        );
        $this->injectRealAuth($volunteerId);
        $volResponse = $this->get('parish/followup');
        self::assertTrue(
            $volResponse->isRedirect() || $volResponse->response()->getStatusCode() >= 400,
            'followup_volunteer (followup.view only) must not access /parish/followup.'
        );

        $memberId = $this->createUserWithGroups(
            'plain.member',
            $dioceseId,
            $parishA,
            ['member']
        );
        $this->injectRealAuth($memberId);
        $memberResponse = $this->get('parish/followup');
        self::assertTrue(
            $memberResponse->isRedirect() || $memberResponse->response()->getStatusCode() >= 400,
            'Plain member must not access /parish/followup.'
        );
    }

    public function testDioceseAdminWithClergyGroupIsBlockedByDiocesanOperationalBoundary(): void
    {
        [, $dioceseId, $parishA] = $this->seedHierarchy();
        $this->seedVisitorWithTask($parishA, 'Alice', 'ParishAlpha');

        $dioceseClergyId = $this->createUserWithGroups(
            'diocese.clergy',
            $dioceseId,
            null,
            ['dioceseadmin', 'clergy']
        );
        $this->injectRealAuth($dioceseClergyId);

        $response = $this->get('parish/followup');
        self::assertTrue(
            $response->isRedirect() || $response->response()->getStatusCode() >= 400,
            'Diocesan admin must be blocked from /parish/followup by diocesanOperationalBoundary.'
        );
        self::assertStringNotContainsString('Alice ParishAlpha', (string) $response->response()->getBody());
    }

    public function testUnparishedFollowupCoordinatorRedirectsToProfileWithoutLoop(): void
    {
        [, $dioceseId] = $this->seedHierarchy();

        $unparishedId = $this->createUserWithGroups(
            'coord.unparished',
            $dioceseId,
            null,
            ['followup_coordinator']
        );
        $this->injectRealAuth($unparishedId);

        $response = $this->get('parish/followup');
        $response->assertRedirect();
        $location = (string) $response->response()->getHeaderLine('Location');
        self::assertStringContainsString('/profile', $location);
        self::assertStringNotContainsString('/parish/followup', $location);
        self::assertStringNotContainsString('/dashboard', $location);
    }

    /**
     * @return array{0:int,1:int,2:int,3:int}
     */
    private function seedHierarchy(): array
    {
        $suffix = substr(uniqid(), -6);
        $provinceId = $this->insertRow('province', [
            'name' => 'Test Province ' . $suffix,
            'province_number' => 'TP' . $suffix,
        ]);
        $dioceseId = $this->insertRow('diocese', [
            'province_id' => $provinceId,
            'name' => 'Test Diocese ' . $suffix,
        ]);
        $parishA = $this->insertRow('parish', [
            'diocese_id' => $dioceseId,
            'name' => 'St. Alpha ' . $suffix,
            'congregation_type' => 'parish',
        ]);
        $parishB = $this->insertRow('parish', [
            'diocese_id' => $dioceseId,
            'name' => 'St. Beta ' . $suffix,
            'congregation_type' => 'parish',
        ]);

        return [$provinceId, $dioceseId, $parishA, $parishB];
    }

    /**
     * @param list<string> $groups
     */
    private function createUserWithGroups(string $slug, int $dioceseId, ?int $parishId, array $groups): int
    {
        $suffix = substr(uniqid(), -8);
        $now = date('Y-m-d H:i:s');
        $personId = $this->insertRow('person', [
            'first_name' => 'User',
            'last_name' => $slug . '_' . $suffix,
        ]);
        $userId = $this->insertRow('users', [
            'username' => $slug . '.' . $suffix,
            'active' => 1,
        ]);
        $this->insertRow('auth_identities', [
            'user_id' => $userId,
            'type' => 'email_password',
            'secret' => $slug . '.' . $suffix . '@example.org',
        ]);
        if ($this->db->tableExists('user_person')) {
            $this->insertRow('user_person', [
                'user_id' => $userId,
                'person_id' => $personId,
                'is_primary' => 1,
            ]);
        }
        $this->insertRow('profile', [
            'user_id' => $userId,
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'parish_id' => $parishId,
            'first_name' => 'User',
            'last_name' => $slug . '_' . $suffix,
            'portal_access' => 'enabled',
        ]);
        foreach ($groups as $group) {
            $this->insertRow('auth_groups_users', [
                'user_id' => $userId,
                'group' => $group,
                'created_at' => $now,
            ]);
        }
        if ($parishId !== null) {
            $this->insertRow('parish_affiliation', [
                'person_id' => $personId,
                'parish_id' => $parishId,
                'linked_user_id' => $userId,
                'membership_status' => 'member',
                'is_primary' => 1,
                'start_date' => date('Y-m-d', strtotime('-1 month')),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $userId;
    }

    private function seedVisitorWithTask(int $parishId, string $firstName, string $lastName): void
    {
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $personId = $this->insertRow('person', [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insertRow('parish_affiliation', [
            'person_id' => $personId,
            'parish_id' => $parishId,
            'membership_status' => 'visitor',
            'followed_up' => 0,
            'start_date' => $today,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insertRow('person_visit', [
            'person_id' => $personId,
            'parish_id' => $parishId,
            'visit_date' => $today,
            'visit_type' => 'first',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $logId = $this->insertRow('followup_log', [
            'person_id' => $personId,
            'parish_id' => $parishId,
            'scheduled_date' => $today,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insertRow('call_task', [
            'parish_id' => $parishId,
            'person_id' => $personId,
            'log_id' => $logId,
            'task_type' => 'call',
            'status' => 'pending',
            'scheduled_date' => $today,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function injectRealAuth(int $userId): void
    {
        $realUser = auth()->getProvider()->findById($userId);
        self::assertNotNull($realUser, 'Seeded user must load through the Shield provider.');

        $auth = new class(config('Auth'), $realUser, $userId) extends Auth {
            public function __construct($config, private User $realUser, private int $uid)
            {
                parent::__construct($config);
            }

            public function getAuthenticator(): AuthenticatorInterface
            {
                return new class($this->realUser) implements AuthenticatorInterface {
                    public function __construct(private User $realUser) {}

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
                        return $this->realUser;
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

            public function id(): ?int
            {
                return $this->uid;
            }

            public function user(): ?User
            {
                return $this->realUser;
            }
        };

        Services::injectMock('auth', $auth);
    }

    private function insertRow(string $table, array $data): int
    {
        $this->db->table($table)->insert($data);
        $id = (int) $this->db->insertID();
        $this->created[$table][] = $id;

        return $id;
    }
}
