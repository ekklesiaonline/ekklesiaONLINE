<?php

use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App as AppConfig;
use Config\Services;
use App\Services\MemberDashboardDataService;

/**
 * Presentation regression coverage for the polished /me member experience.
 *
 * @internal
 */
final class MyDashboardPresentationTest extends CIUnitTestCase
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

    public function testDashboardGroupsContentIntoCanonicalSectionsInOrder(): void
    {
        $this->injectAuthUser(['member'], ['profile.edit']);
        $html = $this->renderDashboard([
            'onboarding_milestones' => $this->completeMilestones(),
        ]);

        $participation = strpos($html, 'id="participation"');
        $giving        = strpos($html, 'id="giving"');
        $family        = strpos($html, 'id="family"');
        $sacraments    = strpos($html, 'id="sacraments"');

        foreach ([$participation, $giving, $family, $sacraments] as $position) {
            $this->assertNotFalse($position);
        }
        $this->assertLessThan($giving, $participation);
        $this->assertLessThan($family, $giving);
        $this->assertLessThan($sacraments, $family);

        $this->assertLessThan(strpos($html, esc(lang('Dashboard.myLeadership'))), strpos($html, esc(lang('Dashboard.myMembership'))));
        $this->assertLessThan(strpos($html, esc(lang('Dashboard.myPledges'))), strpos($html, esc(lang('Dashboard.myLeadership'))));
        $this->assertLessThan(strpos($html, esc(lang('Dashboard.myFamily'))), strpos($html, esc(lang('Dashboard.myGiving'))));
        $this->assertLessThan(strpos($html, esc(lang('Dashboard.mySacraments'))), strpos($html, esc(lang('Dashboard.myFamily'))));
    }

    public function testIncompleteOnboardingMilestonesAreClickableAndContextual(): void
    {
        $this->injectAuthUser(['member'], ['profile.edit']);
        $html = $this->renderDashboard();

        preg_match_all('/<a\\b[^>]*class="onboarding-milestone(?:\\s|")/', $html, $milestoneLinks);
        $this->assertCount(4, $milestoneLinks[0]);
        $this->assertStringContainsString('href="' . esc(base_url('profile/edit'), 'attr') . '"', $html);
        $this->assertStringContainsString('href="' . esc(base_url('profile/join-parish'), 'attr') . '"', $html);
        $this->assertStringContainsString('href="' . esc('#participation', 'attr') . '"', $html);
        $this->assertStringContainsString('href="' . esc('#family', 'attr') . '"', $html);
        $this->assertStringContainsString(esc(lang('Dashboard.onboardingProgress', [0, 4])), $html);
        $this->assertSame(4, substr_count($html, '<span class="visually-hidden"> — ' . esc(lang('Dashboard.onboardingStatePending')) . '</span>'));
        $this->assertStringNotContainsString('href="' . esc(base_url('families'), 'attr') . '"', $html, 'Members without family.view must not receive an unauthorized family-management link.');
    }

    public function testFamilyMilestoneAndEmptyStateUseFamilyDirectoryWhenPermitted(): void
    {
        $this->injectAuthUser(['clergy'], ['profile.edit', 'family.view']);
        $html = $this->renderDashboard();

        $this->assertStringContainsString('href="' . esc(base_url('families'), 'attr') . '"', $html, 'The onboarding milestone should link to the family directory.');
        $this->assertMatchesRegularExpression(
            '/<a href="' . preg_quote((string) base_url('families'), '/') . '" class="btn btn-outline-primary btn-sm">/',
            $html,
            'The family empty state should expose the permitted family-directory action.'
        );
        $this->assertStringContainsString(esc(lang('Dashboard.viewFamilies')), $html);
        $this->assertStringNotContainsString(esc(lang('Dashboard.manageFamilies')), $html, 'Read-only family viewers should not be told they can manage families.');

        $this->injectAuthUser(['parishadmin'], ['profile.edit', 'family.view', 'family.manage']);
        $manageHtml = $this->renderDashboard();
        $this->assertStringContainsString(esc(lang('Dashboard.manageFamilies')), $manageHtml);
    }

    public function testOnboardingCardHidesWhenAllDerivedMilestonesAreComplete(): void
    {
        $this->injectAuthUser(['member'], ['profile.edit']);
        $html = $this->renderDashboard([
            'onboarding_milestones' => $this->completeMilestones(),
        ]);

        $this->assertStringNotContainsString('onboarding-card', $html);
        $this->assertStringNotContainsString('onboarding-milestone', $html);
    }

    public function testOperatorCompletedOnboardingHidesChecklistEvenIfDerivedDataIsSparse(): void
    {
        $this->injectAuthUser(['member'], ['profile.edit']);
        $html = $this->renderDashboard([
            'onboarding' => ['onboarding_status' => 'completed'],
        ]);

        $this->assertStringNotContainsString('onboarding-card', $html);
    }

    public function testEmptyStatesProvideNextStepContextAndPledgeAction(): void
    {
        $this->injectAuthUser(['member'], ['profile.edit']);
        $html = $this->renderDashboard();

        $this->assertSame(6, substr_count($html, 'personal-empty-state'));
        $this->assertSame(3, substr_count($html, 'data-bs-target="#selfPledgeModal"'));
        $this->assertStringContainsString(esc(lang('Dashboard.noPledges')), $html);
        $this->assertStringContainsString(esc(lang('Dashboard.noDonations')), $html);
        $this->assertStringContainsString(esc(lang('Dashboard.noFamilyAssigned')), $html);
        $this->assertStringContainsString(esc(lang('Pledges.makePledge')), $html);
    }

    public function testAccountTabSurfacesTrustedDeviceStatusAndSecurityLink(): void
    {
        $this->injectAuthUser(['member'], ['profile.edit']);
        $html = $this->renderProfileView([
            'securityStatus' => [
                'trusted_device_count' => 2,
                'current_device_trusted' => true,
            ],
        ]);

        $this->assertStringContainsString(esc(lang('Auth.trustedDevicesActiveCount', [2])), $html);
        $this->assertStringContainsString(esc(lang('Auth.thisDeviceTrusted')), $html);
        $this->assertStringContainsString(esc(lang('Auth.manageTrustedDevices')), $html);
        $this->assertStringContainsString('href="' . esc(base_url('session/devices'), 'attr') . '"', $html);
    }

    public function testNewDashboardAndSecurityLabelsExistInAllSupportedLocales(): void
    {
        foreach (['en', 'es', 'fr'] as $locale) {
            foreach ([
                'Dashboard.sectionParticipation',
                'Dashboard.sectionGiving',
                'Dashboard.sectionFamily',
                'Dashboard.sectionSacraments',
                'Dashboard.onboardingProgress',
                'Dashboard.onboardingStateComplete',
                'Dashboard.onboardingStatePending',
                'Dashboard.onboardingProfileHelp',
                'Dashboard.onboardingParishHelp',
                'Dashboard.onboardingMembershipHelp',
                'Dashboard.onboardingFamilyHelp',
                'Dashboard.manageFamilies',
                'Dashboard.viewFamilies',
                'Auth.trustedDevicesActiveCount',
                'Auth.thisDeviceTrusted',
                'Auth.thisDeviceNotTrusted',
                'Auth.manageTrustedDevices',
            ] as $key) {
                $label = lang($key, [2], $locale);

                $this->assertNotSame($key, $label, $key . ' should be translated for ' . $locale);
                $this->assertNotSame('', trim($label), $key . ' should not be empty for ' . $locale);
            }
        }
    }

    public function testTouchedPersonalViewsUseOutlineFirstBadgesAndButtons(): void
    {
        $dashboard = file_get_contents(ROOTPATH . 'MemberPortal/Views/MyDashboard/index.php');
        $pledgeModal = file_get_contents(ROOTPATH . 'MemberPortal/Views/MyDashboard/_pledge_modal.php');
        $profile = file_get_contents(ROOTPATH . 'MemberPortal/Views/Profile/view.php');

        $this->assertNotFalse($dashboard);
        $this->assertNotFalse($pledgeModal);
        $this->assertNotFalse($profile);
        $this->assertStringNotContainsString('badge bg-', $dashboard);
        $this->assertStringNotContainsString('badge bg-', $profile);
        $this->assertStringNotContainsString('badge text-bg-', $profile);
        $this->assertStringNotContainsString('card-header bg-', $profile);
        $this->assertStringNotContainsString('btn btn-primary', $profile);
        $this->assertStringNotContainsString('btn btn-success', $profile);
        $this->assertStringNotContainsString('btn btn-warning', $profile);
        $this->assertStringNotContainsString('btn btn-primary', $pledgeModal);
    }


    public function testDashboardDataServiceDerivesOnboardingMilestonesFromCanonicalData(): void
    {
        $service = new class extends MemberDashboardDataService {
            /**
             * @param array<string,mixed> $identity
             * @param array<string,mixed>|null $family
             * @return array<string,bool>
             */
            public function exposeMilestones(array $identity, ?array $family, int $parishId): array
            {
                return $this->deriveOnboardingMilestones($identity, $family, $parishId);
            }
        };

        $completeIdentity = [
            'profile' => [
                'first_name' => 'Ada',
                'last_name' => 'Member',
                'membership_status' => 'visitor',
            ],
        ];

        $this->assertSame([
            'profile_completed' => true,
            'parish_affiliated' => true,
            'membership_status_set' => true,
            'family_linked' => true,
        ], $service->exposeMilestones($completeIdentity, ['id' => 10], 701));

        $this->assertSame([
            'profile_completed' => false,
            'parish_affiliated' => false,
            'membership_status_set' => false,
            'family_linked' => false,
        ], $service->exposeMilestones([
            'profile' => [
                'first_name' => '',
                'last_name' => 'Member',
                'membership_status' => '',
            ],
        ], null, 0));

        $pending = $service->exposeMilestones([
            'profile' => [
                'first_name' => 'Ada',
                'last_name' => 'Member',
                'membership_status' => 'pending',
            ],
        ], null, 701);

        $this->assertTrue($pending['profile_completed']);
        $this->assertTrue($pending['parish_affiliated']);
        $this->assertFalse($pending['membership_status_set']);
        $this->assertFalse($pending['family_linked']);
    }

    /**
     * @return array{profile_completed: bool, parish_affiliated: bool, membership_status_set: bool, family_linked: bool}
     */
    private function completeMilestones(): array
    {
        return [
            'profile_completed' => true,
            'parish_affiliated' => true,
            'membership_status_set' => true,
            'family_linked' => true,
        ];
    }

    /**
     * @param array<string,mixed> $overrides
     */
    private function renderDashboard(array $overrides = []): string
    {
        $this->injectRequestPath('me');

        return (string) view('MemberPortal\Views\MyDashboard/index', $this->dashboardViewData($overrides));
    }

    /**
     * @param array<string,mixed> $overrides
     */
    private function renderProfileView(array $overrides = []): string
    {
        $this->injectRequestPath('profile');

        return (string) view('MemberPortal\Views\Profile/view', $this->profileViewData($overrides));
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function dashboardViewData(array $overrides = []): array
    {
        return array_merge($this->layoutViewData(), [
            'identity' => [
                'profile' => [
                    'first_name' => 'Personal',
                    'last_name' => 'Member',
                    'membership_status' => 'visitor',
                ],
                'parish_name' => 'Test Parish',
                'parish_id' => 701,
                'person_id' => 901,
                'user_id' => 5,
            ],
            'membership' => [],
            'status_history' => [],
            'sacraments' => [],
            'leadership' => [],
            'family' => null,
            'family_members' => [],
            'pledges' => [],
            'donations' => [],
            'attendance_summary' => [
                'attended_count' => 0,
                'total_services' => 0,
                'communion_count' => 0,
            ],
            'attendance_recent' => [],
            'onboarding' => ['onboarding_status' => 'pending'],
            'onboarding_milestones' => [
                'profile_completed' => false,
                'parish_affiliated' => false,
                'membership_status_set' => false,
                'family_linked' => false,
            ],
            'sacrament_discrepancies' => [],
        ], $overrides);
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function profileViewData(array $overrides = []): array
    {
        return array_merge($this->layoutViewData(), [
            'user' => auth()->user(),
            'profile' => [
                'person_id' => 901,
                'parish_id' => 701,
                'first_name' => 'Personal',
                'last_name' => 'Member',
                'middle_name' => '',
                'membership_status' => 'member',
                'birth_date' => '',
                'baptism_date' => '',
                'spiritual_gifts' => '',
                'phone' => '',
                'address' => '',
                'address_line_2' => '',
                'city' => '',
                'state' => '',
                'zip' => '',
                'country' => '',
                'profile_picture' => '',
                'created_at' => '2025-01-01 12:00:00',
                'updated_at' => '2025-01-02 12:00:00',
            ],
            'isElevatedAdmin' => false,
            'isClergy' => false,
            'isClergyAwaitingAppointment' => false,
            'adminScope' => null,
            'parishAffiliation' => ['province' => '', 'diocese' => '', 'parish' => ''],
            'otherAffiliations' => [],
            'completionPct' => 50,
            'registrationStatus' => 'approved',
            'userGroups' => [],
            'securityStatus' => [
                'trusted_device_count' => 0,
                'current_device_trusted' => false,
            ],
        ], $overrides);
    }

    /**
     * @return array<string,mixed>
     */
    private function layoutViewData(): array
    {
        return [
            'title' => esc(lang('App.navMyParishLife')),
            'page_title' => esc(lang('App.navMyParishLife')),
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
        ];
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
                $this->attributes['username'] = 'personal.dashboard';
                $this->attributes['email'] = 'personal.dashboard@example.com';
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
