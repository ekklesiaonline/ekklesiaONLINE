<?php

namespace App\Services;

use App\Libraries\Email\GmailApiEmail;
use App\Libraries\Email\MicrosoftGraphEmail;
use Config\Email as EmailConfig;

/**
 * EmailScopeService
 *
 * Resolves the effective From identity and SMTP transport for an outbound
 * email based on the hierarchy tier that owns the send.
 *
 * Resolution order (most specific wins):
 *   parish → diocese → province → organisation → system → Config\Email
 *
 * Security boundary:
 *   - Tenant tiers (parish/diocese/province) may configure From identity and,
 *     optionally, their own SMTP transport for non-credential mail.
 *   - Credential-bearing mail (activation codes, magic links, OTP, device
 *     verification, password-change notices) ALWAYS uses System transport
 *     via credentialMailer() — a tenant relay could intercept the code. The
 *     From mailbox stays on the System-aligned domain; tenant branding is
 *     carried only by the display name and Reply-To.
 */
class EmailScopeService
{
    /**
     * Setting key namespace used for all email-related settings.
     */
    private const KEY_PREFIX = 'email.';


    private const ENABLED_KEY = 'email.enabled';

    /**
     * Outbound transport selector values stored under email.mail_transport.
     */
    public const TRANSPORT_SMTP_PASSWORD   = 'smtp_password';
    public const TRANSPORT_GMAIL_API       = 'gmail_api';
    public const TRANSPORT_MICROSOFT_GRAPH = 'microsoft_graph';

    private const MAIL_TRANSPORT_KEY = 'email.mail_transport';

    /**
     * SMTP transport keys resolved as a single atomic block per tier.
     * Maps the outbound mailer config key to the stored setting suffix.
     */
    private const SMTP_BLOCK_KEYS = [
        'host'        => 'smtp_host',
        'user'        => 'smtp_user',
        'pass'        => 'smtp_pass',
        'port'        => 'smtp_port',
        'crypto'      => 'smtp_crypto',
        'timeout'     => 'smtp_timeout',
        'keep_alive'  => 'smtp_keep_alive',
        'auth_method' => 'smtp_auth_method',
        'protocol'    => 'protocol',
        'mail_path'   => 'mail_path',
        'mail_type'   => 'mail_type',
        'charset'     => 'charset',
        'validate'    => 'validate',
        'priority'    => 'priority',
    ];

    /** @var array<string,bool> */
    private array $enabledCache = [];

    private ConfigurationService $config;
    private HierarchyService $hierarchy;
    private EmailConfig $emailConfig;
    private ?GmailOAuthService $gmailOAuth;
    private ?MicrosoftOAuthService $msOAuth = null;

    public function __construct(
        ?ConfigurationService $config = null,
        ?HierarchyService $hierarchy = null,
        ?EmailConfig $emailConfig = null,
        ?GmailOAuthService $gmailOAuth = null
    ) {
        $this->config      = $config ?? new ConfigurationService();
        $this->hierarchy   = $hierarchy ?? new HierarchyService();
        $this->emailConfig = $emailConfig ?? new EmailConfig();
        $this->gmailOAuth  = $gmailOAuth;
    }

    /**
     * Resolve a scope array from whatever hint the caller has.
     *
     * Recognised hints:
     *   - parish_id  → looks up diocese_id/province_id
     *   - diocese_id → looks up province_id
     *   - province_id
     *
     * @param array<string,int|null> $hint
     * @return array{parish_id: int|null, diocese_id: int|null, province_id: int|null}
     */
    public function resolveScope(array $hint = []): array
    {
        $parishId  = !empty($hint['parish_id'])  ? (int) $hint['parish_id']  : null;
        $dioceseId = !empty($hint['diocese_id']) ? (int) $hint['diocese_id'] : null;
        $provinceId = !empty($hint['province_id']) ? (int) $hint['province_id'] : null;

        // Parish -> diocese -> province
        if ($parishId !== null && $parishId > 0) {
            $parishRow = $this->hierarchy->parishRow($parishId);
            if ($parishRow) {
                $dioceseId  = !empty($parishRow['diocese_id'])  ? (int) $parishRow['diocese_id']  : $dioceseId;
                $provinceId = !empty($parishRow['province_id']) ? (int) $parishRow['province_id'] : $provinceId;
            }
        }

        // Diocese -> province
        if ($dioceseId !== null && $dioceseId > 0 && $provinceId === null) {
            $provinceId = $this->hierarchy->provinceIdForDiocese($dioceseId);
        }

        return [
            'parish_id'   => $parishId   ?? null,
            'diocese_id'  => $dioceseId  ?? null,
            'province_id' => $provinceId ?? null,
        ];
    }

