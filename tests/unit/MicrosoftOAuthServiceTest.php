<?php

use App\Libraries\DataEncryption;
use App\Libraries\Email\MicrosoftGraphException;
use App\Services\ConfigurationService;
use App\Services\MicrosoftOAuthService;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Email as EmailConfig;

/**
 * MicrosoftOAuthService tests — HTTP calls are stubbed; no live Entra/Graph access.
 *
 * @internal
 */
final class MicrosoftOAuthServiceTest extends CIUnitTestCase
{
    private FakeMsOAuthConfig $config;
    private EmailConfig $emailConfig;
    private TestableMicrosoftOAuthService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = new FakeMsOAuthConfig();
        $this->emailConfig = new EmailConfig();
        $this->emailConfig->microsoftClientId = 'ms-client-id';
        $this->emailConfig->microsoftClientSecret = 'ms-client-secret';
        $this->emailConfig->microsoftTenant = 'consumers';
        $this->service = new TestableMicrosoftOAuthService($this->config, $this->emailConfig);
    }

    public function testIsConfiguredRequiresClientIdAndSecret(): void
    {
        $this->assertTrue($this->service->isConfigured());

        $empty = new EmailConfig();
        $empty->microsoftClientId = 'id-only';
        $empty->microsoftClientSecret = '';
        $this->assertFalse((new TestableMicrosoftOAuthService($this->config, $empty))->isConfigured());
    }

    public function testSupportsTierIsSystemOnly(): void
    {
        $this->assertTrue($this->service->supportsTier('system'));
        $this->assertFalse($this->service->supportsTier('organisation'));
        $this->assertFalse($this->service->supportsTier('province'));
        $this->assertFalse($this->service->supportsTier('diocese'));
        $this->assertFalse($this->service->supportsTier('parish'));
    }

    public function testConnectUrlBuildsConsumersAuthorizeUrlWithSignedState(): void
    {
        $url = $this->service->connectUrl(['type' => 'system', 'id' => null], 42);

        $this->assertStringStartsWith('https://login.microsoftonline.com/consumers/oauth2/v2.0/authorize?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertSame('ms-client-id', $query['client_id'] ?? null);
        $this->assertSame('code', $query['response_type'] ?? null);
        $this->assertSame($this->service->redirectUri(), $query['redirect_uri'] ?? null);
        $this->assertStringContainsString('https://graph.microsoft.com/Mail.Send', (string) ($query['scope'] ?? ''));
        $this->assertStringContainsString('offline_access', (string) ($query['scope'] ?? ''));
        $this->assertNotEmpty($query['state'] ?? '');

        $parsed = $this->service->parseAndConsumeState((string) $query['state']);
        $this->assertNotNull($parsed);
        $this->assertSame('system', $parsed['tier']);
        $this->assertSame(42, $parsed['user_id']);
        // Nonce is single-use.
        $this->assertNull($this->service->parseAndConsumeState((string) $query['state']));
    }

    public function testConnectUrlRejectsNonSystemTier(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service->connectUrl(['type' => 'parish', 'id' => 5], 42);
    }

    public function testStateVerificationRejectsTamperExpiryAndUnknownNonce(): void
    {
        $url = $this->service->connectUrl(['type' => 'system', 'id' => null], 7);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $state = (string) $query['state'];

        // Tamper signature.
        $this->assertNull($this->service->parseAndConsumeState($state . 'x'));

        // Expired timestamp.
        $expired = $this->service->signForTest([
            'tier' => 'system', 'scope_id' => null, 'user_id' => 7, 'nonce' => 'n-exp', 'ts' => time() - 1000,
        ]);
        $this->service->nonces[] = 'n-exp';
        $this->assertNull($this->service->parseAndConsumeState($expired));

        // Unknown nonce.
        $unknown = $this->service->signForTest([
            'tier' => 'system', 'scope_id' => null, 'user_id' => 7, 'nonce' => 'never-stored', 'ts' => time(),
        ]);
        $this->assertNull($this->service->parseAndConsumeState($unknown));
    }

    public function testHandleCallbackPersistsEncryptedRefreshTokenAndMail(): void
    {
        $this->config->stored['system']['email.from_email'] = 'ekklesiaonline@outlook.com';
        $this->service->httpResponses = [
            ['status' => 200, 'body' => (string) json_encode(['access_token' => 'at-1', 'refresh_token' => 'rt-1'])],
            ['status' => 200, 'body' => (string) json_encode(['mail' => 'EkklesiaOnline@Outlook.com'])],
        ];

        $result = $this->service->handleCallback('auth-code', ['tier' => 'system', 'user_id' => 1]);

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['transport_activated']);
        $this->assertSame('ekklesiaonline@outlook.com', $result['email']);
        $this->assertSame('ekklesiaonline@outlook.com', $this->config->stored['system']['email.ms_account_email'] ?? null);
        $this->assertSame('microsoft_graph', $this->config->stored['system']['email.mail_transport'] ?? null);

        $rawToken = (string) ($this->config->stored['system']['email.ms_refresh_token'] ?? '');
        $this->assertStringStartsWith('enc:v1:', $rawToken);
        $this->assertSame('rt-1', DataEncryption::decrypt($rawToken));
    }

    public function testHandleCallbackWithMismatchedSenderKeepsExistingTransport(): void
    {
        $this->config->stored['system']['email.from_email']     = 'no-reply@example.org';
        $this->config->stored['system']['email.mail_transport'] = 'smtp_password';
        $this->service->httpResponses = [
            ['status' => 200, 'body' => (string) json_encode(['access_token' => 'at-1', 'refresh_token' => 'rt-1'])],
            ['status' => 200, 'body' => (string) json_encode(['mail' => 'ekklesiaonline@outlook.com'])],
        ];

        $result = $this->service->handleCallback('auth-code', ['tier' => 'system', 'user_id' => 1]);

        $this->assertTrue($result['ok']);
        $this->assertFalse($result['transport_activated']);
        $this->assertSame('ekklesiaonline@outlook.com', $this->config->stored['system']['email.ms_account_email'] ?? null);
        $this->assertSame('smtp_password', $this->config->stored['system']['email.mail_transport'] ?? null);
    }

    public function testHandleCallbackFallsBackToUserPrincipalName(): void
    {
        $this->service->httpResponses = [
            ['status' => 200, 'body' => (string) json_encode(['access_token' => 'at-1', 'refresh_token' => 'rt-1'])],
            ['status' => 200, 'body' => (string) json_encode(['mail' => null, 'userPrincipalName' => 'ekklesiaonline@outlook.com'])],
        ];

        $result = $this->service->handleCallback('auth-code', ['tier' => 'system', 'user_id' => 1]);
        $this->assertTrue($result['ok']);
        $this->assertSame('ekklesiaonline@outlook.com', $result['email']);
    }

    public function testHandleCallbackFailureModes(): void
    {
        // Bad tier.
        $res = $this->service->handleCallback('c', ['tier' => 'parish']);
        $this->assertFalse($res['ok']);
        $this->assertSame('MS_OAUTH_BAD_STATE', $res['error']);

        // Missing refresh token.
        $this->service->httpResponses = [
            ['status' => 200, 'body' => (string) json_encode(['access_token' => 'at-1'])],
        ];
        $res = $this->service->handleCallback('c', ['tier' => 'system']);
        $this->assertSame('MS_NO_REFRESH_TOKEN', $res['error']);

        // Network unreachable during token exchange.
        $this->service->httpResponses = [
            ['status' => 0, 'body' => ''],
        ];
        $res = $this->service->handleCallback('c', ['tier' => 'system']);
        $this->assertSame('MS_API_UNREACHABLE', $res['error']);

        // Discovery failed.
        $this->service->httpResponses = [
            ['status' => 200, 'body' => (string) json_encode(['access_token' => 'at-1', 'refresh_token' => 'rt-1'])],
            ['status' => 401, 'body' => '{}'],
        ];
        $res = $this->service->handleCallback('c', ['tier' => 'system']);
        $this->assertSame('MS_ACCOUNT_DISCOVERY_FAILED', $res['error']);
    }

    public function testAccessTokenCachesAndRotatesRefreshToken(): void
    {
        $this->config->stored['system']['email.ms_refresh_token'] = DataEncryption::encrypt('rt-old');
        $this->config->stored['system']['email.ms_account_email'] = 'ekklesiaonline@outlook.com';

        $this->service->httpResponses = [
            ['status' => 200, 'body' => (string) json_encode(['access_token' => 'at-fresh', 'refresh_token' => 'rt-rotated'])],
        ];

        $token1 = $this->service->accessToken('system');
        $token2 = $this->service->accessToken('system');

        $this->assertSame('at-fresh', $token1);
        $this->assertSame('at-fresh', $token2);
        $this->assertCount(1, $this->service->requests);
        $this->assertSame('rt-rotated', DataEncryption::decrypt((string) $this->config->stored['system']['email.ms_refresh_token']));
    }

    public function testAccessTokenThrowsGrantInvalidOnInvalidGrant(): void
    {
        $this->config->stored['system']['email.ms_refresh_token'] = DataEncryption::encrypt('rt-old');
        $this->service->httpResponses = [
            ['status' => 400, 'body' => (string) json_encode(['error' => 'invalid_grant'])],
        ];

        $this->expectException(MicrosoftGraphException::class);
        try {
            $this->service->accessToken('system');
        } catch (MicrosoftGraphException $e) {
            $this->assertSame('MS_GRANT_INVALID', $e->failureCode);
            throw $e;
        }
    }

    public function testSendMimeMessagePostsStandardBase64MimeAndClassifiesFailures(): void
    {
        $this->config->stored['system']['email.ms_refresh_token'] = DataEncryption::encrypt('rt-1');
        $this->config->stored['system']['email.ms_account_email'] = 'ekklesiaonline@outlook.com';
        $this->service->httpResponses = [
            ['status' => 200, 'body' => (string) json_encode(['access_token' => 'at-1'])],
            ['status' => 202, 'body' => ''],
        ];

        $this->service->sendMimeMessage('system', null, "From: ekklesiaonline@outlook.com\r\n\r\nHello");

        $this->assertCount(2, $this->service->requests);
        $sendReq = $this->service->requests[1];
        $this->assertSame('POST', $sendReq['method']);
        $this->assertSame('https://graph.microsoft.com/v1.0/me/sendMail', $sendReq['url']);
        $this->assertSame('text/plain', $sendReq['options']['headers']['Content-Type'] ?? null);
        $this->assertSame('Bearer at-1', $sendReq['options']['headers']['Authorization'] ?? null);
        $this->assertSame(base64_encode("From: ekklesiaonline@outlook.com\r\n\r\nHello"), $sendReq['options']['body'] ?? null);

        $this->assertSame('MS_SENDER_NOT_PERMITTED', MicrosoftOAuthService::classifyGraphFailure(403, '{"error":{"code":"ErrorSendAsDenied"}}'));
        $this->assertSame('MS_SCOPE_INSUFFICIENT', MicrosoftOAuthService::classifyGraphFailure(403, '{"error":{"code":"ErrorAccessDenied"}}'));
        $this->assertSame('MS_RATE_LIMITED', MicrosoftOAuthService::classifyGraphFailure(429, '{}'));
        $this->assertSame('MS_GRANT_INVALID', MicrosoftOAuthService::classifyGraphFailure(401, '{}'));
        $this->assertSame('MS_API_UNREACHABLE', MicrosoftOAuthService::classifyGraphFailure(0, ''));
    }

    public function testDisconnectClearsGrantAndResetsTransportOnlyWhenMicrosoftGraph(): void
    {
        $this->config->stored['system'] = [
            'email.ms_refresh_token' => DataEncryption::encrypt('rt-1'),
            'email.ms_account_email' => 'ekklesiaonline@outlook.com',
            'email.mail_transport'   => 'microsoft_graph',
        ];

        $this->service->disconnect(['type' => 'system', 'id' => null]);

        $this->assertSame('', $this->config->stored['system']['email.ms_refresh_token']);
        $this->assertSame('', $this->config->stored['system']['email.ms_account_email']);
        $this->assertSame('smtp_password', $this->config->stored['system']['email.mail_transport']);

        // If gmail_api is active, disconnect() on Microsoft must leave it untouched.
        $this->config->stored['system']['email.mail_transport'] = 'gmail_api';
        $this->service->disconnect(['type' => 'system', 'id' => null]);
        $this->assertSame('gmail_api', $this->config->stored['system']['email.mail_transport']);
    }
}

