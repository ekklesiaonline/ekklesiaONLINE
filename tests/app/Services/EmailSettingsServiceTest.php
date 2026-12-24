<?php

use App\Libraries\DataEncryption;
use App\Models\SystemSettingModel;
use App\Services\EmailSettingsService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\Database\SystemSettingsTestHelper;

/**
 * @internal
 */
final class EmailSettingsServiceTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    private const SCOPE = ['type' => 'system', 'id' => null];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        SystemSettingsTestHelper::createSystemSettingsTableAndSeed(db_connect());
    }

    protected function setUp(): void
    {
        parent::setUp();

        Services::reset();
        SystemSettingsTestHelper::createSystemSettingsTableAndSeed($this->db);
    }

    public function testIdentityOnlySaveLeavesStoredSmtpBlockUntouched(): void
    {
        $settings = model(SystemSettingModel::class);
        $settings->setValue('email.smtp_host', 'smtp.example.org', 'string', 'email');
        $settings->setValue('email.smtp_user', 'mailer@example.org', 'string', 'email');
        $settings->setValue('email.smtp_port', '587', 'string', 'email');
        $settings->setValue('email.smtp_crypto', 'tls', 'string', 'email');

        $service = new EmailSettingsService();
        $errors  = $service->save(self::SCOPE, [
            'section'    => 'identity',
            'enabled'    => '1',
            'from_email' => 'parish@example.org',
            'from_name'  => 'Parish Office',
            'reply_to'   => 'replies@example.org',
        ], true);

        $this->assertSame([], $errors);
        $this->assertSame('parish@example.org', $settings->getValue('email.from_email'));
        $this->assertSame('Parish Office', $settings->getValue('email.from_name'));
        $this->assertSame('smtp.example.org', $settings->getValue('email.smtp_host'));
        $this->assertSame('mailer@example.org', $settings->getValue('email.smtp_user'));
        $this->assertSame('587', $settings->getValue('email.smtp_port'));
        $this->assertSame('tls', $settings->getValue('email.smtp_crypto'));
    }

    public function testSmtpOnlySaveLeavesStoredIdentityUntouched(): void
    {
        $settings = model(SystemSettingModel::class);
        $settings->setValue('email.enabled', '0', 'string', 'email');
        $settings->setValue('email.from_email', 'keep@example.org', 'string', 'email');
        $settings->setValue('email.from_name', 'Keep Me', 'string', 'email');

        $service = new EmailSettingsService();
        $errors  = $service->save(self::SCOPE, [
            'section'     => 'smtp',
            'smtp_host'   => 'smtp.example.org',
            'smtp_user'   => 'mailer@example.org',
            'smtp_pass'   => 'app-password',
            'smtp_port'   => '465',
            'smtp_crypto' => 'ssl',
        ], true);

        $this->assertSame([], $errors);
        $this->assertSame('keep@example.org', $settings->getValue('email.from_email'));
        $this->assertSame('Keep Me', $settings->getValue('email.from_name'));
        $this->assertSame('0', $settings->getValue('email.enabled'));
        $this->assertSame('smtp.example.org', $settings->getValue('email.smtp_host'));
        $this->assertSame('465', $settings->getValue('email.smtp_port'));
    }

    public function testSubmittedEmptyFieldStillClearsStoredValue(): void
    {
        $settings = model(SystemSettingModel::class);
        $settings->setValue('email.reply_to', 'old@example.org', 'string', 'email');

        $service = new EmailSettingsService();
        $errors  = $service->save(self::SCOPE, [
            'section'    => 'identity',
            'enabled'    => '1',
            'from_email' => '',
            'from_name'  => '',
            'reply_to'   => '',
        ], true);

        $this->assertSame([], $errors);
        $this->assertSame('', (string) $settings->getValue('email.reply_to'));
    }

    public function testInvalidFromEmailReturnsFieldError(): void
    {
        $service = new EmailSettingsService();
        $errors  = $service->save(self::SCOPE, [
            'section'    => 'identity',
            'enabled'    => '1',
            'from_email' => 'not-an-email',
        ], true);

        $this->assertArrayHasKey('from_email', $errors);
    }

    public function testGmailTransportRejectedWithoutGrant(): void
    {
        $service = new EmailSettingsService();
        $errors  = $service->save(self::SCOPE, [
            'section'        => 'smtp',
            'enabled'        => '1',
            'mail_transport' => 'gmail_api',
        ], true);

        $this->assertArrayHasKey('mail_transport', $errors);

        $settings = model(SystemSettingModel::class);
        $this->assertNotSame('gmail_api', (string) $settings->getValue('email.mail_transport'));
    }

    public function testGmailTransportPersistsWhenGrantExists(): void
    {
        $settings = model(SystemSettingModel::class);
        $settings->setValue('email.gmail_refresh_token', (string) DataEncryption::encrypt('rt-1'), 'string', 'email');
        $settings->setValue('email.gmail_account_email', 'admin@gmail.com', 'string', 'email');

        $service = new EmailSettingsService();
        $errors  = $service->save(self::SCOPE, [
            'section'        => 'smtp',
            'enabled'        => '1',
            'mail_transport' => 'gmail_api',
        ], true);

        $this->assertSame([], $errors);
        $this->assertSame('gmail_api', (string) $settings->getValue('email.mail_transport'));
    }

    public function testGmailAccountEmailIsNotWritableViaSave(): void
    {
        $settings = model(SystemSettingModel::class);
        $settings->setValue('email.gmail_refresh_token', (string) DataEncryption::encrypt('rt-1'), 'string', 'email');
        $settings->setValue('email.gmail_account_email', 'real@gmail.com', 'string', 'email');

        $service = new EmailSettingsService();
        $errors  = $service->save(self::SCOPE, [
            'section'              => 'smtp',
            'enabled'              => '1',
            'mail_transport'       => 'gmail_api',
            'gmail_account_email'  => 'attacker@evil.example',
        ], true);

        $this->assertSame([], $errors);
        // The callback-owned address must survive a hostile POST untouched.
        $this->assertSame('real@gmail.com', (string) $settings->getValue('email.gmail_account_email'));
    }

    public function testUnknownTransportValueCoercesToSmtp(): void
    {
        $service = new EmailSettingsService();
        $errors  = $service->save(self::SCOPE, [
            'section'        => 'smtp',
            'enabled'        => '1',
            'mail_transport' => 'pigeon_post',
        ], true);

        $this->assertSame([], $errors);
        $settings = model(SystemSettingModel::class);
        $this->assertSame('smtp_password', (string) $settings->getValue('email.mail_transport'));
    }

    public function testMicrosoftTransportRejectedWithoutGrantAndPersistsWithGrant(): void
    {
        $service = new EmailSettingsService();
        $errors  = $service->save(self::SCOPE, [
            'section'        => 'smtp',
            'enabled'        => '1',
            'mail_transport' => 'microsoft_graph',
        ], true);

        $this->assertArrayHasKey('mail_transport', $errors);

        $settings = model(SystemSettingModel::class);
        $settings->setValue('email.ms_refresh_token', (string) DataEncryption::encrypt('ms-rt-1'), 'string', 'email');
        $settings->setValue('email.ms_account_email', 'ekklesiaonline@outlook.com', 'string', 'email');
        $settings->setValue('email.from_email', 'no-reply@example.org', 'string', 'email');

        // Granted, but System From email does not match connected mailbox -> rejected.
        $errors = $service->save(self::SCOPE, [
            'section'        => 'smtp',
            'enabled'        => '1',
            'mail_transport' => 'microsoft_graph',
        ], true);
        $this->assertArrayHasKey('mail_transport', $errors);
        $this->assertNotSame('microsoft_graph', (string) $settings->getValue('email.mail_transport'));

        // Align System From email -> microsoft_graph persists.
        $settings->setValue('email.from_email', 'ekklesiaonline@outlook.com', 'string', 'email');
        $errors = $service->save(self::SCOPE, [
            'section'          => 'smtp',
            'enabled'          => '1',
            'mail_transport'   => 'microsoft_graph',
            'ms_account_email' => 'attacker@evil.example',
        ], true);

        $this->assertSame([], $errors);
        $this->assertSame('microsoft_graph', (string) $settings->getValue('email.mail_transport'));
        $this->assertSame('ekklesiaonline@outlook.com', (string) $settings->getValue('email.ms_account_email'));

        // Changing System From email away while microsoft_graph is active -> rejected.
        $errors = $service->save(self::SCOPE, [
            'section'    => 'identity',
            'enabled'    => '1',
            'from_email' => 'other@example.org',
        ], true);
        $this->assertArrayHasKey('from_email', $errors);
        $this->assertSame('ekklesiaonline@outlook.com', (string) $settings->getValue('email.from_email'));

        $current = $service->currentSettings(self::SCOPE);
        $this->assertSame('microsoft_graph', $current['values']['mail_transport']);
        $this->assertTrue($current['microsoft']['available']);
        $this->assertTrue($current['microsoft']['connected']);
    }

    public function testMicrosoftTransportCoercedToSmtpOnNonSystemTier(): void
    {
        $service = new EmailSettingsService();
        $errors  = $service->save(['type' => 'organisation', 'id' => null], [
            'section'        => 'smtp',
            'enabled'        => '1',
            'mail_transport' => 'microsoft_graph',
        ], true);

        $this->assertSame([], $errors);
        $settings = model(SystemSettingModel::class);
        $this->assertNotSame('microsoft_graph', (string) $settings->getValue('email.mail_transport'));
    }

    public function testMicrosoftGraphCanBeStagedWhileSystemDisabledAndValidatedOnEnable(): void
    {
        $settings = model(SystemSettingModel::class);
        $settings->setValue('email.enabled', '0', 'string', 'email');
        $settings->setValue('email.ms_refresh_token', (string) DataEncryption::encrypt('ms-rt-1'), 'string', 'email');
        $settings->setValue('email.ms_account_email', 'ekklesiaonline@outlook.com', 'string', 'email');
        $settings->setValue('email.from_email', 'mismatch@example.org', 'string', 'email');

        // Transport form omits enabled; staging microsoft_graph while System
        // tier is disabled succeeds even though stored/fallback From differs.
        $service = new EmailSettingsService();
        $errors  = $service->save(self::SCOPE, [
            'section'        => 'smtp',
            'mail_transport' => 'microsoft_graph',
        ], true);

        $this->assertSame([], $errors);
        $this->assertSame('microsoft_graph', (string) $settings->getValue('email.mail_transport'));

        // Re-enabling System tier with a mismatched From email is blocked.
        $errors = $service->save(self::SCOPE, [
            'section' => 'identity',
            'enabled' => '1',
        ], true);

        $this->assertArrayHasKey('from_email', $errors);
        $this->assertSame('0', (string) $settings->getValue('email.enabled'));

        // Re-enabling with a matching From email succeeds.
        $errors = $service->save(self::SCOPE, [
            'section'    => 'identity',
            'enabled'    => '1',
            'from_email' => 'ekklesiaonline@outlook.com',
        ], true);

        $this->assertSame([], $errors);
        $this->assertSame('1', (string) $settings->getValue('email.enabled'));
    }
}
