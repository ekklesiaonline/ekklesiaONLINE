<?php

use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;

final class TopHeaderPartialTest extends CIUnitTestCase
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

    public function testUserMenuRendersAvatarContextLinksAndPostLogout(): void
    {
        $this->injectAuthUser($this->newHeaderUser());

        $html = $this->renderHeader();

        $unescapedHtml = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $this->assertStringContainsString('app-header-user-menu', $html);
        $this->assertStringContainsString('top-header-meta', $html);
        $this->assertStringContainsString('media/profile-picture/42', $unescapedHtml);
        $this->assertStringContainsString('Alexander Pierce', $html);
        $this->assertStringContainsString('Parish Admin', $html);
        $this->assertStringContainsString('All Saints', $html);
        $this->assertStringContainsString(lang('Profile.memberSince'), $html);
        $this->assertStringContainsString('href="' . base_url('parish/dashboard') . '"', $unescapedHtml);
        $this->assertStringContainsString('href="' . base_url('session/devices') . '"', $unescapedHtml);
        $this->assertStringContainsString('href="' . base_url('profile') . '"', $unescapedHtml);
        $this->assertStringContainsString('href="' . base_url('profile/edit') . '"', $unescapedHtml);
        $this->assertStringContainsString(lang('Profile.editProfile'), $html);
        $this->assertStringNotContainsString('id="pendingCallsBadge"', $html);
        $this->assertStringContainsString('<form method="post" action="' . base_url('logout') . '"', $html);
        $this->assertStringContainsString('name="csrf_token"', $html);
        $this->assertStringNotContainsString('href="' . base_url('logout') . '"', $html);
        $this->assertStringNotContainsString('bi-person-circle', $html);
    }

    public function testUserMenuFallsBackToInitialsWithoutProfilePicture(): void
    {
        $this->injectAuthUser($this->newHeaderUser());

        $html = $this->renderHeader([
            'header_profile' => [
                'first_name' => 'Alexander',
                'last_name' => 'Pierce',
                'created_at' => '2023-11-10 12:00:00',
                'updated_at' => '2026-12-01 10:00:00',
            ],
        ]);

        $this->assertStringContainsString('app-header-user-fallback', $html);
        $this->assertStringContainsString('>AP</span>', $html);
        $this->assertStringNotContainsString('media/profile-picture/42', $html);
    }

    public function testUserMenuUsesHeaderProfileWhenPageProfileIsAnotherPerson(): void
    {
        $this->injectAuthUser($this->newHeaderUser());

        $html = $this->renderHeader([
            'profile' => [
                'first_name' => 'Zoe',
                'last_name' => 'Subject',
                'profile_picture' => 'profile/99/avatar/2026/12/other.jpg',
            ],
        ]);

        $this->assertStringContainsString('Alexander Pierce', $html);
        $this->assertStringContainsString('media/profile-picture/42', html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $this->assertStringNotContainsString('Zoe Subject', $html);
        $this->assertStringNotContainsString('media/profile-picture/99', $html);
    }

    public function testUserMenuLazyLoadsProfileWhenControllerOmitsIt(): void
    {
        $userId = 424242;
        $db = db_connect('tests');
        $db->table('profile')->where('user_id', $userId)->delete();
        $db->table('profile')->insert([
            'user_id' => $userId,
            'first_name' => 'Alexander',
            'last_name' => 'Pierce',
            'profile_picture' => 'profile/424242/avatar/2026/12/portrait.jpg',
            'created_at' => '2023-11-10 12:00:00',
            'updated_at' => '2026-12-01 10:00:00',
        ]);

        $this->injectAuthUser($this->newHeaderUser($userId));

        try {
            $html = (string) view('partials/_top_header', [
                'page_title' => 'Dashboard',
                'scope_icon' => 'bi-building',
                'scope_name' => 'All Saints',
                'role_label' => 'Parish Admin',
                'profile_nav_url' => 'profile',
                'dashboard_url' => 'parish/dashboard',
                'profile_pending' => false,
            ]);

            $this->assertStringContainsString('media/profile-picture/' . $userId, html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $this->assertStringContainsString('Alexander Pierce', $html);
            $this->assertStringNotContainsString('<span class="app-header-user-fallback" aria-hidden="true">AP</span>', $html);
        } finally {
            $db->table('profile')->where('user_id', $userId)->delete();
        }
    }

    public function testPendingProfileUsesCompleteProfileAction(): void
    {
        $this->injectAuthUser($this->newHeaderUser());

        $html = $this->renderHeader([
            'profile_nav_url' => 'profile/complete',
            'profile_pending' => true,
        ]);

        $unescapedHtml = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertStringContainsString('href="' . base_url('profile/complete') . '"', $unescapedHtml);
        $this->assertStringContainsString(lang('Profile.completeProfileNow'), $html);
        $this->assertStringContainsString(lang('App.statusPending'), $html);
        $this->assertStringNotContainsString('href="' . base_url('profile/edit') . '"', $unescapedHtml);
    }

    public function testMainLayoutRendersSharedHeaderPartial(): void
    {
        $this->injectAuthUser($this->newHeaderUser());

        $html = (string) view('layouts/main', [
            'page_title' => 'Dashboard',
            'profile' => [],
            'scope_icon' => 'bi-building',
            'scope_name' => 'All Saints',
            'role_label' => '',
            'profile_nav_url' => 'profile',
            'dashboard_url' => 'me',
            'profile_pending' => false,
            'can_view_diocesan_transfers' => false,
        ]);

        $this->assertStringContainsString('app-header-user-menu', $html);
        $this->assertStringContainsString('assets/css/app-header.css', $html);
        $this->assertStringNotContainsString('id="pendingCallsBadge"', $html);

        $clergyHtml = (string) view('Clergy\\Views\\layouts/main', [
            'page_title' => 'Dashboard',
            'profile' => [],
            'scope_icon' => 'bi-building',
            'scope_name' => 'All Saints',
            'role_label' => '',
            'profile_nav_url' => 'profile',
            'dashboard_url' => 'me',
            'profile_pending' => false,
            'can_view_diocesan_transfers' => false,
        ]);

        $this->assertStringContainsString('app-header-user-menu', $clergyHtml);
        $this->assertStringContainsString('assets/css/app-header.css', $clergyHtml);
        $this->assertStringContainsString('id="pendingCallsBadge"', $clergyHtml);
    }

    public function testAllApplicationLayoutsUseSharedHeaderPartialAndStylesheet(): void
    {
        $layouts = [
            ROOTPATH . 'app/Views/layouts/main.php',
            ROOTPATH . 'Clergy/Views/layouts/main.php',
            ROOTPATH . 'Diocese/Views/layouts/main.php',
            ROOTPATH . 'Finance/Views/layouts/main.php',
            ROOTPATH . 'Province/Views/layouts/main.php',
            ROOTPATH . 'Volunteer/Views/layouts/main.php',
            ROOTPATH . 'Worship/Views/layouts/main.php',
        ];

        foreach ($layouts as $layoutPath) {
            $contents = file_get_contents($layoutPath);
            $this->assertIsString($contents, 'Failed to read layout: ' . $layoutPath);
            $this->assertStringContainsString('assets/css/app-header.css', $contents, 'Missing shared header stylesheet in ' . $layoutPath);
            $this->assertStringContainsString("include('partials/_top_header'", $contents, 'Missing shared header partial in ' . $layoutPath);
        }

        $clergyContents = file_get_contents(ROOTPATH . 'Clergy/Views/layouts/main.php');
        $this->assertIsString($clergyContents);
        $this->assertStringContainsString("setVar('show_followup_tasks_badge', true)", $clergyContents);
    }

    public function testOperationalParishSwitcherMenuIsOutsideTruncationContainer(): void
    {
        $this->injectAuthUser($this->newHeaderUser());

        $multiHtml = $this->renderHeader([
            'scope_name' => "St. Anne's",
            'operational_parish_id' => 10,
            'operational_parish_options' => [
                10 => "St. Anne's",
                20 => "St. Mark's",
            ],
        ]);

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $multiHtml);
        libxml_clear_errors();
        $xpath = new \DOMXPath($dom);

        $menuNodes = $xpath->query("//div[contains(concat(' ', normalize-space(@class), ' '), ' app-header-scope-dropdown ')]//ul[contains(concat(' ', normalize-space(@class), ' '), ' dropdown-menu ')]");
        $this->assertSame(1, $menuNodes->length, 'Switcher dropdown-menu must render inside .app-header-scope-dropdown.');

        $menuNode = $menuNodes->item(0);
        $ancestor = $menuNode?->parentNode;
        while ($ancestor instanceof \DOMElement) {
            $classes = ' ' . trim((string) $ancestor->getAttribute('class')) . ' ';
            $this->assertStringNotContainsString(' text-truncate ', $classes, 'No ancestor of the switcher dropdown-menu may carry text-truncate.');
            $this->assertStringNotContainsString(' overflow-hidden ', $classes, 'No ancestor of the switcher dropdown-menu may carry overflow-hidden.');
            $ancestor = $ancestor->parentNode;
        }

        $labelNodes = $xpath->query("//button[contains(concat(' ', normalize-space(@class), ' '), ' app-header-scope-toggle ')]//span[contains(concat(' ', normalize-space(@class), ' '), ' app-header-scope-label ')]");
        $this->assertSame(1, $labelNodes->length);
        $this->assertStringContainsString(' text-truncate ', ' ' . trim((string) $labelNodes->item(0)->getAttribute('class')) . ' ');

        $optionButtons = $xpath->query(".//button[contains(concat(' ', normalize-space(@class), ' '), ' dropdown-item ')]", $menuNode);
        $this->assertSame(2, $optionButtons->length);
        $this->assertSame("St. Anne's", trim((string) $optionButtons->item(0)->textContent));
        $this->assertStringContainsString(' active ', ' ' . trim((string) $optionButtons->item(0)->getAttribute('class')) . ' ');
        $this->assertSame("St. Mark's", trim((string) $optionButtons->item(1)->textContent));
        $this->assertStringNotContainsString(' active ', ' ' . trim((string) $optionButtons->item(1)->getAttribute('class')) . ' ');

        $singleHtml = $this->renderHeader([
            'scope_name' => 'All Saints',
            'operational_parish_options' => [],
        ]);
        $singleDom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $singleDom->loadHTML('<?xml encoding="utf-8" ?>' . $singleHtml);
        libxml_clear_errors();
        $singleXpath = new \DOMXPath($singleDom);

        $scopeNodes = $singleXpath->query("//div[contains(concat(' ', normalize-space(@class), ' '), ' app-header-scope ')]");
        $this->assertSame(1, $scopeNodes->length);
        $this->assertStringNotContainsString(' text-truncate ', ' ' . trim((string) $scopeNodes->item(0)->getAttribute('class')) . ' ');

        $singleLabelNodes = $singleXpath->query("//div[contains(concat(' ', normalize-space(@class), ' '), ' app-header-scope ')]/span[contains(concat(' ', normalize-space(@class), ' '), ' app-header-scope-label ')]");
        $this->assertSame(1, $singleLabelNodes->length);
        $this->assertStringContainsString(' text-truncate ', ' ' . trim((string) $singleLabelNodes->item(0)->getAttribute('class')) . ' ');
    }

    private function renderHeader(array $overrides = []): string
    {
        return (string) view('partials/_top_header', array_merge([
            'page_title' => 'Dashboard',
            'header_profile' => [
                'first_name' => 'Alexander',
                'last_name' => 'Pierce',
                'profile_picture' => 'profile/42/avatar/2026/12/portrait.jpg',
                'created_at' => '2023-11-10 12:00:00',
                'updated_at' => '2026-12-01 10:00:00',
            ],
            'scope_icon' => 'bi-building',
            'scope_name' => 'All Saints',
            'role_label' => 'Parish Admin',
            'profile_nav_url' => 'profile',
            'dashboard_url' => 'parish/dashboard',
            'profile_pending' => false,
        ], $overrides));
    }

    private function newHeaderUser(int $userId = 42): User
    {
        return new class($userId) extends User {
            public function __construct(int $userId)
            {
                parent::__construct(['id' => $userId, 'username' => 'alexander']);
            }

            public function can(string ...$permissions): bool
            {
                foreach ($permissions as $permission) {
                    if ($permission !== 'profile.edit') {
                        return false;
                    }
                }

                return true;
            }
        };
    }

    private function injectAuthUser(User $user): void
    {
        $auth = new class(config('Auth'), $user) extends Auth {
            public function __construct($config, private User $fakeUser)
            {
                parent::__construct($config);
            }

            public function setAuthenticator(?string $alias = null): self
            {
                return $this;
            }

            public function user(): ?User
            {
                return $this->fakeUser;
            }
        };

        Services::injectMock('auth', $auth);
    }
}
