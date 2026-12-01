<?php

use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\IsolatedMonitoringLogs;

/**
 * @internal
 */
final class RegisterParishHardStopIntegrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use IsolatedMonitoringLogs;

    protected $migrate = true;
    protected $refresh = true;

    private array $originalEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        helper('auth');
        $this->setEnvValue('monitoring.enabled', 'true');
        $this->setEnvValue('monitoring.fileLogEnabled', 'true');
        $this->setEnvValue('security.registerParishSearchRateLimitPerWindow', '60');
        $this->setEnvValue('security.registerParishSearchRateLimitWindowSeconds', '60');
        Services::reset(true);
        Services::injectMock('monitoring', $this->isolatedMonitoringService());
        Services::cache()->clean();
        $this->ensureUsersTable();
        $this->ensureParishesTable();
        $this->ensureSettingsTable();
    }

    protected function tearDown(): void
    {
        Services::cache()->clean();
        $this->cleanupMonitoringLog();
        $this->restoreEnv();
        Services::reset(true);
        parent::tearDown();
    }

    public function testRegisterRejectsWhenParishIsMissingAndDoesNotCreateUser(): void
    {
        $before = $this->db->table($this->resolveTableName('users'))->countAllResults();

        $request = service('request');
        $request->setMethod('post');
        $postData = [
            'email' => 'missing.parish@example.org',
            'password' => 'Passw0rd!234',
            'password_confirm' => 'Passw0rd!234',
        ];
        $request->setGlobal('post', $postData);
        $request->setGlobal('request', $postData);

        $controller = new \App\Controllers\Auth\RegisterController();
        $controller->initController($request, service('response'), service('logger'));
        $result = $controller->registerAction();

        $after = $this->db->table($this->resolveTableName('users'))->countAllResults();

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertSame($before, $after);
    }

    public function testRegisterRejectsWhenParishIsInvalidAndDoesNotCreateUser(): void
    {
        $before = $this->db->table($this->resolveTableName('users'))->countAllResults();

        $request = service('request');
        $request->setMethod('post');
        $postData = [
            'email' => 'invalid.parish@example.org',
            'password' => 'Passw0rd!234',
            'password_confirm' => 'Passw0rd!234',
            'parish_id' => 999999,
        ];
        $request->setGlobal('post', $postData);
        $request->setGlobal('request', $postData);

        $controller = new \App\Controllers\Auth\RegisterController();
        $controller->initController($request, service('response'), service('logger'));
        $result = $controller->registerAction();

        $after = $this->db->table($this->resolveTableName('users'))->countAllResults();

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertSame($before, $after);
    }

    public function testRegisterProceedsWhenParishIsValidAndCreatesUser(): void
    {
        $this->ensureHierarchyTables();

        $this->db->table('parish')->where('id', 42)->delete();
        $this->db->table('diocese')->where('id', 10)->delete();
        $this->db->table('province')->where('id', 1)->delete();

        $this->db->table('province')->insert([
            'id'         => 1,
            'name'       => 'Valid Province',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('diocese')->insert([
            'id'          => 10,
            'province_id' => 1,
            'name'        => 'Valid Diocese',
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('parish')->insert([
            'id'         => 42,
            'diocese_id' => 10,
            'name'       => 'Valid Test Parish',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $before = $this->db->table($this->resolveTableName('users'))->countAllResults();

        $request = service('request');
        $request->setMethod('post');
        $postData = [
            'username'          => 'valid.parish',
            'email'             => 'valid.parish@example.org',
            'password'          => 'T7vL!pQz9$rWk2mX',
            'password_confirm'  => 'T7vL!pQz9$rWk2mX',
            'parish_id'         => 42,
        ];
        $request->setGlobal('post', $postData);
        $request->setGlobal('request', $postData);

        $controller = new \App\Controllers\Auth\RegisterController();
        $controller->initController($request, service('response'), service('logger'));
        $result = $controller->registerAction();

        $after = $this->db->table($this->resolveTableName('users'))->countAllResults();

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertSame($before + 1, $after);
    }

    public function testRegisterRejectsWhenParishLacksHierarchyAndDoesNotCreateUser(): void
    {
        $this->ensureHierarchyTables();

        $this->db->table('parish')->insert([
            'id'         => 99,
            'diocese_id' => null,
            'name'       => 'Orphan Parish',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $before = $this->db->table($this->resolveTableName('users'))->countAllResults();

        $request = service('request');
        $request->setMethod('post');
        $postData = [
            'username'         => 'orphan.parish',
            'email'            => 'orphan.parish@example.org',
            'password'         => 'T7vL!pQz9$rWk2mX',
            'password_confirm' => 'T7vL!pQz9$rWk2mX',
            'parish_id'        => 99,
        ];
        $request->setGlobal('post', $postData);
        $request->setGlobal('request', $postData);

        $controller = new \App\Controllers\Auth\RegisterController();
        $controller->initController($request, service('response'), service('logger'));
        $result = $controller->registerAction();

        $after = $this->db->table($this->resolveTableName('users'))->countAllResults();

        $this->assertInstanceOf(RedirectResponse::class, $result);
        $this->assertSame($before, $after);
    }

    public function testRegisterViewListsOnlyHierarchyValidParishes(): void
    {
        $this->ensureHierarchyTables();

        $this->db->table('parish')->whereIn('id', [101, 102, 103])->delete();
        $this->db->table('diocese')->whereIn('id', [11, 12])->delete();
        $this->db->table('province')->whereIn('id', [2, 9999])->delete();

        $this->db->table('province')->insert([
            'id'         => 2,
            'name'       => 'Lookup Province',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('diocese')->insert([
            'id'          => 11,
            'province_id' => 2,
            'name'        => 'Lookup Diocese',
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('diocese')->insert([
            'id'          => 12,
            'province_id' => 9999,
            'name'        => 'Orphaned Province Diocese',
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('parish')->insert([
            'id'          => 101,
            'diocese_id'  => 11,
            'name'        => 'Valid Lookup Parish',
            'parish_ueid' => 'VALID-101',
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('parish')->insert([
            'id'          => 102,
            'diocese_id'  => null,
            'name'        => 'Unlinked Lookup Parish',
            'parish_ueid' => 'ORPHAN-102',
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('parish')->insert([
            'id'          => 103,
            'diocese_id'  => 12,
            'name'        => 'Orphaned Diocese Parish',
            'parish_ueid' => 'ORPHAN-PROV-103',
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);

        $routes = Services::routes();
        $routes->get('register', 'App\Controllers\Auth\RegisterController::registerView', ['as' => 'register']);
        $routes->get('login', 'CodeIgniter\Shield\Controllers\LoginController::loginView', ['as' => 'login']);

        $controller = new \App\Controllers\Auth\RegisterController();
        $controller->initController(service('request'), service('response'), service('logger'));
        $html = $controller->registerView();

        $this->assertIsString($html);
        $this->assertStringContainsString('Valid Lookup Parish', $html);
        $this->assertStringNotContainsString('Unlinked Lookup Parish', $html);
        $this->assertStringNotContainsString('Orphaned Diocese Parish', $html);
    }

    public function testRegisterRejectsSoftDeletedAndInactiveParishes(): void
    {
        $this->ensureHierarchyTables();

        $this->db->table('parish')->whereIn('id', [201, 202, 203])->delete();
        $this->db->table('diocese')->where('id', 21)->delete();
        $this->db->table('province')->where('id', 3)->delete();

        $this->db->table('province')->insert([
            'id'         => 3,
            'name'       => 'Active Check Province',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('diocese')->insert([
            'id'          => 21,
            'province_id' => 3,
            'name'        => 'Active Check Diocese',
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('parish')->insert([
            'id'         => 201,
            'diocese_id' => 21,
            'name'       => 'Active Open Parish',
            'is_active'  => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('parish')->insert([
            'id'         => 202,
            'diocese_id' => 21,
            'name'       => 'Closed Inactive Parish',
            'is_active'  => 0,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('parish')->insert([
            'id'         => 203,
            'diocese_id' => 21,
            'name'       => 'Soft Deleted Parish',
            'is_active'  => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
            'deleted_at' => date('Y-m-d H:i:s'),
        ]);

        $before = $this->db->table($this->resolveTableName('users'))->countAllResults();

        foreach ([202, 203] as $blockedId) {
            $request = service('request');
            $request->setMethod('post');
            $postData = [
                'username'         => 'blocked.' . $blockedId,
                'email'            => 'blocked.' . $blockedId . '@example.org',
                'password'         => 'T7vL!pQz9$rWk2mX',
                'password_confirm' => 'T7vL!pQz9$rWk2mX',
                'parish_id'        => $blockedId,
            ];
            $request->setGlobal('post', $postData);
            $request->setGlobal('request', $postData);

            $controller = new \App\Controllers\Auth\RegisterController();
            $controller->initController($request, service('response'), service('logger'));
            $result = $controller->registerAction();

            $this->assertInstanceOf(RedirectResponse::class, $result);
        }

        $after = $this->db->table($this->resolveTableName('users'))->countAllResults();
        $this->assertSame($before, $after);

        $routes = Services::routes();
        $routes->get('register', 'App\Controllers\Auth\RegisterController::registerView', ['as' => 'register']);
        $routes->get('register/parishes', 'App\Controllers\Auth\RegisterController::searchParishes', ['as' => 'register-parishes']);
        $routes->get('login', 'CodeIgniter\Shield\Controllers\LoginController::loginView', ['as' => 'login']);

        $viewController = new \App\Controllers\Auth\RegisterController();
        $viewController->initController(service('request'), service('response'), service('logger'));
        $html = $viewController->registerView();

        $this->assertIsString($html);
        $this->assertStringContainsString('Active Open Parish', $html);
        $this->assertStringNotContainsString('Closed Inactive Parish', $html);
        $this->assertStringNotContainsString('Soft Deleted Parish', $html);

        $searchRequest = service('request');
        $searchRequest->setMethod('get');
        $searchRequest->setGlobal('get', ['q' => 'Parish']);
        $searchController = new \App\Controllers\Auth\RegisterController();
        $searchController->initController($searchRequest, service('response'), service('logger'));
        $response = $searchController->searchParishes();
        $payload = json_decode((string) $response->getBody(), true);

        $names = array_column($payload['parishes'] ?? [], 'name');
        $this->assertContains('Active Open Parish', $names);
        $this->assertNotContains('Closed Inactive Parish', $names);
        $this->assertNotContains('Soft Deleted Parish', $names);
    }

    public function testSearchParishesDisambiguatesByCityStateAndSupportsPunctuationAccentAndUeid(): void
    {
        $this->ensureHierarchyTables();

        $this->db->table('parish')->whereIn('id', [301, 302, 303, 304])->delete();
        $this->db->table('diocese')->whereIn('id', [31, 32])->delete();
        $this->db->table('province')->where('id', 4)->delete();

        $this->db->table('province')->insert([
            'id'         => 4,
            'name'       => 'Province I',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('diocese')->insertBatch([
            [
                'id'          => 31,
                'province_id' => 4,
                'name'        => 'Massachusetts',
                'created_at'  => date('Y-m-d H:i:s'),
                'updated_at'  => date('Y-m-d H:i:s'),
            ],
            [
                'id'          => 32,
                'province_id' => 4,
                'name'        => 'Dominican Republic',
                'created_at'  => date('Y-m-d H:i:s'),
                'updated_at'  => date('Y-m-d H:i:s'),
            ],
        ]);
        $this->db->table('parish')->insertBatch([
            [
                'id'           => 301,
                'diocese_id'   => 31,
                'name'         => 'St Johns Episcopal Church',
                'parish_ueid'  => '4004-4174',
                'street'       => '260 Gorham St',
                'city'         => 'Lowell',
                'state'        => 'Massachusetts',
                'county'       => 'Middlesex',
                'zip'          => '01852',
                'tax_id'       => '04-1234567',
                'email'        => 'secret@lowell.example.org',
                'phone'        => '555-0101',
                'public_token' => str_repeat('a', 32),
                'is_active'    => 1,
                'created_at'   => date('Y-m-d H:i:s'),
                'updated_at'   => date('Y-m-d H:i:s'),
            ],
            [
                'id'           => 302,
                'diocese_id'   => 31,
                'name'         => 'St Johns Episcopal Church',
                'parish_ueid'  => '7808-7863',
                'street'       => '159 Main St',
                'city'         => 'Sandwich',
                'state'        => 'Massachusetts',
                'county'       => 'Barnstable',
                'zip'          => '02563',
                'tax_id'       => null,
                'email'        => null,
                'phone'        => null,
                'public_token' => null,
                'is_active'    => 1,
                'created_at'   => date('Y-m-d H:i:s'),
                'updated_at'   => date('Y-m-d H:i:s'),
            ],
            [
                'id'           => 303,
                'diocese_id'   => 32,
                'name'         => 'Iglesia Episcopal La Transfiguración',
                'parish_ueid'  => '9911-2200',
                'street'       => null,
                'city'         => 'Baní',
                'state'        => '',
                'county'       => 'Peravia',
                'zip'          => null,
                'tax_id'       => null,
                'email'        => null,
                'phone'        => null,
                'public_token' => null,
                'is_active'    => 1,
                'created_at'   => date('Y-m-d H:i:s'),
                'updated_at'   => date('Y-m-d H:i:s'),
            ],
            [
                'id'           => 304,
                'diocese_id'   => 31,
                'name'         => 'St Johns Closed Mission',
                'parish_ueid'  => '1111-2222',
                'street'       => null,
                'city'         => 'Lowell',
                'state'        => 'Massachusetts',
                'county'       => null,
                'zip'          => null,
                'tax_id'       => null,
                'email'        => null,
                'phone'        => null,
                'public_token' => null,
                'is_active'    => 0,
                'created_at'   => date('Y-m-d H:i:s'),
                'updated_at'   => date('Y-m-d H:i:s'),
            ],
        ]);

        // 1. Punctuation-insensitive + city disambiguation ("St. John's, Lowell")
        $req1 = service('request');
        $req1->setMethod('get');
        $req1->setGlobal('get', ['q' => "St. John's, Lowell"]);
        $ctrl1 = new \App\Controllers\Auth\RegisterController();
        $ctrl1->initController($req1, service('response'), service('logger'));
        $res1 = $ctrl1->searchParishes();
        $this->assertSame(200, $res1->getStatusCode());
        $body1 = json_decode((string) $res1->getBody(), true);
        $this->assertTrue($body1['success']);
        $this->assertSame('success', $body1['status']);
        $this->assertSame(200, $body1['meta']['http_status']);
        $this->assertCount(1, $body1['parishes']);
        $this->assertSame(301, $body1['parishes'][0]['id']);
        $this->assertSame('Lowell, Massachusetts', $body1['parishes'][0]['location']);
        $this->assertArrayNotHasKey('tax_id', $body1['parishes'][0]);
        $this->assertArrayNotHasKey('public_token', $body1['parishes'][0]);
        $this->assertArrayNotHasKey('email', $body1['parishes'][0]);
        $this->assertArrayNotHasKey('phone', $body1['parishes'][0]);

        // 2. Accent-insensitive search
        $req2 = service('request');
        $req2->setMethod('get');
        $req2->setGlobal('get', ['q' => 'transfiguracion bani']);
        $ctrl2 = new \App\Controllers\Auth\RegisterController();
        $ctrl2->initController($req2, service('response'), service('logger'));
        $body2 = json_decode((string) $ctrl2->searchParishes()->getBody(), true);
        $this->assertCount(1, $body2['parishes']);
        $this->assertSame(303, $body2['parishes'][0]['id']);
        $this->assertSame('Baní, Peravia', $body2['parishes'][0]['location']);

        // 3. Hyphenless UEID search
        $req3 = service('request');
        $req3->setMethod('get');
        $req3->setGlobal('get', ['q' => '78087863']);
        $ctrl3 = new \App\Controllers\Auth\RegisterController();
        $ctrl3->initController($req3, service('response'), service('logger'));
        $body3 = json_decode((string) $ctrl3->searchParishes()->getBody(), true);
        $this->assertCount(1, $body3['parishes']);
        $this->assertSame(302, $body3['parishes'][0]['id']);

        $reqTwoDigit = service('request');
        $reqTwoDigit->setMethod('get');
        $reqTwoDigit->setGlobal('get', ['q' => '78']);
        $ctrlTwoDigit = new \App\Controllers\Auth\RegisterController();
        $ctrlTwoDigit->initController($reqTwoDigit, service('response'), service('logger'));
        $bodyTwoDigit = json_decode((string) $ctrlTwoDigit->searchParishes()->getBody(), true);
        $this->assertSame([], $bodyTwoDigit['parishes']);
        $this->assertSame(0, $bodyTwoDigit['total_matches']);

        $reqThreeDigit = service('request');
        $reqThreeDigit->setMethod('get');
        $reqThreeDigit->setGlobal('get', ['q' => '780']);
        $ctrlThreeDigit = new \App\Controllers\Auth\RegisterController();
        $ctrlThreeDigit->initController($reqThreeDigit, service('response'), service('logger'));
        $bodyThreeDigit = json_decode((string) $ctrlThreeDigit->searchParishes()->getBody(), true);
        $this->assertContains(302, array_column($bodyThreeDigit['parishes'], 'id'));

        $reqDioceseTwoDigit = service('request');
        $reqDioceseTwoDigit->setMethod('get');
        $reqDioceseTwoDigit->setGlobal('get', ['q' => '78', 'diocese_id' => '31']);
        $ctrlDioceseTwoDigit = new \App\Controllers\Auth\RegisterController();
        $ctrlDioceseTwoDigit->initController($reqDioceseTwoDigit, service('response'), service('logger'));
        $bodyDioceseTwoDigit = json_decode((string) $ctrlDioceseTwoDigit->searchParishes()->getBody(), true);
        $this->assertContains(302, array_column($bodyDioceseTwoDigit['parishes'], 'id'));

        // 4. Diocese filter with empty query
        $req4 = service('request');
        $req4->setMethod('get');
        $req4->setGlobal('get', ['q' => '', 'diocese_id' => '32']);
        $ctrl4 = new \App\Controllers\Auth\RegisterController();
        $ctrl4->initController($req4, service('response'), service('logger'));
        $body4 = json_decode((string) $ctrl4->searchParishes()->getBody(), true);
        $this->assertCount(1, $body4['parishes']);
        $this->assertSame(303, $body4['parishes'][0]['id']);
    }

    public function testRegisterViewDoesNotInlineAllParishesWhenDirectoryExceedsThreshold(): void
    {
        $this->ensureHierarchyTables();

        $bulkParishIds = array_map(static fn(int $i): int => 9400 + $i, range(1, 30));
        $this->db->table('parish')->whereIn('id', $bulkParishIds)->delete();
        $this->db->table('diocese')->where('id', 9041)->delete();
        $this->db->table('province')->where('id', 9005)->delete();

        $this->db->table('province')->insert([
            'id'         => 9005,
            'name'       => 'Bulk Province',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('diocese')->insert([
            'id'          => 9041,
            'province_id' => 9005,
            'name'        => 'Bulk Diocese',
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);

        $batch = [];
        for ($i = 1; $i <= 30; $i++) {
            $batch[] = [
                'id'          => 9400 + $i,
                'diocese_id'  => 9041,
                'name'        => 'Bulk Parish ' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'parish_ueid' => sprintf('4%03d-0001', $i),
                'city'        => 'City ' . $i,
                'state'       => 'State',
                'is_active'   => 1,
                'created_at'  => date('Y-m-d H:i:s'),
                'updated_at'  => date('Y-m-d H:i:s'),
            ];
        }
        $this->db->table('parish')->insertBatch($batch);

        $routes = Services::routes();
        $routes->get('register', 'App\Controllers\Auth\RegisterController::registerView', ['as' => 'register']);
        $routes->get('register/parishes', 'App\Controllers\Auth\RegisterController::searchParishes', ['as' => 'register-parishes']);
        $routes->get('login', 'CodeIgniter\Shield\Controllers\LoginController::loginView', ['as' => 'login']);

        $controller = new \App\Controllers\Auth\RegisterController();
        $controller->initController(service('request'), service('response'), service('logger'));
        $html = $controller->registerView();

        $this->assertIsString($html);
        $this->assertStringContainsString('const initialParishes = [];', $html);
        $this->assertStringNotContainsString('Bulk Parish 01', $html);
    }

    public function testRegisterViewPreselectsParishFromPublicToken(): void
    {
        $this->ensureHierarchyTables();

        $this->db->table('parish')->whereIn('id', [9501, 9502])->delete();
        $this->db->table('diocese')->where('id', 9051)->delete();
        $this->db->table('province')->where('id', 9006)->delete();

        $this->db->table('province')->insert([
            'id'         => 9006,
            'name'       => 'Token Province',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('diocese')->insert([
            'id'          => 9051,
            'province_id' => 9006,
            'name'        => 'Token Diocese',
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);

        $activeToken = str_repeat('b', 32);
        $inactiveToken = str_repeat('c', 32);

        $this->db->table('parish')->insertBatch([
            [
                'id'           => 9501,
                'diocese_id'   => 9051,
                'name'         => 'Token Preselected Parish',
                'parish_ueid'  => '5010-5010',
                'city'         => 'Albany',
                'state'        => 'New York',
                'public_token' => $activeToken,
                'is_active'    => 1,
                'created_at'   => date('Y-m-d H:i:s'),
                'updated_at'   => date('Y-m-d H:i:s'),
            ],
            [
                'id'           => 9502,
                'diocese_id'   => 9051,
                'name'         => 'Token Inactive Parish',
                'parish_ueid'  => '5020-5020',
                'city'         => 'Troy',
                'state'        => 'New York',
                'public_token' => $inactiveToken,
                'is_active'    => 0,
                'created_at'   => date('Y-m-d H:i:s'),
                'updated_at'   => date('Y-m-d H:i:s'),
            ],
        ]);

        $routes = Services::routes();
        $routes->get('register', 'App\Controllers\Auth\RegisterController::registerView', ['as' => 'register']);
        $routes->get('register/parishes', 'App\Controllers\Auth\RegisterController::searchParishes', ['as' => 'register-parishes']);
        $routes->get('login', 'CodeIgniter\Shield\Controllers\LoginController::loginView', ['as' => 'login']);

        $req = service('request');
        $req->setMethod('get');
        $req->setGlobal('get', ['parish' => $activeToken]);
        $controller = new \App\Controllers\Auth\RegisterController();
        $controller->initController($req, service('response'), service('logger'));
        $html = $controller->registerView();

        $this->assertIsString($html);
        $this->assertStringContainsString('name="parish_id" value="9501"', $html);
        $this->assertStringContainsString('Token Preselected Parish', $html);

        $reqBad = service('request');
        $reqBad->setMethod('get');
        $reqBad->setGlobal('get', ['parish' => $inactiveToken]);
        $controllerBad = new \App\Controllers\Auth\RegisterController();
        $controllerBad->initController($reqBad, service('response'), service('logger'));
        $htmlBad = $controllerBad->registerView();

        $this->assertIsString($htmlBad);
        $this->assertStringContainsString('name="parish_id" value=""', $htmlBad);
        $this->assertStringNotContainsString('Token Inactive Parish', $htmlBad);
    }

    public function testSearchParishesEnforcesRateLimitAndDisabledRegistration(): void
    {
        $clientIp = '2001:db8::99';
        $server = $_SERVER;
        $server['REMOTE_ADDR'] = $clientIp;

        $request = service('request');
        $request->setGlobal('server', $server);
        $request->setMethod('get');
        $request->setGlobal('get', ['q' => 'Saint']);

        $key = 'reg_parish_search_rl_' . md5((string) $request->getIPAddress());
        Services::cache()->save($key, 60, 60);

        $controller = new \App\Controllers\Auth\RegisterController();
        $controller->initController($request, service('response'), service('logger'));
        $rateLimited = $controller->searchParishes();

        $this->assertSame(429, $rateLimited->getStatusCode());
        $this->assertNotEmpty($rateLimited->getHeaderLine('Retry-After'));
        $rateBody = json_decode((string) $rateLimited->getBody(), true);
        $this->assertFalse($rateBody['success']);
        $this->assertSame('RATE_LIMITED', $rateBody['error']['code']);

        $monitorContents = $this->readMonitoringLog();
        $this->assertStringContainsString('"event":"rate_limit.exceeded"', $monitorContents);
        $this->assertStringContainsString('"path":"/register/parishes"', $monitorContents);
        $this->assertStringContainsString('"method":"GET"', $monitorContents);
        $this->assertStringContainsString('"ip":"[REDACTED]"', $monitorContents);
        $this->assertStringContainsString('"limit":60', $monitorContents);
        $this->assertStringContainsString('"window_seconds":60', $monitorContents);
        $this->assertStringNotContainsString($clientIp, $monitorContents);

        Services::cache()->clean();
        setting('Auth.allowRegistration', false);

        try {
            $controller2 = new \App\Controllers\Auth\RegisterController();
            $controller2->initController($request, service('response'), service('logger'));
            $disabled = $controller2->searchParishes();

            $this->assertSame(403, $disabled->getStatusCode());
            $disabledBody = json_decode((string) $disabled->getBody(), true);
            $this->assertFalse($disabledBody['success']);
            $this->assertSame('REGISTRATION_DISABLED', $disabledBody['error']['code']);
        } finally {
            setting('Auth.allowRegistration', true);
        }
    }

    public function testSearchParishesSupportsSaintStPossessiveStateAbbrevOrderAndCacheInvalidation(): void
    {
        $this->ensureHierarchyTables();

        $this->db->table('parish')->whereIn('id', [301, 302, 303, 304, 9601, 9602, 9603, 9604, 9605, 9606])->delete();
        $this->db->table('diocese')->whereIn('id', [31, 32, 9601, 9602, 9603, 9604])->delete();
        $this->db->table('province')->whereIn('id', [4, 9601])->delete();

        $now = date('Y-m-d H:i:s');
        $this->db->table('province')->insert([
            'id'         => 9601,
            'name'       => 'Province I',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->db->table('diocese')->insertBatch([
            ['id' => 9601, 'province_id' => 9601, 'name' => 'Massachusetts', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 9602, 'province_id' => 9601, 'name' => 'Alabama', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 9603, 'province_id' => 9601, 'name' => 'Michigan', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 9604, 'province_id' => 9601, 'name' => 'Texas', 'created_at' => $now, 'updated_at' => $now],
        ]);
        $this->db->table('parish')->insertBatch([
            [
                'id'          => 9601,
                'diocese_id'  => 9601,
                'name'        => 'St Johns Episcopal Church',
                'parish_ueid' => '4004-4174',
                'city'        => 'Lowell',
                'state'       => 'Massachusetts',
                'is_active'   => 1,
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
            [
                'id'          => 9602,
                'diocese_id'  => 9602,
                'name'        => 'St Johns Episcopal Church',
                'parish_ueid' => '9602-0001',
                'city'        => 'Montgomery',
                'state'       => 'Alabama',
                'is_active'   => 1,
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
            [
                'id'          => 9603,
                'diocese_id'  => 9603,
                'name'        => 'St Paul Episcopal Church',
                'parish_ueid' => '9520-1653',
                'city'        => 'Corunna',
                'state'       => 'Michigan',
                'is_active'   => 1,
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
            [
                'id'          => 9604,
                'diocese_id'  => 9604,
                'name'        => 'Trinity Episcopal Church',
                'parish_ueid' => '9604-0001',
                'city'        => 'Fort Worth',
                'state'       => 'Texas',
                'is_active'   => 1,
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
            [
                'id'          => 9605,
                'diocese_id'  => 9601,
                'name'        => 'Lowell Memorial Chapel',
                'parish_ueid' => '9605-0001',
                'city'        => 'Boston',
                'state'       => 'Massachusetts',
                'is_active'   => 1,
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
        ]);

        $runSearch = static function (string $q) {
            $req = service('request');
            $req->setMethod('get');
            $req->setGlobal('get', ['q' => $q]);
            $ctrl = new \App\Controllers\Auth\RegisterController();
            $ctrl->initController($req, service('response'), service('logger'));

            return $ctrl->searchParishes();
        };

        // 1. Saint <-> St equivalence + Cache-Control header
        $resSaint = $runSearch('Saint Johns Lowell');
        $this->assertStringContainsString('max-age=60', $resSaint->getHeaderLine('Cache-Control'));
        $bodySaint = json_decode((string) $resSaint->getBody(), true);
        $this->assertCount(1, $bodySaint['parishes']);
        $this->assertSame(9601, $bodySaint['parishes'][0]['id']);

        // 2. Possessive 's matches singular "St Paul"
        $bodyPaul = json_decode((string) $runSearch("St. Paul's Corunna")->getBody(), true);
        $this->assertCount(1, $bodyPaul['parishes']);
        $this->assertSame(9603, $bodyPaul['parishes'][0]['id']);

        // 3. US 2-letter state abbreviation ("TX", "MA") without substring false positives ("AlabaMA")
        $bodyTx = json_decode((string) $runSearch('Trinity TX')->getBody(), true);
        $this->assertCount(1, $bodyTx['parishes']);
        $this->assertSame(9604, $bodyTx['parishes'][0]['id']);

        $bodyMa = json_decode((string) $runSearch('St Johns MA')->getBody(), true);
        $maIds = array_column($bodyMa['parishes'], 'id');
        $this->assertSame([9601], $maIds);

        // 4. City-first query ranks the name+city match above a parish that matches every
        //    token only through its street (and would win the alphabetical tie-break).
        $this->db->table('parish')->insert([
            'id'          => 9606,
            'diocese_id'  => 9601,
            'name'        => 'Grace Church',
            'parish_ueid' => '9606-0001',
            'street'      => 'Saint Johns Road',
            'city'        => 'Lowell',
            'state'       => 'Massachusetts',
            'is_active'   => 1,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $bodyCityFirst = json_decode((string) $runSearch('Lowell St Johns')->getBody(), true);
        $this->assertSame([9601, 9606], array_column($bodyCityFirst['parishes'], 'id'));

        // 5. Cache invalidation when a parish is deactivated (even without touching updated_at)
        $this->db->table('parish')->where('id', 9601)->update(['is_active' => 0]);
        $bodyAfterDeactivate = json_decode((string) $runSearch('Saint Johns Lowell')->getBody(), true);
        $this->assertSame([9606], array_column($bodyAfterDeactivate['parishes'], 'id'));

        // Clean up rows so subsequent tests see a clean parish table.
        $this->db->table('parish')->whereIn('id', [9601, 9602, 9603, 9604, 9605, 9606])->delete();
        $this->db->table('diocese')->whereIn('id', [9601, 9602, 9603, 9604])->delete();
        $this->db->table('province')->where('id', 9601)->delete();
    }

    public function testSearchParishesMatchesAddressGroupsSeparatelyWithStateCodesAndCountry(): void
    {
        $this->ensureHierarchyTables();

        $parishIds = [9801, 9802, 9803, 9804, 9805];
        $this->db->table('parish')->whereIn('id', $parishIds)->delete();
        $this->db->table('diocese')->whereIn('id', [9801, 9802])->delete();
        $this->db->table('province')->where('id', 9801)->delete();

        $now = date('Y-m-d H:i:s');
        $this->db->table('province')->insert(['id' => 9801, 'name' => 'Province II', 'created_at' => $now, 'updated_at' => $now]);
        $this->db->table('diocese')->insertBatch([
            ['id' => 9801, 'province_id' => 9801, 'name' => 'Albany', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 9802, 'province_id' => 9801, 'name' => 'Los Angeles', 'created_at' => $now, 'updated_at' => $now],
        ]);
        $base = ['is_active' => 1, 'created_at' => $now, 'updated_at' => $now];
        $this->db->table('parish')->insertBatch([
            // Physical city only; state and country stored only on the mailing address.
            $base + [
                'id' => 9801, 'diocese_id' => 9801, 'name' => 'Grace Church', 'parish_ueid' => '9801-0001',
                'street' => null, 'city' => 'Troy', 'state' => null, 'zip' => null, 'country' => null,
                'mailing_street' => null, 'mailing_city' => null, 'mailing_state' => 'New York', 'mailing_zip' => null, 'mailing_country' => 'Canada',
            ],
            // Two complete, different addresses: physical Lowell 01851, mailing Boston 02110.
            $base + [
                'id' => 9802, 'diocese_id' => 9801, 'name' => 'Christ Church', 'parish_ueid' => '9802-0001',
                'street' => null, 'city' => 'Lowell', 'state' => 'Massachusetts', 'zip' => '01851', 'country' => null,
                'mailing_street' => 'PO Box 1', 'mailing_city' => 'Boston', 'mailing_state' => 'Massachusetts', 'mailing_zip' => '02110', 'mailing_country' => null,
            ],
            // State stored as a postal code.
            $base + [
                'id' => 9803, 'diocese_id' => 9802, 'name' => 'Trinity Church', 'parish_ueid' => '9803-0001',
                'street' => null, 'city' => 'Pasadena', 'state' => 'CA', 'zip' => null, 'country' => null,
                'mailing_street' => null, 'mailing_city' => null, 'mailing_state' => null, 'mailing_zip' => null, 'mailing_country' => null,
            ],
            // Out-of-state name prefix that previously outranked "CA" state matches.
            $base + [
                'id' => 9804, 'diocese_id' => 9801, 'name' => 'Calvary Church', 'parish_ueid' => '9804-0001',
                'street' => null, 'city' => 'Troy', 'state' => 'New York', 'zip' => null, 'country' => null,
                'mailing_street' => null, 'mailing_city' => null, 'mailing_state' => null, 'mailing_zip' => null, 'mailing_country' => null,
            ],
            $base + [
                'id' => 9805, 'diocese_id' => 9802, 'name' => 'All Saints Church', 'parish_ueid' => '9805-0001',
                'street' => null, 'city' => 'Pasadena', 'state' => 'California', 'zip' => null, 'country' => null,
                'mailing_street' => null, 'mailing_city' => null, 'mailing_state' => null, 'mailing_zip' => null, 'mailing_country' => null,
            ],
        ]);

        $service = new \App\Services\RegistrationParishLookupService($this->db);
        $ids = static fn(array $result): array => array_column($result['parishes'], 'id');

        // Alternate-address state gets its postal alias; alternate country is indexed
        // and shared with the other address group.
        $this->assertSame([9801], $ids($service->search('Grace NY Canada')));
        $this->assertSame([9801], $ids($service->search('Grace Troy Canada')));
        // Physical city plus mailing-only state are separate partial addresses.
        $this->assertSame([], $ids($service->search('Grace Troy NY')));

        // A query never pairs fields from two different addresses.
        $this->assertSame([9802], $ids($service->search('Christ Lowell 01851')));
        $this->assertSame([9802], $ids($service->search('Christ Boston 02110')));
        $this->assertSame([], $ids($service->search('Christ Lowell 02110')));

        // Stored postal codes get the exact state-code ranking boost.
        $caIds = $ids($service->search('CA'));
        $this->assertSame([9805, 9803], array_slice($caIds, 0, 2));
        $this->assertContains(9804, $caIds);

        // Diocese-scoped searches only see that diocese.
        $this->assertSame([9805, 9803], $ids($service->search('Church', 9802)));

        // Unknown diocese IDs from public input never leave a cached empty index.
        Services::cache()->clean();
        $this->assertSame([], $ids($service->search('Church', 987654)));
        $cachedKeys = array_keys((array) Services::cache()->getCacheInfo());
        $this->assertSame([], preg_grep('/^reg_parish_idx_.*_987654_/', $cachedKeys));
        $service->search('Church', 9802);
        $cachedKeys = array_keys((array) Services::cache()->getCacheInfo());
        $this->assertCount(1, preg_grep('/^reg_parish_idx_.*_9802_/', $cachedKeys));

        // Preloaded browser data carries the same per-group search terms.
        $groupTerms = new \ReflectionMethod($service, 'addressGroupTerms');
        $rows = array_column(
            $this->db->table('parish')->whereIn('id', [9801, 9802, 9803])->get()->getResultArray(),
            null,
            'id'
        );
        $this->assertSame(['troy canada', 'new york ny canada'], $groupTerms->invoke($service, $rows[9801]));
        $this->assertSame(
            ['lowell massachusetts ma 01851', 'po box 1 boston massachusetts ma 02110'],
            $groupTerms->invoke($service, $rows[9802])
        );
        $this->assertSame(['pasadena ca'], $groupTerms->invoke($service, $rows[9803]));

        $this->db->table('parish')->whereIn('id', $parishIds)->delete();
        $this->db->table('diocese')->whereIn('id', [9801, 9802])->delete();
        $this->db->table('province')->where('id', 9801)->delete();
    }

    public function testRegisterViewDoesNotDuplicateProvinceAndRespectsClearedTokenPost(): void
    {
        $this->ensureHierarchyTables();

        $this->db->table('parish')->where('id', 9701)->delete();
        $this->db->table('diocese')->where('id', 9701)->delete();
        $this->db->table('province')->where('id', 9701)->delete();

        $now = date('Y-m-d H:i:s');
        $token = str_repeat('d', 32);

        $this->db->table('province')->insert([
            'id'         => 9701,
            'name'       => 'Province I',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->db->table('diocese')->insert([
            'id'          => 9701,
            'province_id' => 9701,
            'name'        => 'Massachusetts',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $this->db->table('parish')->insert([
            'id'           => 9701,
            'diocese_id'   => 9701,
            'name'         => 'Token Guard Parish',
            'parish_ueid'  => '9701-0001',
            'city'         => 'Boston',
            'state'        => 'Massachusetts',
            'public_token' => $token,
            'is_active'    => 1,
            'created_at'   => $now,
            'updated_at'   => $now,
        ]);

        $routes = Services::routes();
        $routes->get('register', 'App\Controllers\Auth\RegisterController::registerView', ['as' => 'register']);
        $routes->get('register/parishes', 'App\Controllers\Auth\RegisterController::searchParishes', ['as' => 'register-parishes']);
        $routes->get('login', 'CodeIgniter\Shield\Controllers\LoginController::loginView', ['as' => 'login']);

        // Fresh GET with ?parish=token preselects parish and avoids "Province: Province I".
        $reqFresh = service('request');
        $reqFresh->setMethod('get');
        $reqFresh->setGlobal('get', ['parish' => $token]);
        $ctrlFresh = new \App\Controllers\Auth\RegisterController();
        $ctrlFresh->initController($reqFresh, service('response'), service('logger'));
        $htmlFresh = (string) $ctrlFresh->registerView();

        $this->assertStringContainsString('name="parish_id" value="9701"', $htmlFresh);
        $this->assertStringNotContainsString('Province: Province I', $htmlFresh);
        $this->assertStringContainsString('>Province I</span>', $htmlFresh);

        // Simulated validation redirect where user cleared parish_id (old('parish_id') === ''):
        // ?parish=token must NOT override the explicitly cleared submission.
        session()->setFlashdata('_ci_old_input', ['post' => ['parish_id' => '']]);

        $reqCleared = service('request');
        $reqCleared->setMethod('get');
        $reqCleared->setGlobal('get', ['parish' => $token]);
        $ctrlCleared = new \App\Controllers\Auth\RegisterController();
        $ctrlCleared->initController($reqCleared, service('response'), service('logger'));
        $htmlCleared = (string) $ctrlCleared->registerView();

        $this->assertStringContainsString('name="parish_id" value=""', $htmlCleared);
        $this->assertStringNotContainsString('name="parish_id" value="9701"', $htmlCleared);
    }

    private function setEnvValue(string $key, string $value): void
    {
        if (!array_key_exists($key, $this->originalEnv)) {
            $current = getenv($key);
            $this->originalEnv[$key] = $current === false ? null : $current;
        }

        putenv($key . '=' . $value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    private function restoreEnv(): void
    {
        foreach ($this->originalEnv as $key => $value) {
            if ($value === null) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
                continue;
            }

            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }

    private function ensureUsersTable(): void
    {
        $table = $this->createTableName('users');
        if (!$this->tableExists('users')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $table . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NULL,
                email TEXT NULL,
                active INTEGER DEFAULT 1,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }
    }

    private function tableExists(string $table): bool
    {
        return $this->db->tableExists($table) || $this->db->tableExists($this->db->getPrefix() . $table);
    }

    private function ensureSettingsTable(): void
    {
        $table = $this->createTableName('settings');
        if (!$this->tableExists('settings')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $table . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                class TEXT NOT NULL,
                key TEXT NOT NULL,
                value TEXT NULL,
                type TEXT NULL,
                context TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )');
        }
    }

    private function ensureParishesTable(): void
    {
        $table = $this->createTableName('parishes');
        if (!$this->tableExists('parishes')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $table . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                diocese_id INTEGER NULL,
                parish_ueid TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }
    }

    private function ensureHierarchyTables(): void
    {
        if (! $this->tableExists('province')) {
            $table = $this->createTableName('province');
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $table . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                province_number INTEGER DEFAULT 1,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )');
        }
        if (! $this->tableExists('diocese')) {
            $table = $this->createTableName('diocese');
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $table . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                province_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )');
        }
    }

    private function resolveTableName(string $base): string
    {
        if ($this->db->tableExists($base)) {
            return $base;
        }

        return $this->createTableName($base);
    }

    private function createTableName(string $base): string
    {
        return $this->db->getPrefix() . $base;
    }
}
