<?php

namespace App\Filters;

use CodeIgniter\Filters\SecureHeaders;

/**
 * Application security headers filter.
 *
 * Extends CodeIgniter's SecureHeaders (X-Frame-Options, X-Content-Type-Options,
 * X-Download-Options, X-Permitted-Cross-Domain-Policies, Referrer-Policy)
 * with Permissions-Policy and Cross-Origin-Opener-Policy.
 */
class AppSecureHeaders extends SecureHeaders
{
    public function __construct()
    {
        $this->headers['Permissions-Policy']         = 'camera=(), microphone=(), geolocation=(), payment=()';
        $this->headers['Cross-Origin-Opener-Policy'] = 'same-origin';
    }
}
