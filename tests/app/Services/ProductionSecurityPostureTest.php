<?php

use App\Services\ProductionSecurityPosture;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\TestLogger;
use Config\Services;

/**
 * Coverage for the production boot-time security posture guard registered
 * on the pre_system event. The real ENVIRONMENT constant stays 'testing'
 * under PHPUnit, so the environment is passed explicitly — the guard is
 * only ever invoked unqualified from Events.php.
 *
 * @internal
 */
final class ProductionSecurityPostureTest extends CIUnitTestCase
{
    private const TRACKED_KEYS = [
        'security.disableDeviceVerificationForTesting',
        'app.baseURL',
        'app.CSPEnabled',
        'app.forceGlobalSecureRequests',
        'encryption.key',
        'encryption.blindIndexKey',
        'security.login_2fa_scope',
    ];

    /** @var array<string, array{server_has: bool, server: mixed, env_has: bool, env: mixed, getenv: string|false}> */
    private array $originalEnv = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalEnv = [];
        foreach (self::TRACKED_KEYS as $key) {
            $this->originalEnv[$key] = [
                'server_has' => array_key_exists($key, $_SERVER),
                'server'     => $_SERVER[$key] ?? null,
                'env_has'    => array_key_exists($key, $_ENV),
                'env'        => $_ENV[$key] ?? null,
                'getenv'     => getenv($key),
            ];
        }

        Services::reset(true);
        Factories::reset('config');

