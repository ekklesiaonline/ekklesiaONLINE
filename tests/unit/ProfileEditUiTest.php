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
 * Regression coverage for the /profile/edit UI improvements:
 * 1) Remove Picture button is disabled when no picture is uploaded.
 * 2) File selection preview renders in-place inside #profilePictureDisplay (no bottom preview).
 * 3) Disabled/read-only floating label backdrop matches the field background.
 *
 * @internal
 */
final class ProfileEditUiTest extends CIUnitTestCase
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

    public function testRemovePictureButtonIsDisabledWhenUserHasNoUploadedPicture(): void
    {
        $html = $this->renderEditView([
            'hasProfilePicture' => false,
            'profile' => [
                'profile_picture' => '',
            ],
        ]);

        $this->assertMatchesRegularExpression(
            '/<button\b[^>]*id="deleteProfilePictureBtn"[^>]*disabled[^>]*aria-disabled="true"/s',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/<div\s+class="mx-auto profile-avatar-wrap"\s+id="profilePicturePlaceholder">/s',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/<img\s+alt="[^"]*"\s+class="img-fluid mx-auto d-block profile-avatar d-none"\s+id="currentPicture"/s',
            $html
        );
        $this->assertDoesNotMatchRegularExpression('/<img\b[^>]*id="currentPicture"[^>]*\s+src="/s', $html);
        $this->assertStringNotContainsString('id="profile_preview"', $html);
        $this->assertStringNotContainsString('profile_preview_img', $html);
    }

    public function testRemovePictureButtonIsEnabledWhenUserHasUploadedPicture(): void
    {
        $html = $this->renderEditView([
            'hasProfilePicture' => true,
            'profile' => [
                'profile_picture' => 'profile/5/avatar/test.jpg',
            ],
        ]);

        $this->assertMatchesRegularExpression(
            '/<button\b[^>]*id="deleteProfilePictureBtn"[^>]*>/s',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<button\b[^>]*id="deleteProfilePictureBtn"[^>]*\bdisabled\b/s',
            $html
        );
        $this->assertStringContainsString('src="' . esc(base_url('media/profile-picture/5'), 'attr') . '"', $html);
        $this->assertStringContainsString('data-img-fallback="next"', $html);
        $this->assertMatchesRegularExpression(
            '/<div\s+class="mx-auto profile-avatar-wrap d-none"\s+id="profilePicturePlaceholder">/s',
            $html
        );
    }

    public function testPreviewRendersInPlaceWithoutBottomPreviewBlock(): void
    {
        $html = $this->renderEditView([
            'hasProfilePicture' => false,
            'profile' => [
                'profile_picture' => '',
            ],
        ]);

        $this->assertStringContainsString('id="profilePictureDisplay"', $html);
        $this->assertStringContainsString('id="currentPicture"', $html);
        $this->assertStringContainsString('id="profilePicturePlaceholder"', $html);
        $this->assertStringContainsString('id="profilePicturePreviewBadge"', $html);
        $this->assertStringNotContainsString('id="profile_preview"', $html);
        $this->assertStringNotContainsString('profile_preview_img', $html);
    }

    public function testDisabledFloatingLabelBackdropMatchesFieldBackground(): void
    {
        $html = $this->renderEditView();

        $this->assertStringContainsString('.profile-page .form-floating > .form-control:disabled ~ label::after', $html);
        $this->assertStringContainsString('.profile-page .form-floating > .form-control[readonly] ~ label::after', $html);
        $this->assertStringContainsString('background-color: transparent;', $html);
    }

    public function testBaptismDateInputIsReadOnlyAndNotSubmitted(): void
    {
        $html = $this->renderEditView([
            'baptismRecordStatus' => [
                'is_recorded' => true,
                'baptism_date' => '1992-06-14',
            ],
        ]);

        $this->assertMatchesRegularExpression(
            '/<input\b[^>]*id="baptism_date"[^>]*value="1992-06-14"[^>]*disabled/s',
            $html
        );
        $this->assertDoesNotMatchRegularExpression('/<input\b[^>]*name="baptism_date"/s', $html);
        $this->assertStringContainsString(esc(lang('Profile.baptismDateReadOnly')), $html);
        $this->assertStringContainsString(esc(lang('Profile.baptismDateChangeContactAdmin')), $html);
    }

    public function testOldInputValuesAreEscapedOnceWithoutDoubleEscaping(): void
    {
        session()->setFlashdata('_ci_old_input', [
            'get' => [],
            'post' => [
                'first_name' => 'O\'Brien "Test" <script>',
                'spiritual_gifts' => 'Teaching & <Music>',
            ],
        ]);

        try {
            $html = $this->renderEditView();
        } finally {
            session()->remove('_ci_old_input');
        }

        $this->assertStringContainsString(
            'value="' . esc('O\'Brien "Test" <script>', 'attr') . '"',
            $html
        );
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('&amp;#039;', $html);
        $this->assertStringContainsString(
            '>' . esc('Teaching & <Music>') . '</textarea>',
            $html
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function renderEditView(array $overrides = []): string
    {
        $user = $this->injectAuthUser();
        $this->injectRequestPath('profile/edit');

        $defaultProfile = [
            'user_id'            => 5,
            'parish_id'          => 1,
            'first_name'         => 'Elena',
            'middle_name'        => '',
            'last_name'          => 'Vargas',
            'membership_status'  => 'member',
            'birth_date'         => '1990-01-15',
            'baptism_date'       => '1990-05-20',
            'profile_picture'    => '',
            'phone'              => '',
            'phone_country_code' => '+1',
            'country'            => 'US',
            'address'            => '',
            'address_line_2'     => '',
            'city'               => '',
            'state'              => '',
            'zip'                => '',
            'spiritual_gifts'    => '',
            'locale'             => 'en',
        ];

        $profile = array_merge($defaultProfile, $overrides['profile'] ?? []);
        unset($overrides['profile']);

        $data = array_merge([
            'title'                               => 'Edit Profile',
            'page_title'                          => 'Edit Profile',
            'user'                                => $user,
            'profile'                             => $profile,
            'hasProfilePicture'                   => false,
            'isElevatedAdmin'                     => false,
            'isClergy'                            => false,
            'is_clergy'                           => false,
            'isClergyAwaitingAppointment'         => false,
            'adminScope'                          => null,
            'parishAffiliation'                   => ['province' => 'Province I', 'diocese' => 'Diocese A', 'parish' => 'St. Mark'],
            'otherAffiliations'                   => [],
            'provinces'                           => [],
            'diocesesByProvince'                  => [],
            'parishesByDiocese'                   => [],
            'membershipStatusOptions'             => ['member' => 'Member', 'regular_attender' => 'Regular Attender'],
            'registrationStatus'                  => 'approved',
            'primaryParishId'                     => 1,
            'pendingParishId'                     => 0,
            'returnTo'                            => '/profile',
            'parish'                              => [],
            'scope_icon'                          => 'bi-parish',
            'scope_name'                          => 'St. Mark',
            'role_label'                          => 'Member',
            'can_view_diocesan_transfers'         => false,
            'can_access_my_dashboard'             => true,
            'show_parish_life_nav'                => true,
            'can_edit_profile'                    => true,
            'profile_nav_url'                     => 'profile',
            'profile_pending'                     => false,
            'dashboard_landing_path'              => '/me',
            'pending_registrations_sidebar_count' => 0,
        ], $overrides);

        return (string) view('MemberPortal\Views\Profile/edit', $data);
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

    private function injectAuthUser(): User
    {
        $fakeUser = new class extends User {
            public function __construct()
            {
                $this->attributes['id']       = 5;
                $this->attributes['username'] = 'elena.vargas';
                $this->attributes['email']    = 'elena.vargas@example.com';
            }

            public function inGroup(string ...$groups): bool
            {
                return in_array('member', $groups, true);
            }

            public function can(string ...$permissions): bool
            {
                return in_array('profile.edit', $permissions, true);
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
                return 5;
            }

            public function user(): User
            {
                return $this->fakeUser;
            }
        };

        Services::injectMock('auth', $auth);

        return $fakeUser;
    }
}
