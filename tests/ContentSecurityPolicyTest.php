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
        $this->assertStringContainsString("style-src-attr 'none'", $header);
        $this->assertStringNotContainsString("style-src-attr 'unsafe-inline'", $header);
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

    public function testNoInlineStyleAttributesRemainInViews(): void
    {
        $this->assertFileExists(FCPATH . 'assets/css/ui-utilities.css');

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
        $pattern = '/\bstyle\s*=\s*["\']/i';

        foreach ($viewDirs as $dir) {
            if (! is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
            foreach ($it as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $rel = str_replace(ROOTPATH, '', $file->getPathname());
                // Email templates require inline CSS for mail clients; CI4's dev
                // exception template is not served in production.
                if (str_starts_with($rel, 'app/Views/emails/') || $rel === 'app/Views/errors/html/error_exception.php') {
                    continue;
                }
                $contents = (string) file_get_contents($file->getPathname());
                if (preg_match($pattern, $contents) === 1) {
                    $violations[] = $rel;
                }
            }
        }

        $this->assertSame(
            [],
            $violations,
            'Inline style attributes violate style-src-attr none in: ' . implode(', ', $violations)
        );
    }

    public function testFlaggedDomXssSinksRemainRemediated(): void
    {
        $this->assertFileExists(FCPATH . 'assets/js/ui-delegates.js');

        $tplView = (string) file_get_contents(ROOTPATH . 'Clergy/Views/FollowupWorkflow/templates.php');
        libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $dom->loadHTML($tplView);
        libxml_clear_errors();

        $previewFrame = $dom->getElementById('previewBodyHtmlOut');
        $this->assertNotNull($previewFrame, 'previewBodyHtmlOut element must exist.');
        $this->assertSame('iframe', strtolower($previewFrame->tagName));
        $this->assertTrue($previewFrame->hasAttribute('sandbox'));
        $this->assertSame('', $previewFrame->getAttribute('sandbox'));

        $fullPreviewView = (string) file_get_contents(ROOTPATH . 'Clergy/Views/FollowupWorkflow/preview_template.php');
        libxml_use_internal_errors(true);
        $previewDom = new \DOMDocument();
        $previewDom->loadHTML($fullPreviewView);
        libxml_clear_errors();
        $fullFrame = $previewDom->getElementById('htmlPreviewFrame');
        $this->assertNotNull($fullFrame, 'htmlPreviewFrame element must exist.');
        $this->assertSame('iframe', strtolower($fullFrame->tagName));
        $this->assertTrue($fullFrame->hasAttribute('sandbox'));
        $this->assertSame('', $fullFrame->getAttribute('sandbox'));
        $this->assertStringNotContainsString('doc.write(', $fullPreviewView);

        if (! function_exists('shell_exec') || ! function_exists('exec')) {
            $this->markTestSkipped('shell_exec and exec are required for the Node DOM XSS harness.');
        }

        $node = trim((string) @shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('node is required for the Node DOM XSS harness.');
        }

        $harness = ROOTPATH . 'tests/_support/JavaScript/dom_xss_and_delegates_harness.js';
        $this->assertFileExists($harness);

        $output = [];
        $exitCode = 1;
        exec('node ' . escapeshellarg($harness) . ' ' . escapeshellarg(ROOTPATH) . ' 2>&1', $output, $exitCode);

        $this->assertSame(0, $exitCode, "Node DOM XSS harness failed:\n" . implode("\n", $output));
        $this->assertContains('DOM_XSS_HARNESS_OK', $output);
    }
}