class FakeMsOAuthConfig extends ConfigurationService
{
    /** @var array<string,array<string,mixed>> */
    public array $stored = [];

    public function __construct()
    {
    }

    public function isSettingLocked(string $key): bool
    {
        return false;
    }

    public function getSettingForTier(string $tier, ?int $id, string $key, mixed $default = null): mixed
    {
        $val = $this->stored[$tier][$key] ?? $default;
        if (is_string($val) && str_starts_with($val, 'enc:v1:')) {
            return DataEncryption::decrypt($val);
        }

        return $val;
    }

    public function setSettingForTier(string $tier, ?int $id, string $key, mixed $value, bool $encrypt = false): bool
    {
        $this->stored[$tier][$key] = $value;

        return true;
    }
}

class TestableMicrosoftOAuthService extends MicrosoftOAuthService
{
    /** @var list<string> */
    public array $nonces = [];

    /** @var list<array{status: int, body: string}> */
    public array $httpResponses = [];

    /** @var list<array{method: string, url: string, options: array}> */
    public array $requests = [];

    protected function storeStateNonce(string $nonce): void
    {
        $this->nonces[] = $nonce;
    }

    protected function consumeStateNonce(string $nonce): bool
    {
        $idx = array_search($nonce, $this->nonces, true);
        if ($idx === false) {
            return false;
        }
        unset($this->nonces[$idx]);

        return true;
    }

    protected function httpRequest(string $method, string $url, array $options): array
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        return array_shift($this->httpResponses) ?? ['status' => 500, 'body' => '{}'];
    }

    public function signForTest(array $payload): string
    {
        return $this->signState($payload);
    }
}
