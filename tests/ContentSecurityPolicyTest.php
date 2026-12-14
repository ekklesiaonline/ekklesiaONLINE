<?php

declare(strict_types=1);

namespace Tests;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;

/**
 * Guards the Content-Security-Policy rollout: the policy must be enabled,
 * emit the hardened directive set on real page responses, and autoNonce
 * must rewrite the {csp-script-nonce}/{csp-style-nonce} placeholders used
 * by inline <script>/<style> tags in views.
 *
 * @internal
 */
final class ContentSecurityPolicyTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    protected function tearDown(): void
    {
        Services::reset(true);

        parent::tearDown();
    }

    public function testPageResponseEmitsContentSecurityPolicyHeader(): void
    {
        $result = $this->get('health');
        $result->assertOK();

        $response = $result->response();

        // FeatureTestTrait returns the response before Response::send();
        // finalize() is the framework hook that emits the header and
        // injects nonces in production.
        $response->getCSP()->finalize($response);

        $this->assertTrue($response->hasHeader('Content-Security-Policy'));

        $header = $response->getHeaderLine('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'self'", $header);
        $this->assertStringContainsString("script-src 'self'", $header);
        $this->assertStringContainsString('https://cdn.jsdelivr.net', $header);
        $this->assertStringContainsString('https://code.jquery.com', $header);
        $this->assertStringContainsString("img-src 'self' data:", $header);
        $this->assertStringContainsString("frame-ancestors 'self'", $header);
        $this->assertStringContainsString("base-uri 'self'", $header);
        $this->assertStringContainsString("form-action 'self'", $header);
        $this->assertStringContainsString("object-src 'none'", $header);
        $this->assertStringContainsString("script-src-attr 'none'", $header);
        $this->assertStringNotContainsString("script-src-attr 'unsafe-inline'", $header);
    }

    public function testAutoNonceRewritesInlineTagPlaceholders(): void
    {
        $result = $this->get('health');
        $result->assertOK();

        $response = $result->response();
        $response->setContentType('text/html');
        $response->setBody(
            '<html><head><style {csp-style-nonce}>body { color: #000; }</style></head>'
            . '<body><script {csp-script-nonce}>init();</script></body></html>'
        );

        $response->getCSP()->finalize($response);

        $body = (string) $response->getBody();

        $this->assertStringNotContainsString('{csp-script-nonce}', $body);
        $this->assertStringNotContainsString('{csp-style-nonce}', $body);
        $this->assertMatchesRegularExpression('/<script nonce="[^"]+"/', $body);
        $this->assertMatchesRegularExpression('/<style nonce="[^"]+"/', $body);
        $this->assertStringContainsString("'nonce-", $response->getHeaderLine('Content-Security-Policy'));
    }

    public function testUpgradeInsecureRequestsIsOffInTestingAndScopedToProductionInConfig(): void
    {
        $config = config(\Config\ContentSecurityPolicy::class);
        $this->assertFalse($config->upgradeInsecureRequests);

        $src = file_get_contents(APPPATH . 'Config/ContentSecurityPolicy.php');
        $this->assertIsString($src);
        $this->assertStringContainsString(
            "public bool \$upgradeInsecureRequests = (ENVIRONMENT === 'production');",
            $src
        );

        $result = $this->get('health');
        $result->assertOK();
        $response = $result->response();
        $csp = $response->getCSP();
        $csp->upgradeInsecureRequests(true);
        $csp->finalize($response);

        $this->assertStringContainsString(
            'upgrade-insecure-requests',
            $response->getHeaderLine('Content-Security-Policy')
        );
    }

    public function testNoInlineScriptEventHandlersRemainInViews(): void
    {
        $viewDirs = [
            ROOTPATH . 'app/Views',
            ROOTPATH . 'Province/Views',
            ROOTPATH . 'Diocese/Views',
            ROOTPATH . 'Clergy/Views',
            ROOTPATH . 'Parish/Views',
            ROOTPATH . 'Worship/Views',
            ROOTPATH . 'Finance/Views',
            ROOTPATH . 'Volunteer/Views',
            ROOTPATH . 'MemberPortal/Views',
        ];

        $violations = [];
        $pattern = '/\bon(?:click|change|submit|input|keyup|keydown|keypress|blur|focus|load|error|dblclick|mouseover|mouseout|mousedown|mouseup|reset|paste)\s*=\s*["\']/i';

        foreach ($viewDirs as $dir) {
            if (! is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
            foreach ($it as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $contents = (string) file_get_contents($file->getPathname());
                if (preg_match($pattern, $contents) === 1) {
                    $violations[] = str_replace(ROOTPATH, '', $file->getPathname());
                }
            }
        }

        $this->assertSame(
            [],
            $violations,
            'Inline event-handler attributes violate script-src-attr none in: ' . implode(', ', $violations)
        );
    }

    public function testFlaggedDomXssSinksRemainRemediated(): void
    {
        $this->assertFileExists(FCPATH . 'assets/js/ui-delegates.js');

        $tplView = (string) file_get_contents(ROOTPATH . 'Clergy/Views/FollowupWorkflow/templates.php');
        $this->assertStringContainsString('sandbox=""', $tplView);
        $this->assertStringContainsString('bodyHtmlOut.srcdoc', $tplView);
        $this->assertStringNotContainsString('bodyHtmlOut.innerHTML', $tplView);

        $clergyCreate = (string) file_get_contents(ROOTPATH . 'Diocese/Views/Clergy/create.php');
        $parishClergy = (string) file_get_contents(ROOTPATH . 'Parish/Views/Clergy/index.php');
        $this->assertStringContainsString('selected.replaceChildren(badge)', $clergyCreate);
        $this->assertStringContainsString('selected.replaceChildren(badge)', $parishClergy);
        $this->assertStringNotContainsString("selected.innerHTML = '<span", $clergyCreate);
        $this->assertStringNotContainsString("selected.innerHTML = '<span", $parishClergy);

        $manualAttendance = (string) file_get_contents(ROOTPATH . 'app/Views/attendance/manual.php');
        $this->assertStringNotContainsString('${record.full_name}', $manualAttendance);
        $this->assertStringNotContainsString('${record.email', $manualAttendance);
    }
}
