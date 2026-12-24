<?php

namespace App\Services;

use App\Libraries\DataEncryption;
use App\Libraries\Email\MicrosoftGraphException;
use Config\Email as EmailConfig;

/**
 * MicrosoftOAuthService
 *
 * OAuth2 lifecycle for the Microsoft Graph outbound transport
 * (personal Outlook.com / Microsoft accounts via the `consumers` tenant):
 *   - builds the Microsoft identity platform consent URL with a signed,
 *     single-use state payload
 *   - exchanges the auth code, discovers the mailbox address via Graph /me,
 *     and persists ONLY the refresh token (encrypted) plus the account email
 *   - refreshes access tokens lazily at send time; Microsoft rotates refresh
 *     tokens, so any newly issued refresh token is re-persisted
 *   - sends RFC 822 MIME through Graph POST /me/sendMail
 *
 * Scope: the System tier only. Tenant tiers keep SMTP / Gmail transports.
 *
 * Security invariants (mirroring GmailOAuthService):
 *   - client id/secret come from Config\Email (.env only), never db_settings
 *   - refresh tokens are stored with is_encrypted=1; access tokens never
 *     touch disk
 *   - state is HMAC-signed, time-boxed (15 min) and nonce-bound to the
 *     initiating session
 *   - no token, auth code, or Microsoft response body is ever logged
 */
class MicrosoftOAuthService
{
    public const TRANSPORT_MICROSOFT_GRAPH = 'microsoft_graph';
    public const TRANSPORT_SMTP            = 'smtp_password';

    public const SCOPE_MAIL_SEND = 'https://graph.microsoft.com/Mail.Send';

    private const OAUTH_SCOPES = [
        'offline_access',
        'openid',
        'email',
        'https://graph.microsoft.com/User.Read',
        self::SCOPE_MAIL_SEND,
    ];

    private const LOGIN_BASE = 'https://login.microsoftonline.com/';
    private const GRAPH_BASE = 'https://graph.microsoft.com/v1.0';

    private const SETTING_TRANSPORT     = 'email.mail_transport';
    private const SETTING_REFRESH_TOKEN = 'email.ms_refresh_token';
    private const SETTING_ACCOUNT_EMAIL = 'email.ms_account_email';

    private const STATE_TTL_SECONDS = 900;
    private const SESSION_NONCES    = 'ms_oauth_nonces';

    /** Microsoft Graph sending is a System-level default only. */
    public const VALID_TIERS = ['system'];

    private ConfigurationService $config;
    private EmailConfig $emailConfig;

    /** @var array<string,string> per-request access-token cache */
    private array $tokenCache = [];

    public function __construct(?ConfigurationService $config = null, ?EmailConfig $emailConfig = null)
    {
        $this->config      = $config ?? new ConfigurationService();
        $this->emailConfig = $emailConfig ?? new EmailConfig();
    }

    public function isConfigured(): bool
    {
        return $this->emailConfig->microsoftClientId !== '' && $this->emailConfig->microsoftClientSecret !== '';
    }

    public function supportsTier(string $tier): bool
    {
        return in_array($tier, self::VALID_TIERS, true);
    }

    /**
     * Registered redirect URI. Must match the Entra app registration exactly.
     */
    public function redirectUri(): string
    {
        return site_url('email/oauth/microsoft/callback');
    }

    private function tenant(): string
    {
        $tenant = trim($this->emailConfig->microsoftTenant);

        return preg_match('/^[A-Za-z0-9.\-]+$/', $tenant) === 1 ? $tenant : 'consumers';
    }

    private function authorizeEndpoint(): string
    {
        return self::LOGIN_BASE . $this->tenant() . '/oauth2/v2.0/authorize';
    }

    private function tokenEndpoint(): string
    {
        return self::LOGIN_BASE . $this->tenant() . '/oauth2/v2.0/token';
    }

    // ------------------------------------------------------------------
    // OAuth flow
    // ------------------------------------------------------------------