        // TestLogger history is process-wide static state; clear it so
        // "did not log" assertions stay deterministic.
        $this->setPrivateProperty(TestLogger::class, 'op_logs', []);
    }

    protected function tearDown(): void
    {
        foreach (self::TRACKED_KEYS as $key) {
            $orig = $this->originalEnv[$key] ?? null;
            if ($orig === null) {
                continue;
            }

            if ($orig['server_has']) {
                $_SERVER[$key] = $orig['server'];
            } else {
                unset($_SERVER[$key]);
            }

            if ($orig['env_has']) {
                $_ENV[$key] = $orig['env'];
            } else {
                unset($_ENV[$key]);
            }

            if ($orig['getenv'] !== false) {
                putenv($key . '=' . $orig['getenv']);
            } else {
                putenv($key);
            }
        }

        $this->setPrivateProperty(TestLogger::class, 'op_logs', []);
        Services::reset(true);
        Factories::reset('config');

        parent::tearDown();
    }

    private function seedCleanProductionEnv(): void
    {
        $clean = [
            'security.disableDeviceVerificationForTesting' => '0',
            'app.baseURL'                                  => 'https://app.example.org/',
            'app.CSPEnabled'                               => 'true',
            'app.forceGlobalSecureRequests'                => 'true',
            'encryption.key'                               => 'hex2bin:' . str_repeat('a', 64),
            'encryption.blindIndexKey'                     => 'hex2bin:' . str_repeat('b', 64),
            'security.login_2fa_scope'                     => 'admins',
        ];

        foreach ($clean as $key => $value) {
            $this->setEnvValue($key, $value);
        }
    }

    private function setEnvValue(string $key, ?string $value): void
    {
        if ($value === null) {
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);
            return;
        }

        $_SERVER[$key] = $value;
        $_ENV[$key]    = $value;
        putenv($key . '=' . $value);
    }

    public function testLogsCriticalWhenBypassFlagTruthyInProduction(): void
    {
        $this->seedCleanProductionEnv();
        $this->setEnvValue('security.disableDeviceVerificationForTesting', '1');
        Factories::reset('config');

        ProductionSecurityPosture::warnIfMisconfigured('production');

        $this->assertLogContains(
            'critical',
            'disableDeviceVerificationForTesting',
            'A truthy bypass flag in production must log a critical warning.'
        );
    }

    public function testLogsCriticalWhenBaseUrlIsInsecureHttpInProduction(): void
    {
        $this->seedCleanProductionEnv();
        $this->setEnvValue('app.baseURL', 'http://app.example.org/');
        Factories::reset('config');

        ProductionSecurityPosture::warnIfMisconfigured('production');

        $this->assertLogContains(
            'critical',
            'http://',
            'An http:// baseURL in production must log a critical warning.'
        );
    }

    public function testLogsCriticalWhenCspDisabledInProduction(): void
    {
        $this->seedCleanProductionEnv();
        $this->setEnvValue('app.CSPEnabled', 'false');
        Factories::reset('config');

        ProductionSecurityPosture::warnIfMisconfigured('production');

        $this->assertLogContains(
            'critical',
            'app.CSPEnabled',
            'Disabling CSP in production must log a critical warning.'
        );
    }

    public function testLogsCriticalWhenForceHttpsDisabledInProduction(): void
    {
        $this->seedCleanProductionEnv();
        $this->setEnvValue('app.forceGlobalSecureRequests', 'false');
        Factories::reset('config');

        ProductionSecurityPosture::warnIfMisconfigured('production');

        $this->assertLogContains(
            'critical',
            'app.forceGlobalSecureRequests',
            'Disabling forceGlobalSecureRequests in production must log a critical warning.'
        );
    }

    public function testLogsCriticalWhenEncryptionKeysMissingOrPlaceholderInProduction(): void
    {
        $this->seedCleanProductionEnv();
        $this->setEnvValue('encryption.key', 'CHANGE_ME_SECRET_VALUE');
        $this->setEnvValue('encryption.blindIndexKey', '');
        Factories::reset('config');

        ProductionSecurityPosture::warnIfMisconfigured('production');

        $this->assertLogContains('critical', 'encryption.key');
        $this->assertLogContains('critical', 'encryption.blindIndexKey');
        $this->assertFalse(
            TestLogger::didLog('critical', 'CHANGE_ME_SECRET_VALUE', false),
            'Key material must never be written into posture logs.'
        );
    }

    public function testLogsCriticalWhenLogin2faScopeIsOffInProduction(): void
    {
        $this->seedCleanProductionEnv();
        $this->setEnvValue('security.login_2fa_scope', 'off');
        Factories::reset('config');

        ProductionSecurityPosture::warnIfMisconfigured('production');

        $this->assertLogContains(
            'critical',
            'security.login_2fa_scope',
            'Disabling login 2FA in production must log a critical warning.'
        );
    }

    public function testSilentWhenProductionPostureIsClean(): void
    {
        $this->seedCleanProductionEnv();
        Factories::reset('config');

        ProductionSecurityPosture::warnIfMisconfigured('production');

        $this->assertFalse(
            TestLogger::didLog('critical', 'Production security posture warning', false),
            'A clean production posture must not log a critical warning.'
        );
    }

    public function testSilentOutsideProductionEvenWhenFlagTruthy(): void
    {
        $this->setEnvValue('security.disableDeviceVerificationForTesting', '1');
        $this->setEnvValue('app.baseURL', 'http://app.example.org/');
        Factories::reset('config');

        ProductionSecurityPosture::warnIfMisconfigured('testing');
        ProductionSecurityPosture::warnIfMisconfigured('development');

        $this->assertFalse(
            TestLogger::didLog('critical', 'Production security posture warning', false),
            'The guard must not fire outside production.'
        );
    }

    public function testGuardIsWiredIntoPreSystemEvent(): void
    {
        $src = file_get_contents(ROOTPATH . 'app/Config/Events.php');
        $this->assertNotFalse($src);

        $this->assertStringContainsString("Events::on('pre_system'", $src);
        $this->assertStringContainsString('ProductionSecurityPosture::warnIfMisconfigured', $src);
    }

    public function testProductionEnvTemplateIncludesSecurityAlertEmail(): void
    {
        $template = file_get_contents(ROOTPATH . 'build/env-templates/production.env.template');
        $this->assertIsString($template);
        $this->assertStringContainsString('security.alertEmail', $template);
    }
}
