<?php

namespace Tests;

use App\Controllers\Health;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;

final class HealthControllerTest extends CIUnitTestCase
{
    protected function tearDown(): void
    {
        Services::reset(true);
        parent::tearDown();
    }

    public function testLivenessReturnsMinimalSafePayload(): void
    {
        $response = $this->controller(false, false, false)->index();
        $payload = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['success', 'status', 'message', 'meta'], array_keys($payload));
        $this->assertTrue($payload['success']);
        $this->assertSame('healthy', $payload['status']);
        $this->assertSame(200, $payload['meta']['http_status']);
        $this->assertStringNotContainsString('version', strtolower($response->getBody()));
        $this->assertStringNotContainsString('path', strtolower($response->getBody()));
    }

    public function testReadinessRejectsUnauthorizedCaller(): void
    {
        $response = $this->controller(false, true, true)->ready();
        $payload = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('HEALTH_READINESS_FORBIDDEN', $payload['error']['code']);
    }

    public function testReadinessReturnsComponentStatesForSystemAdmin(): void
    {
        $response = $this->controller(true, true, true, true)->ready();
        $payload = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ready', $payload['status']);
        $this->assertSame(['database' => 'ready', 'writable' => 'ready', 'directory' => 'ready'], $payload['components']);
    }

    public function testReadinessIncludesReleaseMetadataWhenPresent(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ekk-release-meta-');
        $this->assertIsString($path);
        file_put_contents($path, json_encode([
            'sha' => str_repeat('a', 40),
            'tree' => str_repeat('b', 40),
            'tag' => 'v1.2.0',
            'synced_at_utc' => '2026-12-27T00:00:00Z',
            'source' => 'hostgator_sync.sh',
            'workspace_clean' => true,
        ], JSON_THROW_ON_ERROR));

        try {
            $response = $this->controller(true, true, true, true, $path)->ready();
            $payload = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('present', $payload['release']['status']);
            $this->assertSame(str_repeat('a', 40), $payload['release']['sha']);
            $this->assertSame(str_repeat('b', 40), $payload['release']['tree']);
            $this->assertSame('v1.2.0', $payload['release']['tag']);
            $this->assertTrue($payload['release']['workspace_clean']);
        } finally {
            @unlink($path);
        }
    }

    public function testReadinessReportsInvalidReleaseMetadataWithoutFailingReadiness(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ekk-release-meta-');
        $this->assertIsString($path);
        file_put_contents($path, '{not-json');

        try {
            $response = $this->controller(true, true, true, true, $path)->ready();
            $payload = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('ready', $payload['status']);
            $this->assertSame('invalid', $payload['release']['status']);
        } finally {
            @unlink($path);
        }
    }

    public function testReadinessReportsMissingReleaseMetadata(): void
    {
        $path = sys_get_temp_dir() . '/ekk-release-meta-missing-' . bin2hex(random_bytes(4));
        $response = $this->controller(true, true, true, true, $path)->ready();
        $payload = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('missing', $payload['release']['status']);
    }

    public function testReadinessReturns503WhenDirectoryHierarchyNotPopulated(): void
    {
        $response = $this->controller(true, true, true, false)->ready();
        $payload = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('HEALTH_READINESS_FAILED', $payload['error']['code']);
        $this->assertSame('unavailable', $payload['error']['details']['components']['directory']);
        $this->assertSame('ready', $payload['error']['details']['components']['database']);
        $this->assertSame('ready', $payload['error']['details']['components']['writable']);
    }

    public function testReadinessReturnsGeneric503WithoutExceptionDetails(): void
    {
        $response = $this->controller(true, false, true)->ready();
        $payload = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('HEALTH_READINESS_FAILED', $payload['error']['code']);
        $this->assertSame('unavailable', $payload['error']['details']['components']['database']);
        $this->assertStringNotContainsString('exception', strtolower($response->getBody()));
        $this->assertStringNotContainsString('sql', strtolower($response->getBody()));
    }

    public function testRoutesDeclarePublicAndProtectedHealthEndpoints(): void
    {
        $routes = (string) file_get_contents(ROOTPATH . 'app/Config/Routes.php');
        $filters = (string) file_get_contents(ROOTPATH . 'app/Config/Filters.php');
        $maintenance = (string) file_get_contents(ROOTPATH . 'app/Filters/MaintenanceMode.php');

        $this->assertStringContainsString("get('health', '\\\\App\\\\Controllers\\\\Health::index')", $routes);
        $this->assertStringContainsString("'filter' => ['session', 'permission:system.admin']", $routes);
        $this->assertStringContainsString("'health'", $filters);
        $this->assertStringContainsString("'health'", $maintenance);
    }

    private function controller(
        bool $authorized,
        bool $databaseReady,
        bool $writableReady,
        bool $directoryReady = true,
        ?string $releaseMetadataPath = null,
    ): Health {
        $controller = new class($authorized, $databaseReady, $writableReady, $directoryReady, $releaseMetadataPath) extends Health {
            public function __construct(
                private readonly bool $authorized,
                private readonly bool $databaseAvailable,
                private readonly bool $writableAvailable,
                private readonly bool $directoryAvailable,
                private readonly ?string $metadataPath,
            ) {
            }

            protected function releaseMetadataPath(): string
            {
                return $this->metadataPath ?? parent::releaseMetadataPath();
            }

            protected function isSystemAdmin(): bool
            {
                return $this->authorized;
            }

            protected function databaseReady(): bool
            {
                return $this->databaseAvailable;
            }

            protected function writableReady(): bool
            {
                return $this->writableAvailable;
            }

            protected function directoryReady(): bool
            {
                return $this->directoryAvailable;
            }
        };
        $controller->initController(
            Services::request(),
            Services::response(),
            Services::logger(),
        );

        return $controller;
    }
}
