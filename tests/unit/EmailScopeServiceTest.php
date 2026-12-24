<?php

use App\Services\ConfigurationService;
use App\Services\EmailScopeService;
use App\Services\HierarchyService;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Email as EmailConfig;

/**
 * EmailScopeService logic tests using test doubles for the DB-backed
 * collaborators. Keeps the test independent of canonical/test schema drift.
 *
 * @internal
 */
final class EmailScopeServiceTest extends CIUnitTestCase
{
    private FakeConfigurationService $config;
    private FakeHierarchyService $hierarchy;
    private EmailScopeService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = new FakeConfigurationService();
        $this->hierarchy = new FakeHierarchyService();
        $this->service = new EmailScopeService(
            $this->config,
            $this->hierarchy,
            new EmailConfig()
        );
    }

    public function testResolveScopeWalksParishToDioceseToProvince(): void
    {
        $this->hierarchy->parishRows = [
            30 => ['id' => 30, 'diocese_id' => 20, 'province_id' => null],
        ];
        $this->hierarchy->dioceseProvinces = [20 => 10];

        $scope = $this->service->resolveScope(['parish_id' => 30]);

        $this->assertSame(30, $scope['parish_id']);
        $this->assertSame(20, $scope['diocese_id']);
        $this->assertSame(10, $scope['province_id']);
    }

    public function testResolveScopeFallsBackFromDioceseToProvince(): void
    {
        $this->hierarchy->dioceseProvinces = [20 => 10];

        $scope = $this->service->resolveScope(['diocese_id' => 20]);

        $this->assertNull($scope['parish_id']);
        $this->assertSame(20, $scope['diocese_id']);
        $this->assertSame(10, $scope['province_id']);
    }

    public function testSenderConfigFallsBackToConfigEmailWhenNoSettings(): void
    {
        $sender = $this->service->senderConfig([]);
        $config = new EmailConfig();

        $this->assertSame($config->fromEmail, $sender['from_email']);
        $this->assertSame($config->fromName, $sender['from_name']);
        $this->assertSame('', $sender['reply_to']);
    }

    public function testSenderConfigRespectsHierarchy(): void
    {
        $this->hierarchy->parishRows = [
            30 => ['id' => 30, 'diocese_id' => 20, 'province_id' => null],
        ];
        $this->hierarchy->dioceseProvinces = [20 => 10];

        // Set values at every tier; parish wins when present.
        $this->config->values = [
            'email.from_email' => 'system@example.test',
        ];
        $this->config->scopedValues = [
            ['email.from_email', ['parish_id' => 30], 'parish@example.test'],
            ['email.from_email', ['diocese_id' => 20], 'diocese@example.test'],
            ['email.from_email', ['province_id' => 10], 'province@example.test'],
        ];

        $this->assertSame(
            'parish@example.test',
            $this->service->senderConfig(['parish_id' => 30])['from_email']
        );

        $this->assertSame(
            'diocese@example.test',
            $this->service->senderConfig(['diocese_id' => 20])['from_email']
        );
    }

    public function testSmtpConfigRequiresCompleteBlock(): void
    {
        // Partial block → null.
        $this->config->scopedValues = [
            ['email.smtp_host', ['parish_id' => 30], 'smtp.parish.test'],
        ];
        $this->assertNull($this->service->smtpConfig(['parish_id' => 30]));

        // Complete block → used.
        $this->config->scopedValues = [
            ['email.smtp_host', ['parish_id' => 30], 'smtp.parish.test'],
            ['email.smtp_user', ['parish_id' => 30], 'user'],
            ['email.smtp_pass', ['parish_id' => 30], 'secret'],
        ];
        $smtp = $this->service->smtpConfig(['parish_id' => 30]);
        $this->assertNotNull($smtp);
        $this->assertSame('smtp.parish.test', $smtp['host']);
        $this->assertSame('user', $smtp['user']);
        $this->assertSame('secret', $smtp['pass']);
    }

    public function testSmtpConfigNeverMixesTiers(): void
    {
        // Parish has only a host (incomplete); diocese has a complete block.
        // The resolved block must come entirely from the diocese tier.
        $this->config->scopedValues = [
            ['email.smtp_host', ['parish_id' => 30], 'smtp.parish.test'],
            ['email.smtp_host', ['diocese_id' => 20], 'smtp.diocese.test'],
            ['email.smtp_user', ['diocese_id' => 20], 'dio-user'],
            ['email.smtp_pass', ['diocese_id' => 20], 'dio-secret'],
        ];

        $smtp = $this->service->smtpConfig(['parish_id' => 30, 'diocese_id' => 20]);

        $this->assertNotNull($smtp);
        $this->assertSame('smtp.diocese.test', $smtp['host']);
        $this->assertSame('dio-user', $smtp['user']);
        $this->assertSame('dio-secret', $smtp['pass']);
    }

    public function testLockedSmtpKeyForcesSystemTierBlock(): void
    {
        $this->config->locked = ['email.smtp_host' => true];
        $this->config->values = [
            'email.smtp_host' => 'smtp.system.test',
            'email.smtp_user' => 'sys-user',
            'email.smtp_pass' => 'sys-secret',
        ];
        $this->config->scopedValues = [
            ['email.smtp_host', ['parish_id' => 30], 'smtp.parish.test'],
            ['email.smtp_user', ['parish_id' => 30], 'user'],
            ['email.smtp_pass', ['parish_id' => 30], 'secret'],
        ];

        $smtp = $this->service->smtpConfig(['parish_id' => 30]);

        $this->assertNotNull($smtp);
        $this->assertSame('smtp.system.test', $smtp['host']);
        $this->assertSame('sys-user', $smtp['user']);
        $this->assertSame('sys-secret', $smtp['pass']);
    }

    public function testDisabledTierSkipsSmtpAndSender(): void
    {
        $this->config->scopedValues = [
            ['email.enabled',    ['parish_id' => 30], '0'],
            ['email.from_email', ['parish_id' => 30], 'parish@example.test'],
            ['email.smtp_host',  ['parish_id' => 30], 'smtp.parish.test'],
            ['email.smtp_user',  ['parish_id' => 30], 'user'],
            ['email.smtp_pass',  ['parish_id' => 30], 'secret'],
            ['email.from_email', ['diocese_id' => 20], 'diocese@example.test'],
            ['email.smtp_host',  ['diocese_id' => 20], 'smtp.diocese.test'],
            ['email.smtp_user',  ['diocese_id' => 20], 'dio-user'],
            ['email.smtp_pass',  ['diocese_id' => 20], 'dio-secret'],
        ];

        $scope = ['parish_id' => 30, 'diocese_id' => 20];

        $this->assertSame(
            'diocese@example.test',
            $this->service->senderConfig($scope)['from_email']
        );

        $smtp = $this->service->smtpConfig($scope);
        $this->assertNotNull($smtp);
        $this->assertSame('smtp.diocese.test', $smtp['host']);
    }

    public function testEnabledDefaultsToOnWhenUnset(): void
    {
        $this->config->scopedValues = [
            ['email.from_email', ['parish_id' => 30], 'parish@example.test'],
        ];

        $this->assertSame(
            'parish@example.test',
            $this->service->senderConfig(['parish_id' => 30])['from_email']
        );
    }

    public function testSystemLockOverridesLowerTierFrom(): void
    {
        $this->config->locked = ['email.from_email' => true];
        $this->config->values = ['email.from_email' => 'locked@example.test'];
        $this->config->scopedValues = [
            ['email.from_email', ['parish_id' => 30], 'parish@example.test'],
        ];

        $this->assertSame(
            'locked@example.test',
            $this->service->senderConfig(['parish_id' => 30])['from_email']
        );
    }

    public function testSenderConfigStripsAddressListSpecialsFromFromName(): void
    {
        // A comma left literal inside a Q-encoded display name makes
        // Exchange parse From: as multiple addresses (550 5.1.20).
        $this->config->scopedValues = [
            ['email.from_name', ['parish_id' => 30], 'Iglesia Episcopal La Transfiguración, Bani RD'],
        ];

        $fromName = $this->service->senderConfig(['parish_id' => 30])['from_name'];

        $this->assertSame('Iglesia Episcopal La Transfiguración Bani RD', $fromName);
        $this->assertStringNotContainsString(',', $fromName);
    }

    public function testMailerUsesSharedInstanceForSystemTransport(): void
    {
        $mailer1 = $this->service->mailer([]);
        $mailer2 = $this->service->mailer([]);

        $this->assertSame($mailer1, $mailer2);
    }

    public function testMailerUsesNonSharedInstanceForTenantSmtp(): void
    {
        $this->config->scopedValues = [
            ['email.smtp_host', ['parish_id' => 30], 'smtp.parish.test'],
            ['email.smtp_user', ['parish_id' => 30], 'user'],
            ['email.smtp_pass', ['parish_id' => 30], 'secret'],
        ];

        $mailer1 = $this->service->mailer(['parish_id' => 30]);
        $mailer2 = $this->service->mailer(['parish_id' => 30]);

        $this->assertNotSame($mailer1, $mailer2);
        $this->assertInstanceOf(\CodeIgniter\Email\Email::class, $mailer1);
    }

    public function testSystemMailerForcesSystemTransport(): void
    {
        $this->config->scopedValues = [
            ['email.smtp_host', ['parish_id' => 30], 'smtp.parish.test'],
            ['email.smtp_user', ['parish_id' => 30], 'user'],
            ['email.smtp_pass', ['parish_id' => 30], 'secret'],
        ];

        // systemMailer() ignores tenant SMTP.
        $mailer = $this->service->systemMailer();
        $this->assertInstanceOf(\CodeIgniter\Email\Email::class, $mailer);

        $mailer2 = $this->service->systemMailer();
        $this->assertSame($mailer, $mailer2);
    }

    public function testCredentialSenderConfigKeepsSystemFromEmailWithTenantIdentity(): void
    {
        $this->config->values = [
            'email.from_email' => 'noreply@system.test',
            'email.from_name'  => 'ekklesiaONLINE',
        ];
        $this->config->scopedValues = [
            ['email.from_email', ['parish_id' => 30], 'office@parish.test'],
            ['email.from_name',  ['parish_id' => 30], 'Parish Office'],
            ['email.reply_to',   ['parish_id' => 30], 'replies@parish.test'],
        ];

        $sender = $this->service->credentialSenderConfig(['parish_id' => 30]);

        // A tenant From mailbox on System transport would fail DMARC
        // alignment, so only the display name and Reply-To are scoped.
        $this->assertSame('noreply@system.test', $sender['from_email']);
        $this->assertSame('Parish Office', $sender['from_name']);
        $this->assertSame('replies@parish.test', $sender['reply_to']);
    }

    public function testCredentialSenderConfigFallsBackToSystemIdentity(): void
    {
        $this->config->values = [
            'email.from_email' => 'noreply@system.test',
            'email.from_name'  => 'ekklesiaONLINE',
            'email.reply_to'   => 'support@system.test',
        ];

        $sender = $this->service->credentialSenderConfig(['parish_id' => 30]);

        $this->assertSame('noreply@system.test', $sender['from_email']);
        $this->assertSame('ekklesiaONLINE', $sender['from_name']);
        $this->assertSame('support@system.test', $sender['reply_to']);
    }

    public function testCredentialMailerUsesSystemTransport(): void
    {
        $this->config->scopedValues = [
            ['email.smtp_host', ['parish_id' => 30], 'smtp.parish.test'],
            ['email.smtp_user', ['parish_id' => 30], 'user'],
            ['email.smtp_pass', ['parish_id' => 30], 'secret'],
        ];

        // Even with a complete tenant SMTP block, credential mail rides the
        // shared system-transport instance.
        $mailer = $this->service->credentialMailer(['parish_id' => 30]);

        $this->assertInstanceOf(\CodeIgniter\Email\Email::class, $mailer);
        $this->assertSame($this->service->systemMailer(), $mailer);
    }

    public function testGmailTransportSelectsDedicatedMailerAtTier(): void
    {
        $this->config->scopedValues = [
            ['email.mail_transport', ['parish_id' => 30], 'gmail_api'],
        ];

        $mailer = $this->service->mailer(['parish_id' => 30]);

        $this->assertInstanceOf(\App\Libraries\Email\GmailApiEmail::class, $mailer);
        // Never the shared service('email') singleton — tenant grants must
        // not contaminate shared state.
        $this->assertNotSame(service('email'), $mailer);
    }

    public function testGmailTransportFailsClosedWithoutParentSmtpFallback(): void
    {
        // Parish selects gmail_api; the diocese has a complete SMTP block.
        // The Gmail selection must win at its own tier and must NOT fall
        // through to the diocese SMTP transport.
        $this->config->scopedValues = [
            ['email.mail_transport', ['parish_id' => 30], 'gmail_api'],
            ['email.smtp_host', ['diocese_id' => 20], 'smtp.diocese.test'],
            ['email.smtp_user', ['diocese_id' => 20], 'dio-user'],
            ['email.smtp_pass', ['diocese_id' => 20], 'dio-secret'],
        ];

        $mailer = $this->service->mailer(['parish_id' => 30, 'diocese_id' => 20]);

        $this->assertInstanceOf(\App\Libraries\Email\GmailApiEmail::class, $mailer);
    }

    public function testSmtpPasswordTransportKeepsExistingBlockSemantics(): void
    {
        $this->config->scopedValues = [
            ['email.mail_transport', ['parish_id' => 30], 'smtp_password'],
            ['email.smtp_host', ['parish_id' => 30], 'smtp.parish.test'],
            ['email.smtp_user', ['parish_id' => 30], 'user'],
            ['email.smtp_pass', ['parish_id' => 30], 'secret'],
        ];

        $mailer = $this->service->mailer(['parish_id' => 30]);

        $this->assertNotInstanceOf(\App\Libraries\Email\GmailApiEmail::class, $mailer);
        $this->assertInstanceOf(\CodeIgniter\Email\Email::class, $mailer);
    }

    public function testCredentialMailerNeverUsesTenantGmailGrant(): void
    {
        // Parish has an active gmail_api selection; credential mail must
        // still resolve transport from organisation/system tiers only.
        $this->config->scopedValues = [
            ['email.mail_transport', ['parish_id' => 30], 'gmail_api'],
            ['email.mail_transport', ['diocese_id' => 20], 'gmail_api'],
            ['email.mail_transport', ['province_id' => 10], 'gmail_api'],
        ];

        $mailer = $this->service->credentialMailer(['parish_id' => 30]);

        $this->assertNotInstanceOf(\App\Libraries\Email\GmailApiEmail::class, $mailer);
        $this->assertSame($this->service->systemMailer(), $mailer);
    }

    public function testSystemGmailTransportCarriesCredentialMail(): void
    {
        // When the System tier itself selects gmail_api, credential mail
        // legitimately rides the System Gmail grant.
        $this->config->values = [
            'email.mail_transport' => 'gmail_api',
        ];

        $mailer = $this->service->credentialMailer(['parish_id' => 30]);

        $this->assertInstanceOf(\App\Libraries\Email\GmailApiEmail::class, $mailer);
    }

    public function testLockedMailTransportForcesSystemTier(): void
    {
        // A locked transport selector means only the System tier's choice
        // applies — a parish gmail_api selection is ignored.
        $this->config->locked = ['email.mail_transport' => true];
        $this->config->scopedValues = [
            ['email.mail_transport', ['parish_id' => 30], 'gmail_api'],
        ];

        $mailer = $this->service->mailer(['parish_id' => 30]);

        $this->assertNotInstanceOf(\App\Libraries\Email\GmailApiEmail::class, $mailer);
    }

    public function testSystemMicrosoftGraphTransportReturnsDedicatedMailerAndCarriesCredentialMail(): void
    {
        $this->config->values = [
            'email.mail_transport' => 'microsoft_graph',
            'email.from_email'     => 'ekklesiaonline@outlook.com',
            'email.from_name'      => 'EkklesiaONLINE',
        ];
        $this->config->scopedValues = [
            ['email.from_email', ['parish_id' => 30], 'office@parish.test'],
            ['email.from_name',  ['parish_id' => 30], 'Parish Office'],
            ['email.reply_to',   ['parish_id' => 30], 'replies@parish.test'],
        ];

        $mailer = $this->service->mailer([]);
        $this->assertInstanceOf(\App\Libraries\Email\MicrosoftGraphEmail::class, $mailer);
        $this->assertNotSame(service('email'), $mailer);

        $credMailer = $this->service->credentialMailer(['parish_id' => 30]);
        $this->assertInstanceOf(\App\Libraries\Email\MicrosoftGraphEmail::class, $credMailer);
    }

    public function testNonSystemMicrosoftGraphTransportIsIgnored(): void
    {
        $this->config->scopedValues = [
            ['email.mail_transport', ['parish_id' => 30], 'microsoft_graph'],
        ];

        $mailer = $this->service->mailer(['parish_id' => 30]);
        $this->assertNotInstanceOf(\App\Libraries\Email\MicrosoftGraphEmail::class, $mailer);
    }

    public function testParishInheritingSystemMicrosoftGraphUsesConnectedMailboxAndSends(): void
    {
        $fakeMs = new FakeScopeMicrosoftOAuthService();
        $fakeMs->accountEmailValue = 'ekklesiaonline@outlook.com';
        $this->service->setMicrosoftOAuthService($fakeMs);

        $this->config->values = [
            'email.mail_transport' => 'microsoft_graph',
            'email.from_email'     => 'ekklesiaonline@outlook.com',
            'email.from_name'      => 'EkklesiaONLINE',
        ];
        $this->config->scopedValues = [
            ['email.from_email', ['parish_id' => 30], 'office@parish.example'],
            ['email.from_name',  ['parish_id' => 30], 'St. Luke Parish'],
            ['email.reply_to',   ['parish_id' => 30], 'replies@parish.example'],
            ['email.from_email', ['parish_id' => 31], 'office31@parish.example'],
            ['email.from_name',  ['parish_id' => 31], 'St. Mark Parish'],
        ];

        // Parish 30 with explicit reply_to
        $mailer = $this->service->mailer(['parish_id' => 30]);
        $mailer->setTo('admin@parish.example');
        $mailer->setSubject('Pending Registration');
        $mailer->setMessage('<p>Review</p>');

        $this->assertTrue($mailer->send(false));
        $this->assertCount(1, $fakeMs->sentMessages);
        $mime = $fakeMs->sentMessages[0]['mime'];
        $this->assertStringContainsString('ekklesiaonline@outlook.com', $mime);
        $this->assertStringContainsString('St. Luke Parish', $mime);
        $this->assertStringNotContainsString('office@parish.example', $mime);
        $this->assertStringContainsString('Reply-To: <replies@parish.example>', $mime);

        // Parish 31 with no explicit reply_to falls back to parish from_email in Reply-To
        $mailer31 = $this->service->mailer(['parish_id' => 31]);
        $mailer31->setTo('admin@parish.example');
        $mailer31->setSubject('Pending Registration');
        $mailer31->setMessage('<p>Review</p>');

        $this->assertTrue($mailer31->send(false));
        $this->assertCount(2, $fakeMs->sentMessages);
        $mime31 = $fakeMs->sentMessages[1]['mime'];
        $this->assertStringContainsString('ekklesiaonline@outlook.com', $mime31);
        $this->assertStringContainsString('St. Mark Parish', $mime31);
        $this->assertStringContainsString('Reply-To: <office31@parish.example>', $mime31);

        // System scope itself still fails closed when System From mismatches
        $this->config->values['email.from_email'] = 'wrong@example.org';
        $sysMailer = $this->service->mailer([]);
        $sysMailer->setTo('admin@example.org');
        $sysMailer->setSubject('System Test');
        $sysMailer->setMessage('<p>Body</p>');

        $this->assertFalse($sysMailer->send(false));
        $this->assertStringContainsString('MS_SENDER_NOT_PERMITTED', (string) $sysMailer->printDebugger(['headers']));
    }
}

