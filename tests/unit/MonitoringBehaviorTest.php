<?php

use App\Filters\ApiRateLimitFilter;
use App\Filters\RequestMonitoringFilter;
use App\Services\MonitoringService;
use CodeIgniter\Database\QueryInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\HTTP\URI;
use CodeIgniter\Shield\Auth;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\Mock\MockCache;
use Config\Services;

/**
 * @internal
 */
final class MonitoringBehaviorTest extends CIUnitTestCase
{
    private array $originalEnv = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setEnvValue('monitoring.enabled', 'true');
        $this->setEnvValue('monitoring.fileLogEnabled', 'true');
        $this->setEnvValue('monitoring.slowQueryMs', '100');
        $this->setEnvValue('monitoring.slowRequestMs', '800');

        $this->cleanupMonitoringLog();
        Services::reset(true);

        $auth = new class(config('Auth')) extends Auth {
            public function setAuthenticator(?string $alias = null): self
            {
                return $this;
            }

            public function __call(string $method, array $args)
            {
                if ($method === 'loggedIn') {
                    return false;
                }

                return null;
            }
        };
        Services::injectMock('auth', $auth);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REQUEST_TIME_FLOAT']);
        $this->cleanupMonitoringLog();
        $this->restoreEnv();
        Services::reset(true);

