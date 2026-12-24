<?php

namespace App\Libraries\Email;

use RuntimeException;

/**
 * MicrosoftGraphException
 *
 * Carries a stable, redacted MS_* failure code for the Microsoft Graph
 * transport. The message must never contain tokens, auth codes, response
 * bodies, or recipient addresses — only the failure code.
 */
class MicrosoftGraphException extends RuntimeException
{
    public function __construct(
        public readonly string $failureCode,
        string $detail = '',
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct($detail !== '' ? $detail : $failureCode, $code, $previous);
    }
}
