<?php

use App\Libraries\Email\MicrosoftGraphEmail;
use App\Libraries\Email\MicrosoftGraphException;
use App\Services\MicrosoftOAuthService;
use CodeIgniter\Email\Email;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Email as EmailConfig;

/**
 * MicrosoftGraphEmail transport tests — no live Graph calls.
 *
 * @internal
 */
final class MicrosoftGraphEmailTest extends CIUnitTestCase
{
    private FakeMsEmailOAuthService $oauth;

    protected function setUp(): void
    {
        parent::setUp();
        $this->oauth = new FakeMsEmailOAuthService();
    }

    private function mailer(string $from = 'ekklesiaonline@outlook.com'): MicrosoftGraphEmail
    {
        $mailer = new MicrosoftGraphEmail(new EmailConfig());
        $mailer->initialize([
            'protocol' => 'microsoft_graph',
            'mailType' => 'text',
        ]);
        $mailer->setMicrosoftTransport($this->oauth, 'system');
        $mailer->setFrom($from, 'EkklesiaONLINE');
        $mailer->setTo('recipient@example.test');
        $mailer->setSubject('Hello');
        $mailer->setMessage('Plain body');

        return $mailer;
    }

    public function testSendSubmitsRfc822MimeMessage(): void
    {
        $mailer = $this->mailer();

        $this->assertTrue($mailer->send(false));
        $this->assertCount(1, $this->oauth->sentMessages);

        $sent = $this->oauth->sentMessages[0];
        $this->assertSame('system', $sent['tier']);
        $this->assertStringContainsString('From:', $sent['mime']);
        $this->assertStringContainsString('ekklesiaonline@outlook.com', $sent['mime']);
        $this->assertStringContainsString('recipient@example.test', $sent['mime']);
        $this->assertStringContainsString('Plain body', $sent['mime']);
    }

    public function testFromMismatchFailsClosed(): void
    {
        $this->oauth->accountEmailValue = 'ekklesiaonline@outlook.com';
        $mailer = $this->mailer('other@example.test');

        $this->assertFalse($mailer->send(false));
        $this->assertCount(0, $this->oauth->sentMessages);
        $this->assertStringContainsString('MS_SENDER_NOT_PERMITTED', (string) $mailer->printDebugger(['headers']));
    }

    public function testMissingBindingFailsClosed(): void
    {
        $mailer = new MicrosoftGraphEmail(new EmailConfig());
        $mailer->initialize(['protocol' => 'microsoft_graph', 'mailType' => 'text']);
        $mailer->setFrom('ekklesiaonline@outlook.com');
        $mailer->setTo('recipient@example.test');
        $mailer->setMessage('Body');

        $this->assertFalse($mailer->send(false));
        $this->assertStringContainsString('MS_GRANT_INVALID', (string) $mailer->printDebugger(['headers']));
    }

    public function testApiFailureSurfacesClassifiedMarkerWithoutLeakingSecrets(): void
    {
        $this->oauth->sendException = new MicrosoftGraphException('MS_RATE_LIMITED');
        $mailer = $this->mailer();

        $this->assertFalse($mailer->send(false));
        $debugger = (string) $mailer->printDebugger(['headers']);
        $this->assertStringContainsString('MS_RATE_LIMITED', $debugger);
        $this->assertStringNotContainsString('refresh_token', $debugger);
    }

    public function testUnclassifiedThrowableIsNormalized(): void
    {
        $this->oauth->sendException = new RuntimeException('unexpected error');
        $mailer = $this->mailer();

        $this->assertFalse($mailer->send(false));
        $this->assertStringContainsString('MS_API_ERROR', (string) $mailer->printDebugger(['headers']));
    }

    public function testMicrosoftGraphProtocolIsNotCoercedToMail(): void
    {
        $mailer = new MicrosoftGraphEmail(new EmailConfig());
        $mailer->initialize(['protocol' => 'microsoft_graph']);

        $method = new ReflectionMethod(Email::class, 'getProtocol');
        $this->assertSame('microsoft_graph', $method->invoke($mailer));
    }

    public function testMultipartAlternativeAndAttachmentCompile(): void
    {
        $mailer = new MicrosoftGraphEmail(new EmailConfig());
        $mailer->initialize(['protocol' => 'microsoft_graph', 'mailType' => 'html']);
        $mailer->setMicrosoftTransport($this->oauth, 'system');
        $mailer->setFrom('ekklesiaonline@outlook.com');
        $mailer->setTo('recipient@example.test');
        $mailer->setSubject('Multipart');
        $mailer->setMessage('<p>HTML body</p>');
        $mailer->setAltMessage('Plain body');

        $tmp = tempnam(sys_get_temp_dir(), 'msatt') . '.txt';
        file_put_contents($tmp, 'attachment-bytes');
        $mailer->attach($tmp, 'attachment', 'notes.txt');

        try {
            $this->assertTrue($mailer->send(false));
        } finally {
            @unlink($tmp);
        }

        $mime = $this->oauth->sentMessages[0]['mime'];
        $this->assertStringContainsString('multipart/mixed', $mime);
        $this->assertStringContainsString('multipart/alternative', $mime);
        $this->assertStringContainsString('HTML body', $mime);
        $this->assertStringContainsString('notes.txt', $mime);
        $this->assertStringContainsString(base64_encode('attachment-bytes'), $mime);
    }
}

class FakeMsEmailOAuthService extends MicrosoftOAuthService
{
    public ?string $accountEmailValue = 'ekklesiaonline@outlook.com';
    public ?\Throwable $sendException = null;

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
        if ($this->sendException !== null) {
            throw $this->sendException;
        }

        $this->sentMessages[] = ['tier' => $tier, 'mime' => $rawMime];
    }
}
