<?php

declare(strict_types=1);

namespace Tests;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use Config\Services;
use Tests\Support\Database\CanonicalTestSchema;

final class AuthCsrfTokenTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        helper(['form', 'security']);
        Services::reset(true);
        Services::injectMock('cache', new MockCache());
        CanonicalTestSchema::ensure($this->db);
        $this->session = [];
        $this->headers = [];
    }

    protected function tearDown(): void
    {
        Services::reset(true);
        parent::tearDown();
    }

    public function testCsrfTokenEndpointReturnsCurrentTokenWithSecurityContract(): void
    {
        Services::resetSingle('security');

        $response = $this->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept'           => 'application/json',
        ])->get('auth/csrf-token');

        $response->assertOK();
        $payload = json_decode((string) $response->response()->getBody(), true);

        $this->assertIsArray($payload);
        $this->assertTrue($payload['success'] ?? false);
        $this->assertSame('success', $payload['status'] ?? null);
        $this->assertSame(csrf_token(), $payload['token_name'] ?? null);
        $this->assertSame(csrf_header(), $payload['header'] ?? null);
        $this->assertNotEmpty($payload['token'] ?? null);
        $this->assertSame(200, $payload['meta']['http_status'] ?? null);
        $this->assertStringContainsString('no-store', $response->response()->getHeaderLine('Cache-Control'));
    }

    public function testLogoutAcceptsPostWithCsrf(): void
    {
        Services::resetSingle('security');
        $this->get('login')->assertOK();

        $response = $this->withHeaders([
            csrf_header() => csrf_hash(),
        ])->withBodyFormat('form')->post('logout', [
            csrf_token() => csrf_hash(),
        ]);

        $this->assertTrue(
            $response->isRedirect(),
            'POST logout must pass CSRF verification and reach Shield logout handling.'
        );
    }

    public function testUserFacingLogoutActionsUsePostForms(): void
    {
        $views = [
            ROOTPATH . 'app/Views/partials/_top_header.php',
            ROOTPATH . 'app/Views/partials/sidebar.php',
            ROOTPATH . 'MemberPortal/Views/Auth/pending_approval.php',
            ROOTPATH . 'MemberPortal/Views/Profile/complete.php',
            ROOTPATH . 'MemberPortal/Views/Session/device_verify.php',
        ];

        foreach ($views as $viewPath) {
            $contents = file_get_contents($viewPath);
            $this->assertIsString($contents, 'Failed to read view: ' . $viewPath);
            $this->assertStringContainsString('<form method="post" action="<?= base_url(\'logout\') ?>"', $contents, 'Missing POST logout form in ' . $viewPath);
            $this->assertStringContainsString('csrf_field()', $contents, 'Missing logout CSRF field in ' . $viewPath);
            $this->assertStringNotContainsString('href="<?= base_url(\'logout\') ?>"', $contents, 'GET logout link remains in ' . $viewPath);
        }
    }

    public function testRefreshedTokenAllowsLoginPostAfterOriginalSessionTokenDisappears(): void
    {
        Services::resetSingle('security');
        $loginPage = $this->get('login');
        $loginPage->assertOK();
        $this->assertStringContainsString('auth/csrf-token', (string) $loginPage->getBody());
        $this->assertStringContainsString('data-csrf-refresh-state', (string) $loginPage->getBody());

        $tokenName = csrf_token();
        $this->assertArrayHasKey($tokenName, $_SESSION);

        $expiredAnonymousSession = $_SESSION;
        unset($expiredAnonymousSession[$tokenName]);

        $this->withSession($expiredAnonymousSession);
        Services::resetSingle('security');
        $refresh = $this->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept'           => 'application/json',
        ])->get('auth/csrf-token');

        $refresh->assertOK();
        $payload = json_decode((string) $refresh->response()->getBody(), true);
        $this->assertIsArray($payload);
        $freshToken = (string) ($payload['token'] ?? '');
        $this->assertNotSame('', $freshToken);

        $this->withSession($_SESSION);
        $this->withHeaders([]);
        Services::resetSingle('security');

        $login = $this->call('POST', 'login', [
            $tokenName => $freshToken,
            'email'    => 'nobody@example.test',
            'password' => 'invalid-password',
        ]);

        $this->assertTrue(
            $login->isRedirect(),
            'A token fetched immediately before submit must pass CSRF verification and reach Shield login handling.'
        );
    }
}
