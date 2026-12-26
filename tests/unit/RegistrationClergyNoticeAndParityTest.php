<?php

declare(strict_types=1);

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Verifies EN/ES/FR key parity for onboarding conversion & clergy notice keys,
 * and ensures /register view renders the static clergy guidance notice.
 *
 * @internal
 */
final class RegistrationClergyNoticeAndParityTest extends CIUnitTestCase
{
    public function testRegisterViewContainsClergyNotice(): void
    {
        $viewSource = file_get_contents(APPPATH . 'Views/auth/register.php');
        self::assertIsString($viewSource);
        self::assertStringContainsString("lang('Auth.registerClergyNotice')", $viewSource);
    }

    public function testOnboardingAndClergyConversionLocaleParity(): void
    {
        $files = ['Diocesan.php', 'Clergy.php', 'Auth.php', 'System.php'];
        $locales = ['en', 'es', 'fr'];

        foreach ($files as $file) {
            $base = require APPPATH . 'Language/en/' . $file;
            $baseKeys = array_keys($base);
            sort($baseKeys);

            foreach ($locales as $locale) {
                $loaded = require APPPATH . 'Language/' . $locale . '/' . $file;
                $keys = array_keys($loaded);
                sort($keys);
                self::assertSame($baseKeys, $keys, sprintf('Key mismatch in %s for locale %s', $file, $locale));
            }
        }
    }
}
