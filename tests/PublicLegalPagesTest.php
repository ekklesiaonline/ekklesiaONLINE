<?php

namespace Tests;

use CodeIgniter\Test\CIUnitTestCase;
use MemberPortal\Controllers\PublicLegal;

class PublicLegalPagesTest extends CIUnitTestCase
{
    public function testPrivacyPolicyRendersGoogleOauthDisclosure(): void
    {
        $html = (new PublicLegal())->privacyPolicy();

        $this->assertStringContainsString('Privacy Policy', $html);
        $this->assertStringContainsString('Google OAuth and the Gmail API', $html);
        $this->assertStringContainsString('openid, email, and gmail.send', $html);
        $this->assertStringContainsString('does not read, scan, index, or analyze', $html);
        $this->assertStringContainsString('Only the refresh token is persisted', $html);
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
}
