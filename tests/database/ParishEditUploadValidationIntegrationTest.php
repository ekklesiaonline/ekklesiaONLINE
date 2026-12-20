<?php

use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Authentication\AuthenticatorInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Result;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;

/**
 * Regression coverage for parish edit image upload validation:
 * invalid logo or banner uploads must redirect back to /parish_list/edit/{id}
 * with field-level warnings rather than following a polluted _ci_previous_url
 * (such as /media/profile-picture/{id}).
 *
 * @internal
 */
final class ParishEditUploadValidationIntegrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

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
        service('superglobals')->setFilesArray([]);
        Services::reset(true);

        parent::tearDown();
    }

    public function testOversizedLogoRedirectsToParishEditWithWarningEvenWhenPreviousUrlIsAvatar(): void
    {
        [$dioceseId, $parishId, $userId] = $this->seedDioceseParishAndAdmin('logo');
        $this->injectDiocesanAdminAuth($userId);

        $request = service('request');
        $fixturePath = WRITEPATH . 'parish_logo_oversize_test.jpg';

        try {
            file_put_contents($fixturePath, 'not needed for an ini-size failure');
            session()->set('_ci_previous_url', base_url('media/profile-picture/23?v=1797712742'));

            service('superglobals')->setFilesArray([
                'logo' => [
                    'name' => 'huge-logo.jpg',
                    'type' => 'image/jpeg',
                    'tmp_name' => $fixturePath,
                    'error' => UPLOAD_ERR_INI_SIZE,
                    'size' => 3 * 1024 * 1024,
                ],
            ]);

            $request->setGlobal('post', [
                'email' => 'updated@example.test',
                'phone' => '555-0199',
            ]);

            $controller = new \Diocese\Controllers\Parishes();
            $controller->initController($request, service('response'), service('logger'));
            $result = $controller->update($parishId);

            $this->assertInstanceOf(RedirectResponse::class, $result);
            $targetPath = parse_url($result->getHeaderLine('Location'), PHP_URL_PATH);
            $this->assertSame('/parish_list/edit/' . $parishId, $targetPath);
            $this->assertStringNotContainsString('/media/profile-picture/', $result->getHeaderLine('Location'));

            $errors = (array) session()->getFlashdata('errors');
            $this->assertSame('The file must be 2 MB or smaller.', $errors['logo'] ?? null);

            $parish = $this->db->table('parish')->where('id', $parishId)->get()->getRowArray();
            $this->assertSame('original@example.test', (string) ($parish['email'] ?? ''));
            $this->assertNull($parish['logo'] ?? null);
        } finally {
            service('superglobals')->setFilesArray([]);
            if (is_file($fixturePath)) {
                unlink($fixturePath);
            }
        }
    }

    public function testDisallowedBannerMimeRedirectsToParishEditWithWarningEvenWhenPreviousUrlIsAvatar(): void
    {
        [$dioceseId, $parishId, $userId] = $this->seedDioceseParishAndAdmin('banner');
        $this->injectDiocesanAdminAuth($userId);

        $fixturePath = WRITEPATH . 'parish_banner_invalid_mime_test.svg';
        $baseRequest = service('request');

        try {
            file_put_contents($fixturePath, '<svg xmlns="http://www.w3.org/2000/svg"><rect width="10" height="10"/></svg>');
            session()->set('_ci_previous_url', base_url('media/profile-picture/23?v=1797712742'));

            $fakeBannerFile = new class(
                $fixturePath,
                'bad-banner.svg',
                'image/svg+xml',
                (int) filesize($fixturePath),
                UPLOAD_ERR_OK
            ) extends \CodeIgniter\HTTP\Files\UploadedFile {
                private string $detectedMime;

                public function __construct(
                    string $path,
                    string $originalName,
                    ?string $mimeType = null,
                    ?int $size = null,
                    ?int $error = null,
                    ?string $clientPath = null
                ) {
                    $this->detectedMime = (string) $mimeType;
                    parent::__construct($path, $originalName, $mimeType, $size, $error, $clientPath);
                }

                public function isValid(): bool
                {
                    return $this->error === UPLOAD_ERR_OK && is_file($this->path);
                }

                public function getMimeType(): string
                {
                    return $this->detectedMime;
                }
            };

            $request = new class(
                config('App'),
                $baseRequest->getUri(),
                null,
                $baseRequest->getUserAgent(),
                $fakeBannerFile
            ) extends \CodeIgniter\HTTP\IncomingRequest {
                public function __construct(
                    $config,
                    $uri,
                    $body,
                    $userAgent,
                    private \CodeIgniter\HTTP\Files\UploadedFile $fakeBanner
                ) {
                    parent::__construct($config, $uri, $body, $userAgent);
                }

                public function getFile(string $fileID): ?\CodeIgniter\HTTP\Files\UploadedFile
                {
                    return $fileID === 'banner' ? $this->fakeBanner : null;
                }
            };
            $request->setLocale('en');
            $request->setGlobal('post', [
                'email' => 'updated@example.test',
                'phone' => '555-0199',
            ]);
            Services::injectMock('request', $request);

            $controller = new \Diocese\Controllers\Parishes();
            $controller->initController($request, service('response'), service('logger'));
            $result = $controller->update($parishId);

            $this->assertInstanceOf(RedirectResponse::class, $result);
            $targetPath = parse_url($result->getHeaderLine('Location'), PHP_URL_PATH);
            $this->assertSame('/parish_list/edit/' . $parishId, $targetPath);
            $this->assertStringNotContainsString('/media/profile-picture/', $result->getHeaderLine('Location'));

            $errors = (array) session()->getFlashdata('errors');
            $this->assertArrayHasKey('banner', $errors);
            $this->assertStringContainsString('JPG, PNG, GIF, WEBP', (string) $errors['banner']);

            $parish = $this->db->table('parish')->where('id', $parishId)->get()->getRowArray();
            $this->assertSame('original@example.test', (string) ($parish['email'] ?? ''));
            $this->assertNull($parish['banner'] ?? null);
        } finally {
            service('superglobals')->setFilesArray([]);
            if (is_file($fixturePath)) {
                unlink($fixturePath);
            }
        }
    }

    /**
     * @return array{0:int,1:int,2:int}
     */
    private function seedDioceseParishAndAdmin(string $suffix): array
    {
        $this->db->table('province')->insert([
            'name' => 'Parish Upload Province ' . $suffix,
            'province_number' => '1',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $provinceId = (int) $this->db->insertID();

        $this->db->table('diocese')->insert([
            'province_id' => $provinceId,
            'name' => 'Parish Upload Diocese ' . $suffix,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $dioceseId = (int) $this->db->insertID();

        $this->db->table('parish')->insert([
            'diocese_id' => $dioceseId,
            'name' => 'St. Upload Test Parish ' . $suffix,
            'email' => 'original@example.test',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $parishId = (int) $this->db->insertID();

        $this->db->table('users')->insert([
            'username' => 'parish.upload.admin.' . $suffix,
            'active' => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $userId = (int) $this->db->insertID();

        $this->db->table('profile')->insert([
            'user_id' => $userId,
            'parish_id' => $parishId,
            'diocese_id' => $dioceseId,
            'first_name' => 'Diocesan',
            'last_name' => 'Admin',
            'portal_access' => 'enabled',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return [$dioceseId, $parishId, $userId];
    }

    private function injectDiocesanAdminAuth(int $userId): void
    {
        $fakeUser = new class($userId) extends User {
            public function __construct(private int $idForTest)
            {
                parent::__construct([
                    'id' => $idForTest,
                    'username' => 'parish.upload.admin.' . $idForTest,
                    'email' => 'parish.upload.admin.' . $idForTest . '@example.org',
                ]);
            }

            public function can(string ...$permissions): bool
            {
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
