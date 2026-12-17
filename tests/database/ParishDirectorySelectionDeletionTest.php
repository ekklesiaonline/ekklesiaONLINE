<?php

use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Authentication\AuthenticatorInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Result;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;

/**
 * Regression coverage for the parish directory deletion guard: the
 * auto-inferred diocesan default parish must not be treated as the
 * admin's deliberately selected working parish, while explicit
 * selections and home parishes remain protected.
 *
 * @internal
 */
final class ParishDirectorySelectionDeletionTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    protected function setUp(): void
    {
        parent::setUp();

        helper('auth');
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

    public function testAutoInferredDefaultParishIsDeletable(): void
    {
        $dioceseId = $this->insertDiocese('Directory Default Diocese');
        $deletedParish = $this->insertParish($dioceseId, 'Deleted Lower Parish');
        $liveParish = $this->insertParish($dioceseId, 'Remaining Live Parish');
        $this->db->table('parish')->where('id', $deletedParish)
            ->update(['deleted_at' => date('Y-m-d H:i:s')]);

        $userId = $this->insertUser('directory.default.admin');
        $this->upsertProfile($userId, 0, $dioceseId);
        $this->injectDiocesanAdminAuth($userId);

        $response = $this->get('parish_list');

        $response->assertOK();
        $response->assertSee('Remaining Live Parish');
        $response->assertSee('media/profile-picture/' . $userId);
        $response->assertSee('data-delete-parish-id="' . $liveParish . '"');
        $response->assertDontSee('Deleted Lower Parish');
        // The directory itself must not persist any parish selection.
        $response->assertSessionMissing('selected_parish_id');
        $response->assertSessionMissing('default_parish_id');

        // Parish workflows still resolve the inferred live-parish default,
        // but the deliberate-selection view of the world stays empty.
        $controller = new class extends \App\Controllers\BaseController {
            public function resolvedParish(): ?int
            {
                return $this->getOperationalParishId();
            }

            public function deliberateParish(): ?int
            {
                return $this->getDeliberateParishSelectionId();
            }
        };
        $controller->initController(service('request'), service('response'), service('logger'));
        self::assertSame($liveParish, $controller->resolvedParish());
        self::assertNull($controller->deliberateParish());
        self::assertSame($liveParish, (int) session('default_parish_id'));
        self::assertNull(session('selected_parish_id'));

        // Even with the inferred default stored, the deletion guard must
        // not treat it as the admin's chosen working parish.
        $delete = $this->withHeaders($this->withCsrfHeaders([]))
            ->withBodyFormat('form')
            ->post('parish_list/delete/' . $liveParish);

        $delete->assertOK();
        $row = $this->db->table('parish')->where('id', $liveParish)->get()->getRowArray();
        self::assertNotNull($row['deleted_at'] ?? null);
    }

    public function testExplicitlySelectedParishStaysProtected(): void
    {
        $dioceseId = $this->insertDiocese('Directory Explicit Diocese');
        $selectedParish = $this->insertParish($dioceseId, 'Chosen Working Parish');
        $otherParish = $this->insertParish($dioceseId, 'Other Live Parish');

        $userId = $this->insertUser('directory.explicit.admin');
        $this->upsertProfile($userId, 0, $dioceseId);
        $this->injectDiocesanAdminAuth($userId);

        $response = $this->withSession(['selected_parish_id' => $selectedParish])
            ->get('parish_list');

        $response->assertOK();
        $response->assertSee('Chosen Working Parish');
        $response->assertSee('Other Live Parish');
        // The deliberately selected parish keeps its protection: no Delete
        // action in the directory, 409 from the server-side guard.
        $response->assertDontSee('data-delete-parish-id="' . $selectedParish . '"');
        $response->assertSee('data-delete-parish-id="' . $otherParish . '"');

        $delete = $this->withSession(['selected_parish_id' => $selectedParish])
            ->withHeaders($this->withCsrfHeaders([]))
            ->withBodyFormat('form')
            ->post('parish_list/delete/' . $selectedParish);

        $delete->assertStatus(409);
        $row = $this->db->table('parish')->where('id', $selectedParish)->get()->getRowArray();
        self::assertNull($row['deleted_at'] ?? null);
    }

    public function testHomeParishStaysProtected(): void
    {
        $dioceseId = $this->insertDiocese('Directory Home Diocese');
        $homeParish = $this->insertParish($dioceseId, 'Admin Home Parish');
        $otherParish = $this->insertParish($dioceseId, 'Non Home Parish');

        $userId = $this->insertUser('directory.home.admin');
        $this->upsertProfile($userId, $homeParish, $dioceseId);
        $this->injectDiocesanAdminAuth($userId);

        $response = $this->get('parish_list');

        $response->assertOK();
        $response->assertDontSee('data-delete-parish-id="' . $homeParish . '"');
        $response->assertSee('data-delete-parish-id="' . $otherParish . '"');

        $delete = $this->withHeaders($this->withCsrfHeaders([]))
            ->withBodyFormat('form')
            ->post('parish_list/delete/' . $homeParish);

        $delete->assertStatus(409);
        $row = $this->db->table('parish')->where('id', $homeParish)->get()->getRowArray();
        self::assertNull($row['deleted_at'] ?? null);
    }

    private function withCsrfHeaders(array $headers): array
    {
        $headers[csrf_header()] = csrf_hash();

        return $headers;
    }

    private function insertProvince(string $name): int
    {
        $this->db->table('province')->insert([
            'name' => $name,
            'province_number' => '1',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertDiocese(string $name): int
    {
        $provinceId = $this->insertProvince($name . ' Province');

        $this->db->table('diocese')->insert([
            'province_id' => $provinceId,
            'name' => $name,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertParish(int $dioceseId, string $name): int
    {
        $this->db->table('parish')->insert([
            'diocese_id' => $dioceseId,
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

        $userId = (int) $this->db->insertID();

        return $userId;
    }

    private function upsertProfile(int $userId, int $parishId, int $dioceseId): void
    {
        $this->db->table('profile')->insert([
            'user_id' => $userId,
            'parish_id' => $parishId,
            'diocese_id' => $dioceseId,
            'first_name' => 'Directory',
            'last_name' => 'Admin',
            'profile_picture' => 'profile/' . $userId . '/avatar/test.jpg',
            'portal_access' => 'enabled',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function injectDiocesanAdminAuth(int $userId): void
    {
        $fakeUser = new class($userId) extends User {
            public function __construct(private int $idForTest)
            {
                parent::__construct([
                    'id' => $idForTest,
                    'username' => 'directory.admin.' . $idForTest,
                    'email' => 'directory.admin.' . $idForTest . '@example.org',
                    'active' => 1,
                ]);
            }

            public function can(string ...$permissions): bool
            {
                $granted = [
                    'diocese.admin',
                    'dashboard.view',
                ];

                foreach ($permissions as $permission) {
                    if (! in_array($permission, $granted, true)) {
                        return false;
                    }
                }

                return true;
            }

            public function inGroup(string ...$groups): bool
            {
                return in_array('dioceseadmin', $groups, true);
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