        parent::tearDown();
    }

    public function testSlowQueryLoggingWritesSanitizedStructuredEntry(): void
    {
        $query = $this->createMock(QueryInterface::class);
        $query->expects($this->once())
            ->method('getDuration')
            ->with(6)
            ->willReturn('0.150000');
        $query->method('getQuery')->willReturn("SELECT * FROM donation WHERE email = 'alice@example.org' AND amount > 45.50 AND user_id = 99");
        $query->method('isWriteType')->willReturn(false);
        $query->method('hasError')->willReturn(false);

        service('monitoring')->logSlowQuery($query);

        $contents = $this->readMonitoringLog();

        $this->assertStringContainsString('"event":"db.query.slow"', $contents);
        $this->assertStringContainsString('"duration_ms":150', $contents);
        $this->assertStringContainsString('"is_write":false', $contents);
        $this->assertStringContainsString('"sql_hash":', $contents);
        $this->assertStringNotContainsString('alice@example.org', $contents);
        $this->assertStringNotContainsString('45.50', $contents);
        $this->assertStringNotContainsString('99', $contents);
    }

    public function testRequestMonitoringLogsSlowRequestsAndServerErrors(): void
    {
        $filter = new RequestMonitoringFilter();
        $request = $this->createStub(RequestInterface::class);
        $request->method('getMethod')->willReturn('post');
        $request->method('getUri')->willReturn(new URI('https://example.test/follow-up/tasks'));
        $request->method('getIPAddress')->willReturn('127.0.0.1');

        $slowResponse = $this->createStub(ResponseInterface::class);
        $slowResponse->method('getStatusCode')->willReturn(200);

        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 1.2;
        $filter->after($request, $slowResponse);

        $errorResponse = $this->createStub(ResponseInterface::class);
        $errorResponse->method('getStatusCode')->willReturn(503);

        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true);
        $filter->after($request, $errorResponse);

        $contents = $this->readMonitoringLog();

        $this->assertSame(2, substr_count($contents, '"event":"request.monitor"'));
        $this->assertStringContainsString('"status":200', $contents);
        $this->assertStringContainsString('"status":503', $contents);
        $this->assertStringContainsString('"path":"/follow-up/tasks"', $contents);
        $this->assertStringContainsString('"method":"POST"', $contents);
        $this->assertStringNotContainsString('127.0.0.1', $contents);
    }

    public function testStructuredLogRedactsIpKeysWithoutOvermatchingNonSensitiveKeys(): void
    {
        service('monitoring')->log('test.redaction', [
            'ip' => '192.0.2.44',
            'client_ip' => '2001:db8::10',
            'nested' => [
                'remote_ip' => '198.51.100.23',
            ],
            'leadership' => 'rector',
            'parish_id' => 42,
        ]);

        $contents = $this->readMonitoringLog();

        $this->assertStringNotContainsString('192.0.2.44', $contents);
        $this->assertStringNotContainsString('2001:db8::10', $contents);
        $this->assertStringNotContainsString('198.51.100.23', $contents);
        $this->assertStringContainsString('"ip":"[REDACTED]"', $contents);
        $this->assertStringContainsString('"client_ip":"[REDACTED]"', $contents);
        $this->assertStringContainsString('"remote_ip":"[REDACTED]"', $contents);
        $this->assertStringContainsString('"leadership":"rector"', $contents);
        $this->assertStringContainsString('"parish_id":42', $contents);
    }

    public function testMonitoringLogRedactsIpAddressesInStructuredPayloads(): void
    {
        service('monitoring')->log('rate_limit.exceeded', [
            'path' => '/register/parishes',
            'method' => 'GET',
            'ip' => '203.0.113.10',
            'clientIp' => 'client-unresolved',
            'meta' => [
                'ip_address' => '198.51.100.20',
                'x_forwarded_for' => '203.0.113.10, 198.51.100.20',
                'literal_ipv6' => '2001:db8::10',
                'fingerprint' => '192.0.2.55',
                'status' => 'throttled',
            ],
        ], 'warning');

        $contents = $this->readMonitoringLog();

        foreach (['203.0.113.10', '2001:db8::10', '198.51.100.20', '192.0.2.55'] as $ipAddress) {
            $this->assertStringNotContainsString($ipAddress, $contents);
        }

        $this->assertStringContainsString('"ip":"[REDACTED]"', $contents);
        $this->assertStringContainsString('"clientIp":"[REDACTED]"', $contents);
        $this->assertStringContainsString('"ip_address":"[REDACTED]"', $contents);
        $this->assertStringContainsString('"x_forwarded_for":"[REDACTED]"', $contents);
        $this->assertStringContainsString('"literal_ipv6":"[REDACTED]"', $contents);
        $this->assertStringContainsString('"fingerprint":"[REDACTED]"', $contents);
        $this->assertStringContainsString('"status":"throttled"', $contents);
    }

    public function testRateLimitMonitoringRedactsClientIp(): void
    {
        $this->setEnvValue('security.apiRateLimitPerWindow', '1');
        $this->setEnvValue('security.apiRateLimitWindowSeconds', '60');

        Services::injectMock('cache', new MockCache());

        $clientIp = '2001:db8::' . bin2hex(random_bytes(4));
        $filter = new ApiRateLimitFilter();
        $request = $this->createStub(RequestInterface::class);
        $request->method('getMethod')->willReturn('post');
        $request->method('getUri')->willReturn(new URI('https://example.test/custom-write'));
        $request->method('getIPAddress')->willReturn($clientIp);

        $firstResult = $filter->before($request);
        $this->assertNull($firstResult);

        $rateLimited = $filter->before($request);
        if (!$rateLimited instanceof ResponseInterface) {
            $this->fail('Expected the second request to be rate limited.');
        }
        $this->assertSame(429, $rateLimited->getStatusCode());

        $contents = $this->readMonitoringLog();

        service('monitoring')->log('test.redaction', [
            'client_ip' => $clientIp,
            'membership' => 'member',
        ]);

        $contents = $this->readMonitoringLog();

        $this->assertStringContainsString('"event":"rate_limit.exceeded"', $contents);
        $this->assertStringNotContainsString($clientIp, $contents);
        $this->assertStringContainsString('"ip":"[REDACTED]"', $contents);
        $this->assertStringContainsString('"client_ip":"[REDACTED]"', $contents);
        $this->assertStringContainsString('"membership":"member"', $contents);
    }

    private function monitoringLogPath(): string
    {
        return WRITEPATH . 'logs/monitoring-' . date('Y-m-d') . '.log';
    }

    private function cleanupMonitoringLog(): void
    {
        $path = $this->monitoringLogPath();
        if (is_file($path)) {
            unlink($path);
        }
    }

    private function readMonitoringLog(): string
    {
        $path = $this->monitoringLogPath();
        $this->assertFileExists($path);

        $contents = file_get_contents($path);
        $this->assertNotFalse($contents);

        return (string) $contents;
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
}
