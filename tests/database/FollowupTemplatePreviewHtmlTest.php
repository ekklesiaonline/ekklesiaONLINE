<?php

use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Authentication\Authenticators\Session as SessionAuthenticator;
use CodeIgniter\Shield\Authentication\AuthenticatorInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Result;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;

/**
 * Verifies the isolated follow-up email HTML preview endpoint preserves inline
 * email CSS under a dedicated restrictive CSP while keeping `style-src-attr 'none'`
 * on the main application.
 *
 * @internal
 */
final class FollowupTemplatePreviewHtmlTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    protected function setUp(): void
    {
        parent::setUp();

        helper(['auth', 'form', 'followup_template']);
        Services::reset(true);
        session()->remove('selected_parish_id');
        session()->remove('default_parish_id');

        $this->withRoutes([
            ['GET', 'followup-workflow/templates/preview/(:num)', '\\Clergy\\Controllers\\FollowupTemplates::preview_template/$1', ['filter' => 'permission:followup.view']],
            ['GET', 'followup-workflow/templates/preview-html/(:num)', '\\Clergy\\Controllers\\FollowupTemplates::previewHtml/$1', ['filter' => 'permission:followup.view']],
            ['POST', 'followup-workflow/templates/preview-parsed', '\\Clergy\\Controllers\\FollowupTemplates::previewParsed', ['filter' => 'permission:followup.view']],
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->db->tableExists('parish_affiliation')) {
            $this->db->table('parish_affiliation')->emptyTable();
        }
        session()->remove('selected_parish_id');
        session()->remove('default_parish_id');
        Services::reset(true);

        parent::tearDown();
    }

    public function testPreviewHtmlServesSandboxedInlineCssWithDedicatedRestrictiveCsp(): void
    {
        $provinceId = $this->insertProvince('Preview Province');
        $dioceseId  = $this->insertDiocese($provinceId, 'Preview Diocese');
        $parishA    = $this->insertParish($dioceseId, 'Parish A');
        $parishB    = $this->insertParish($dioceseId, 'Parish B');

        $staffId = $this->insertUser('preview.staff');
        $this->insertProfile($staffId, $parishA, $dioceseId);
        $this->insertAffiliation($staffId, $parishA, 'member', 1);
        $this->injectAuth($staffId, ['followup.view']);

        $templateId = $this->insertTemplate(
            $parishA,
            'Welcome {first_name}',
            '<h2 style="color: navy; font-size: 24px;">Hello {first_name}</h2>{csp-script-nonce}'
        );
        $otherTemplateId = $this->insertTemplate(
            $parishB,
            'Other Parish',
            '<p style="color: red;">Secret</p>'
        );

        $visitorId = $this->insertVisitor($parishA, '<img src=x onerror=alert(1)>', 'Visitor');

        $resp = $this->get('followup-workflow/templates/preview-html/' . $templateId . '?visitor_id=' . $visitorId);
        $resp->assertOK();

        $response = $resp->response();
        $response->getCSP()->finalize($response);

        $this->assertStringContainsString('text/html', $response->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));

        $csp = $response->getHeaderLine('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'none'", $csp);
        $this->assertStringContainsString("base-uri 'none'", $csp);
        $this->assertStringContainsString("script-src 'none'", $csp);
        $this->assertStringContainsString("script-src-elem 'none'", $csp);
        $this->assertStringContainsString("script-src-attr 'none'", $csp);
        $this->assertStringContainsString("style-src 'unsafe-inline'", $csp);
        $this->assertStringContainsString("style-src-elem 'unsafe-inline'", $csp);
        $this->assertStringContainsString("style-src-attr 'unsafe-inline'", $csp);
        $this->assertStringContainsString("form-action 'none'", $csp);
        $this->assertStringContainsString("connect-src 'none'", $csp);
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);
        $this->assertStringContainsString('sandbox', $csp);
        $this->assertStringNotContainsString("'nonce-", $csp);

        $body = (string) $response->getBody();
        $this->assertStringContainsString('<h2 style="color: navy; font-size: 24px;">', $body);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $body);
        $this->assertStringNotContainsString('<img src=x onerror=alert(1)>', $body);
        $this->assertStringNotContainsString('{csp-script-nonce}', $body);

        // Cross-parish template preview must return 404 (not-in-scope).
        $this->get('followup-workflow/templates/preview-html/' . $otherTemplateId)->assertStatus(404);

        // Shared upstream template (parish_id = NULL) remains previewable.
        $sharedTemplateId = $this->insertTemplate(
            null,
            'Global Welcome',
            '<p style="color: green;">Shared Template</p>'
        );
        $sharedResp = $this->get('followup-workflow/templates/preview-html/' . $sharedTemplateId);
        $sharedResp->assertOK();
        $this->assertStringContainsString('<p style="color: green;">Shared Template</p>', (string) $sharedResp->getBody());

        // previewParsed() returns preview_html_url pointing to the sandboxed endpoint.
        $parsedResp = $this->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            csrf_header()      => csrf_hash(),
        ])->withBodyFormat('form')->post('followup-workflow/templates/preview-parsed', [
            'template_id' => $templateId,
            'visitor_id'  => $visitorId,
        ]);
        $parsedResp->assertOK();
        $json = json_decode((string) $parsedResp->getJSON(), true);
        $this->assertTrue($json['success'] ?? false);
        $this->assertStringContainsString(
            'followup-workflow/templates/preview-html/' . $templateId . '?visitor_id=' . $visitorId,
            (string) ($json['preview_html_url'] ?? '')
        );
    }

    public function testFullPagePreviewAndSampleIframeShareIdenticalSampleValues(): void
    {
        $provinceId = $this->insertProvince('Sample Province');
        $dioceseId  = $this->insertDiocese($provinceId, 'Sample Diocese');
        $parishId   = $this->insertParish($dioceseId, "St. Mark's & Grace");

        $staffId = $this->insertUser('sample.preview.staff');
        $this->insertProfile($staffId, $parishId, $dioceseId);
        $this->insertAffiliation($staffId, $parishId, 'member', 1);
        $this->injectAuth($staffId, ['followup.view']);

        $templateId = $this->insertTemplate(
            $parishId,
            'Welcome to {parish_name}',
            '<p style="color: navy;">Visited {visit_date} at {parish_name} — {clergy_name}</p>'
        );

        $expectedDate = date('F j, Y');

        // Full-page preview HTML source tab and iframe src must align on sample mode.
        $pageResp = $this->get('followup-workflow/templates/preview/' . $templateId);
        $pageResp->assertOK();
        $pageBody = (string) $pageResp->getBody();
        $this->assertStringContainsString('followup-workflow/templates/preview-html/' . $templateId . '?mode=sample', $pageBody);
        $this->assertStringContainsString($expectedDate, $pageBody);
        $this->assertStringContainsString('Clergy Juan', $pageBody);

        // Sandboxed iframe in sample mode renders the exact same sample date, clergy, and escaped parish name.
        $sampleHtmlResp = $this->get('followup-workflow/templates/preview-html/' . $templateId . '?mode=sample');
        $sampleHtmlResp->assertOK();
        $sampleHtmlBody = (string) $sampleHtmlResp->getBody();
        $this->assertStringContainsString($expectedDate, $sampleHtmlBody);
        $this->assertStringContainsString('Clergy Juan', $sampleHtmlBody);
        $this->assertStringContainsString("St. Mark's &amp; Grace", $sampleHtmlBody);
        $this->assertStringNotContainsString("St. Mark's & Grace", $sampleHtmlBody);
        $this->assertStringContainsString('<p style="color: navy;">', $sampleHtmlBody);

        // Live preview mode without mode=sample remains distinct (uses ISO fallback date).
        $liveHtmlResp = $this->get('followup-workflow/templates/preview-html/' . $templateId);
        $liveHtmlResp->assertOK();
        $this->assertStringContainsString(date('Y-m-d'), (string) $liveHtmlResp->getBody());
    }

    private function insertProvince(string $name): int
    {
        $this->db->table('province')->insert([
            'name'            => $name,
            'province_number' => '1',
            'created_at'      => date('Y-m-d H:i:s'),
            'updated_at'      => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertDiocese(int $provinceId, string $name): int
    {
        $this->db->table('diocese')->insert([
            'province_id' => $provinceId,
            'name'        => $name,
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertParish(int $dioceseId, string $name): int
    {
        $this->db->table('parish')->insert([
            'diocese_id' => $dioceseId,
            'name'       => $name,
            'is_active'  => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertUser(string $username): int
    {
        $this->db->table('users')->insert([
            'username'   => $username,
            'active'     => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertProfile(int $userId, int $parishId, int $dioceseId): void
    {
        $this->db->table('profile')->insert([
            'user_id'    => $userId,
            'parish_id'  => $parishId,
            'diocese_id' => $dioceseId,
            'first_name' => 'Preview',
            'last_name'  => 'Staff',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function insertAffiliation(int $userId, int $parishId, string $status, int $isPrimary): void
    {
        $this->db->table('person')->insert([
            'first_name' => 'Staff',
            'last_name'  => 'User',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $personId = (int) $this->db->insertID();

        $this->db->table('parish_affiliation')->insert([
            'parish_id'         => $parishId,
            'person_id'         => $personId,
            'linked_user_id'    => $userId,
            'membership_status' => $status,
            'is_primary'        => $isPrimary,
            'created_at'        => date('Y-m-d H:i:s'),
            'updated_at'        => date('Y-m-d H:i:s'),
        ]);
    }

    private function insertVisitor(int $parishId, string $first, string $last): int
    {
        $this->db->table('person')->insert([
            'first_name' => $first,
            'last_name'  => $last,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $personId = (int) $this->db->insertID();

        $this->db->table('parish_affiliation')->insert([
            'parish_id'         => $parishId,
            'person_id'         => $personId,
            'membership_status' => 'visitor',
            'is_primary'        => 1,
            'created_at'        => date('Y-m-d H:i:s'),
            'updated_at'        => date('Y-m-d H:i:s'),
        ]);

        return $personId;
    }

    private function insertTemplate(?int $parishId, string $subject, string $bodyHtml): int
    {
        $this->db->table('followup_template')->insert([
            'parish_id'  => $parishId,
            'channel'    => 'email',
            'name'       => 'Inline CSS Preview Template',
            'subject'    => $subject,
            'body_text'  => 'Plain text',
            'body_html'  => $bodyHtml,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * @param array<int, string> $permissions
     */
    private function injectAuth(int $userId, array $permissions): void
    {
        $fakeUser = new class($userId, $permissions) extends User {
            /**
             * @param array<int, string> $permissions
             */
            public function __construct(private int $testUserId, private array $permissions)
            {
                parent::__construct([
                    'id'       => $testUserId,
                    'username' => 'preview.staff.' . $testUserId,
                    'email'    => 'preview.staff.' . $testUserId . '@example.org',
                ]);
            }

            public function can(string ...$permissions): bool
            {
                foreach ($permissions as $permission) {
                    if (! in_array($permission, $this->permissions, true)) {
                        return false;
                    }
                }

                return true;
            }

            public function inGroup(string ...$groups): bool
            {
                return in_array('parishadmin', $groups, true);
            }
        };

        $auth = new class(config('Auth'), $fakeUser, $userId) extends Auth {
            public function __construct($config, private User $fakeUser, private int $testUserId)
            {
                parent::__construct($config);
            }

            public function loggedIn(): bool
            {
                return true;
            }

            public function id(): int
            {
                return $this->testUserId;
            }

            public function user(): ?User
            {
                return $this->fakeUser;
            }

            public function setAuthenticator(?string $alias = null): self
            {
                return $this;
            }

            public function getAuthenticator(): AuthenticatorInterface
            {
                return new class($this->fakeUser) extends SessionAuthenticator {
                    public function __construct(private User $fakeUser) {}

                    public function loggedIn(): bool
                    {
                        return true;
                    }

                    public function getUser(): ?User
                    {
                        return $this->fakeUser;
                    }

                    public function check(array $credentials): Result
                    {
                        return new Result(['success' => false, 'reason' => 'not-used-in-test']);
                    }
                };
            }
        };

        Services::injectMock('auth', $auth);
    }
}
