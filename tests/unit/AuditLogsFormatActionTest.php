<?php

use App\Services\AuditService;
use CodeIgniter\Events\Events;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App as AppConfig;
use Config\Services;
use MemberPortal\Controllers\AuditLogs;

/**
 * @internal
 */
final class AuditLogsFormatActionTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        AuditService::consumeLogoutContext();
        Services::reset(true);
        Services::request()->setLocale('en');
    }

    protected function tearDown(): void
    {
        AuditService::consumeLogoutContext();
        Services::reset(true);
        parent::tearDown();
    }

    /**
     * @return array<string, string>
     */
    private function invokeFormatActionName(string $action): array
    {
        $controller = new class extends AuditLogs {
            public function __construct()
            {
                // Avoid DB connection in pure unit test
            }

            public function exposeFormatActionName(string $action): array
            {
                return $this->formatActionName($action);
            }
        };

        return $controller->exposeFormatActionName($action);
    }

    public function testThreePartAuthActionsFormatCleanly(): void
    {
        $loginSuccess = $this->invokeFormatActionName('auth.login.success');
        $this->assertSame('Auth', $loginSuccess['scope']);
        $this->assertSame('Login', $loginSuccess['entity']);
        $this->assertSame('Success', $loginSuccess['action']);
        $this->assertSame('Auth Login Success', $loginSuccess['label']);
        $this->assertSame('info', $loginSuccess['badge_class']);
        $this->assertSame('box-arrow-in-right', $loginSuccess['icon']);

        $loginFailed = $this->invokeFormatActionName('auth.login.failed');
        $this->assertSame('Auth Login Failed', $loginFailed['label']);
        $this->assertSame('exclamation-triangle', $loginFailed['icon']);

        $logoutManual = $this->invokeFormatActionName('auth.logout.manual');
        $this->assertSame('Auth', $logoutManual['scope']);
        $this->assertSame('Logout', $logoutManual['entity']);
        $this->assertSame('Manual', $logoutManual['action']);
        $this->assertSame('Auth Logout Manual', $logoutManual['label']);
        $this->assertSame('box-arrow-right', $logoutManual['icon']);

        $logoutTimeout = $this->invokeFormatActionName('auth.logout.timeout');
        $this->assertSame('Auth', $logoutTimeout['scope']);
        $this->assertSame('Logout', $logoutTimeout['entity']);
        $this->assertSame('Timeout', $logoutTimeout['action']);
        $this->assertSame('Auth Logout Timeout', $logoutTimeout['label']);
        $this->assertSame('clock-history', $logoutTimeout['icon']);

        $logoutForced = $this->invokeFormatActionName('auth.logout.forced');
        $this->assertSame('Auth', $logoutForced['scope']);
        $this->assertSame('Logout', $logoutForced['entity']);
        $this->assertSame('Forced', $logoutForced['action']);
        $this->assertSame('Auth Logout Forced', $logoutForced['label']);
        $this->assertSame('shield-lock', $logoutForced['icon']);
    }

    public function testTwoPartActionsNeverAppendUnknownOrDoubleSpaces(): void
    {
        $historicalLogout = $this->invokeFormatActionName('auth.logout');
        $this->assertSame('Auth', $historicalLogout['scope']);
        $this->assertSame('', $historicalLogout['entity']);
        $this->assertSame('Logout', $historicalLogout['action']);
        $this->assertSame('Auth Logout', $historicalLogout['label']);
        $this->assertStringNotContainsString('Unknown', $historicalLogout['label']);
        $this->assertStringNotContainsString('  ', $historicalLogout['label']);

        $permissionDenied = $this->invokeFormatActionName('permission.denied');
        $this->assertSame('Permission', $permissionDenied['scope']);
        $this->assertSame('', $permissionDenied['entity']);
        $this->assertSame('Denied', $permissionDenied['action']);
        $this->assertSame('Permission Denied', $permissionDenied['label']);

        $scopeDenied = $this->invokeFormatActionName('scope.denied');
        $this->assertSame('Scope Denied', $scopeDenied['label']);

        $deaneryCreate = $this->invokeFormatActionName('deanery.create');
        $this->assertSame('Deanery Created', $deaneryCreate['label']);
    }

    public function testSinglePartAndEmptyEdgeCases(): void
    {
        $single = $this->invokeFormatActionName('auth');
        $this->assertSame('Auth', $single['scope']);
        $this->assertSame('', $single['entity']);
        $this->assertSame('', $single['action']);
        $this->assertSame('Auth', $single['label']);

        $empty = $this->invokeFormatActionName('   ');
        $this->assertSame('', $empty['scope']);
        $this->assertSame('', $empty['entity']);
        $this->assertSame('', $empty['action']);
        $this->assertSame('', $empty['label']);
    }

    public function testLocalizedAuthLogoutLabels(): void
    {
        Services::request()->setLocale('es');
        Services::language('es', false);
        Services::language()->setLocale('es');
        $esTimeout = $this->invokeFormatActionName('auth.logout.timeout');
        $this->assertSame('Autenticación Logout Tiempo agotado', $esTimeout['label']);

        Services::request()->setLocale('fr');
        Services::language()->setLocale('fr');
        $frManual = $this->invokeFormatActionName('auth.logout.manual');
        $this->assertSame('Authentification Logout Manuel', $frManual['label']);
    }

    public function testLogoutEventRecordsManualByDefaultAndTimeoutWhenQueryParamSet(): void
    {
        // Load app/Config/Events.php listeners if not yet loaded
        require_once APPPATH . 'Config/Events.php';

        $recorded = [];
        $auditStub = $this->createStub(AuditService::class);
        $auditStub->method('log')->willReturnCallback(
            static function (string $action, array $payload = []) use (&$recorded): void {
                $recorded[] = ['action' => $action, 'payload' => $payload];
            }
        );
        Services::injectMock('audit', $auditStub);

        $user = new class extends User {
            public function getGroups(): array
            {
                return ['parishadmin'];
            }
        };
        $user->id = 42;

        // 1. Default manual logout
        $manualReq = new IncomingRequest(new AppConfig(), new URI('http://localhost/logout'), null, new UserAgent());
        $manualReq->setGlobal('get', []);
        Services::injectMock('request', $manualReq);

        Events::trigger('logout', $user);

        // 2. Idle/timeout logout
        $timeoutReq = new IncomingRequest(new AppConfig(), new URI('http://localhost/logout?reason=timeout'), null, new UserAgent());
        $timeoutReq->setGlobal('get', ['reason' => 'timeout']);
        Services::injectMock('request', $timeoutReq);

        Events::trigger('logout', $user);

        // 3. Untrusted reason on /logout falls back to manual
        $untrustedReq = new IncomingRequest(new AppConfig(), new URI('http://localhost/logout?reason=hacked'), null, new UserAgent());
        $untrustedReq->setGlobal('get', ['reason' => 'hacked']);
        Services::injectMock('request', $untrustedReq);

        Events::trigger('logout', $user);

        // 4. Forced enforcement logout on a protected route (server-side context)
        $protectedReq = new IncomingRequest(new AppConfig(), new URI('http://localhost/parish/dashboard'), null, new UserAgent());
        $protectedReq->setGlobal('get', []);
        Services::injectMock('request', $protectedReq);
        AuditService::setLogoutContext('forced', 'account_inactive');

        Events::trigger('logout', $user);

        // 5. Programmatic logout outside /logout with no context stays unclassified (never manual)
        Events::trigger('logout', $user);

        // 6. Login event
        Events::trigger('login', $user);

        $this->assertCount(6, $recorded);

        $this->assertSame('auth.logout.manual', $recorded[0]['action']);
        $this->assertSame(42, $recorded[0]['payload']['user_id']);
        $this->assertSame(42, $recorded[0]['payload']['entity_id']);
        $this->assertSame('manual', $recorded[0]['payload']['new_values']['reason']);
        $this->assertSame('manual', $recorded[0]['payload']['new_values']['logout_type']);
        $this->assertSame('session', $recorded[0]['payload']['new_values']['auth_method']);
        $this->assertSame(['parishadmin'], $recorded[0]['payload']['new_values']['user_groups']);

        $this->assertSame('auth.logout.timeout', $recorded[1]['action']);
        $this->assertSame('timeout', $recorded[1]['payload']['new_values']['reason']);
        $this->assertSame('timeout', $recorded[1]['payload']['new_values']['logout_type']);

        $this->assertSame('auth.logout.manual', $recorded[2]['action']);
        $this->assertSame('manual', $recorded[2]['payload']['new_values']['reason']);

        $this->assertSame('auth.logout.forced', $recorded[3]['action']);
        $this->assertSame('account_inactive', $recorded[3]['payload']['new_values']['reason']);
        $this->assertSame('forced', $recorded[3]['payload']['new_values']['logout_type']);

        $this->assertSame('auth.logout', $recorded[4]['action']);
        $this->assertSame('unclassified', $recorded[4]['payload']['new_values']['reason']);
        $this->assertSame('unclassified', $recorded[4]['payload']['new_values']['logout_type']);

        $this->assertSame('auth.login.success', $recorded[5]['action']);
        $this->assertSame(42, $recorded[5]['payload']['user_id']);
        $this->assertSame('login_success', $recorded[5]['payload']['new_values']['reason']);
        $this->assertSame(['parishadmin'], $recorded[5]['payload']['new_values']['user_groups']);
    }

    public function testAllModuleLayoutsPassTimeoutReasonOnIdleLogout(): void
    {
        $layouts = [
            ROOTPATH . 'app/Views/layouts/main.php',
            ROOTPATH . 'Diocese/Views/layouts/main.php',
            ROOTPATH . 'Province/Views/layouts/main.php',
            ROOTPATH . 'Clergy/Views/layouts/main.php',
            ROOTPATH . 'Worship/Views/layouts/main.php',
            ROOTPATH . 'Finance/Views/layouts/main.php',
            ROOTPATH . 'Volunteer/Views/layouts/main.php',
        ];

        foreach ($layouts as $layoutPath) {
            $contents = file_get_contents($layoutPath);
            $this->assertIsString($contents, 'Failed to read layout: ' . $layoutPath);
            $this->assertStringContainsString(
                "var LOGOUT_URL = '<?= base_url('logout') ?>?reason=timeout';",
                $contents,
                'Idle logout URL missing ?reason=timeout in ' . $layoutPath
            );
        }
    }
}
