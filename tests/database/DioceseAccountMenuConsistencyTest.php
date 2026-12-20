<?php

use CodeIgniter\Config\Factories;
use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Authentication\AuthenticatorInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Result;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;
use Config\Services;
use Tests\Support\Database\CanonicalTestSchema;

/**
 * Regression coverage ensuring diocesan/system directory and liturgical-source
 * pages merge BaseController::getCommonViewData() so the top-right account menu
 * matches the rest of the application.
 *
 * @internal
 */
final class DioceseAccountMenuConsistencyTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    protected function setUp(): void
    {
        parent::setUp();

        helper(['auth', 'url']);
        Services::reset(true);
        $this->resetFixtureTables();
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        service('request')->setLocale('en');
        service('language')->setLocale('en');
        session()->remove('user_locale');
        session()->set('locale', 'en');

        $forge = Database::forge($this->DBGroup);
        $forge->dropTable('liturgical_calendar_entries', true);
        $forge->addField([
            'id'                 => ['type' => 'INTEGER', 'auto_increment' => true],
            'parish_id'          => ['type' => 'INTEGER', 'null' => true],
            'code'               => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
            'name'               => ['type' => 'VARCHAR', 'constraint' => 255],
            'season'             => ['type' => 'VARCHAR', 'constraint' => 64, 'default' => 'Advent'],
            'observance_type'    => ['type' => 'VARCHAR', 'constraint' => 32, 'default' => 'sunday'],
            'sort_order'         => ['type' => 'INTEGER', 'default' => 1],
            'liturgical_color'   => ['type' => 'VARCHAR', 'constraint' => 32, 'default' => 'purple'],
            'season_icon'        => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
            'observance_icon'    => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
            'is_active'          => ['type' => 'INTEGER', 'default' => 1],
            'source_tier'        => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'system'],
            'is_system_template' => ['type' => 'INTEGER', 'default' => 1],
            'created_by_user_id' => ['type' => 'INTEGER', 'null' => true],
            'owner_province_id'  => ['type' => 'INTEGER', 'null' => true],
            'owner_diocese_id'   => ['type' => 'INTEGER', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('liturgical_calendar_entries');

        Factories::reset('models');
    }

    protected function tearDown(): void
    {
        Database::forge($this->DBGroup)->dropTable('liturgical_calendar_entries', true);
        $this->resetFixtureTables();
        Factories::reset('models');
        Services::reset(true);

        parent::tearDown();
    }

    private function resetFixtureTables(): void
    {
        CanonicalTestSchema::ensure($this->db);
        foreach ([
            'province',
            'diocese',
            'parish',
            'person',
            'users',
            'profile',
            'parish_affiliation',
            'leadership_position',
        ] as $table) {
            CanonicalTestSchema::reset($this->db, $table);
        }
    }

    public function testLiturgicalSourceRendersConsistentAccountMenuForAffiliatedDiocesanAdmin(): void
    {
        [$userId] = $this->seedAffiliatedDiocesanAdmin('Elena', 'Vargas', 'Diocese of Consistency');
        $this->insertLiturgicalEntry('First Sunday of Advent', 'system');
        $this->injectAuth($userId, ['dioceseadmin'], ['diocese.admin', 'dashboard.view', 'profile.edit']);

        $response = $this->get('liturgical-source');

        $response->assertOK();
        $this->assertDiocesanAdminAccountMenu($response, 'Elena Vargas', 'Diocese of Consistency');
    }

    public function testParishListRendersConsistentAccountMenuForAffiliatedDiocesanAdmin(): void
    {
        [$userId] = $this->seedAffiliatedDiocesanAdmin('Elena', 'Vargas', 'Diocese of Consistency');
        $this->injectAuth($userId, ['dioceseadmin'], ['diocese.admin', 'dashboard.view', 'profile.edit']);

        $response = $this->get('parish_list');

        $response->assertOK();
        $this->assertDiocesanAdminAccountMenu($response, 'Elena Vargas', 'Diocese of Consistency');
    }

    public function testLiturgicalSourceRendersConsistentAccountMenuForProvinceAdmin(): void
    {
        $provinceId = $this->insertProvince('Province IX', '9');
        $dioceseId = $this->insertDiocese($provinceId, 'Diocese of Province IX');
        $this->insertParish($dioceseId, 'Cathedral Parish');
        $userId = $this->insertUser('marco.province');
        $this->insertProfile($userId, 'Marco', 'Province', null, $dioceseId, $provinceId, null);
        $this->insertLiturgicalEntry('Advent Province Entry', 'system');
        $this->injectAuth($userId, ['provinceadmin'], ['province.admin', 'dashboard.view', 'profile.edit']);

        $response = $this->get('liturgical-source');

        $response->assertOK();
        $response->assertSee('app-header-user-menu');
        $response->assertSee('app-header-user-fallback');
        $response->assertSee('app-header-user-header');
        $response->assertSee('Marco Province');
        $response->assertSee('Province Administrator');
        $response->assertSee('Province IX');
        $response->assertSee(lang('App.navDashboard'));
        $this->assertStringContainsString(base_url('province/dashboard'), html_entity_decode((string) $response->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public function testParishListRendersConsistentAccountMenuForSystemAdmin(): void
    {
        $provinceId = $this->insertProvince('System Province', '1');
        $dioceseId = $this->insertDiocese($provinceId, 'System Diocese');
        $this->insertParish($dioceseId, 'System Cathedral');
        $userId = $this->insertUser('clara.system.parishes');
        $this->insertProfile($userId, 'Clara', 'System', null, null, null, null);
        $this->injectAuth($userId, ['systemadmin'], ['system.admin', 'dashboard.view', 'profile.edit']);

        $response = $this->get('parish_list');

        $response->assertOK();
        $response->assertSee('app-header-user-menu');
        $response->assertSee('app-header-user-fallback');
        $response->assertSee('app-header-user-header');
        $response->assertSee('Clara System');
        $response->assertSee('System Administrator');
        $response->assertSee(lang('App.scopeSystemGlobal'));
        $response->assertSee(lang('App.navDashboard'));
        $this->assertStringContainsString(base_url('system/dashboard'), html_entity_decode((string) $response->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public function testLiturgicalSourceEditRendersConsistentAccountMenuForSystemAdmin(): void
    {
        $userId = $this->insertUser('clara.system');
        $this->insertProfile($userId, 'Clara', 'System', null, null, null, null);
        $entryId = $this->insertLiturgicalEntry('System Feast Day', 'system');
        $this->injectAuth($userId, ['systemadmin'], ['system.admin', 'dashboard.view', 'profile.edit']);

        $response = $this->get('system/liturgical-source/edit/' . $entryId);

        $response->assertOK();
        $response->assertSee('app-header-user-menu');
        $response->assertSee('app-header-user-fallback');
        $response->assertSee('app-header-user-header');
        $response->assertSee('Clara System');
        $response->assertSee('System Administrator');
        $response->assertSee(lang('App.scopeSystemGlobal'));
        $response->assertSee(lang('App.navDashboard'));
        $this->assertStringContainsString(base_url('system/dashboard'), html_entity_decode((string) $response->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function seedAffiliatedDiocesanAdmin(string $firstName, string $lastName, string $dioceseName): array
    {
        $provinceId = $this->insertProvince('Consistency Province', '1');
        $dioceseId = $this->insertDiocese($provinceId, $dioceseName);
        $parishId = $this->insertParish($dioceseId, 'St. Consistency Parish');
        $personId = $this->insertPerson($firstName, $lastName);
        $userId = $this->insertUser(strtolower($firstName . '.' . $lastName));
        $this->insertProfile($userId, $firstName, $lastName, $personId, $dioceseId, $provinceId, $parishId);
        $this->insertUserPerson($userId, $personId);
        $this->insertAffiliation($personId, $parishId, $userId);

        return [$userId, $dioceseId, $parishId];
    }

    private function assertDiocesanAdminAccountMenu($response, string $fullName, string $dioceseName): void
    {
        $response->assertSee('app-header-user-menu');
        $response->assertSee('app-header-user-fallback');
        $response->assertSee('app-header-user-header');
        $response->assertSee($fullName);
        $response->assertSee('Diocesan Administrator');
        $response->assertSee($dioceseName);
        $response->assertSee(lang('App.navDashboard'));
        $this->assertStringContainsString(base_url('diocese/dashboard'), html_entity_decode((string) $response->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $response->assertSee(lang('App.navMyParishLife'));
    }

    private function insertProvince(string $name, string $number): int
    {
        $this->db->table('province')->insert([
            'name'            => $name,
            'province_number' => $number,
            'created_at'      => date('Y-m-d H:i:s'),
            'updated_at'      => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertDiocese(int $provinceId, string $name): int
    {
        $this->db->table('diocese')->insert([
            'province_id' => $provinceId,
            'name'        => $name,
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertParish(int $dioceseId, string $name): int
    {
        $this->db->table('parish')->insert([
            'diocese_id' => $dioceseId,
            'name'       => $name,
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

    private function insertUser(string $username): int
    {
        $this->db->table('users')->insert([
            'username'   => $username,
            'active'     => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertProfile(
        int $userId,
        string $firstName,
        string $lastName,
        ?int $personId,
        ?int $dioceseId,
        ?int $provinceId,
        ?int $parishId
    ): void {
        $this->db->table('profile')->insert([
            'user_id'       => $userId,
            'person_id'     => $personId,
            'diocese_id'    => $dioceseId,
            'province_id'   => $provinceId,
            'parish_id'     => $parishId,
            'first_name'    => $firstName,
            'last_name'     => $lastName,
            'portal_access' => 'enabled',
            'created_at'    => date('Y-m-d H:i:s'),
            'updated_at'    => date('Y-m-d H:i:s'),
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

    private function insertAffiliation(int $personId, int $parishId, int $userId): void
    {
        $this->db->table('parish_affiliation')->insert([
            'person_id'         => $personId,
            'parish_id'         => $parishId,
            'linked_user_id'    => $userId,
            'membership_status' => 'member',
            'is_primary'        => 1,
            'start_date'        => date('Y-m-d'),
            'created_at'        => date('Y-m-d H:i:s'),
            'updated_at'        => date('Y-m-d H:i:s'),
        ]);
    }

    private function insertLiturgicalEntry(string $name, string $sourceTier): int
    {
        $this->db->table('liturgical_calendar_entries')->insert([
            'code'               => strtolower(str_replace(' ', '_', $name)),
            'name'               => $name,
            'season'             => 'Advent',
            'observance_type'    => 'sunday',
            'sort_order'         => 1,
            'liturgical_color'   => 'purple',
            'is_active'          => 1,
            'source_tier'        => $sourceTier,
            'is_system_template' => $sourceTier === 'system' ? 1 : 0,
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * @param list<string> $groups
     * @param list<string> $permissions
     */
    private function injectAuth(int $userId, array $groups, array $permissions): void
    {
        $fakeUser = new class($userId, $groups, $permissions) extends User {
            /**
             * @param list<string> $testGroups
             * @param list<string> $testPermissions
             */
            public function __construct(
                private int $idForTest,
                private array $testGroups,
                private array $testPermissions
            ) {
                parent::__construct([
                    'id'       => $idForTest,
                    'username' => 'consistency.user.' . $idForTest,
                    'email'    => 'consistency.user.' . $idForTest . '@example.org',
                    'active'   => 1,
                ]);
            }

            public function can(string ...$permissions): bool
            {
                foreach ($permissions as $permission) {
                    if (! in_array($permission, $this->testPermissions, true)) {
                        return false;
                    }
                }

                return true;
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
        };

        $auth = new class(config('Auth'), $fakeUser, $userId) extends Auth {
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

            public function id(): ?int
            {
                return $this->testUserId;
            }

            public function user(): ?User
            {
                return $this->fakeUser;
            }
        };

        Services::injectMock('auth', $auth);
    }
}
