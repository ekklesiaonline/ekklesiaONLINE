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
 * Regression coverage for the shared Personal Hub navigation and the
 * top-right account menu introduced with the personal-area UX cleanup.
 *
 * @internal
 */
final class PersonalNavigationTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        helper('auth');
        Services::reset(true);
    }

    protected function tearDown(): void
    {
        Services::reset(true);

        parent::tearDown();
    }

    public function testMemberPersonalHubContainsCanonicalNavigationItems(): void
    {
        $this->injectAuthUser(['member'], ['dashboard.view', 'profile.edit']);
        $html = $this->renderPersonalNav('me');

        foreach (['me', 'profile', 'session/devices'] as $path) {
            $this->assertStringContainsString('href="' . esc(base_url($path), 'attr') . '"', $html);
        }

        $this->assertStringContainsString(esc(lang('App.navMyParishLife')), $html);
        $this->assertStringContainsString(esc(lang('App.navProfileSettings')), $html);
        $this->assertStringContainsString(esc(lang('App.navSecurityDevices')), $html);
        $this->assertStringContainsString('bi-house-heart', $html);
        $this->assertStringContainsString('bi-person-gear', $html);
        $this->assertStringContainsString('bi-shield-lock', $html);
        $this->assertStringNotContainsString(lang('Clergy.navMyTransfer'), $html);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('activePathProvider')]
    public function testPersonalHubActiveStateFollowsCurrentPersonalRoute(string $path, string $expectedHref): void
    {
        $this->injectAuthUser(['member', 'clergy'], ['dashboard.view', 'profile.edit']);
        $html = $this->renderPersonalNav($path, ['is_clergy' => true]);

        $this->assertSame(1, substr_count($html, 'aria-current="page"'));
        $this->assertMatchesRegularExpression(
            '/<a class="nav-link text-nowrap active"\s+href="' . preg_quote(esc(base_url($expectedHref), 'attr'), '/') . '"\s+aria-current="page">/s',
            $html
        );
    }

    public static function activePathProvider(): array
    {
        return [
            'parish life dashboard' => ['me', 'me'],
            'profile view' => ['profile', 'profile'],
            'profile edit keeps profile tab active' => ['profile/edit', 'profile'],
            'join parish keeps profile tab active' => ['profile/join-parish', 'profile'],
            'security devices' => ['session/devices', 'session/devices'],
            'clergy transfer' => ['me/clergy-transfer', 'me/clergy-transfer'],
        ];
    }

    public function testParishLifeItemIsHiddenWhenContextIsNotUsable(): void
    {
        $this->injectAuthUser(['member'], ['dashboard.view']);
        $html = $this->renderPersonalNav('profile', [
            'can_access_my_dashboard' => true,
            'show_parish_life_nav' => false,
        ]);

        $this->assertStringNotContainsString('href="' . esc(base_url('me'), 'attr') . '"', $html);
        $this->assertStringContainsString('href="' . esc(base_url('profile'), 'attr') . '"', $html);
    }

    public function testClergyTransferItemIsVisibleOnlyForClergyContext(): void
    {
        $this->injectAuthUser(['member'], ['dashboard.view']);
        $memberHtml = $this->renderPersonalNav('me');
        $this->assertStringNotContainsString('href="' . esc(base_url('me/clergy-transfer'), 'attr') . '"', $memberHtml);

        $this->injectAuthUser(['clergy'], ['dashboard.view']);
        $clergyHtml = $this->renderPersonalNav('me/clergy-transfer', ['is_clergy' => true]);
        $this->assertStringContainsString('href="' . esc(base_url('me/clergy-transfer'), 'attr') . '"', $clergyHtml);
        $this->assertStringContainsString(lang('Clergy.navMyTransfer'), $clergyHtml);
    }

    public function testPendingProfileUsesCompletionDestinationAndLabel(): void
    {
        $this->injectAuthUser(['member'], ['dashboard.view']);
        $html = $this->renderPersonalNav('profile', [
            'profile_nav_url' => 'profile/complete',
            'profile_pending' => true,
        ]);

        $this->assertStringContainsString('href="' . esc(base_url('profile/complete'), 'attr') . '"', $html);
        $this->assertStringContainsString(lang('Profile.completeProfileNow'), $html);
    }

    public function testPersonalPageRenderIncludesSharedNavAndInteractiveAccountMenu(): void
    {
        $this->injectAuthUser(['member'], ['dashboard.view', 'profile.edit']);
        $html = $this->renderSessionDevicesPage();

        $this->assertStringContainsString('personal-hub-nav', $html);
        $this->assertStringContainsString('account-dropdown', $html);
        $this->assertStringContainsString('data-bs-toggle="dropdown"', $html);
        $this->assertStringContainsString('href="' . esc(base_url('session/devices'), 'attr') . '"', $html);
        $this->assertStringContainsString(
            'href="' . esc(base_url('profile/edit') . '?return_to=' . rawurlencode('/session/devices'), 'attr') . '"',
            $html,
            'Editing from a personal-hub page should preserve that page as the post-save context.'
        );
        $this->assertStringContainsString('href="' . esc(base_url('logout'), 'attr') . '"', $html);
        $this->assertStringNotContainsString(esc(lang('App.navDashboard')), $this->extractAccountMenuHtml($html), 'A member landing on /me should not see a duplicate dashboard item.');
        $this->assertStringNotContainsString('href="' . esc(base_url('me/clergy-transfer'), 'attr') . '"', $html);
    }

    public function testAccountMenuIncludesCanonicalTransferForClergyContext(): void
    {
        $this->injectAuthUser(['clergy'], ['dashboard.view', 'profile.edit']);
        $html = $this->renderSessionDevicesPage([
            'is_clergy' => true,
        ]);

        $this->assertStringContainsString('href="' . esc(base_url('me/clergy-transfer'), 'attr') . '"', $html);
        $this->assertStringContainsString(lang('Clergy.navMyTransfer'), $html);
    }

    public function testPendingAccountMenuUsesCompletionLinkAndHidesDirectEdit(): void
    {
        $this->injectAuthUser(['member'], ['dashboard.view', 'profile.edit']);
        $html = $this->renderSessionDevicesPage([
            'profile_nav_url' => 'profile/complete',
            'profile_pending' => true,
        ]);

        $this->assertStringContainsString('href="' . esc(base_url('profile/complete'), 'attr') . '"', $html);
        $this->assertStringContainsString(lang('Profile.completeProfileNow'), $html);
        $this->assertStringNotContainsString('href="' . esc(base_url('profile/edit'), 'attr') . '"', $html);
    }

    public function testPersonalHubNavigationLabelExistsInAllSupportedLocales(): void
    {
        foreach (['en', 'es', 'fr'] as $locale) {
            foreach ([
                'App.personalHubNavigation',
                'App.navMyParishLife',
                'App.navProfileSettings',
                'App.navSecurityDevices',
                'App.navWorkspaceDashboard',
                'App.navAccount',
                'App.navLogout',
                'Profile.editProfile',
                'Profile.completeProfileNow',
                'Clergy.navMyTransfer',
            ] as $key) {
                $label = lang($key, [], $locale);

                $this->assertNotSame($key, $label, $key . ' should be translated for ' . $locale);
                $this->assertNotSame('', trim($label), $key . ' should not be empty for ' . $locale);
            }
        }
    }

    public function testCanonicalPersonalViewsRenderSharedPersonalHubPartial(): void
    {
        foreach ([
            'MemberPortal/Views/MyDashboard/index.php',
            'MemberPortal/Views/Profile/view.php',
            'MemberPortal/Views/Profile/edit.php',
            'MemberPortal/Views/Session/devices.php',
            'MemberPortal/Views/ClergyTransfer/index.php',
        ] as $viewFile) {
            $source = file_get_contents(ROOTPATH . $viewFile);
            $this->assertNotFalse($source);
            $this->assertStringContainsString(
                'partials/_personal_hub_nav',
                $source,
                $viewFile . ' should render the shared Personal Hub navigation.'
            );
        }

        foreach ([
            'MemberPortal/Views/Profile/view.php',
            'MemberPortal/Views/Profile/edit.php',
        ] as $viewFile) {
            $source = file_get_contents(ROOTPATH . $viewFile);
            $this->assertNotFalse($source);
            $this->assertStringNotContainsString(
                'Profile.backToDashboard',
                $source,
                $viewFile . ' should not duplicate the Personal Hub navigation with a dashboard back action.'
            );
            $this->assertStringNotContainsString(
                "base_url('dashboard')",
                $source,
                $viewFile . ' should not retain the redundant dashboard breadcrumb.'
            );
        }
    }

    public function testWorkspaceDashboardAccountLinkUsesResolvedRoleLandingPath(): void
    {
        $this->injectAuthUser(['parishadmin'], ['dashboard.view', 'profile.edit', 'member.view']);
        $html = $this->renderSessionDevicesPage([
            'profile' => [
                'first_name' => 'Parish',
                'last_name' => 'Admin',
            ],
            'role_label' => 'Parish Admin',
            'dashboard_landing_path' => '/parish/dashboard',
        ]);

        $menuHtml = $this->extractAccountMenuHtml($html);
        $this->assertStringContainsString(esc(lang('App.navDashboard')), $menuHtml);
        $this->assertStringContainsString('href="' . esc(base_url('parish/dashboard'), 'attr') . '"', $menuHtml);
    }


    public function testElevatedAccountMenuKeepsWorkspaceButHidesUnavailableParishLife(): void
    {
        $this->injectAuthUser(['dioceseadmin'], ['dashboard.view', 'profile.edit', 'diocese.admin']);
        $html = $this->renderSessionDevicesPage([
            'role_label' => 'Diocesan Admin',
            'dashboard_landing_path' => '/diocese/dashboard',
            'can_access_my_dashboard' => true,
            'show_parish_life_nav' => false,
        ]);

        $this->assertStringContainsString('href="' . esc(base_url('diocese/dashboard'), 'attr') . '"', $html);
        $this->assertStringNotContainsString('href="' . esc(base_url('me'), 'attr') . '"', $html);
        $this->assertStringContainsString('href="' . esc(base_url('profile'), 'attr') . '"', $html);
    }


    public function testAccountMenuHidesWorkspaceLinkWhenLandingContextIsUnavailable(): void
    {
        $this->injectAuthUser(['member'], ['dashboard.view', 'profile.edit']);
        $data = $this->commonLayoutViewData();
        unset($data['dashboard_landing_path']);
        $this->injectRequestPath('session/devices');

        $html = (string) view('MemberPortal\Views\Session/devices', $data);

        $menuHtml = $this->extractAccountMenuHtml($html);
        $this->assertStringNotContainsString(esc(lang('App.navDashboard')), $menuHtml);
        $this->assertStringContainsString('href="' . esc(base_url('profile'), 'attr') . '"', $menuHtml);
    }

    public function testWorkspaceAccountMenuEditLinkDoesNotInventPersonalReturnContext(): void
    {
        $this->injectAuthUser(['parishadmin'], ['dashboard.view', 'profile.edit', 'member.view']);
        $this->injectRequestPath('parish/dashboard');

        $html = (string) view('MemberPortal\Views\Session/devices', $this->commonLayoutViewData([
            'dashboard_landing_path' => '/parish/dashboard',
        ]));

        $this->assertStringContainsString('href="' . esc(base_url('profile/edit'), 'attr') . '"', $html);
        $this->assertStringNotContainsString('return_to=', $html);
    }

    public function testWorkspaceAccountMenuEditLinkDoesNotInventPersonalReturnContext(): void
    {
        $this->injectAuthUser(['parishadmin'], ['dashboard.view', 'profile.edit', 'member.view']);
        $this->injectRequestPath('parish/dashboard');

        $html = (string) view('MemberPortal\Views\Session/devices', $this->commonLayoutViewData([
            'dashboard_landing_path' => '/parish/dashboard',
        ]));

        $this->assertStringContainsString('href="' . esc(base_url('profile/edit'), 'attr') . '"', $html);
        $this->assertStringNotContainsString('return_to=', $html);
    }

    public function testTopRightAccountMenuStructureAndLanguageIcon(): void
    {
        $layout = file_get_contents(APPPATH . 'Views/layouts/main.php');
        $partial = file_get_contents(APPPATH . 'Views/partials/_account_menu.php');
        $sharedCss = file_get_contents(ROOTPATH . 'public/assets/css/ui-utilities.css');

        $this->assertNotFalse($layout);
        $this->assertNotFalse($partial);
        $this->assertNotFalse($sharedCss);
        $this->assertStringContainsString('partials/_account_menu', $layout);

        foreach ([
            'account-dropdown',
            'account-toggle-btn',
            'account-avatar-img',
            'account-avatar-fallback',
            'data-img-fallback="next"',
            'account-menu-header',
            'account-menu-name',
            'data-bs-toggle="dropdown"',
            "base_url('me')",
            "base_url('profile/edit')",
            "base_url('session/devices')",
            "base_url('me/clergy-transfer')",
            "base_url('logout')",
            'navDashboard',
        ] as $needle) {
            $this->assertStringContainsString($needle, $partial);
        }

        $this->assertSame(2, substr_count($layout, 'bi-globe2'), 'Language selector and menu items should use the globe icon.');
        $this->assertSame(0, substr_count($layout, 'bi-person-circle'), 'The person icon belongs to the shared account-menu partial.');
        $this->assertSame(0, substr_count($partial, 'bi-person-circle'), 'The account toggle should render an avatar or monogram instead of a person icon.');
        $this->assertStringNotContainsString('badge text-bg-secondary', $partial, 'The account role badge should follow outline-first badge styling.');

        foreach (['account-toggle-btn', 'account-avatar-img', 'account-avatar-fallback', 'account-menu', 'account-menu-header', 'personal-hub-nav'] as $cssSelector) {
            $this->assertStringContainsString($cssSelector, $sharedCss);
        }
    }

    public function testAccountMenuRendersPhotoThumbnailAndDropdownIdentityHeader(): void
    {
        $this->injectAuthUser(['dioceseadmin'], ['dashboard.view', 'profile.edit', 'diocese.admin']);
        $html = $this->renderSessionDevicesPage([
            'profile' => [
                'first_name' => 'Elena',
                'last_name' => 'Vargas',
                'profile_picture' => 'profile/5/avatar/elena.jpg',
            ],
            'role_label' => 'Diocesan Administrator',
            'dashboard_landing_path' => '/diocese/dashboard',
        ]);

        $toggleHtml = $this->extractAccountToggleHtml($html);
        $this->assertStringContainsString('src="' . esc(base_url('media/profile-picture/5'), 'attr') . '"', $toggleHtml);
        $this->assertStringContainsString('class="account-avatar-img"', $toggleHtml);
        $this->assertStringContainsString('data-img-fallback="next"', $toggleHtml);
        $this->assertStringContainsString('<span class="account-avatar-fallback d-none"', $toggleHtml);
        $this->assertStringContainsString('>E</span>', $toggleHtml);

        $toggleVisibleText = trim(strip_tags($toggleHtml));
        $this->assertSame('E', $toggleVisibleText);
        $this->assertStringNotContainsString('Diocesan Administrator', $toggleHtml);

        $menuHtml = $this->extractAccountMenuHtml($html);
        $this->assertStringContainsString('account-menu-header', $menuHtml);
        $headerPos = strpos($menuHtml, 'Elena Vargas');
        $rolePos = strpos($menuHtml, 'Diocesan Administrator');
        $dashboardPos = strpos($menuHtml, esc(lang('App.navDashboard')));
        $profilePos = strpos($menuHtml, esc(lang('App.navProfileSettings')));

        $this->assertNotFalse($headerPos);
        $this->assertNotFalse($rolePos);
        $this->assertNotFalse($dashboardPos);
        $this->assertNotFalse($profilePos);
        $this->assertLessThan($rolePos, $headerPos);
        $this->assertLessThan($dashboardPos, $rolePos);
        $this->assertLessThan($profilePos, $dashboardPos);
    }

    public function testAccountMenuRendersUnicodeInitialMonogramWhenNoProfilePicture(): void
    {
        $this->injectAuthUser(['member'], ['dashboard.view', 'profile.edit']);
        $html = $this->renderSessionDevicesPage([
            'profile' => [
                'first_name' => 'Álvaro',
                'last_name' => 'Núñez',
                'profile_picture' => '',
            ],
            'role_label' => 'Member',
        ]);

        $toggleHtml = $this->extractAccountToggleHtml($html);
        $this->assertStringNotContainsString('account-avatar-img', $toggleHtml);
        $this->assertStringContainsString('<span class="account-avatar-fallback"', $toggleHtml);
        $this->assertStringContainsString('>Á</span>', $toggleHtml);
        $this->assertSame('Á', trim(strip_tags($toggleHtml)));

        $menuHtml = $this->extractAccountMenuHtml($html);
        $this->assertStringContainsString('account-menu-header', $menuHtml);
        $this->assertStringContainsString('Álvaro Núñez', $menuHtml);
        $this->assertStringContainsString('Member', $menuHtml);
    }

    public function testActiveModuleLayoutsUseSharedAccountMenuAndGlobeLanguageIcon(): void
    {
        foreach ([
            'Clergy/Views/layouts/main.php',
            'Diocese/Views/layouts/main.php',
            'Finance/Views/layouts/main.php',
            'Province/Views/layouts/main.php',
            'Volunteer/Views/layouts/main.php',
            'Worship/Views/layouts/main.php',
        ] as $layoutFile) {
            $source = file_get_contents(ROOTPATH . $layoutFile);
            $this->assertNotFalse($source);
            $this->assertStringContainsString('partials/_account_menu', $source, $layoutFile . ' should use the shared account menu.');
            $this->assertSame(2, substr_count($source, 'bi-globe2'), $layoutFile . ' should use the globe icon for language controls.');
            $this->assertSame(0, substr_count($source, 'bi-person-circle'), $layoutFile . ' should not retain a static user badge.');
            $this->assertStringNotContainsString('badge text-bg-secondary', $source);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('moduleLayoutProvider')]
    public function testModuleLayoutRendersSharedInteractiveAccountMenu(string $layoutView): void
    {
        $this->injectAuthUser(['parishadmin'], ['dashboard.view', 'profile.edit', 'member.view']);
        $this->injectRequestPath('parish/dashboard');

        $html = (string) view($layoutView, $this->commonLayoutViewData([
            'dashboard_landing_path' => '/parish/dashboard',
            'role_label' => 'Parish Admin',
            'profile' => [
                'first_name' => 'Parish',
                'last_name' => 'Admin',
            ],
        ]));

        $this->assertStringContainsString('account-dropdown', $html);
        $this->assertStringContainsString('data-bs-toggle="dropdown"', $html);
        $this->assertStringContainsString('href="' . esc(base_url('parish/dashboard'), 'attr') . '"', $html);
        $this->assertStringContainsString('href="' . esc(base_url('session/devices'), 'attr') . '"', $html);
        $this->assertStringContainsString('bi-globe2', $html);
        $this->assertStringContainsString('Parish Admin', $html);
    }

    public static function moduleLayoutProvider(): array
    {
        return [
            'clergy workspace' => ['Clergy\Views\layouts/main'],
            'diocese workspace' => ['Diocese\Views\layouts/main'],
            'finance workspace' => ['Finance\Views\layouts/main'],
            'province workspace' => ['Province\Views\layouts/main'],
            'volunteer workspace' => ['Volunteer\Views\layouts/main'],
            'worship workspace' => ['Worship\Views\layouts/main'],
        ];
    }

    private function extractAccountToggleHtml(string $html): string
    {
        if (preg_match('/<button\s+class="btn account-toggle-btn".*?<\/button>/s', $html, $matches) === 1) {
            return $matches[0];
        }

        return '';
    }

    private function extractAccountMenuHtml(string $html): string
    {
        if (preg_match('/<ul\s+class="dropdown-menu dropdown-menu-end account-menu shadow-sm">.*?<\/ul>/s', $html, $matches) === 1) {
            return $matches[0];
        }

        return '';
    }

    /**
     * @param array<string,mixed> $overrides
     */
    private function renderSessionDevicesPage(array $overrides = []): string
    {
        $this->injectRequestPath('session/devices');

        return (string) view('MemberPortal\Views\Session/devices', $this->commonLayoutViewData($overrides));
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function commonLayoutViewData(array $overrides = []): array
    {
        return array_merge([
            'title' => esc(lang('App.navSecurityDevices')),
            'page_title' => esc(lang('App.navSecurityDevices')),
            'devices' => [],
            'currentDeviceId' => null,
            'profile' => [
                'first_name' => 'Personal',
                'last_name' => 'Member',
            ],
            'parish' => [],
            'scope_icon' => 'bi-parish',
            'scope_name' => 'All Parishes',
            'role_label' => 'Member',
            'can_view_diocesan_transfers' => false,
            'can_access_my_dashboard' => true,
            'show_parish_life_nav' => true,
            'can_edit_profile' => true,
            'is_clergy' => false,
            'profile_nav_url' => 'profile',
            'profile_pending' => false,
            'dashboard_landing_path' => '/me',
            'pending_registrations_sidebar_count' => 0,
        ], $overrides);
    }

    /**
     * @param array<string,mixed> $overrides
     */
    private function renderPersonalNav(string $path, array $overrides = []): string
    {
        $this->injectRequestPath($path);

        $data = array_merge([
            'can_access_my_dashboard' => true,
            'show_parish_life_nav' => true,
            'is_clergy' => false,
            'profile_nav_url' => 'profile',
            'profile_pending' => false,
        ], $overrides);

        return (string) view('MemberPortal\Views\partials/_personal_hub_nav', $data);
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

    /**
     * @param string[] $groups
     * @param string[] $permissions
     */
    private function injectAuthUser(array $groups, array $permissions): void
    {
        $fakeUser = new class($groups, $permissions) extends User {
            public function __construct(private array $groups, private array $permissions)
            {
                $this->attributes['id'] = 5;
                $this->attributes['username'] = 'personal.nav';
                $this->attributes['email'] = 'personal.nav@example.com';
            }

            public function inGroup(string ...$groups): bool
            {
                foreach ($groups as $group) {
                    if (in_array($group, $this->groups, true)) {
                        return true;
                    }
                }

                return false;
            }

            public function can(string ...$permissions): bool
            {
                foreach ($permissions as $permission) {
                    if (!in_array($permission, $this->permissions, true)) {
                        return false;
                    }
                }

                return true;
            }
        };

        $auth = new class($fakeUser) extends Auth {
            public function __construct(private User $fakeUser)
            {
            }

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
                return 5;
            }

            public function user(): User
            {
                return $this->fakeUser;
            }
        };

        Services::injectMock('auth', $auth);
    }
}
