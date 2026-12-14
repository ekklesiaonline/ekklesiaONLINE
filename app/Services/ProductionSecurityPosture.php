<?php

namespace App\Services;

use Config\App;
use Config\Encryption;

/**
 * ProductionSecurityPosture
 *
 * Boot-time guard that warns when the application is running in production
 * with development-only or insecure configuration.
 *
 * Several security controls only engage under CI_ENVIRONMENT=production
 * (Cookie.secure, App.forceGlobalSecureRequests, Security CSRF redirect),
 * and DeviceVerificationPolicy silently refuses the device-verification
 * bypass outside testing/development. A production deploy must never rely
 * on those silent refusals, so this check surfaces misconfiguration loudly.
 *
 * This check is log-only: it never blocks or alters the request. It is
 * registered on the pre_system event in app/Config/Events.php (rather than
 * app/Config/Boot/production.php) because env()/log_message()/config() are
 * not yet available while the environment boot files are being included.
 */
final class ProductionSecurityPosture
{
    /**
     * Logs a critical warning when the given environment is production and
     * any dev-only or insecure posture is detected. Safe to call in every
     * environment; returns immediately outside production.
     */
    public static function warnIfMisconfigured(?string $environment = null): void
    {
        $environment ??= defined('ENVIRONMENT') ? ENVIRONMENT : 'production';

        if ($environment !== 'production') {
            return;
        }

        $findings = [];

        $rawFlag = strtolower((string) env('security.disableDeviceVerificationForTesting', '0'));
        if (in_array($rawFlag, ['1', 'true', 'yes', 'on'], true)) {
            $findings[] = 'security.disableDeviceVerificationForTesting is enabled; the device-verification bypass is a development/testing toggle and must be absent or false in production';
        }

        $appConfig = config(App::class);
        $baseUrl = (string) ($appConfig->baseURL ?? '');
        if ($baseUrl !== '' && str_starts_with(strtolower($baseUrl), 'http://')) {
            $findings[] = 'app.baseURL uses the insecure http:// scheme (' . $baseUrl . '); production requires https:// so secure cookies, forced secure requests, and CSRF redirects engage correctly';
        }

        if ($appConfig->CSPEnabled !== true) {
            $findings[] = 'app.CSPEnabled is disabled; production must enforce Content-Security-Policy';
        }

        if ($appConfig->forceGlobalSecureRequests !== true) {
            $findings[] = 'app.forceGlobalSecureRequests is disabled; production must force HTTPS and emit HSTS';
        }

        $encKey = trim((string) (config(Encryption::class)->key ?: env('encryption.key', '')));
        if ($encKey === '' || str_contains(strtoupper($encKey), 'CHANGE_ME')) {
            $findings[] = 'encryption.key is missing or still uses a CHANGE_ME placeholder';
        }

        $blindKey = trim((string) env('encryption.blindIndexKey', ''));
        if ($blindKey === '' || str_contains(strtoupper($blindKey), 'CHANGE_ME')) {
            $findings[] = 'encryption.blindIndexKey is missing or still uses a CHANGE_ME placeholder';
        }

        $twoFaScope = strtolower(trim((string) env('security.login_2fa_scope', 'admins')));
        if ($twoFaScope === 'off') {
            $findings[] = 'security.login_2fa_scope is set to off; production should enforce email 2FA for admins or all users';
        }

        if ($findings === []) {
            return;
        }

        log_message(
            'critical',
            'Production security posture warning: {findings}',
            ['findings' => implode(' | ', $findings)]
        );
    }
}