    /**
     * @param array{type: string, id: int|null} $scope
     */
    public function connectUrl(array $scope, int $userId): string
    {
        $tier = (string) ($scope['type'] ?? '');
        $this->assertValidScope($tier);

        $nonce = bin2hex(random_bytes(16));
        $state = $this->signState([
            'tier'     => $tier,
            'scope_id' => null,
            'user_id'  => $userId,
            'nonce'    => $nonce,
            'ts'       => time(),
        ]);
        $this->storeStateNonce($nonce);

        return $this->authorizeEndpoint() . '?' . http_build_query([
            'client_id'     => $this->emailConfig->microsoftClientId,
            'response_type' => 'code',
            'redirect_uri'  => $this->redirectUri(),
            'response_mode' => 'query',
            'scope'         => implode(' ', self::OAUTH_SCOPES),
            'state'         => $state,
            'prompt'        => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @return array<string,mixed>|null
     */
    public function parseAndConsumeState(string $state): ?array
    {
        $payload = $this->verifyState($state);
        if ($payload === null || !$this->consumeStateNonce((string) ($payload['nonce'] ?? ''))) {
            return null;
        }

        return $payload;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function verifyState(string $state): ?array
    {
        $parts = explode('.', $state);
        if (count($parts) !== 2) {
            return null;
        }

        [$encoded, $signature] = $parts;
        if (!hash_equals(hash_hmac('sha256', $encoded, $this->stateKey()), $signature)) {
            return null;
        }

        $json    = base64_decode(strtr($encoded, '-_', '+/'), true);
        $payload = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($payload)) {
            return null;
        }

        foreach (['tier', 'scope_id', 'user_id', 'nonce', 'ts'] as $key) {
            if (!array_key_exists($key, $payload)) {
                return null;
            }
        }

        $ts = (int) $payload['ts'];
        if ($ts <= 0 || (time() - $ts) > self::STATE_TTL_SECONDS || $ts > time() + 60) {
            return null;
        }

        if (!is_string($payload['nonce']) || $payload['nonce'] === '') {
            return null;
        }

        return $payload;
    }

    /**
     * @param array<string,mixed> $state verified state payload
     * @return array{ok: bool, tier: string, email: ?string, error: ?string, transport_activated: bool}
     */
    public function handleCallback(string $code, array $state): array
    {
        $tier   = (string) ($state['tier'] ?? '');
        $result = ['ok' => false, 'tier' => $tier, 'email' => null, 'error' => null, 'transport_activated' => false];

        if (!$this->supportsTier($tier)) {
            $result['error'] = 'MS_OAUTH_BAD_STATE';
            return $result;
        }

        if (!$this->isConfigured()) {
            $result['error'] = 'MS_OAUTH_NOT_CONFIGURED';
            return $result;
        }

        try {
            $tokens = $this->requestToken([
                'grant_type'   => 'authorization_code',
                'code'         => $code,
                'redirect_uri' => $this->redirectUri(),
            ]);
        } catch (MicrosoftGraphException $e) {
            $result['error'] = $e->failureCode;
            return $result;
        }
        if (!is_array($tokens) || empty($tokens['access_token'])) {
            $result['error'] = 'MS_OAUTH_EXCHANGE_FAILED';
            return $result;
        }

        $refreshToken = $tokens['refresh_token'] ?? null;
        if (!is_string($refreshToken) || $refreshToken === '') {
            $result['error'] = 'MS_NO_REFRESH_TOKEN';
            return $result;
        }

        $email = $this->discoverAccountEmail((string) $tokens['access_token']);
        if ($email === null) {
            $result['error'] = 'MS_ACCOUNT_DISCOVERY_FAILED';
            return $result;
        }

        $activated = $this->persistGrant($tier, $refreshToken, $email);

        $result['ok']                  = true;
        $result['email']               = $email;
        $result['transport_activated'] = $activated;

        return $result;
    }

    /**
     * Effective System-tier From address (organisation -> system -> Config\Email).
     */
    public function effectiveSystemFromEmail(): string
    {
        $sender = (new EmailScopeService($this->config, null, $this->emailConfig))->senderConfig([]);

        return trim((string) ($sender['from_email'] ?? ''));
    }

    // ------------------------------------------------------------------
    // Grant storage & token lifecycle
    // ------------------------------------------------------------------

    public function refreshToken(string $tier, ?int $id = null): ?string
    {
        if (!$this->supportsTier($tier)) {
            return null;
        }
        $value = $this->config->getSettingForTier($tier, null, self::SETTING_REFRESH_TOKEN, null);

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    public function accountEmail(string $tier, ?int $id = null): ?string
    {
        if (!$this->supportsTier($tier)) {
            return null;
        }
        $value = $this->config->getSettingForTier($tier, null, self::SETTING_ACCOUNT_EMAIL, null);
        $value = is_string($value) ? trim($value) : '';

        return $value !== '' ? $value : null;
    }

    public function hasGrant(string $tier, ?int $id = null): bool
    {
        return $this->refreshToken($tier) !== null && $this->accountEmail($tier) !== null;
    }

    public function transportAt(string $tier, ?int $id = null): string
    {
        if (!$this->supportsTier($tier)) {
            return self::TRANSPORT_SMTP;
        }
        $value = $this->config->getSettingForTier($tier, null, self::SETTING_TRANSPORT, null);

        return $value === self::TRANSPORT_MICROSOFT_GRAPH ? self::TRANSPORT_MICROSOFT_GRAPH : self::TRANSPORT_SMTP;
    }

    /**
     * @return array{available: bool, configured: bool, transport: string, connected: bool, account_email: ?string}
     */
    public function statusForSettings(string $tier, ?int $id = null): array
    {
        $available = $this->supportsTier($tier);

        return [
            'available'     => $available,
            'configured'    => $available && $this->isConfigured(),
            'transport'     => $this->transportAt($tier),
            'connected'     => $available && $this->hasGrant($tier),
            'account_email' => $this->accountEmail($tier),
        ];
    }

    /**
     * Fresh access token. Throws MicrosoftGraphException (MS_*) on failure.
     */
    public function accessToken(string $tier, ?int $id = null): string
    {
        if (isset($this->tokenCache[$tier])) {
            return $this->tokenCache[$tier];
        }

        $refreshToken = $this->refreshToken($tier);
        if ($refreshToken === null) {
            throw new MicrosoftGraphException('MS_GRANT_INVALID');
        }

        $result = $this->requestToken([
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);

        if (!is_array($result) || empty($result['access_token'])) {
            $error = is_array($result) ? strtolower((string) ($result['error'] ?? '')) : '';
            if (in_array($error, ['invalid_grant', 'invalid_client', 'unauthorized_client', 'interaction_required'], true)) {
                throw new MicrosoftGraphException('MS_GRANT_INVALID');
            }
            throw new MicrosoftGraphException('MS_API_ERROR');
        }

        // Microsoft rotates refresh tokens; keep the newest one.
        $rotated = $result['refresh_token'] ?? null;
        if (is_string($rotated) && $rotated !== '' && $rotated !== $refreshToken) {
            $this->config->setSettingForTier($tier, null, self::SETTING_REFRESH_TOKEN, DataEncryption::encrypt($rotated) ?? '', true);
        }

        return $this->tokenCache[$tier] = (string) $result['access_token'];
    }

    /**
     * Submit an RFC 822 message through Graph /me/sendMail (MIME, base64).
     */
    public function sendMimeMessage(string $tier, ?int $id, string $rawMime): void
    {
        $token = $this->accessToken($tier);

        $response = $this->httpRequest('POST', self::GRAPH_BASE . '/me/sendMail', [
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'text/plain',
            ],
            'body' => base64_encode($rawMime),
        ]);

        $status = $response['status'];
        if ($status >= 200 && $status < 300) {
            return;
        }

        throw new MicrosoftGraphException(self::classifyGraphFailure($status, $response['body']));
    }

    /**
     * Map a Graph HTTP failure to a stable MS_* code (body never surfaced).
     */
    public static function classifyGraphFailure(int $status, string $body): string
    {
        $code = '';
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $code = strtolower((string) ($decoded['error']['code'] ?? ''));
        }

        if ($status === 0) {
            return 'MS_API_UNREACHABLE';
        }
        if (str_contains($code, 'sendasdenied')) {
            return 'MS_SENDER_NOT_PERMITTED';
        }
        if ($status === 401) {
            return 'MS_GRANT_INVALID';
        }
        if ($status === 403) {
            return str_contains($code, 'sendas') ? 'MS_SENDER_NOT_PERMITTED' : 'MS_SCOPE_INSUFFICIENT';
        }
        if ($status === 429 || str_contains($code, 'quota') || str_contains($code, 'throttl')) {
            return 'MS_RATE_LIMITED';
        }
        if ($status >= 500) {
            return 'MS_API_UNREACHABLE';
        }

        return 'MS_API_ERROR';
    }

    /**
     * Clear stored credentials and reset the transport to SMTP. Remote
     * consent can be revoked by the owner at account.microsoft.com.
     *
     * @param array{type: string, id: int|null} $scope
     */
    public function disconnect(array $scope): void
    {
        $tier = (string) ($scope['type'] ?? '');
        if (!$this->supportsTier($tier)) {
            return;
        }

        $this->config->setSettingForTier($tier, null, self::SETTING_REFRESH_TOKEN, '', true);
        $this->config->setSettingForTier($tier, null, self::SETTING_ACCOUNT_EMAIL, '', false);
        if ($this->transportAt($tier) === self::TRANSPORT_MICROSOFT_GRAPH) {
            $this->config->setSettingForTier($tier, null, self::SETTING_TRANSPORT, self::TRANSPORT_SMTP, false);
        }

        unset($this->tokenCache[$tier]);
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    private function assertValidScope(string $tier): void
    {
        if (!$this->supportsTier($tier)) {
            throw new \InvalidArgumentException('Microsoft Graph transport is only available at the System tier');
        }
    }

    /**
     * POST to the token endpoint. Returns the decoded body (which may carry
     * an `error` key) or null on transport failure.
     *
     * @param array<string,string> $params
     * @return array<string,mixed>|null
     */
    protected function requestToken(array $params): ?array
    {
        $params += [
            'client_id'     => $this->emailConfig->microsoftClientId,
            'client_secret' => $this->emailConfig->microsoftClientSecret,
            'scope'         => implode(' ', self::OAUTH_SCOPES),
        ];

        $response = $this->httpRequest('POST', $this->tokenEndpoint(), [
            'headers'     => ['Accept' => 'application/json'],
            'form_params' => $params,
        ]);

        if ($response['status'] === 0) {
            throw new MicrosoftGraphException('MS_API_UNREACHABLE');
        }

        $body = json_decode($response['body'], true);

        return is_array($body) ? $body : null;
    }

    protected function discoverAccountEmail(string $accessToken): ?string
    {
        $response = $this->httpRequest('GET', self::GRAPH_BASE . '/me?$select=mail,userPrincipalName', [
            'headers' => [
                'Authorization' => 'Bearer ' . $accessToken,
                'Accept'        => 'application/json',
            ],
        ]);

        if ($response['status'] !== 200) {
            return null;
        }

        $body = json_decode($response['body'], true);
        if (!is_array($body)) {
            return null;
        }

        foreach (['mail', 'userPrincipalName'] as $field) {
            $candidate = (string) ($body[$field] ?? '');
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
                return strtolower($candidate);
            }
        }

        return null;
    }

    /**
     * Minimal HTTP wrapper; extracted so tests can avoid live calls.
     * Returns status 0 on connection failure.
     *
     * @param array<string,mixed> $options
     * @return array{status: int, body: string}
     */
    protected function httpRequest(string $method, string $url, array $options): array
    {
        try {
            $response = \Config\Services::curlrequest([], null, null, false)->request($method, $url, $options + [
                'http_errors' => false,
                'timeout'     => 20,
            ]);

            return ['status' => $response->getStatusCode(), 'body' => (string) $response->getBody()];
        } catch (\Throwable) {
            return ['status' => 0, 'body' => ''];
        }
    }

    /**
     * Persist the encrypted refresh token and mailbox email. Activates the
     * Microsoft Graph transport only when the effective System From address
     * already matches the connected mailbox so sign-in/credential mail
     * cannot break.
     */
    private function persistGrant(string $tier, string $refreshToken, string $email): bool
    {
        $this->config->setSettingForTier($tier, null, self::SETTING_REFRESH_TOKEN, DataEncryption::encrypt($refreshToken) ?? '', true);
        $this->config->setSettingForTier($tier, null, self::SETTING_ACCOUNT_EMAIL, $email, false);
        unset($this->tokenCache[$tier]);

        $effectiveFrom = $this->effectiveSystemFromEmail();
        $matches       = $effectiveFrom !== '' && strcasecmp($effectiveFrom, $email) === 0;
        if ($matches) {
            $this->config->setSettingForTier($tier, null, self::SETTING_TRANSPORT, self::TRANSPORT_MICROSOFT_GRAPH, false);
        }

        return $matches;
    }

    protected function storeStateNonce(string $nonce): void
    {
        $nonces   = (array) (session()->get(self::SESSION_NONCES) ?? []);
        $nonces[] = $nonce;
        session()->set(self::SESSION_NONCES, array_slice(array_values(array_unique($nonces)), -50));
    }

    protected function consumeStateNonce(string $nonce): bool
    {
        if ($nonce === '') {
            return false;
        }

        $nonces = (array) (session()->get(self::SESSION_NONCES) ?? []);
        $index  = array_search($nonce, $nonces, true);
        if ($index === false) {
            return false;
        }

        unset($nonces[$index]);
        session()->set(self::SESSION_NONCES, array_values($nonces));

        return true;
    }

    protected function signState(array $payload): string
    {
        $encoded = rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=');

        return $encoded . '.' . hash_hmac('sha256', $encoded, $this->stateKey());
    }

    protected function stateKey(): string
    {
        $key = (string) (env('encryption.blindIndexKey') ?: env('encryption.key') ?: '');
        if ($key === '') {
            throw new \RuntimeException('No OAuth state signing key configured (encryption.key).');
        }

        // Domain-separate from the Gmail state key.
        return 'microsoft-oauth|' . $key;
    }
}
