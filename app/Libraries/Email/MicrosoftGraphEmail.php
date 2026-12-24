<?php

namespace App\Libraries\Email;

use App\Services\MicrosoftOAuthService;
use CodeIgniter\Email\Email;

/**
 * MicrosoftGraphEmail
 *
 * CI4 Email transport that submits the assembled RFC 822 message through
 * Microsoft Graph (POST /me/sendMail, MIME) instead of SMTP.
 *
 * - 'microsoft_graph' must stay in $protocols, otherwise CI4 silently
 *   coerces the protocol to 'mail' (sendmail).
 * - Failures surface only as sanitized MS_* markers via setErrorMessage().
 */
class MicrosoftGraphEmail extends Email
{
    /** @var list<string> */
    protected $protocols = [
        'mail',
        'sendmail',
        'smtp',
        'microsoft_graph',
    ];

    private ?MicrosoftOAuthService $msOAuth = null;
    private string $msTier = '';

    public function setMicrosoftTransport(MicrosoftOAuthService $oauth, string $tier): self
    {
        $this->msOAuth = $oauth;
        $this->msTier  = $tier;

        return $this;
    }

    /**
     * Dispatched by spoolEmail() as 'sendWith' . ucfirst('microsoft_graph').
     */
    protected function sendWithMicrosoft_graph()
    {
        if ($this->msOAuth === null) {
            $this->setErrorMessage('MS_GRANT_INVALID');

            return false;
        }

        // Graph sends as the signed-in mailbox; enforce From alignment.
        $accountEmail = $this->msOAuth->accountEmail($this->msTier);
        if ($accountEmail !== null && $accountEmail !== '') {
            $fromHeader = (string) ($this->headers['From'] ?? '');
            $fromEmail  = '';
            if (preg_match('/<([^<>\s]+@[^<>\s]+)>/', $fromHeader, $m) === 1) {
                $fromEmail = $m[1];
            } elseif (filter_var(trim($fromHeader), FILTER_VALIDATE_EMAIL)) {
                $fromEmail = trim($fromHeader);
            }

            if ($fromEmail === '' || strcasecmp($fromEmail, $accountEmail) !== 0) {
                $this->setErrorMessage('MS_SENDER_NOT_PERMITTED');

                return false;
            }
        }

        try {
            $this->msOAuth->sendMimeMessage($this->msTier, null, $this->headerStr . $this->finalBody);
        } catch (MicrosoftGraphException $e) {
            $this->setErrorMessage($e->failureCode);

            return false;
        } catch (\Throwable) {
            $this->setErrorMessage('MS_API_ERROR');

            return false;
        }

        return true;
    }
}
