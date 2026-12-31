<?php

use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;

final class PublicHomeViewTest extends CIUnitTestCase
{
    public function testHomeViewRendersPureBootstrapThemeAwareLayout(): void
    {
        $source = file_get_contents(ROOTPATH . 'app/Views/home/index.php');
        $this->assertIsString($source);

        // Guard against earlier unit tests leaving a mocked renderer service behind.
        Services::resetSingle('renderer');
        $html = view('home/index');

        // Pure Bootstrap 5.3 without Tailwind or non-CSP-allowed Google Fonts.
        $this->assertStringContainsString('bootstrap@5.3.3', $html);
        $this->assertStringNotContainsString('tailwindcss', strtolower($html));
        $this->assertStringNotContainsString('fonts.googleapis.com', $html);

        // Strict CSP nonce markers and no inline style/event attributes.
        $this->assertStringContainsString('{csp-style-nonce}', $source);
        $this->assertStringContainsString('{csp-script-nonce}', $source);
        $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html);
        $this->assertDoesNotMatchRegularExpression('/\sonclick\s*=/i', $html);

        // Color-scheme metadata and shared theme toggle contract.
        $this->assertStringContainsString('<meta name="color-scheme" content="light dark">', $html);
        $this->assertStringContainsString('data-bs-theme="light"', $html);
        $this->assertStringContainsString('ekklesiaONLINE-theme', $html);
        $this->assertStringContainsString('id="themeToggleBtn"', $html);
        $this->assertStringContainsString('id="themeToggleIcon"', $html);

        // Canonical app routes and legal/support links (decode CI4 'attr' entity encoding).
        $decodedHtml = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertStringContainsString((string) base_url('login'), $decodedHtml);
        $this->assertStringContainsString((string) base_url('register'), $decodedHtml);
        $this->assertStringContainsString((string) base_url('privacy-policy'), $decodedHtml);
        $this->assertStringContainsString((string) base_url('terms-of-service'), $decodedHtml);
        $this->assertStringContainsString('locale/set/en', $decodedHtml);
        $this->assertStringContainsString('locale/set/es', $decodedHtml);
        $this->assertStringContainsString('locale/set/fr', $decodedHtml);
        $this->assertStringNotContainsString('mailto:privacy@ekklessia.online', $decodedHtml);
        $this->assertStringNotContainsString('Diocesan Support', $decodedHtml);

        // Key page sections and outline-only badge rule within <body>.
        $bodyStart = stripos($html, '<body');
        $this->assertNotFalse($bodyStart);
        $bodyHtml = substr($html, $bodyStart);

        $this->assertStringContainsString('assets/images/brand/eo-mark-dark.png', $decodedHtml);
        $this->assertStringContainsString('assets/images/brand/eo-mark-light.png', $decodedHtml);
        $this->assertStringNotContainsString('bi-building', $bodyHtml);
        $this->assertMatchesRegularExpression('/\.public-header\s*\{[^}]*z-index\s*:\s*\d+/s', $source);
        $this->assertStringNotContainsString('class="public-hero', $bodyHtml);
        $this->assertStringContainsString('id="capabilities"', $bodyHtml);
        $this->assertStringNotContainsString('id="governance"', $bodyHtml);
        $this->assertStringNotContainsString('id="onboarding"', $bodyHtml);
        $this->assertStringContainsString('Church Management System (ChMS)', $decodedHtml);
        $this->assertStringContainsString('Streamline your parish administration, manage members, track attendance.', $decodedHtml);
        $this->assertStringContainsString('Congregation, Families & Portal', $decodedHtml);
        $this->assertStringContainsString('Services, Volunteers & Events', $decodedHtml);
        $this->assertStringContainsString('Visitors & Follow-Up Workflows', $decodedHtml);
        $this->assertStringContainsString('Finance, Vestry & Diocese', $decodedHtml);
        $this->assertStringNotContainsString('Core Parish & Diocesan Capabilities', $decodedHtml);
        $this->assertStringNotContainsString('Onboarding a Diocese or Parish?', $decodedHtml);
        $this->assertStringContainsString('card-public', $bodyHtml);
        $this->assertStringNotContainsString('badge bg-', $bodyHtml);
    }

    public function testHomeLanguageFilesHaveExactKeyParity(): void
    {
        $locales = ['en', 'es', 'fr'];
        $loaded  = [];

        foreach ($locales as $locale) {
            $path = ROOTPATH . 'app/Language/' . $locale . '/Home.php';
            $this->assertFileExists($path);

            $messages = require $path;
            $this->assertIsArray($messages);

            foreach ($messages as $key => $value) {
                $this->assertIsString($key);
                $this->assertIsString($value);
                $this->assertNotSame('', trim($value), "Empty Home language string for {$locale}.{$key}");
            }

            $keys = array_keys($messages);
            sort($keys);
            $loaded[$locale] = $keys;
        }

        $this->assertSame($loaded['en'], $loaded['es'], 'es/Home.php keys must match en/Home.php');
        $this->assertSame($loaded['en'], $loaded['fr'], 'fr/Home.php keys must match en/Home.php');
    }
}
