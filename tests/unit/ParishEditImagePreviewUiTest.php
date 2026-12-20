<?php

use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App as AppConfig;
use Config\Services;

/**
 * Regression coverage for in-place logo & banner previews in Diocese/Views/Parishes/edit.php
 * and mirrored rule/skill documentation between .agents/ and .devin/.
 *
 * @internal
 */
final class ParishEditImagePreviewUiTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        helper(['auth', 'form', 'url']);
        Services::reset(true);
    }

    protected function tearDown(): void
    {
        Services::reset(true);

        parent::tearDown();
    }

    public function testLogoAndBannerPlaceholdersRenderWithoutEmptySrcOrBottomPreviewBoxes(): void
    {
        $html = $this->renderEditView([
            'logo' => '',
            'banner' => '',
        ]);

        $this->assertStringContainsString('id="parishLogoDisplay"', $html);
        $this->assertStringContainsString('id="parishLogoPlaceholder"', $html);
        $this->assertStringContainsString('id="parishLogoPreviewBadge"', $html);
        $this->assertMatchesRegularExpression(
            '/<img\b[^>]*class="[^"]*\bd-none\b[^"]*"[^>]*id="currentParishLogo"/s',
            $html
        );
        $this->assertDoesNotMatchRegularExpression('/<img\b[^>]*id="currentParishLogo"[^>]*\ssrc="/s', $html);
        $this->assertDoesNotMatchRegularExpression('/<img\b[^>]*id="currentParishLogo"[^>]*data-img-fallback="next"/s', $html);
        $this->assertMatchesRegularExpression(
            '/<div\s+class="border bg-body-secondary[^"]*"\s+id="parishLogoPlaceholder">/s',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<div\s+class="[^"]*\bd-none\b[^"]*"\s+id="parishLogoPlaceholder">/s',
            $html
        );

        $this->assertStringContainsString('id="parishBannerDisplay"', $html);
        $this->assertStringContainsString('id="parishBannerPlaceholder"', $html);
        $this->assertStringContainsString('id="parishBannerPreviewBadge"', $html);
        $this->assertMatchesRegularExpression(
            '/<img\b[^>]*class="[^"]*\bd-none\b[^"]*"[^>]*id="currentParishBanner"/s',
            $html
        );
        $this->assertDoesNotMatchRegularExpression('/<img\b[^>]*id="currentParishBanner"[^>]*\ssrc="/s', $html);
        $this->assertDoesNotMatchRegularExpression('/<img\b[^>]*id="currentParishBanner"[^>]*data-img-fallback="next"/s', $html);
        $this->assertDoesNotMatchRegularExpression(
            '/<div\s+class="[^"]*\bd-none\b[^"]*"\s+id="parishBannerPlaceholder">/s',
            $html
        );

        foreach (['logo_preview_box', 'logo_preview_img', 'banner_preview_box', 'banner_preview_img', 'style.display'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $html);
        }
    }

    public function testExistingLogoAndBannerRenderWithOriginalSrcAndFallback(): void
    {
        $html = $this->renderEditView([
            'id' => 1406,
            'logo' => 'parish/1406/logo/logo.png',
            'banner' => 'parish/1406/banner/banner.jpg',
        ]);

        $expectedLogoUrl = esc(base_url('media/parish-logo/1406'), 'attr');
        $expectedBannerUrl = esc(base_url('media/parish-banner/1406'), 'attr');

        $this->assertMatchesRegularExpression(
            '/<img\s+src="' . preg_quote($expectedLogoUrl, '/') . '"[^>]*id="currentParishLogo"[^>]*data-original-src="' . preg_quote($expectedLogoUrl, '/') . '"[^>]*data-img-fallback="next"/s',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<img\b[^>]*class="[^"]*\bd-none\b[^"]*"[^>]*id="currentParishLogo"/s',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/<div\s+class="[^"]*\bd-none\b[^"]*"\s+id="parishLogoPlaceholder">/s',
            $html
        );

        $this->assertMatchesRegularExpression(
            '/<img\s+src="' . preg_quote($expectedBannerUrl, '/') . '"[^>]*id="currentParishBanner"[^>]*data-original-src="' . preg_quote($expectedBannerUrl, '/') . '"[^>]*data-img-fallback="next"/s',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<img\b[^>]*class="[^"]*\bd-none\b[^"]*"[^>]*id="currentParishBanner"/s',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/<div\s+class="[^"]*\bd-none\b[^"]*"\s+id="parishBannerPlaceholder">/s',
            $html
        );

        $this->assertStringContainsString('id="remove_banner"', $html);
        $this->assertStringContainsString("clearCheckboxId: 'remove_banner'", $html);
    }

    public function testLogoAndBannerValidationErrorsRenderInlineWarnings(): void
    {
        $logoError = 'The file must be 2 MB or smaller.';
        $bannerError = 'The file type is not allowed. Accepted types: JPG, PNG, GIF, WEBP.';

        session()->setFlashdata('errors', [
            'logo' => $logoError,
            'banner' => $bannerError,
        ]);

        try {
            $html = $this->renderEditView([
                'id' => 1406,
                'logo' => '',
                'banner' => '',
            ]);

            $this->assertMatchesRegularExpression('/<input\b[^>]*class="[^"]*\bis-invalid\b[^"]*"[^>]*id="logo_upload"/s', $html);
            $this->assertMatchesRegularExpression('/<input\b[^>]*class="[^"]*\bis-invalid\b[^"]*"[^>]*id="banner_upload"/s', $html);
            $this->assertStringContainsString('<div class="invalid-feedback d-block">' . esc($logoError) . '</div>', $html);
            $this->assertStringContainsString('<div class="invalid-feedback d-block">' . esc($bannerError) . '</div>', $html);
        } finally {
            session()->remove('errors');
        }
    }

    public function testImageUploadRuleAndSkillAreMirroredBetweenAgentsAndDevin(): void
    {
        $agentsRule = file_get_contents(ROOTPATH . '.agents/rules/views.md');
        $devinRule = file_get_contents(ROOTPATH . '.devin/rules/views.md');
        $this->assertNotFalse($agentsRule);
        $this->assertSame($agentsRule, $devinRule);
        $this->assertStringContainsString('## Image Upload & In-Place Preview', $agentsRule);

        $agentsSkill = file_get_contents(ROOTPATH . '.agents/skills/image-upload-preview/SKILL.md');
        $devinSkill = file_get_contents(ROOTPATH . '.devin/skills/image-upload-preview/SKILL.md');
        $this->assertNotFalse($agentsSkill);
        $this->assertSame($agentsSkill, $devinSkill);
        $this->assertStringContainsString('name: image-upload-preview', $agentsSkill);
    }

    /**
     * @param array<string, mixed> $parishOverrides
     */
    private function renderEditView(array $parishOverrides = []): string
    {
        $this->injectAuthUser();
        $this->injectRequestPath('parish_list/edit/1406');

        $parish = array_merge([
            'id' => 1406,
            'name' => 'St. Mark Parish',
            'parish_ueid' => '12345678',
            'province_id' => 1,
            'diocese_id' => 2,
            'diocese_name' => 'Diocese of Example',
            'tax_id' => '',
            'logo' => '',
            'banner' => '',
            'street' => '',
            'city' => '',
            'state' => '',
            'zip' => '',
            'county' => '',
            'country' => 'United States',
            'mailing_street' => '',
            'mailing_city' => '',
            'mailing_state' => '',
            'mailing_zip' => '',
            'mailing_county' => '',
            'mailing_country' => 'United States',
            'email' => '',
            'phone' => '',
            'website' => '',
            'address' => '',
        ], $parishOverrides);

        return (string) view('Diocese\Views\Parishes/edit', [
            'title' => 'Edit Parish',
            'page_title' => 'Edit Parish',
            'parish' => $parish,
            'profile' => [
                'first_name' => 'Admin',
                'last_name' => 'User',
            ],
            'header_profile' => [
                'first_name' => 'Admin',
                'last_name' => 'User',
            ],
            'scope_icon' => 'bi-building',
            'scope_name' => 'Diocese of Example',
            'role_label' => 'Diocesan Administrator',
            'profile_nav_url' => 'profile',
            'dashboard_url' => 'diocese/dashboard',
            'dashboard_landing_path' => '/diocese/dashboard',
            'profile_pending' => false,
            'can_view_diocesan_transfers' => false,
            'pending_registrations_sidebar_count' => 0,
            'provinces' => [],
            'diocesesByProvince' => [],
            'isProvinceAdmin' => false,
            'canEditOfficial' => true,
            'canEditIdentity' => false,
            'canEditTaxId' => true,
        ]);
    }

    private function injectRequestPath(string $path): void
    {
        $request = new IncomingRequest(
            new AppConfig(),
            new SiteURI(config('App'), ltrim($path, '/')),
            null,
            new UserAgent()
        );
        $request->setGlobal('get', []);
        Services::injectMock('request', $request);
    }

    private function injectAuthUser(): void
    {
        $fakeUser = new class extends User {
            public function __construct()
            {
                parent::__construct([
                    'id' => 7,
                    'username' => 'diocesan.admin',
                    'email' => 'diocesan.admin@example.org',
                    'active' => 1,
                ]);
            }

            public function inGroup(string ...$groups): bool
            {
                return in_array('dioceseadmin', $groups, true);
            }

            public function can(string ...$permissions): bool
            {
                return true;
            }
        };

        $auth = new class($fakeUser) extends Auth {
            public function __construct(private User $fakeUser) {}

            public function setAuthenticator(?string $alias = null): self
            {
                return $this;
            }

            public function loggedIn(): bool
            {
                return true;
            }

            public function id(): int
            {
                return 7;
            }

            public function user(): ?User
            {
                return $this->fakeUser;
            }
        };

        Services::injectMock('auth', $auth);
    }
}
