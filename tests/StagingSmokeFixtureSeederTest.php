<?php

namespace Tests;

use App\Database\Seeds\StagingSmokeFixtureSeeder;
use App\Filters\DeviceVerificationFilter;
use App\Filters\SessionTrackingFilter;
use App\Models\PersonModel;
use App\Services\DirectoryReadinessService;
use App\Services\TrustedDeviceService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Shield\Auth;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Shield\Entities\User;
use Config\Database;
use Config\Services;
use RuntimeException;
use Tests\Support\Database\CanonicalTestSchema;

final class StagingSmokeFixtureSeederTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    private const ENV_KEYS = [
        'STAGING_FIXTURES_ENABLED',
        'STAGING_SYSTEMADMIN_EMAIL',
        'STAGING_SYSTEMADMIN_PASSWORD',
        'STAGING_PROVINCEADMIN_EMAIL',
        'STAGING_PROVINCEADMIN_PASSWORD',
        'STAGING_DIOCESANADMIN_EMAIL',
        'STAGING_DIOCESANADMIN_PASSWORD',
    ];

    /** @var array<string, string|null> */
    private array $environmentBackup = [];

    private string $originalBaseURL = '';

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->db->DBDriver !== 'SQLite3') {
            $this->markTestSkipped('Staging fixture integration tests run only on SQLite3.');
        }

        CanonicalTestSchema::ensure($this->db);
        $this->resetFixtureTables();

        $this->originalBaseURL = (string) config('App')->baseURL;
        foreach (self::ENV_KEYS as $key) {
            $value = getenv($key);
            $this->environmentBackup[$key] = $value === false ? null : $value;
            putenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environmentBackup as $key => $value) {
            if ($value === null) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
        $this->environmentBackup = [];

        if ($this->originalBaseURL !== '') {
            config('App')->baseURL = $this->originalBaseURL;
        }

        if ($this->db->DBDriver === 'SQLite3') {
            $this->resetFixtureTables();
        }

        parent::tearDown();
    }

    public function testMasterSeederDoesNotCallStagingFixtures(): void
    {
        $masterSeederPath = ROOTPATH . 'app/Database/Seeds/DatabaseSeeder.php';
        $this->assertFileExists($masterSeederPath);
        $masterSeeder = (string) file_get_contents($masterSeederPath);
        $this->assertStringNotContainsString('StagingSmokeFixtureSeeder', $masterSeeder);
    }

    public function testSeederExitsNonzeroWhenInvokedThroughDbSeedCommand(): void
    {
        $source = (string) file_get_contents(ROOTPATH . 'app/Database/Seeds/StagingSmokeFixtureSeeder.php');
        $this->assertStringContainsString('abortForSeedCommand', $source);
        $this->assertStringContainsString('Seed::class', $source);
        $this->assertStringContainsString('exit(1)', $source);
    }

    public function testSeederRefusesToRunWithoutExplicitStagingOptIn(): void
    {
        putenv('STAGING_FIXTURES_ENABLED=0');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('STAGING_FIXTURES_ENABLED=1');
        $this->newSeeder()->run();
    }

    public function testSeederRefusesNonStagingBaseUrlBeforeMutation(): void
    {
        $this->enableFixtureEnvironment();
        config('App')->baseURL = 'https://ekklessia.online/';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('staging.*');
        $this->newSeeder()->run();
    }

    public function testSeederRejectsHostnameMerelyContainingStaging(): void
    {
        $this->enableFixtureEnvironment();
        config('App')->baseURL = 'https://notstaging.ekklessia.online/';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('staging.*');
        $this->newSeeder()->run();
    }

    public function testSeederRejectsPersistedFixtureConfigurationInDotEnv(): void
    {
        $this->enableFixtureEnvironment();
        $envDir = WRITEPATH . 'cache';
        if (! is_dir($envDir)) {
            mkdir($envDir, 0775, true);
        }
        $envPath = $envDir . '/staging-fixture.env';
        file_put_contents($envPath, "STAGING_FIXTURES_ENABLED=1\n# STAGING_SYSTEMADMIN_PASSWORD=commented-example\n");

        $seeder = new class (new Database(), $this->db, $envPath) extends StagingSmokeFixtureSeeder {
            public function __construct(
                Database $config,
                ?BaseConnection $db,
                private readonly string $fixtureEnvPath,
            ) {
                parent::__construct($config, $db);
            }

            protected function fixtureEnvFilePath(): string
            {
                return $this->fixtureEnvPath;
            }
        };

        try {
            $seeder->run();
            $this->fail('Expected the seeder to refuse persisted fixture configuration.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('shell-only', $exception->getMessage());
        } finally {
            unlink($envPath);
        }
    }

    public function testSeederRejectsWeakPasswordsBeforeMutation(): void
    {
        $this->enableFixtureEnvironment();
        putenv('STAGING_SYSTEMADMIN_PASSWORD=short');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('STAGING_SYSTEMADMIN_PASSWORD');
        $this->newSeeder()->run();
    }

    public function testSeederRefusesToResetANonFixtureAccountWithTheSmokeEmail(): void
    {
        $this->enableFixtureEnvironment();
        $users = auth()->getProvider();
        $users->save(new User([
            'username' => 'ordinary_operator',
            'email' => 'staging.systemadmin@example.invalid',
            'password' => 'OriginalPassword-456789abcde',
            'active' => 1,
        ]));

        try {
            $this->newSeeder()->run();
            $this->fail('Expected the seeder to refuse a non-fixture account.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('refusing credential reset', $exception->getMessage());
        }
    }

    public function testSeederRefusesToResetExistingSmokeAccountWithoutFixturePerson(): void
    {
        $this->enableFixtureEnvironment();
        $users = auth()->getProvider();
        $users->save(new User([
            'username' => 'staging_systemadmin',
            'email' => 'staging.systemadmin@example.invalid',
            'password' => 'OriginalPassword-456789abcde',
            'active' => 1,
        ]));
        $user = $users->findByCredentials(['email' => 'staging.systemadmin@example.invalid']);
        $this->assertInstanceOf(User::class, $user);
        $userId = (int) $user->id;
        $identity = $this->db->table('auth_identities')
            ->where('user_id', $userId)
            ->where('type', 'email_password')
            ->get()
            ->getRowArray();
        $this->assertIsArray($identity);
        $originalSecret = (string) $identity['secret'];

        try {
            $this->newSeeder()->run();
            $this->fail('Expected the seeder to refuse an unlinked existing smoke account.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('no fixture person link', $exception->getMessage());
        }

        $identity = $this->db->table('auth_identities')
            ->where('user_id', $userId)
            ->where('type', 'email_password')
            ->get()
            ->getRowArray();
        $this->assertSame($originalSecret, (string) $identity['secret']);
        $this->assertSame(0, $this->db->table('person')->countAllResults());
    }

    public function testSeederRefusesUsernameCollisionWithAnotherAccount(): void
    {
        $this->enableFixtureEnvironment();
        $users = auth()->getProvider();
        $users->save(new User([
            'username' => 'staging_systemadmin',
            'email' => 'other.operator@example.invalid',
            'password' => 'OriginalPassword-456789abcde',
            'active' => 1,
        ]));

        try {
            $this->newSeeder()->run();
            $this->fail('Expected the seeder to refuse a username collision.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('username is already assigned', $exception->getMessage());
        }
    }

    public function testSeederRefusesToReuseANonFixturePersonWithTheSmokeEmail(): void
    {
        $this->enableFixtureEnvironment();
        (new PersonModel())->insert([
            'first_name' => 'Existing',
            'last_name' => 'Operator',
            'email' => 'staging.systemadmin@example.invalid',
            'is_active' => 1,
            'source' => 'registration',
        ], true);

        try {
            $this->newSeeder()->run();
            $this->fail('Expected the seeder to refuse a non-fixture person.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('refusing identity reuse', $exception->getMessage());
        }

        $this->assertSame(0, $this->db->table('users')->countAllResults());
    }

    public function testSeederRefusesToReuseNonFixtureParishWithSyntheticUeid(): void
    {
        $this->enableFixtureEnvironment();
        $now = date('Y-m-d H:i:s');
        $this->db->table('province')->insert([
            'province_number' => '1',
            'name' => 'Imported Province',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->db->table('diocese')->insert([
            'province_id' => (int) $this->db->insertID(),
            'name' => 'Imported Diocese',
            'alias_norm' => 'imported diocese',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $dioceseId = (int) $this->db->insertID();
        $this->db->table('parish')->insert([
            'name' => 'Imported Directory Parish',
            'parish_ueid' => '9999-9901',
            'is_active' => 1,
            'diocese_id' => $dioceseId,
            'public_token' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        try {
            $this->newSeeder()->run();
            $this->fail('Expected the seeder to refuse a non-fixture parish with the synthetic UEID.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('non-fixture parish', $exception->getMessage());
        }

        $parish = $this->db->table('parish')->where('parish_ueid', '9999-9901')->get()->getRowArray();
        $this->assertIsArray($parish);
        $this->assertSame('Imported Directory Parish', $parish['name']);
        $this->assertSame(0, $this->db->table('users')->countAllResults());
    }

    public function testSeederRefusesSyntheticProvinceNumberCollisionBeforeMutation(): void
    {
        $this->enableFixtureEnvironment();
        $now = date('Y-m-d H:i:s');
        $this->db->table('province')->insert([
            'province_number' => '90',
            'name' => 'Existing Province Ninety',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        try {
            $this->newSeeder()->run();
            $this->fail('Expected the seeder to refuse a synthetic province number collision.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('province number is already assigned', $exception->getMessage());
        }

        $this->assertSame(0, $this->countRows('diocese', ['name' => 'Staging Test Diocese']));
        $this->assertSame(0, $this->db->table('users')->countAllResults());
    }

    public function testSeederRefusesToRemoveReferencedPlaceholderDiocese(): void
    {
        $this->enableFixtureEnvironment();
        $this->seedPlaceholderDirectory();

        $placeholder = $this->db->table('diocese')->where('name', 'Sample Diocese One')->get()->getRowArray();
        $this->assertIsArray($placeholder);
        $dioceseId = (int) $placeholder['id'];
        $now = date('Y-m-d H:i:s');
        $this->db->table('diocese_setting')->insert([
            'diocese_id' => $dioceseId,
            'key' => 'staging_reference_guard_test',
            'value' => '1',
            'is_encrypted' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        try {
            $this->newSeeder()->run();
            $this->fail('Expected the seeder to refuse a referenced placeholder diocese.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('refusing removal', $exception->getMessage());
            $this->assertStringContainsString('diocese_setting.diocese_id=' . $dioceseId, $exception->getMessage());
        }

        $this->assertSame(1, $this->countRows('diocese', ['id' => $dioceseId]));
        $this->assertSame(0, $this->db->table('users')->countAllResults());
    }

    public function testSeederCreatesGuardedSyntheticFixturesIdempotently(): void
    {
        $this->enableFixtureEnvironment();
        $this->seedPlaceholderDirectory();

        $firstOutput = $this->runSeeder();
        $this->assertStringContainsString('STAGING_FIXTURE_PARISH_UEID=9999-9901', $firstOutput);
        $this->assertStringContainsString('STAGING_FIXTURE_REFERENCE_PARISH_UEID=9999-9902', $firstOutput);
        $this->assertStringNotContainsString('SysStaging-456789abcde', $firstOutput);
        $this->assertStringNotContainsString('ProvStaging-456789abcde', $firstOutput);
        $this->assertStringNotContainsString('DioStaging-456789abcde', $firstOutput);

        $this->assertSame(0, $this->countRows('diocese', ['name' => 'Sample Diocese One']));
        $this->assertSame(0, $this->countRows('diocese', ['name' => 'Sample Diocese Two']));
        $this->assertSame(1, $this->countRows('province', ['province_number' => '90', 'name' => 'Staging Test Province']));
        $this->assertSame(1, $this->countRows('diocese', ['name' => 'Staging Test Diocese']));
        $this->assertSame(1, $this->countRows('diocese', ['name' => 'Staging Reference Diocese']));
        $this->assertSame(1, $this->countRows('parish', ['parish_ueid' => '9999-9901']));
        $this->assertSame(1, $this->countRows('parish', ['parish_ueid' => '9999-9902']));
        $this->assertSame(3, $this->db->table('users')->countAllResults());
        $this->assertSame(3, $this->db->table('person')->countAllResults());
        $this->assertSame(3, $this->db->table('user_person')->countAllResults());
        $this->assertSame(3, $this->db->table('profile')->countAllResults());
        $this->assertSame(3, $this->countRows('profile', ['portal_access' => 'enabled']));

        foreach (['systemadmin', 'provinceadmin', 'dioceseadmin'] as $group) {
            $this->assertSame(1, $this->countRows('auth_groups_users', ['group' => $group]));
        }

        $systemUserId = $this->userIdForGroup('systemadmin');
        $provinceUserId = $this->userIdForGroup('provinceadmin');
        $dioceseUserId = $this->userIdForGroup('dioceseadmin');
        $dioceseId = (int) $this->db->table('diocese')->select('id')->where('name', 'Staging Test Diocese')->get()->getRow('id');
        $referenceDioceseId = (int) $this->db->table('diocese')->select('id')->where('name', 'Staging Reference Diocese')->get()->getRow('id');
        $referenceParish = $this->db->table('parish')->where('parish_ueid', '9999-9902')->get()->getRowArray();
        $this->assertIsArray($referenceParish);
        $provinceId = (int) $this->db->table('diocese')->select('province_id')->where('id', $dioceseId)->get()->getRow('province_id');
        $this->assertSame(1, $this->countRows('province', ['id' => $provinceId, 'name' => 'Staging Test Province']));
        $this->assertSame($referenceDioceseId, (int) $referenceParish['diocese_id']);

        $this->assertSame(1, $this->countRows('system_admin_primary', ['user_id' => $systemUserId]));
        $this->assertSame(1, $this->countRows('province_admin_primary', ['province_id' => $provinceId, 'user_id' => $provinceUserId]));
        $this->assertSame(1, $this->countRows('diocese_admin_primary', ['diocese_id' => $dioceseId, 'user_id' => $dioceseUserId]));

        $provinceProfile = $this->db->table('profile')->where('user_id', $provinceUserId)->get()->getRowArray();
        $dioceseProfile = $this->db->table('profile')->where('user_id', $dioceseUserId)->get()->getRowArray();
        $this->assertSame($provinceId, (int) $provinceProfile['province_id']);
        $this->assertSame($dioceseId, (int) $dioceseProfile['diocese_id']);

        $readiness = (new DirectoryReadinessService())->evaluate($this->db);
        $this->assertTrue($readiness['ready'], implode('; ', $readiness['blocking_issues']));
        $this->assertSame(0, $readiness['counts']['placeholder_dioceses']);
        $this->assertSame(2, $readiness['counts']['linked_active_parishes']);

        $this->db->table('auth_groups_users')->insert([
            'user_id' => $systemUserId,
            'group' => 'parishadmin',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $secondOutput = $this->runSeeder();
        $this->assertStringContainsString('STAGING_FIXTURE_PARISH_UEID=9999-9901', $secondOutput);
        $this->assertStringContainsString('STAGING_FIXTURE_REFERENCE_PARISH_UEID=9999-9902', $secondOutput);
        $this->assertSame(3, $this->db->table('users')->countAllResults());
        $this->assertSame(3, $this->db->table('person')->countAllResults());
        $this->assertSame(3, $this->db->table('user_person')->countAllResults());
        $this->assertSame(3, $this->db->table('profile')->countAllResults());
        $this->assertSame(1, $this->countRows('parish', ['parish_ueid' => '9999-9901']));
        $this->assertSame(1, $this->countRows('parish', ['parish_ueid' => '9999-9902']));
        $this->assertSame(0, $this->countRows('auth_groups_users', ['user_id' => $systemUserId, 'group' => 'parishadmin']));
    }

    public function testFreshFixtureAdminsTriggerDeviceChallengeAndIssueRoleScopedTrust(): void
    {
        $this->enableFixtureEnvironment();
        $this->runSeeder();

        $provinceUserId = $this->userIdForGroup('provinceadmin');
        $dioceseUserId = $this->userIdForGroup('dioceseadmin');
        $this->assertSame(0, $this->countRows('user_session', ['user_id' => $provinceUserId]));
        $this->assertSame(0, $this->countRows('user_trusted_device', ['user_id' => $provinceUserId]));
        $this->assertSame(0, $this->countRows('user_session', ['user_id' => $dioceseUserId]));
        $this->assertSame(0, $this->countRows('user_trusted_device', ['user_id' => $dioceseUserId]));

        $flagKey = 'security.disableDeviceVerificationForTesting';
        $prevServer = $_SERVER[$flagKey] ?? null;
        $prevEnv = $_ENV[$flagKey] ?? null;
        $prevGet = getenv($flagKey);
        $_SERVER[$flagKey] = '0';
        $_ENV[$flagKey] = '0';
        putenv($flagKey . '=0');

        try {
            Services::reset(true);
            $this->injectFakeMailer();

            $provinceUser = auth()->getProvider()->findById($provinceUserId);
            $this->assertInstanceOf(User::class, $provinceUser);
            $this->injectAuth($provinceUser);

            // 1. Fresh provinceadmin has no session history or trusted device:
            //    SessionTrackingFilter + DeviceVerificationFilter must redirect to /session/device-verify.
            $request = $this->makeRequest('province/dashboard');
            $this->assertNull((new SessionTrackingFilter())->before($request));
            $this->assertTrue((bool) session()->get('device_verification_required'));

            $challengeResponse = (new DeviceVerificationFilter())->before($request);
            $this->assertInstanceOf(RedirectResponse::class, $challengeResponse);
            $this->assertStringContainsString('session/device-verify', $challengeResponse->getHeaderLine('Location'));
            $this->assertSame(1, $this->countRows('user_session', ['user_id' => $provinceUserId, 'is_new_device' => 1]));

            // 2. Issuing a trusted-device cookie for provinceadmin suppresses re-challenge
            //    even when user_session history is cleared.
            $trustedService = new TrustedDeviceService();
            $deviceId = $trustedService->issue($provinceUserId, 'curl/8.0', '127.0.0.1');
            $this->assertNotNull($deviceId);
            $cookie = service('response')->getCookie(TrustedDeviceService::COOKIE_NAME);
            $this->assertNotNull($cookie);

            $this->db->table('user_session')->where('user_id', $provinceUserId)->delete();
            session()->remove([
                'ekklesia_session_token',
                'device_verification_required',
                'device_verification_code_hash',
                'device_verification_expires_at',
                'device_verification_attempts',
                'device_verification_sent_at',
            ]);

            $trustedRequest = $this->makeRequest('province/dashboard', $cookie->getValue());
            $this->assertNull((new SessionTrackingFilter())->before($trustedRequest));
            $this->assertNull(session()->get('device_verification_required'));
            $this->assertNull((new DeviceVerificationFilter())->before($trustedRequest));

            // 3. The provinceadmin trusted-device cookie must NOT trust dioceseadmin.
            $dioceseUser = auth()->getProvider()->findById($dioceseUserId);
            $this->assertInstanceOf(User::class, $dioceseUser);
            $this->injectAuth($dioceseUser);
            session()->remove([
                'ekklesia_session_token',
                'device_verification_required',
                'device_verification_code_hash',
                'device_verification_expires_at',
                'device_verification_attempts',
                'device_verification_sent_at',
            ]);

            $crossRoleRequest = $this->makeRequest('chart-accounts', $cookie->getValue());
            $this->assertNull((new SessionTrackingFilter())->before($crossRoleRequest));
            $this->assertTrue((bool) session()->get('device_verification_required'));
            $crossRoleRedirect = (new DeviceVerificationFilter())->before($crossRoleRequest);
            $this->assertInstanceOf(RedirectResponse::class, $crossRoleRedirect);
            $this->assertStringContainsString('session/device-verify', $crossRoleRedirect->getHeaderLine('Location'));
        } finally {
            unset($_COOKIE[TrustedDeviceService::COOKIE_NAME]);
            Services::reset(true);
            if ($prevServer === null) {
                unset($_SERVER[$flagKey]);
            } else {
                $_SERVER[$flagKey] = $prevServer;
            }
            if ($prevEnv === null) {
                unset($_ENV[$flagKey]);
            } else {
                $_ENV[$flagKey] = $prevEnv;
            }
            if ($prevGet === false) {
                putenv($flagKey);
            } else {
                putenv($flagKey . '=' . $prevGet);
            }
        }
    }

    private function makeRequest(string $path, ?string $trustedCookie = null): IncomingRequest
    {
        if ($trustedCookie !== null) {
            $_COOKIE[TrustedDeviceService::COOKIE_NAME] = $trustedCookie;
        } else {
            unset($_COOKIE[TrustedDeviceService::COOKIE_NAME]);
        }
        service('superglobals')->setCookieArray($_COOKIE);

        $config = new \Config\App();
        $uri = new SiteURI($config, $path);
        $request = new IncomingRequest($config, $uri, 'php://input', new UserAgent());
        $request->setMethod('GET');
        Services::injectMock('request', $request);

        return $request;
    }

    private function injectFakeMailer(): void
    {
        $mock = new class (new \Config\Email()) extends \CodeIgniter\Email\Email {
            public function send($autoClear = true): bool
            {
                return false;
            }
        };

        Services::injectMock('email', $mock);
    }

    private function injectAuth(User $user): void
    {
        $auth = new class ($user) extends Auth {
            public function __construct(private User $testUser)
            {
                parent::__construct(config('Auth'));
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
                return (int) $this->testUser->id;
            }

            public function user(): ?User
            {
                return $this->testUser;
            }
        };

        Services::injectMock('auth', $auth);
    }

    private function newSeeder(): StagingSmokeFixtureSeeder
    {
        return new StagingSmokeFixtureSeeder(new Database(), $this->db);
    }

    private function enableFixtureEnvironment(): void
    {
        putenv('STAGING_FIXTURES_ENABLED=1');
        putenv('STAGING_SYSTEMADMIN_EMAIL=staging.systemadmin@example.invalid');
        putenv('STAGING_SYSTEMADMIN_PASSWORD=SysStaging-456789abcde');
        putenv('STAGING_PROVINCEADMIN_EMAIL=staging.provinceadmin@example.invalid');
        putenv('STAGING_PROVINCEADMIN_PASSWORD=ProvStaging-456789abcde');
        putenv('STAGING_DIOCESANADMIN_EMAIL=staging.dioceseadmin@example.invalid');
        putenv('STAGING_DIOCESANADMIN_PASSWORD=DioStaging-456789abcde');
        config('App')->baseURL = 'https://staging.ekklessia.online/';
    }

    private function seedPlaceholderDirectory(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('province')->insert([
            'province_number' => '1',
            'name' => 'Province I',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $provinceId = (int) $this->db->insertID();

        foreach (['Sample Diocese One', 'Sample Diocese Two'] as $name) {
            $this->db->table('diocese')->insert([
                'province_id' => $provinceId,
                'name' => $name,
                'alias_norm' => strtolower($name),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function runSeeder(): string
    {
        ob_start();
        try {
            $this->newSeeder()->run();
            return (string) ob_get_clean();
        } catch (\Throwable $exception) {
            ob_end_clean();
            throw $exception;
        }
    }

    /**
     * @param array<string, mixed> $where
     */
    private function countRows(string $table, array $where): int
    {
        $builder = $this->db->table($table);
        foreach ($where as $column => $value) {
            $builder->where($column, $value);
        }

        return (int) $builder->countAllResults();
    }

    private function userIdForGroup(string $group): int
    {
        return (int) $this->db->table('auth_groups_users')
            ->select('user_id')
            ->where('group', $group)
            ->get()
            ->getRow('user_id');
    }

    private function resetFixtureTables(): void
    {
        foreach ([
            'user_trusted_device',
            'user_session',
            'permission_role_sync_managed',
            'auth_permissions_users',
            'auth_groups_users',
            'auth_identities',
            'system_admin_primary',
            'province_admin_primary',
            'diocese_admin_primary',
            'user_person',
            'profile',
            'person',
            'leadership_position',
            'clergy_canonical_status',
            'diocese_setting',
            'deanery',
            'parish',
            'diocese',
            'province',
            'users',
        ] as $table) {
            CanonicalTestSchema::reset($this->db, $table);
        }
    }
}