// ------------------------------------------------------------------
// Test doubles
// ------------------------------------------------------------------

class FakeConfigurationService extends ConfigurationService
{
    public array $values = [];
    public array $orgValues = [];
    public array $scopedValues = [];
    public array $locked = [];

    public function __construct()
    {
        // Skip parent constructor; avoid DB-backed model instantiation.
    }

    public function isSettingLocked(string $key): bool
    {
        return $this->locked[$key] ?? false;
    }

    public function getSettingForTier(string $tier, ?int $id, string $key, $default = null): mixed
    {
        if ($tier === 'system') {
            return $this->values[$key] ?? $default;
        }
        if ($tier === 'organisation') {
            return $this->orgValues[$key] ?? $default;
        }

        $tierKey = $tier . '_id';
        foreach ($this->scopedValues as $row) {
            [$rowKey, $rowScope, $rowValue] = $row;
            if ($rowKey === $key && $id !== null && ($rowScope[$tierKey] ?? null) === $id) {
                return $rowValue;
            }
        }

        return $default;
    }

    public function getSettingForScope(string $key, array $scope = [], $default = null): mixed
    {
        // Prefer the most specific scoped match.
        $scope = [
            'parish_id'   => $scope['parish_id']   ?? null,
            'diocese_id'  => $scope['diocese_id']  ?? null,
            'province_id' => $scope['province_id'] ?? null,
        ];

        foreach ($this->scopedValues as $row) {
            [$rowKey, $rowScope, $rowValue] = $row;
            if ($rowKey !== $key) {
                continue;
            }
            $rowScope = [
                'parish_id'   => $rowScope['parish_id']   ?? null,
                'diocese_id'  => $rowScope['diocese_id']  ?? null,
                'province_id' => $rowScope['province_id'] ?? null,
            ];

            $matches = true;
            foreach (['parish_id', 'diocese_id', 'province_id'] as $s) {
                if ($rowScope[$s] !== null && $rowScope[$s] !== $scope[$s]) {
                    $matches = false;
                    break;
                }
            }
            if ($matches) {
                return $rowValue;
            }
        }

        return $this->values[$key] ?? $default;
    }
}

class FakeHierarchyService extends HierarchyService
{
    public array $parishRows = [];
    public array $dioceseProvinces = [];

    public function __construct()
    {
        // Skip parent constructor.
    }

    public function parishRow(int $parishId): ?array
    {
        return $this->parishRows[$parishId] ?? null;
    }

    public function provinceIdForDiocese(int $dioceseId): ?int
    {
        return $this->dioceseProvinces[$dioceseId] ?? null;
    }
}

class FakeScopeMicrosoftOAuthService extends \App\Services\MicrosoftOAuthService
{
    public ?string $accountEmailValue = 'ekklesiaonline@outlook.com';

    /** @var list<array{tier: string, mime: string}> */
    public array $sentMessages = [];

    public function __construct()
    {
    }

    public function accountEmail(string $tier, ?int $id = null): ?string
    {
        return $this->accountEmailValue;
    }

    public function sendMimeMessage(string $tier, ?int $id, string $rawMime): void
    {
        $this->sentMessages[] = ['tier' => $tier, 'mime' => $rawMime];
    }
}