    /**
     * Resolve scope from an existing user's profile/affiliations.
     *
     * @return array{parish_id: int|null, diocese_id: int|null, province_id: int|null}
     */
    public function resolveScopeForUser(int $userId): array
    {
        $db = db_connect();
        $scope = [];

        try {
            $profile = $db->table('profile')->where('user_id', $userId)->get()->getRowArray();
            if (!empty($profile['parish_id'])) {
                $scope['parish_id'] = (int) $profile['parish_id'];
            }
            if (!empty($profile['diocese_id'])) {
                $scope['diocese_id'] = (int) $profile['diocese_id'];
            }
            if (!empty($profile['province_id'])) {
                $scope['province_id'] = (int) $profile['province_id'];
            }
        } catch (\Throwable $e) {
            log_message('debug', '[EmailScopeService] profile lookup failed for user {userId}: {message}', [
                'userId'  => $userId,
                'message' => $e->getMessage(),
            ]);
        }

        if (empty($scope['parish_id'])) {
            try {
                $columns = array_map('strtolower', $db->getFieldNames('parish_affiliation'));
                if (in_array('linked_user_id', $columns, true) && in_array('parish_id', $columns, true)) {
                    $builder = $db->table('parish_affiliation')
                        ->where('linked_user_id', $userId)
                        ->where('deleted_at IS NULL', null, false);

                    if (in_array('is_operational', $columns, true)) {
                        $builder->orderBy('is_operational', 'DESC');
                    }

                    $affiliation = $builder->orderBy('id', 'ASC')->get()->getRowArray();
                    if (!empty($affiliation['parish_id'])) {
                        $scope['parish_id'] = (int) $affiliation['parish_id'];
                    }
                }
            } catch (\Throwable $e) {
                log_message('debug', '[EmailScopeService] affiliation lookup failed for user {userId}: {message}', [
                    'userId'  => $userId,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return $this->resolveScope($scope);
    }

    /**
     * Resolve scope for a freshly registered user using the registration
     * request row (which holds the parish they selected) before affiliations
     * are fully established.
     *
     * @return array{parish_id: int|null, diocese_id: int|null, province_id: int|null}
     */
    public function resolveScopeForPendingUser(int $userId): array
    {
        $db = db_connect();

        try {
            $columns = array_map('strtolower', $db->getFieldNames('user_registration_requests'));
            $parishColumn = null;
            foreach (['requested_parish_id', 'parish_id'] as $candidate) {
                if (in_array($candidate, $columns, true)) {
                    $parishColumn = $candidate;
                    break;
                }
            }

            if ($parishColumn !== null) {
                $request = $db->table('user_registration_requests')
                    ->where('user_id', $userId)
                    ->get()
                    ->getRowArray();

                if (!empty($request[$parishColumn])) {
                    return $this->resolveScope(['parish_id' => (int) $request[$parishColumn]]);
                }
            }
        } catch (\Throwable $e) {
            log_message('debug', '[EmailScopeService] registration-request lookup failed for user {userId}: {message}', [
                'userId'  => $userId,
                'message' => $e->getMessage(),
            ]);
        }

        return $this->resolveScopeForUser($userId);
    }

    /**
     * Resolve the From identity and email config keys for a scope.
     *
     * @param array<string,int|null> $scope
     * @return array{from_email: string, from_name: string, reply_to: string}
     */
    public function senderConfig(array $scope = []): array
    {
        return [
            'from_email' => (string) $this->getScopedSetting($scope, 'from_email', $this->emailConfig->fromEmail),
            'from_name'  => $this->sanitizeFromName((string) $this->getScopedSetting($scope, 'from_name', $this->emailConfig->fromName)),
            'reply_to'   => (string) $this->getScopedSetting($scope, 'reply_to', ''),
        ];
    }

    /**
     * Remove RFC 5322 address-list specials from a display name.
     *
     * Email::setFrom() Q-encodes names containing non-ASCII characters
     * via iconv_mime_encode(), which leaves characters like ',' literal
     * inside the encoded word. Exchange then parses From: as multiple
     * addresses and rejects with "550 5.1.20 Multiple From addresses
     * are not allowed without a Sender address".
     */
    private function sanitizeFromName(string $name): string
    {
        $name = (string) preg_replace('/[,;:@<>"()\[\]\\\\]+/', ' ', $name);

        return trim((string) preg_replace('/\s+/', ' ', $name));
    }

    /**
     * Resolve a complete SMTP config block for a scope, if one exists.
     *
     * The block is resolved atomically per tier: host, user and password
     * must all come from the SAME tier. A partial block is skipped and the
     * next tier up is tried — fields are never mixed across tiers.
     *
     * @param array<string,int|null> $scope
     * @return array<string,mixed>|null
     */
    public function smtpConfig(array $scope = []): ?array
    {
        // A locked core transport key mandates the System-tier block so a
        // tenant cannot partially override a locked transport.
        if ($this->smtpTransportLocked()) {
            return $this->smtpBlockAtTier('system', null);
        }

        foreach ($this->scopeTiers($scope) as [$tier, $id]) {
            if (!$this->isTierEnabled($tier, $id)) {
                continue;
            }

            $block = $this->smtpBlockAtTier($tier, $id);
            if ($block !== null) {
                return $block;
            }
        }

        return null;
    }

    /**
     * Ordered tiers for a scope, most specific first.
     *
     * @param array<string,int|null> $scope
     * @return list<array{0:string,1:int|null}>
     */
    private function scopeTiers(array $scope): array
    {
        $tiers = [];
        foreach (['parish_id' => 'parish', 'diocese_id' => 'diocese', 'province_id' => 'province'] as $scopeKey => $tier) {
            if (!empty($scope[$scopeKey])) {
                $tiers[] = [$tier, (int) $scope[$scopeKey]];
            }
        }
        $tiers[] = ['organisation', null];
        $tiers[] = ['system', null];

        return $tiers;
    }

    /**
     * A tier may disable its own email.* settings without deleting them;
     * a disabled tier is skipped and the next tier up applies.
     */
    private function isTierEnabled(string $tier, ?int $id): bool
    {
        $cacheKey = $tier . ':' . ($id ?? 0);
        if (array_key_exists($cacheKey, $this->enabledCache)) {
            return $this->enabledCache[$cacheKey];
        }

        $value = $this->config->getSettingForTier($tier, $id, self::ENABLED_KEY, null);

        return $this->enabledCache[$cacheKey] = $value === null
            ? true
            : (filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false);
    }

    /**
     * Whether a core SMTP key is locked at the System tier.
     */
    private function smtpTransportLocked(): bool
    {
        foreach (['smtp_host', 'smtp_user', 'smtp_pass'] as $key) {
            if ($this->config->isSettingLocked(self::KEY_PREFIX . $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Read the SMTP block from a single tier. Returns null unless host,
     * user and password are all present at that tier.
     */
    private function smtpBlockAtTier(string $tier, ?int $id): ?array
    {
        $smtp = [];
        foreach (self::SMTP_BLOCK_KEYS as $outKey => $settingKey) {
            $value = $this->config->getSettingForTier($tier, $id, self::KEY_PREFIX . $settingKey, null);
            if ($value !== null && $value !== '') {
                $smtp[$outKey] = $value;
            }
        }

        if (empty($smtp['host']) || empty($smtp['user']) || empty($smtp['pass'])) {
            return null;
        }

        return $smtp;
    }

    /**
     * Resolve the outbound transport for a scope, atomically per tier.
     *
     * The transport selector (email.mail_transport) and its credentials are
     * always read from the SAME tier — a parish Gmail grant never mixes with
     * a diocese SMTP block and vice versa.
     *
     * Semantics:
     *   - transport 'gmail_api' at a tier → Gmail transport for that tier.
     *     A missing/invalid grant does NOT fall through to a parent tier;
     *     the returned GmailApiEmail fails closed with GMAIL_GRANT_INVALID.
     *   - transport 'smtp_password' (or unset) → existing all-or-nothing
     *     SMTP block semantics: a partial block skips to the next tier.
     *   - no tier yields a transport → kind smtp_password with smtp=null,
     *     which mailer() resolves to Config\Email / shared service('email').
     *
     * When the transport selector or a core SMTP key is locked at the
     * System tier, only the System tier is evaluated — tenants cannot
     * substitute their own transport.
     *
     * @param array<string,int|null> $scope
     * @return array{kind: string, smtp?: array<string,mixed>|null, tier?: string, id?: int|null}
     */
    private function resolveTransport(array $scope): array
    {
        $tiers = ($this->transportLocked() || $this->smtpTransportLocked())
            ? [['system', null]]
            : $this->scopeTiers($scope);

        foreach ($tiers as [$tier, $id]) {
            if (!$this->isTierEnabled($tier, $id)) {
                continue;
            }

            $tierTransport = $this->transportAtTier($tier, $id);
            if ($tierTransport === self::TRANSPORT_MICROSOFT_GRAPH) {
                return [
                    'kind' => self::TRANSPORT_MICROSOFT_GRAPH,
                    'tier' => $tier,
                    'id'   => $id,
                ];
            }

            if ($tierTransport === self::TRANSPORT_GMAIL_API) {
                return [
                    'kind' => self::TRANSPORT_GMAIL_API,
                    'tier' => $tier,
                    'id'   => $id,
                ];
            }

            $block = $this->smtpBlockAtTier($tier, $id);
            if ($block !== null) {
                return ['kind' => self::TRANSPORT_SMTP_PASSWORD, 'smtp' => $block];
            }
        }

        return ['kind' => self::TRANSPORT_SMTP_PASSWORD, 'smtp' => null];
    }

    /**
     * Transport selector stored at exactly one tier. Anything other than
     * 'gmail_api' resolves to password SMTP (safe default).
     */
    private function transportAtTier(string $tier, ?int $id): string
    {
        $value = $this->config->getSettingForTier($tier, $id, self::MAIL_TRANSPORT_KEY, null);

        // Microsoft Graph is a System-tier-only transport.
        if ($value === self::TRANSPORT_MICROSOFT_GRAPH && $tier === 'system') {
            return self::TRANSPORT_MICROSOFT_GRAPH;
        }

        return $value === self::TRANSPORT_GMAIL_API ? self::TRANSPORT_GMAIL_API : self::TRANSPORT_SMTP_PASSWORD;
    }

    /**
     * Whether the transport selector is locked at the System tier.
     */
    private function transportLocked(): bool
    {
        return $this->config->isSettingLocked(self::MAIL_TRANSPORT_KEY);
    }

    private function gmailOAuthService(): GmailOAuthService
    {
        return $this->gmailOAuth ??= new GmailOAuthService($this->config, $this->emailConfig);
    }

    private function microsoftOAuthService(): MicrosoftOAuthService
    {
        return $this->msOAuth ??= new MicrosoftOAuthService($this->config, $this->emailConfig);
    }

    /**
     * Inject a Microsoft OAuth service (tests).
     */
    public function setMicrosoftOAuthService(MicrosoftOAuthService $service): void
    {
        $this->msOAuth = $service;
    }

    /**
     * Build a CI4 Email instance configured for the scope.
     *
     * Options:
     *   - force_system_transport (bool): ignore tenant SMTP; always use the
     *     System/Config\Email transport. Used for credential-bearing mail.
     *   - overrides (array): additional CI4 Email config keys merged on top.
     *
     * @param array<string,int|null> $scope
     * @param array<string,mixed>    $options
     * @return \CodeIgniter\Email\Email
     */
    public function mailer(array $scope = [], array $options = []): \CodeIgniter\Email\Email
    {
        $forceSystem = (bool) ($options['force_system_transport'] ?? false);
        $overrides   = (array) ($options['overrides'] ?? []);

        $sender   = $this->senderConfig($scope);
        // Forced system transport resolves credentials only from the
        // organisation/system tiers so credential-bearing mail never rides
        // a tenant-controlled transport. 'transport_override' pins an
        // explicit transport+tier (used by the settings test mailer to
        // exercise the tier being edited before it is persisted).
        $resolved = $options['transport_override'] ?? $this->resolveTransport($forceSystem ? [] : $scope);
        $isGmail  = $resolved['kind'] === self::TRANSPORT_GMAIL_API;
        $isMs     = $resolved['kind'] === self::TRANSPORT_MICROSOFT_GRAPH;

        if ($isMs) {
            $config = array_merge($this->buildEmailConfig($sender, null), $overrides);
            // Graph owns the protocol end-to-end; never downgrade.
            $config['protocol'] = self::TRANSPORT_MICROSOFT_GRAPH;

            $msOAuth = $this->microsoftOAuthService();
            $mailer  = new MicrosoftGraphEmail(new EmailConfig());
            $mailer->initialize($config);
            $mailer->setMicrosoftTransport($msOAuth, (string) $resolved['tier']);

            $isTenantScope = !empty($scope['parish_id']) || !empty($scope['diocese_id']) || !empty($scope['province_id']);
            $fromEmail     = $sender['from_email'];
            if ($isTenantScope) {
                $connectedMailbox = $msOAuth->accountEmail((string) $resolved['tier']);
                if ($connectedMailbox !== null && $connectedMailbox !== '') {
                    $fromEmail = $connectedMailbox;
                }
            }

            $replyTo = $sender['reply_to'];
            if ($replyTo === '' && $isTenantScope && $sender['from_email'] !== '' && strcasecmp($sender['from_email'], $fromEmail) !== 0) {
                $replyTo = $sender['from_email'];
            }

            if ($fromEmail !== '') {
                $mailer->setFrom($fromEmail, $sender['from_name']);
            }
            if ($replyTo !== '') {
                $mailer->setReplyTo($replyTo);
            }

            return $mailer;
        }

        $config = $this->buildEmailConfig($sender, $isGmail ? null : $resolved['smtp']);
        if ($isGmail) {
            // The Gmail API transport owns the protocol end-to-end; a stored
            // or overridden 'protocol' value must never downgrade the grant
            // to sendmail/mail.
            $config['protocol'] = self::TRANSPORT_GMAIL_API;
        }
        $config = array_merge($config, $overrides);
        if ($isGmail) {
            $config['protocol'] = self::TRANSPORT_GMAIL_API;
        }

        if ($isGmail) {
            // Gmail grants are per-tier credentials — always a dedicated
            // instance, never the shared service('email') singleton.
            $mailer = new GmailApiEmail(new EmailConfig());
        } elseif ($forceSystem || $resolved['smtp'] === null) {
            $mailer = service('email');
        } else {
            // If a tenant is providing their own SMTP credentials, use a
            // non-shared instance so those credentials cannot leak into the
            // shared service('email') state.
            $mailer = new \CodeIgniter\Email\Email(new EmailConfig());
        }
        $mailer->initialize($config);

        if ($isGmail && $mailer instanceof GmailApiEmail) {
            $mailer->setGmailTransport(
                $this->gmailOAuthService(),
                (string) $resolved['tier'],
                isset($resolved['id']) ? (int) $resolved['id'] : null
            );
        }

        if ($sender['from_email'] !== '') {
            $mailer->setFrom($sender['from_email'], $sender['from_name']);
        }

        if ($sender['reply_to'] !== '') {
            $mailer->setReplyTo($sender['reply_to']);
        }

        return $mailer;
    }

    /**
     * System-only mailer. Used for credential-bearing or platform-level mail.
     *
     * @param array<string,mixed> $options
     * @return \CodeIgniter\Email\Email
     */
    public function systemMailer(array $options = []): \CodeIgniter\Email\Email
    {
        return $this->mailer([], array_merge($options, ['force_system_transport' => true]));
    }

    /**
     * Resolve the sender identity for credential-bearing mail.
     *
     * The From mailbox always comes from the Organisation/System tier so the
     * From domain stays aligned with the System transport (a tenant From
     * domain on System SMTP fails DKIM/DMARC alignment). Tenant branding is
     * preserved through the display name and Reply-To.
     *
     * @param array<string,int|null> $scope
     * @return array{from_email: string, from_name: string, reply_to: string}
     */
    public function credentialSenderConfig(array $scope = []): array
    {
        $system = $this->senderConfig([]);
        $scoped = $this->senderConfig($scope);

        return [
            'from_email' => $system['from_email'],
            'from_name'  => $scoped['from_name'],
            'reply_to'   => $scoped['reply_to'],
        ];
    }

    /**
     * Mailer for credential-bearing mail (activation codes, magic links,
     * OTPs, device verification, password-change notices): always System
     * transport with a System-aligned From mailbox, plus the tenant-scoped
     * display name and Reply-To.
     *
     * @param array<string,int|null> $scope
     * @param array<string,mixed>    $options
     * @return \CodeIgniter\Email\Email
     */
    public function credentialMailer(array $scope = [], array $options = []): \CodeIgniter\Email\Email
    {
        $mailer = $this->systemMailer($options);
        $sender = $this->credentialSenderConfig($scope);

        if ($sender['from_email'] !== '') {
            $mailer->setFrom($sender['from_email'], $sender['from_name']);
        }

        if ($sender['reply_to'] !== '') {
            $mailer->setReplyTo($sender['reply_to']);
        }

        return $mailer;
    }

    /**
     * Look up one setting across the hierarchy, respecting system-level locks.
     *
     * @param array<string,int|null> $scope
     * @param string                 $key             Without the 'email.' prefix
     * @param mixed                  $default
     * @return mixed
     */
    public function getScopedSetting(array $scope, string $key, mixed $default = null): mixed
    {
        $fullKey = self::KEY_PREFIX . $key;

        // System lock: a locked system_settings key wins over all lower tiers.
        if ($this->config->isSettingLocked($fullKey)) {
            return $this->config->getSettingForTier('system', null, $fullKey, $default);
        }

        foreach ($this->scopeTiers($scope) as [$tier, $id]) {
            // The enabled flag itself stays readable at every tier; all
            // other keys are skipped when the tier is disabled.
            if ($key !== 'enabled' && !$this->isTierEnabled($tier, $id)) {
                continue;
            }

            $value = $this->config->getSettingForTier($tier, $id, $fullKey, null);
            if ($value !== null) {
                return $value;
            }
        }

        return $default;
    }

    /**
     * Build the CI4 Email configuration array from resolved settings.
     *
     * @param array{from_email: string, from_name: string, reply_to: string} $sender
     * @param array<string,mixed>|null                                       $smtp
     * @return array<string,mixed>
     */
    private function buildEmailConfig(array $sender, ?array $smtp): array
    {
        $config = [
            'userAgent'     => $this->emailConfig->userAgent,
            'protocol'      => $this->stringSetting($smtp['protocol'] ?? null, $this->emailConfig->protocol),
            'mailPath'      => $this->stringSetting($smtp['mail_path'] ?? null, $this->emailConfig->mailPath),
            'SMTPHost'      => $this->stringSetting($smtp['host'] ?? null, $this->emailConfig->SMTPHost),
            'SMTPUser'      => $this->stringSetting($smtp['user'] ?? null, $this->emailConfig->SMTPUser),
            'SMTPPass'      => $this->stringSetting($smtp['pass'] ?? null, $this->emailConfig->SMTPPass),
            'SMTPPort'      => $this->intSetting($smtp['port'] ?? null, $this->emailConfig->SMTPPort),
            'SMTPTimeout'   => $this->intSetting($smtp['timeout'] ?? null, $this->emailConfig->SMTPTimeout),
            'SMTPKeepAlive' => $this->boolSetting($smtp['keep_alive'] ?? null, $this->emailConfig->SMTPKeepAlive),
            'SMTPCrypto'    => $this->stringSetting($smtp['crypto'] ?? null, $this->emailConfig->SMTPCrypto),
            'SMTPAuthMethod'=> $this->stringSetting($smtp['auth_method'] ?? null, $this->emailConfig->SMTPAuthMethod),
            'wordWrap'      => $this->emailConfig->wordWrap,
            'wrapChars'     => $this->emailConfig->wrapChars,
            'mailType'      => $this->stringSetting($smtp['mail_type'] ?? null, $this->emailConfig->mailType),
            'charset'       => $this->stringSetting($smtp['charset'] ?? null, $this->emailConfig->charset),
            'validate'      => $this->boolSetting($smtp['validate'] ?? null, $this->emailConfig->validate),
            'priority'      => $this->intSetting($smtp['priority'] ?? null, $this->emailConfig->priority),
            'CRLF'          => $this->emailConfig->CRLF,
            'newline'       => $this->emailConfig->newline,
            'BCCBatchMode'  => $this->emailConfig->BCCBatchMode,
            'BCCBatchSize'  => $this->emailConfig->BCCBatchSize,
            'DSN'           => $this->emailConfig->DSN,
        ];

        return $config;
    }

    private function stringSetting(mixed $value, string $fallback): string
    {
        return ($value !== null && $value !== '') ? (string) $value : $fallback;
    }

    private function intSetting(mixed $value, int $fallback): int
    {
        return ($value !== null && $value !== '') ? (int) $value : $fallback;
    }

    private function boolSetting(mixed $value, bool $fallback): bool
    {
        if ($value === null || $value === '') {
            return $fallback;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $fallback;
    }
}
