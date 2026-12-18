<?php

namespace Tests;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;
use MemberPortal\Controllers\PublicLegal;
use MemberPortal\Controllers\PublicSitemap;

class PublicLegalPagesTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    public function testPrivacyPolicyRendersExpandedDisclosures(): void
    {
        $html = (new PublicLegal())->privacyPolicy();

        $this->assertStringContainsString('Privacy Policy', $html);
        $this->assertStringContainsString('Scope, roles, and key definitions', $html);
        $this->assertStringContainsString('Sensitive personal information includes', $html);
        $this->assertStringContainsString('Cookies, sessions, and device recognition', $html);
        $this->assertStringContainsString('ci_session', $html);
        $this->assertStringContainsString('Google OAuth, the Gmail API, and integrations', $html);
        $this->assertStringContainsString('openid, email, and gmail.send', $html);
        $this->assertStringContainsString('does not read, scan, index, or analyze', $html);
        $this->assertStringContainsString('Only the refresh token is persisted', $html);
        $this->assertStringContainsString('does not sell personal information, share it for cross-context behavioral advertising', $html);
        $this->assertStringContainsString('Backup copies are deleted according to backup rotation schedules', $html);
        $this->assertStringContainsString('Third-party websites and services', $html);
        $this->assertStringContainsString('privacy@ekklessia.online', $html);
    }

    public function testTermsOfServiceRenderChurchDataAndGoogleTerms(): void
    {
        $html = (new PublicLegal())->termsOfService();

        $this->assertStringContainsString('Terms of Service', $html);
        $this->assertStringContainsString('Church and user responsibilities', $html);
        $this->assertStringContainsString('Google OAuth and connected services', $html);
        $this->assertStringContainsString('does not determine membership, ordination, canonical standing', $html);
        $this->assertStringContainsString('privacy@ekklessia.online', $html);
    }

    public function testSitemapXmlIsValidAndListsCanonicalPublicPages(): void
    {
        $controller = new PublicSitemap();
        $controller->initController(
            Services::request(),
            Services::response(),
            Services::logger(),
        );

        $response = $controller->index();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/xml; charset=UTF-8', $response->getHeaderLine('Content-Type'));

        $body = (string) $response->getBody();
        $xml = simplexml_load_string($body);
        $this->assertInstanceOf(\SimpleXMLElement::class, $xml);
        $xml->registerXPathNamespace('sm', 'http://www.sitemaps.org/schemas/sitemap/0.9');

        $locs = array_map(
            static fn (\SimpleXMLElement $node): string => (string) $node,
            $xml->xpath('/sm:urlset/sm:url/sm:loc') ?: [],
        );

        $this->assertSame([
            (string) base_url(),
            (string) base_url('login'),
            (string) base_url('register'),
            (string) base_url('privacy-policy'),
            (string) base_url('terms-of-service'),
        ], $locs);
    }

    public function testSitemapRouteReturnsXmlOverHttp(): void
    {
        $result = $this->get('sitemap.xml');

        $result->assertStatus(200);
        $this->assertStringContainsString('application/xml', $result->response()->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">', (string) $result->getBody());
    }

    public function testSitemapRouteRobotsAndPublicFilterExemptionsAreWired(): void
    {
        $memberPortalRoutes = file_get_contents(ROOTPATH . 'MemberPortal/Config/Routes.php');
        $rootRoutes = file_get_contents(ROOTPATH . 'app/Config/Routes.php');
        $filters = file_get_contents(ROOTPATH . 'app/Config/Filters.php');
        $maintenance = file_get_contents(ROOTPATH . 'app/Filters/MaintenanceMode.php');
        $robots = file_get_contents(ROOTPATH . 'public/robots.txt');

        $this->assertNotFalse($memberPortalRoutes);
        $this->assertNotFalse($rootRoutes);
        $this->assertNotFalse($filters);
        $this->assertNotFalse($maintenance);
        $this->assertNotFalse($robots);

        $this->assertStringContainsString("get('sitemap.xml'", $memberPortalRoutes);
        $this->assertStringContainsString("head('sitemap.xml'", $memberPortalRoutes);
        $this->assertStringContainsString('PublicSitemap::index', $memberPortalRoutes);
        $this->assertStringNotContainsString('PublicSitemap::index', $rootRoutes);
        $this->assertSame(6, substr_count($filters, "'sitemap.xml'"));
        $this->assertStringContainsString("'sitemap.xml'", $maintenance);
        $this->assertStringContainsString('Sitemap: https://ekklessia.online/sitemap.xml', $robots);
    }

    public function testLegalRoutesAreOwnedByMemberPortalModule(): void
    {
        $memberPortalRoutes = file_get_contents(ROOTPATH . 'MemberPortal/Config/Routes.php');
        $rootRoutes = file_get_contents(ROOTPATH . 'app/Config/Routes.php');

        $this->assertNotFalse($memberPortalRoutes);
        $this->assertNotFalse($rootRoutes);
        $this->assertStringContainsString("get('privacy-policy'", $memberPortalRoutes);
        $this->assertStringContainsString("get('terms-of-service'", $memberPortalRoutes);
        $this->assertStringContainsString('PublicLegal::privacyPolicy', $memberPortalRoutes);
        $this->assertStringContainsString('PublicLegal::termsOfService', $memberPortalRoutes);
        $this->assertStringNotContainsString('PublicLegal::privacyPolicy', $rootRoutes);
        $this->assertStringNotContainsString('PublicLegal::termsOfService', $rootRoutes);
    }

    public function testPublicHomeFooterLinksToLegalDocuments(): void
    {
        $home = file_get_contents(ROOTPATH . 'app/Views/home/index.php');

        $this->assertNotFalse($home);
        $this->assertStringContainsString("base_url('privacy-policy')", $home);
        $this->assertStringContainsString("base_url('terms-of-service')", $home);
    }

    public function testLegalTranslationsKeepKeyParity(): void
    {
        $english = require ROOTPATH . 'app/Language/en/Legal.php';

        foreach (['es', 'fr'] as $locale) {
            $translations = require ROOTPATH . 'app/Language/' . $locale . '/Legal.php';
            $this->assertSame(array_keys($english), array_keys($translations), 'Legal translation keys diverged for locale: ' . $locale);
        }
    }

    public function testSecurityTxtServesRfc9116MetadataAndRouteIsWired(): void
    {
        $response = (new PublicLegal())->securityTxt();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/plain; charset=UTF-8', $response->getHeaderLine('Content-Type'));

        $body = (string) $response->getBody();
        $this->assertStringContainsString('Contact: https://github.com/ekklesiaonline/ekklesiaONLINE/security/advisories/new', $body);
        $this->assertStringContainsString('Contact: mailto:privacy@ekklessia.online', $body);
        $this->assertStringContainsString('Expires:', $body);
        $this->assertStringContainsString('Preferred-Languages: en, es, fr', $body);
        $this->assertStringContainsString('Canonical: https://ekklessia.online/.well-known/security.txt', $body);
        $this->assertStringContainsString('Policy: https://github.com/ekklesiaonline/ekklesiaONLINE/blob/main/SECURITY.md', $body);

        $memberPortalRoutes = file_get_contents(ROOTPATH . 'MemberPortal/Config/Routes.php');
        $this->assertNotFalse($memberPortalRoutes);
        $this->assertStringContainsString("get('.well-known/security.txt'", $memberPortalRoutes);
        $this->assertStringContainsString("get('security.txt'", $memberPortalRoutes);
        $this->assertStringContainsString('PublicLegal::securityTxt', $memberPortalRoutes);
    }

    public function testSecurityPolicyDocumentAlignsWithRuleCrossReferences(): void
    {
        $policy = file_get_contents(ROOTPATH . 'SECURITY.md');

        $this->assertNotFalse($policy);
        $this->assertStringContainsString('## 3.', $policy);
        $this->assertStringContainsString('## 4.', $policy);
        $this->assertStringContainsString('## 5.', $policy);
        $this->assertStringContainsString('Shield 1.5', $policy);
        $this->assertStringContainsString('privacy@ekklessia.online', $policy);
        $this->assertStringContainsString('encryption:rotate', $policy);
        $this->assertStringContainsString('encryption:rehash-indexes', $policy);
        $this->assertStringContainsString('encryption:audit', $policy);
        $this->assertStringNotContainsString('ekklesiaonline.org', $policy);
    }
}
