<?php

use App\Libraries\DataEncryption;
use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;
use Tests\Support\Database\SystemSettingsTestHelper;

/**
 * Feature coverage for the System-tier Microsoft Graph OAuth2 transport:
 * connect/disconnect permission guards, CSRF-protected disconnect,
 * form-boundary protection for ms_account_email / ms_refresh_token, and
 * signed single-use state validation on /email/oauth/microsoft/callback.
 *
 * @internal
 */
final class MicrosoftOAuthSettingsFeatureTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    protected function setUp(): void
    {
        parent::setUp();

        helper(['auth', 'form']);
        Services::reset(true);
        SystemSettingsTestHelper::createAuditLogTable($this->db);
        SystemSettingsTestHelper::createSystemSettingsTableAndSeed($this->db);

        $this->withRoutes([
            ['POST', 'system/email', '\\App\\Controllers\\SystemEmailSettingsController::save'],
            ['GET', 'system/email/microsoft/connect', '\\App\\Controllers\\SystemEmailSettingsController::microsoftConnect'],
            ['POST', 'system/email/microsoft/disconnect', '\\App\\Controllers\\SystemEmailSettingsController::microsoftDisconnect'],
            ['GET', 'email/oauth/microsoft/callback', '\\App\\Controllers\\EmailOAuthController::microsoftCallback'],
        ]);
    }

    protected function tearDown(): void
    {
        Services::reset(true);
        parent::tearDown();
    }

    public function testMicrosoftConnectRequiresSystemAdminPermission(): void
    {
        $userId = $this->insertUser('ms.connect.noperm');
        $this->injectAuth($userId, [], []);

        $response = $this->get('system/email/microsoft/connect');

        $response->assertRedirect();
        $response->assertSessionHas('error');
    }

    public function testMicrosoftDisconnectClearsGrantAndResetsTransport(): void
    {
        $adminId = $this->insertUser('ms.disconnect.admin');
        $this->injectAuth($adminId, ['system.admin'], ['systemadmin']);
        $this->seedMicrosoftGrant();

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->post('system/email/microsoft/disconnect', []);

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $this->assertSystemSetting('email.ms_refresh_token', '');
        $this->assertSystemSetting('email.ms_account_email', '');
        $this->assertSystemSetting('email.mail_transport', 'smtp_password');

        $audit = $this->db->table('audit_log')
            ->where('action', 'email_settings.microsoft_disconnected')
            ->where('user_id', $adminId)
            ->get()
            ->getRowArray();
        self::assertNotNull($audit);
    }

    public function testSaveNeverPersistsMicrosoftCredentialsFromPost(): void
    {
        $adminId = $this->insertUser('ms.save.creds');
        $this->injectAuth($adminId, ['system.admin'], ['systemadmin']);
        $this->seedMicrosoftGrant();
        model(\App\Models\SystemSettingModel::class)->setValue('email.from_email', 'ekklesiaonline@outlook.com', 'string', 'email');

        $this->withHeaders([csrf_header() => csrf_hash()])
            ->post('system/email', [
                'scope_type'       => 'system',
                'mail_transport'   => 'microsoft_graph',
                'ms_refresh_token' => 'forged-token',
                'ms_account_email' => 'attacker@example.org',
            ]);

        $tokenRow = $this->db->table('system_settings')
            ->where('setting_key', 'email.ms_refresh_token')
            ->get()
            ->getRowArray();
        self::assertNotNull($tokenRow);
        self::assertSame('seeded-ms-refresh', DataEncryption::decrypt((string) $tokenRow['setting_value']));
        $this->assertSystemSetting('email.ms_account_email', 'ekklesiaonline@outlook.com');
    }

    public function testSaveMicrosoftTransportRejectedWhenSystemFromDoesNotMatch(): void
    {
        $adminId = $this->insertUser('ms.save.mismatch');
        $this->injectAuth($adminId, ['system.admin'], ['systemadmin']);

        $settings = model(\App\Models\SystemSettingModel::class);
        $settings->setValue('email.ms_refresh_token', (string) DataEncryption::encrypt('seeded-ms-refresh'), 'string', 'email', true);
        $settings->setValue('email.ms_account_email', 'ekklesiaonline@outlook.com', 'string', 'email');
        $settings->setValue('email.mail_transport', 'smtp_password', 'string', 'email');
        $settings->setValue('email.from_email', 'no-reply@example.org', 'string', 'email');

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->post('system/email', [
                'scope_type'     => 'system',
                'mail_transport' => 'microsoft_graph',
            ]);

        $response->assertOK();
        $this->assertSystemSetting('email.mail_transport', 'smtp_password');
    }

    public function testCallbackRejectsTamperedExpiredAndUnknownNonce(): void
    {
        $adminId = $this->insertUser('ms.cb.admin');
        $this->injectAuth($adminId, ['system.admin'], ['systemadmin']);

        $r1 = $this->get('email/oauth/microsoft/callback?state=forged.sig&code=x');
        $r1->assertRedirect();
        $r1->assertSessionHas('error');

        $expired = $this->signMsState([
            'tier' => 'system', 'scope_id' => null, 'user_id' => $adminId, 'nonce' => 'n-exp', 'ts' => time() - 2000,
        ]);
        $r2 = $this->get('email/oauth/microsoft/callback?state=' . $expired . '&code=x');
        $r2->assertRedirect();
        $r2->assertSessionHas('error');

        $unknown = $this->signMsState([
            'tier' => 'system', 'scope_id' => null, 'user_id' => $adminId, 'nonce' => 'never-issued', 'ts' => time(),
        ]);
        $r3 = $this->get('email/oauth/microsoft/callback?state=' . $unknown . '&code=x');
        $r3->assertRedirect();
        $r3->assertSessionHas('error');
    }

    public function testCallbackRejectsNonSystemAdminAndOAuthError(): void
    {
        $userId = $this->insertUser('ms.cb.nonadmin');
        $this->injectAuth($userId, ['parish.edit'], ['parishadmin']);

        $nonce = 'ms-nonce-1';
        $state = $this->signMsState([
            'tier' => 'system', 'scope_id' => null, 'user_id' => $userId, 'nonce' => $nonce, 'ts' => time(),
        ]);
        service('session')->set('ms_oauth_nonces', [$nonce]);

        $response = $this->withSession(['ms_oauth_nonces' => [$nonce]])
            ->get('email/oauth/microsoft/callback?state=' . $state . '&code=x');
        $response->assertRedirect();
        $response->assertSessionHas('error');

        $audit = $this->db->table('audit_log')
            ->where('action', 'email_settings.microsoft_oauth_denied')
            ->where('user_id', $userId)
            ->get()
            ->getRowArray();
        self::assertNotNull($audit);

        // User-denied OAuth error callback.
        $nonce2 = 'ms-nonce-2';
        $state2 = $this->signMsState([
            'tier' => 'system', 'scope_id' => null, 'user_id' => $userId, 'nonce' => $nonce2, 'ts' => time(),
        ]);
        service('session')->set('ms_oauth_nonces', [$nonce2]);
        $response2 = $this->withSession(['ms_oauth_nonces' => [$nonce2]])
            ->get('email/oauth/microsoft/callback?state=' . $state2 . '&error=access_denied');
        $response2->assertRedirect();
        $response2->assertSessionHas('error');
    }

    private function seedMicrosoftGrant(): void
    {
        $settings = model(\App\Models\SystemSettingModel::class);
        $settings->setValue('email.ms_refresh_token', (string) DataEncryption::encrypt('seeded-ms-refresh'), 'string', 'email', true);
        $settings->setValue('email.ms_account_email', 'ekklesiaonline@outlook.com', 'string', 'email');
        $settings->setValue('email.mail_transport', 'microsoft_graph', 'string', 'email');
    }

    private function assertSystemSetting(string $key, string $expected): void
    {
        $row = $this->db->table('system_settings')
            ->where('setting_key', $key)
            ->get()
            ->getRowArray();
        self::assertNotNull($row);
        self::assertSame($expected, (string) $row['setting_value']);
    }

    private function signMsState(array $payload): string
    {
        $key     = 'microsoft-oauth|' . (string) (env('encryption.blindIndexKey') ?: env('encryption.key') ?: '');
        $encoded = rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=');

        return $encoded . '.' . hash_hmac('sha256', $encoded, $key);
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

    private function injectAuth(int $userId, array $permissions, array $groups): void
    {
        $fakeUser = new class($userId, $permissions, $groups) extends User {
            public function __construct(private int $testUserId, private array $permissions, private array $groups)
            {
                parent::__construct([
                    'id'       => $testUserId,
                    'username' => 'ms.oauth.' . $testUserId,
                    'email'    => 'ms.oauth.' . $testUserId . '@example.org',
                ]);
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

            public function inGroup(string ...$groups): bool
            {
                foreach ($groups as $group) {
                    if (in_array($group, $this->groups, true)) {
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
