<?php

use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;

/**
 * @internal
 */
final class ProfileLocaleUpdateIntegrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    protected function setUp(): void
    {
        parent::setUp();
        helper('auth');
        Services::reset(true);
    }

    protected function tearDown(): void
    {
        Services::reset(true);
        parent::tearDown();
    }

    public function testProfileLocaleUpdateRenderingAndReturnContext(): void
    {
        $this->ensureCoreTablesExist();

        $provinceId = $this->insertProvince();
        $dioceseId = $this->insertDiocese($provinceId);
        $parishId = $this->insertParish($dioceseId);
        $userId = $this->insertUser();
        $profileId = $this->insertProfile($userId, $parishId, 'en');

        $fakeUser = new class($userId) extends User {
            public function __construct(private int $userId)
            {
                parent::__construct([
                    'id' => $userId,
                    'username' => 'locale.integration.user',
                    'email' => 'locale.integration@example.org',
                ]);
            }

            public function can(string ...$permissions): bool
            {
                return true;
            }

            public function inGroup(string ...$groups): bool
            {
                return in_array('member', $groups, true);
            }
        };

        $auth = new class(config('Auth'), $fakeUser, $userId) extends Auth {
            public function __construct($config, private User $fakeUser, private int $userId)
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
                return $this->userId;
            }

            public function user(): User
            {
                return $this->fakeUser;
            }
        };
        Services::injectMock('auth', $auth);

        $request = service('request');
        $request->setLocale('es');
        $request->setGlobal('get', ['return_to' => '/me']);
        $postData = [
            'first_name' => 'Locale',
            'last_name' => 'Integration',
            'locale' => 'fr',
            'return_to' => '/me',
        ];
        $request->setGlobal('post', $postData);

        $response = service('response');
        $logger = service('logger');

        $editController = new \MemberPortal\Controllers\Profile();
        $editController->initController($request, $response, $logger);
        $editHtml = (string) $editController->edit();
        $this->assertStringContainsString('name="return_to" value="' . esc('/me', 'attr') . '"', $editHtml);
        $this->assertStringNotContainsString('Edit My Profile', $editHtml);

        session()->setFlashdata('_ci_old_input', [
            'get' => [],
            'post' => ['return_to' => '/me'],
        ]);
        $request->setGlobal('get', []);
        $oldInputEditController = new \MemberPortal\Controllers\Profile();
        $oldInputEditController->initController($request, $response, $logger);
        $oldInputEditHtml = (string) $oldInputEditController->edit();
        $this->assertStringContainsString(
            'name="return_to" value="' . esc('/me', 'attr') . '"',
            $oldInputEditHtml,
            'Validation-failure old input should preserve the edit return context.'
        );
        session()->remove('_ci_old_input');

        $controller = new \MemberPortal\Controllers\Profile();
        $controller->initController($request, $response, $logger);
        $result = $controller->update();

        $this->assertInstanceOf(\CodeIgniter\HTTP\RedirectResponse::class, $result);
        $this->assertMatchesRegularExpression('#/me/?$#', $result->getHeaderLine('Location'));

        $profile = $this->db->table($this->resolveTableName('profile'))->where('id', $profileId)->get()->getRowArray();
        $this->assertSame('fr', (string) ($profile['locale'] ?? ''), 'Profile locale was not updated to French.');

        $nextRequest = service('request');
        $nextRequest->setLocale('es');
        $nextResponse = service('response');

        $nextController = new \MemberPortal\Controllers\Profile();
        $nextController->initController($nextRequest, $nextResponse, $logger);
        $html = (string) $nextController->index();

        $this->assertStringContainsString('Profil et paramètres', $html);
        $this->assertStringNotContainsString('Perfil y configuración', $html);

        $postData['return_to'] = 'https://evil.example/me';
        $nextRequest->setGlobal('post', $postData);
        $fallbackController = new \MemberPortal\Controllers\Profile();
        $fallbackController->initController($nextRequest, $nextResponse, $logger);
        $fallbackResult = $fallbackController->update();

        $this->assertInstanceOf(\CodeIgniter\HTTP\RedirectResponse::class, $fallbackResult);
        $this->assertMatchesRegularExpression('#/profile/?$#', $fallbackResult->getHeaderLine('Location'));
        $this->assertStringNotContainsString('evil.example', $fallbackResult->getHeaderLine('Location'));
    }

    public function testProfileUpdateIgnoresPostedBaptismDateAndIndexReadsCanonicalSacramentRecord(): void
    {
        $this->ensureCoreTablesExist();
        $this->ensureBaptismRecordTablesExist();

        $provinceId = $this->insertProvince();
        $dioceseId = $this->insertDiocese($provinceId);
        $parishId = $this->insertParish($dioceseId);
        $userId = $this->insertUser();

        $personTable = $this->resolveTableName('person');
        $this->db->table($personTable)->insert([
            'first_name' => 'Canonical',
            'last_name' => 'Member',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $personId = (int) $this->db->insertID();

        $profileId = $this->insertProfile($userId, $parishId, 'en');
        $profileTable = $this->resolveTableName('profile');
        $this->ensureColumnExists($profileTable, 'person_id', 'INTEGER NULL');
        $this->db->table($profileTable)->where('id', $profileId)->update([
            'person_id' => $personId,
            'baptism_date' => '1995-04-10',
        ]);

        $fakeUser = new class($userId) extends User {
            public function __construct(private int $userId)
            {
                parent::__construct([
                    'id' => $userId,
                    'username' => 'baptism.readonly.user',
                    'email' => 'baptism.readonly@example.org',
                ]);
            }

            public function can(string ...$permissions): bool
            {
                return true;
            }

            public function inGroup(string ...$groups): bool
            {
                return in_array('member', $groups, true);
            }
        };

        $auth = new class(config('Auth'), $fakeUser, $userId) extends Auth {
            public function __construct($config, private User $fakeUser, private int $userId)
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
                return $this->userId;
            }

            public function user(): User
            {
                return $this->fakeUser;
            }
        };
        Services::injectMock('auth', $auth);

        $request = service('request');
        $response = service('response');
        $logger = service('logger');

        // 1. Valid-looking posted baptism_date must be ignored.
        $request->setGlobal('post', [
            'first_name' => 'Updated',
            'last_name' => 'Member',
            'baptism_date' => '2020-01-01',
            'locale' => 'en',
        ]);
        $controller = new \MemberPortal\Controllers\Profile();
        $controller->initController($request, $response, $logger);
        $result = $controller->update();

        $this->assertInstanceOf(\CodeIgniter\HTTP\RedirectResponse::class, $result);
        $updated = $this->db->table($profileTable)->where('id', $profileId)->get()->getRowArray();
        $this->assertSame('Updated', (string) ($updated['first_name'] ?? ''));
        $this->assertSame('1995-04-10', (string) ($updated['baptism_date'] ?? ''));

        // 2. Invalid posted baptism_date must not fail validation and must leave DB untouched.
        $request->setGlobal('post', [
            'first_name' => 'StillUpdated',
            'last_name' => 'Member',
            'baptism_date' => 'not-a-date',
            'locale' => 'en',
        ]);
        $invalidController = new \MemberPortal\Controllers\Profile();
        $invalidController->initController($request, $response, $logger);
        $invalidResult = $invalidController->update();

        $this->assertInstanceOf(\CodeIgniter\HTTP\RedirectResponse::class, $invalidResult);
        $afterInvalid = $this->db->table($profileTable)->where('id', $profileId)->get()->getRowArray();
        $this->assertSame('StillUpdated', (string) ($afterInvalid['first_name'] ?? ''));
        $this->assertSame('1995-04-10', (string) ($afterInvalid['baptism_date'] ?? ''));

        // 3. Undated canonical sacramental_record drives the overview indicator and 6-item checklist.
        $this->db->table($this->resolveTableName('sacramental_record'))->insert([
            'parish_id' => $parishId,
            'person_id' => $personId,
            'sacrament_type' => 'Baptism',
            'sacrament_date' => null,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $indexController = new \MemberPortal\Controllers\Profile();
        $indexController->initController($request, $response, $logger);
        $html = (string) $indexController->index();

        $this->assertSame(6, substr_count($html, 'profile-checklist-item'));
        $this->assertStringContainsString(esc(lang('Profile.baptismRecordedByParish')), $html);
    }

    public function testProfileUpdateRejectsOversizedProfilePictureBeforeMutation(): void
    {
        $this->ensureCoreTablesExist();

        $provinceId = $this->insertProvince();
        $dioceseId = $this->insertDiocese($provinceId);
        $parishId = $this->insertParish($dioceseId);
        $userId = $this->insertUser();
        $profileId = $this->insertProfile($userId, $parishId, 'en');
        $profileTable = $this->resolveTableName('profile');

        $fakeUser = new class($userId) extends User {
            public function __construct(private int $userId)
            {
                parent::__construct([
                    'id' => $userId,
                    'username' => 'picture.validation.user',
                    'email' => 'picture.validation@example.org',
                ]);
            }

            public function can(string ...$permissions): bool
            {
                return true;
            }

            public function inGroup(string ...$groups): bool
            {
                return in_array('member', $groups, true);
            }
        };

        $auth = new class(config('Auth'), $fakeUser, $userId) extends Auth {
            public function __construct($config, private User $fakeUser, private int $userId)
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
                return $this->userId;
            }

            public function user(): User
            {
                return $this->fakeUser;
            }
        };
        Services::injectMock('auth', $auth);

        $request = service('request');
        $originalServer = service('superglobals')->getServerArray();
        $fixturePath = WRITEPATH . 'profile_picture_oversize_test.jpg';

        try {
            file_put_contents($fixturePath, 'not needed for an ini-size failure');

            service('superglobals')->setFilesArray([
                'profile_picture' => [
                    'name' => 'phone-photo.jpg',
                    'type' => 'image/jpeg',
                    'tmp_name' => $fixturePath,
                    'error' => UPLOAD_ERR_INI_SIZE,
                    'size' => 3 * 1024 * 1024,
                ],
            ]);

            $request->setGlobal('post', [
                'first_name' => 'ShouldNotPersist',
                'last_name' => 'Integration',
                'locale' => 'en',
            ]);

            $controller = new \MemberPortal\Controllers\Profile();
            $controller->initController($request, service('response'), service('logger'));
            $result = $controller->update();

            $this->assertInstanceOf(\CodeIgniter\HTTP\RedirectResponse::class, $result);
            $errors = (array) session()->getFlashdata('errors');
            $this->assertSame('The file must be 2 MB or smaller.', $errors['profile_picture'] ?? null);

            $profile = $this->db->table($profileTable)->where('id', $profileId)->get()->getRowArray();
            $this->assertSame('Locale', (string) ($profile['first_name'] ?? ''));
            $this->assertNull($profile['profile_picture'] ?? null);

            service('superglobals')->setFilesArray([]);
            $server = $originalServer;
            $server['CONTENT_LENGTH'] = (1024 * 1024 * 1024);
            $request->setGlobal('server', $server);

            $postMaxController = new \MemberPortal\Controllers\Profile();
            $postMaxController->initController($request, service('response'), service('logger'));
            $postMaxResult = $postMaxController->update();

            $this->assertInstanceOf(\CodeIgniter\HTTP\RedirectResponse::class, $postMaxResult);
            $postMaxErrors = (array) session()->getFlashdata('errors');
            $this->assertSame(lang('Upload.postTooLarge'), $postMaxErrors['profile_picture'] ?? null);

            $afterPostMax = $this->db->table($profileTable)->where('id', $profileId)->get()->getRowArray();
            $this->assertSame('Locale', (string) ($afterPostMax['first_name'] ?? ''));
        } finally {
            service('superglobals')->setFilesArray([]);
            $request->setGlobal('server', $originalServer);
            if (is_file($fixturePath)) {
                unlink($fixturePath);
            }
        }
    }

    private function ensureBaptismRecordTablesExist(): void
    {
        $personTable = $this->createTableName('person');
        if (!$this->tableExists('person')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $personTable . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                first_name TEXT NULL,
                last_name TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }

        $sacramentTable = $this->createTableName('sacramental_record');
        if (!$this->tableExists('sacramental_record')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $sacramentTable . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                parish_id INTEGER NOT NULL,
                person_id INTEGER NOT NULL,
                sacrament_type TEXT NOT NULL,
                sacrament_date TEXT NULL,
                register_ref TEXT NULL,
                certificate_number TEXT NULL,
                officiant_person_id INTEGER NULL,
                location_notes TEXT NULL,
                notes TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )');
        }
    }

    private function ensureCoreTablesExist(): void
    {
        $usersTable = $this->createTableName('users');
        if (!$this->tableExists('users')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $usersTable . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NULL,
                email TEXT NULL,
                active INTEGER DEFAULT 1,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }

        $this->ensureColumnExists($this->resolveTableName('users'), 'email', 'TEXT NULL');

        $parishesTable = $this->createTableName('parishes');
        if (!$this->tableExists('parishes')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $parishesTable . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                diocese_id INTEGER NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }

        $this->ensureColumnExists($this->resolveTableName('parishes'), 'diocese_id', 'INTEGER NULL');

        $provincesTable = $this->createTableName('provinces');
        if (!$this->tableExists('provinces')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $provincesTable . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                province_number TEXT NULL,
                sort_order INTEGER NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )');
        }

        $provinceTable = $this->createTableName('province');
        if (!$this->tableExists('province')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $provinceTable . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                province_number TEXT NULL,
                sort_order INTEGER NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )');
        }

        $this->ensureColumnExists($this->resolveTableName('province'), 'province_number', 'TEXT NULL');
        $this->ensureColumnExists($this->resolveTableName('province'), 'sort_order', 'INTEGER NULL');

        $diocesesTable = $this->createTableName('dioceses');
        if (!$this->tableExists('dioceses')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $diocesesTable . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                province_id INTEGER NULL,
                name TEXT NOT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )');
        }

        $dioceseTable = $this->createTableName('diocese');
        if (!$this->tableExists('diocese')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $dioceseTable . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                province_id INTEGER NULL,
                name TEXT NOT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )');
        }

        $this->ensureColumnExists($this->resolveTableName('dioceses'), 'province_id', 'INTEGER NULL');
        $this->ensureColumnExists($this->createTableName('dioceses'), 'province_id', 'INTEGER NULL');
        $this->ensureColumnExists($this->resolveTableName('diocese'), 'province_id', 'INTEGER NULL');
        $this->ensureColumnExists($this->createTableName('diocese'), 'province_id', 'INTEGER NULL');

        $profilesTable = $this->createTableName('profile');
        if (!$this->tableExists('profile')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $profilesTable . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                parish_id INTEGER NULL,
                first_name TEXT NULL,
                middle_name TEXT NULL,
                last_name TEXT NULL,
                phone TEXT NULL,
                phone_hash TEXT NULL,
                address TEXT NULL,
                city TEXT NULL,
                state TEXT NULL,
                zip TEXT NULL,
                country TEXT NULL,
                birth_date TEXT NULL,
                baptism_date TEXT NULL,
                spiritual_gifts TEXT NULL,
                locale TEXT NULL,
                profile_picture TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }

        $resolvedProfiles = $this->resolveTableName('profile');
        $this->ensureColumnExists($resolvedProfiles, 'first_name', 'TEXT NULL');
        $this->ensureColumnExists($resolvedProfiles, 'middle_name', 'TEXT NULL');
        $this->ensureColumnExists($resolvedProfiles, 'last_name', 'TEXT NULL');
        $this->ensureColumnExists($resolvedProfiles, 'phone', 'TEXT NULL');
        $this->ensureColumnExists($resolvedProfiles, 'phone_hash', 'TEXT NULL');
        $this->ensureColumnExists($resolvedProfiles, 'address', 'TEXT NULL');
        $this->ensureColumnExists($resolvedProfiles, 'city', 'TEXT NULL');
        $this->ensureColumnExists($resolvedProfiles, 'state', 'TEXT NULL');
        $this->ensureColumnExists($resolvedProfiles, 'zip', 'TEXT NULL');
        $this->ensureColumnExists($resolvedProfiles, 'country', 'TEXT NULL');
        $this->ensureColumnExists($resolvedProfiles, 'birth_date', 'TEXT NULL');
        $this->ensureColumnExists($resolvedProfiles, 'baptism_date', 'TEXT NULL');
        $this->ensureColumnExists($resolvedProfiles, 'spiritual_gifts', 'TEXT NULL');
        $this->ensureColumnExists($resolvedProfiles, 'locale', 'TEXT NULL');
        $this->ensureColumnExists($resolvedProfiles, 'profile_picture', 'TEXT NULL');
        $this->ensureColumnExists($resolvedProfiles, 'parish_id', 'INTEGER NULL');
        $this->ensureColumnExists($resolvedProfiles, 'province_id', 'INTEGER NULL');
        $this->ensureColumnExists($resolvedProfiles, 'diocese_id', 'INTEGER NULL');
        $prefixedProfiles = $this->createTableName('profile');
        $this->ensureColumnExists($prefixedProfiles, 'first_name', 'TEXT NULL');
        $this->ensureColumnExists($prefixedProfiles, 'middle_name', 'TEXT NULL');
        $this->ensureColumnExists($prefixedProfiles, 'last_name', 'TEXT NULL');
        $this->ensureColumnExists($prefixedProfiles, 'phone', 'TEXT NULL');
        $this->ensureColumnExists($prefixedProfiles, 'phone_hash', 'TEXT NULL');
        $this->ensureColumnExists($prefixedProfiles, 'address', 'TEXT NULL');
        $this->ensureColumnExists($prefixedProfiles, 'city', 'TEXT NULL');
        $this->ensureColumnExists($prefixedProfiles, 'state', 'TEXT NULL');
        $this->ensureColumnExists($prefixedProfiles, 'zip', 'TEXT NULL');
        $this->ensureColumnExists($prefixedProfiles, 'country', 'TEXT NULL');
        $this->ensureColumnExists($prefixedProfiles, 'birth_date', 'TEXT NULL');
        $this->ensureColumnExists($prefixedProfiles, 'baptism_date', 'TEXT NULL');
        $this->ensureColumnExists($prefixedProfiles, 'spiritual_gifts', 'TEXT NULL');
        $this->ensureColumnExists($prefixedProfiles, 'profile_picture', 'TEXT NULL');
        $this->ensureColumnExists($prefixedProfiles, 'province_id', 'INTEGER NULL');
        $this->ensureColumnExists($prefixedProfiles, 'diocese_id', 'INTEGER NULL');
        $this->ensureColumnExists($prefixedProfiles, 'parish_id', 'INTEGER NULL');
        $this->ensureColumnExists($prefixedProfiles, 'locale', 'TEXT NULL');
    }

    private function tableExists(string $table): bool
    {
        return $this->db->tableExists($table) || $this->db->tableExists($this->db->getPrefix() . $table);
    }

    private function insertProvince(): int
    {
        $this->db->table($this->resolveTableName('provinces'))->insert([
            'name' => 'Integration Province',
            'province_number' => 'P1',
            'sort_order' => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertDiocese(int $provinceId): int
    {
        $this->db->table($this->resolveTableName('dioceses'))->insert([
            'province_id' => $provinceId,
            'name' => 'Integration Diocese',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertParish(int $dioceseId): int
    {
        $this->db->table($this->resolveTableName('parishes'))->insert([
            'name' => 'Locale Integration Parish',
            'diocese_id' => $dioceseId,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertUser(): int
    {
        $this->db->table($this->resolveTableName('users'))->insert([
            'username' => 'locale.integration.user',
            'active' => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertProfile(int $userId, int $parishId, string $locale): int
    {
        $profileTable = $this->resolveTableName('profile');
        $this->db->resetDataCache();
        $columns = array_map('strtolower', $this->db->getFieldNames($profileTable) ?: []);

        $payload = [
            'user_id' => $userId,
            'first_name' => 'Locale',
            'last_name' => 'Integration',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if (in_array('locale', $columns, true)) {
            $payload['locale'] = $locale;
        }
        if (in_array('parish_id', $columns, true)) {
            $payload['parish_id'] = $parishId;
        }

        if (in_array('parish_id', $columns, true)) {
            $payload['parish_id'] = $parishId;
        }

        $this->db->table($profileTable)->insert($payload);

        return (int) $this->db->insertID();
    }

    private function resolveTableName(string $base): string
    {
        $prefixed = $this->createTableName($base);
        if ($this->db->getPrefix() !== '') {
            return $prefixed;
        }

        return $base;
    }

    private function createTableName(string $base): string
    {
        return $this->db->getPrefix() . $base;
    }

    private function ensureColumnExists(string $table, string $column, string $definition): void
    {
        $hasColumn = false;
        try {
            $columns = $this->db->getFieldNames($table);
            $hasColumn = in_array($column, $columns, true);
        } catch (\Throwable $e) {
            // Fall through and attempt ALTER defensively.
        }

        if ($hasColumn) {
            return;
        }

        try {
            $this->db->query('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $definition);
            $this->db->resetDataCache();
        } catch (\Throwable $e) {
            // Ignore if the current DB driver cannot alter this table in test mode.
        }
    }
}
