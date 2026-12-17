<?php

use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Authentication\AuthenticatorInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Result;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;
use Diocese\Controllers\Parishes;

/**
 * Integration coverage for the three Create Parish environments:
 * 1) System Admin (province + diocese selectors alongside parish name)
 * 2) Province Admin (disabled Add Parish button + blocked create/store)
 * 3) Diocesan Admin (card-header Diocese Scope title, pre-scoped hidden diocese_id)
 *
 * @internal
 */
final class ParishCreateFormEnvironmentsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    protected function setUp(): void
    {
        parent::setUp();

        helper(['auth', 'form', 'url']);
        Services::reset(true);
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        service('request')->setLocale('en');
        service('language')->setLocale('en');
        session()->remove('user_locale');
        session()->set('locale', 'en');
    }

    protected function tearDown(): void
    {
        Services::reset(true);

        parent::tearDown();
    }

    public function testSystemAdminSeesProvinceAndDioceseSelectorsAndCanCreateParish(): void
    {
        $provinceA = $this->insertProvince('1', 'Province Alpha');
        $provinceB = $this->insertProvince('2', 'Province Beta');
        $dioceseA = $this->insertDiocese($provinceA, 'Diocese of Alpha');
        $dioceseB = $this->insertDiocese($provinceB, 'Diocese of Beta');

        $userId = $this->insertUser('system.parish.creator');
        $this->upsertProfile($userId, 0, 0);
        $this->injectAuth($userId, ['systemadmin'], ['system.admin', 'parishes.manage.official', 'dashboard.view']);

        $indexResponse = $this->get('parish_list');
        $indexResponse->assertOK();
        $this->assertStringContainsString('href="' . base_url('parish_list/create') . '"', (string) $indexResponse->getBody());

        $createResponse = $this->get('parish_list/create');
        $createResponse->assertOK();
        $createHtml = (string) $createResponse->getBody();
        $this->assertStringContainsString('id="name"', $createHtml);
        $this->assertStringContainsString('id="province_id"', $createHtml);
        $this->assertStringContainsString('id="diocese_id"', $createHtml);
        $this->assertStringContainsString('const diocesesByProvince =', $createHtml);
        $createResponse->assertSee('Province Alpha');
        $createResponse->assertSee('Diocese of Alpha');
        $createResponse->assertDontSee(lang('Parishes.dioceseScopeLabel'));

        // Mismatched province + diocese is rejected on AJAX (422)
        $mismatchAjax = $this->withHeaders($this->withCsrfHeaders(['X-Requested-With' => 'XMLHttpRequest']))
            ->withBodyFormat('form')
            ->post('parish_list/store', [
                'name' => 'Mismatched Parish',
                'province_id' => (string) $provinceA,
                'diocese_id' => (string) $dioceseB,
            ]);
        $mismatchAjax->assertStatus(422);
        $this->assertNull($this->db->table('parish')->where('name', 'Mismatched Parish')->get()->getRowArray());

        // Mismatched province + diocese redirects back with validation errors on form POST
        $mismatchForm = $this->withHeaders($this->withCsrfHeaders([]))
            ->withBodyFormat('form')
            ->post('parish_list/store', [
                'name' => 'Mismatched Form Parish',
                'province_id' => (string) $provinceA,
                'diocese_id' => (string) $dioceseB,
            ]);
        $mismatchForm->assertRedirect();
        $this->assertNull($this->db->table('parish')->where('name', 'Mismatched Form Parish')->get()->getRowArray());

        // Non-numeric or negative province_id is rejected (422 AJAX / validation redirect on form)
        $negativeProvinceAjax = $this->withHeaders($this->withCsrfHeaders(['X-Requested-With' => 'XMLHttpRequest']))
            ->withBodyFormat('form')
            ->post('parish_list/store', [
                'name' => 'Negative Province Parish',
                'province_id' => '-1',
                'diocese_id' => (string) $dioceseA,
            ]);
        $negativeProvinceAjax->assertStatus(422);
        $this->assertNull($this->db->table('parish')->where('name', 'Negative Province Parish')->get()->getRowArray());

        $alphaProvinceForm = $this->withHeaders($this->withCsrfHeaders([]))
            ->withBodyFormat('form')
            ->post('parish_list/store', [
                'name' => 'Alpha Province Parish',
                'province_id' => 'abc',
                'diocese_id' => (string) $dioceseA,
            ]);
        $alphaProvinceForm->assertRedirect();
        $this->assertNull($this->db->table('parish')->where('name', 'Alpha Province Parish')->get()->getRowArray());

        // Malformed diocese_id ("5abc") is rejected (400 AJAX)
        $malformedDioceseAjax = $this->withHeaders($this->withCsrfHeaders(['X-Requested-With' => 'XMLHttpRequest']))
            ->withBodyFormat('form')
            ->post('parish_list/store', [
                'name' => 'Malformed Diocese Parish',
                'province_id' => (string) $provinceA,
                'diocese_id' => $dioceseA . 'abc',
            ]);
        $malformedDioceseAjax->assertStatus(400);
        $this->assertNull($this->db->table('parish')->where('name', 'Malformed Diocese Parish')->get()->getRowArray());

        // Valid province + matching diocese succeeds
        $validStore = $this->withHeaders($this->withCsrfHeaders([]))
            ->withBodyFormat('form')
            ->post('parish_list/store', [
                'name' => 'System Created Parish',
                'province_id' => (string) $provinceA,
                'diocese_id' => (string) $dioceseA,
            ]);
        $validStore->assertRedirectTo('/parish_list');
        $created = $this->db->table('parish')->where('name', 'System Created Parish')->get()->getRowArray();
        $this->assertNotNull($created);
        $this->assertSame($dioceseA, (int) $created['diocese_id']);
    }

    public function testProvinceAdminHasDisabledAddButtonAndIsBlockedFromCreateAndStore(): void
    {
        $provinceId = $this->insertProvince('3', 'Province Gamma');
        $dioceseId = $this->insertDiocese($provinceId, 'Diocese of Gamma');

        $userId = $this->insertUser('province.parish.blocked');
        $this->upsertProfile($userId, 0, $dioceseId, $provinceId);
        $this->injectAuth($userId, ['provinceadmin', 'dioceseadmin'], ['province.admin', 'parishes.edit', 'diocese.admin']);

        // View-level check for Province Admin index toolbar
        $indexHtml = view('Diocese\Views\Parishes/index', [
            'parishes' => [],
            'selectedParishId' => 0,
            'selectedparishId' => 0,
            'isProvinceAdmin' => true,
            'isDiocesanAdmin' => false,
            'isSystemAdmin' => false,
            'canCreateParish' => false,
            'page_title' => lang('Parishes.pageTitle'),
            'search' => '',
            'letter' => '',
            'filterDioceseId' => 0,
            'filterProvinceId' => 0,
            'filterMailingDiffers' => false,
            'perPage' => 10,
            'diocesesForFilter' => [],
            'provincesForFilter' => [],
            'total' => 0,
            'current_page' => 1,
            'total_pages' => 1,
        ]);

        $this->assertStringContainsString('disabled', $indexHtml);
        $this->assertStringContainsString(lang('Parishes.btn_addParish'), $indexHtml);
        $this->assertStringNotContainsString('href="' . base_url('parish_list/create') . '"', $indexHtml);

        $controller = new class extends Parishes {
            public function checkCanCreate(): bool
            {
                return $this->canCreateParish();
            }
        };
        $controller->initController(service('request'), service('response'), service('logger'));
        $this->assertFalse($controller->checkCanCreate());

        $createResponse = $this->get('parish_list/create');
        $createResponse->assertRedirectTo('/parish_list');
        $this->assertSame(lang('Diocesan.parishCreateRestricted'), session('error'));

        $storeAjax = $this->withHeaders($this->withCsrfHeaders(['X-Requested-With' => 'XMLHttpRequest']))
            ->withBodyFormat('form')
            ->post('parish_list/store', [
                'name' => 'Province Blocked Parish',
                'diocese_id' => (string) $dioceseId,
            ]);
        $storeAjax->assertStatus(403);
        $payload = json_decode((string) $storeAjax->getJSON(), true);
        $this->assertSame('PARISH_CREATE_FORBIDDEN', $payload['error']['code'] ?? null);
        $this->assertNull($this->db->table('parish')->where('name', 'Province Blocked Parish')->get()->getRowArray());

        $storeForm = $this->withHeaders($this->withCsrfHeaders([]))
            ->withBodyFormat('form')
            ->post('parish_list/store', [
                'name' => 'Province Blocked Form Parish',
                'diocese_id' => (string) $dioceseId,
            ]);
        $storeForm->assertRedirectTo('/parish_list');
        $this->assertNull($this->db->table('parish')->where('name', 'Province Blocked Form Parish')->get()->getRowArray());
    }

    public function testDiocesanAdminSeesCardHeaderScopeAndCannotCreateInOtherDiocese(): void
    {
        $provinceId = $this->insertProvince('4', 'Province Delta');
        $ownDioceseId = $this->insertDiocese($provinceId, 'Diocese of Own');
        $otherDioceseId = $this->insertDiocese($provinceId, 'Diocese of Other');

        $userId = $this->insertUser('diocesan.parish.creator');
        $this->upsertProfile($userId, 0, $ownDioceseId, $provinceId);
        $this->injectAuth($userId, ['dioceseadmin'], ['diocese.admin', 'parishes.edit', 'dashboard.view']);

        $indexResponse = $this->get('parish_list');
        $indexResponse->assertOK();
        $this->assertStringContainsString('href="' . base_url('parish_list/create') . '"', (string) $indexResponse->getBody());

        $createResponse = $this->get('parish_list/create');
        $createResponse->assertOK();
        $createHtml = (string) $createResponse->getBody();
        $createResponse->assertSee(lang('Parishes.dioceseScopeLabel'));
        $createResponse->assertSee('Diocese of Own');
        $this->assertStringContainsString('<input type="hidden" name="diocese_id" value="' . $ownDioceseId . '">', $createHtml);
        $this->assertStringNotContainsString('id="province_id"', $createHtml);
        $this->assertStringNotContainsString('id="diocese_id"', $createHtml);

        // Creating with hidden own diocese_id succeeds
        $storeOwn = $this->withHeaders($this->withCsrfHeaders([]))
            ->withBodyFormat('form')
            ->post('parish_list/store', [
                'name' => 'Diocesan Scoped Parish',
                'diocese_id' => (string) $ownDioceseId,
            ]);
        $storeOwn->assertRedirectTo('/parish_list');
        $ownRow = $this->db->table('parish')->where('name', 'Diocesan Scoped Parish')->get()->getRowArray();
        $this->assertNotNull($ownRow);
        $this->assertSame($ownDioceseId, (int) $ownRow['diocese_id']);

        // Creating when diocese_id is omitted defaults to the user's scoped diocese
        $storeOmitted = $this->withHeaders($this->withCsrfHeaders([]))
            ->withBodyFormat('form')
            ->post('parish_list/store', [
                'name' => 'Diocesan Defaulted Parish',
            ]);
        $storeOmitted->assertRedirectTo('/parish_list');
        $omittedRow = $this->db->table('parish')->where('name', 'Diocesan Defaulted Parish')->get()->getRowArray();
        $this->assertNotNull($omittedRow);
        $this->assertSame($ownDioceseId, (int) $omittedRow['diocese_id']);

        // Tampered cross-diocese diocese_id is rejected (AJAX 403 & form redirect)
        $storeTamperedAjax = $this->withHeaders($this->withCsrfHeaders(['X-Requested-With' => 'XMLHttpRequest']))
            ->withBodyFormat('form')
            ->post('parish_list/store', [
                'name' => 'Cross Diocese Tampered Parish',
                'diocese_id' => (string) $otherDioceseId,
            ]);
        $storeTamperedAjax->assertStatus(403);
        $tamperedPayload = json_decode((string) $storeTamperedAjax->getJSON(), true);
        $this->assertSame('SCOPE_FORBIDDEN', $tamperedPayload['error']['code'] ?? null);
        $this->assertNull($this->db->table('parish')->where('name', 'Cross Diocese Tampered Parish')->get()->getRowArray());

        $storeTamperedForm = $this->withHeaders($this->withCsrfHeaders([]))
            ->withBodyFormat('form')
            ->post('parish_list/store', [
                'name' => 'Cross Diocese Tampered Form Parish',
                'diocese_id' => (string) $otherDioceseId,
            ]);
        $storeTamperedForm->assertRedirectTo('/parish_list');
        $this->assertSame(lang('Diocesan.selectedParishOutsideScope'), session('error'));
        $this->assertNull($this->db->table('parish')->where('name', 'Cross Diocese Tampered Form Parish')->get()->getRowArray());
    }

    public function testParishAdminIsBlockedFromCreateAndStore(): void
    {
        $provinceId = $this->insertProvince('5', 'Province Epsilon');
        $dioceseId = $this->insertDiocese($provinceId, 'Diocese of Epsilon');
        $this->db->table('parish')->insert([
            'diocese_id' => $dioceseId,
            'name' => 'Existing Parish',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $parishId = (int) $this->db->insertID();

        $userId = $this->insertUser('parish.admin.blocked');
        $this->upsertProfile($userId, $parishId, $dioceseId, $provinceId);
        $this->injectAuth($userId, ['parishadmin'], ['parish.edit', 'dashboard.view']);

        $createResponse = $this->get('parish_list/create');
        $createResponse->assertRedirectTo('/parish_list');
        $this->assertSame(lang('Diocesan.parishCreateRestricted'), session('error'));

        $storeAjax = $this->withHeaders($this->withCsrfHeaders(['X-Requested-With' => 'XMLHttpRequest']))
            ->withBodyFormat('form')
            ->post('parish_list/store', [
                'name' => 'Parish Admin Blocked Ajax',
                'diocese_id' => (string) $dioceseId,
            ]);
        $storeAjax->assertStatus(403);
        $payload = json_decode((string) $storeAjax->getJSON(), true);
        $this->assertSame('PARISH_CREATE_FORBIDDEN', $payload['error']['code'] ?? null);
        $this->assertNull($this->db->table('parish')->where('name', 'Parish Admin Blocked Ajax')->get()->getRowArray());

        $storeForm = $this->withHeaders($this->withCsrfHeaders([]))
            ->withBodyFormat('form')
            ->post('parish_list/store', [
                'name' => 'Parish Admin Blocked Form',
                'diocese_id' => (string) $dioceseId,
            ]);
        $storeForm->assertRedirectTo('/parish_list');
        $this->assertNull($this->db->table('parish')->where('name', 'Parish Admin Blocked Form')->get()->getRowArray());
    }

    private function withCsrfHeaders(array $headers): array
    {
        $headers[csrf_header()] = csrf_hash();

        return $headers;
    }

    private function insertProvince(string $number, string $name): int
    {
        $this->db->table('province')->insert([
            'province_number' => $number,
            'name' => $name,
            'sort_order' => (int) $number,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertDiocese(int $provinceId, string $name): int
    {
        $this->db->table('diocese')->insert([
            'province_id' => $provinceId,
            'name' => $name,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertUser(string $username): int
    {
        $this->db->table('users')->insert([
            'username' => $username,
            'active' => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function upsertProfile(int $userId, int $parishId, int $dioceseId, ?int $provinceId = null): void
    {
        $this->db->table('profile')->insert([
            'user_id' => $userId,
            'parish_id' => $parishId > 0 ? $parishId : null,
            'diocese_id' => $dioceseId > 0 ? $dioceseId : null,
            'province_id' => $provinceId,
            'first_name' => 'Test',
            'last_name' => 'Admin',
            'portal_access' => 'enabled',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param list<string> $groups
     * @param list<string> $permissions
     */
    private function injectAuth(int $userId, array $groups, array $permissions): void
    {
        $fakeUser = new class($userId, $groups, $permissions) extends User {
            /**
             * @param list<string> $groupsForTest
             * @param list<string> $permsForTest
             */
            public function __construct(
                private int $idForTest,
                private array $groupsForTest,
                private array $permsForTest
            ) {
                parent::__construct([
                    'id' => $idForTest,
                    'username' => 'parish.create.test.' . $idForTest,
                    'email' => 'parish.create.test.' . $idForTest . '@example.org',
                    'active' => 1,
                ]);
            }

            public function can(string ...$permissions): bool
            {
                foreach ($permissions as $permission) {
                    if (! in_array($permission, $this->permsForTest, true)) {
                        return false;
                    }
                }

                return true;
            }

            public function inGroup(string ...$groups): bool
            {
                foreach ($groups as $group) {
                    if (in_array($group, $this->groupsForTest, true)) {
                        return true;
                    }
                }

                return false;
            }
        };

        $auth = new class(config('Auth'), $fakeUser, $userId) extends Auth {
            public function __construct($config, private User $fakeUser, private int $testUserId)
            {
                parent::__construct($config);
            }

            public function getAuthenticator(): AuthenticatorInterface
            {
                return new class($this->fakeUser) implements AuthenticatorInterface {
                    public function __construct(private User $fakeUser) {}

                    public function attempt(array $credentials): Result
                    {
                        return new Result(['success' => false, 'reason' => 'not-used-in-test']);
                    }

                    public function check(array $credentials): Result
                    {
                        return new Result(['success' => false, 'reason' => 'not-used-in-test']);
                    }

                    public function loggedIn(): bool
                    {
                        return true;
                    }

                    public function login(User $user): void {}

                    public function loginById($userId): void {}

                    public function logout(): void {}

                    public function getUser(): ?User
                    {
                        return $this->fakeUser;
                    }

                    public function recordActiveDate(): void {}

                    public function isPending(): bool
                    {
                        return false;
                    }

                    public function getPendingMessage(): string
                    {
                        return '';
                    }

                    public function startUpAction(string $type, User $user): bool
                    {
                        return false;
                    }
                };
            }

            public function setAuthenticator(?string $alias = null): self
            {
                return $this;
            }

            public function loggedIn(): bool
            {
                return true;
            }

            public function id(): ?int
            {
                return $this->testUserId;
            }

            public function user(): ?User
            {
                return $this->fakeUser;
            }
        };

        Services::injectMock('auth', $auth);
    }
}
