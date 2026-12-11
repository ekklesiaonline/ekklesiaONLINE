<?php

declare(strict_types=1);

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Ensures en / es / fr localization parity for Clergy & Leadership transfer keys.
 *
 * @internal
 */
final class ClergyTransferLocalizationParityTest extends CIUnitTestCase
{
    public function testClergyAndLeadershipLanguageFilesMaintainFullLocaleParity(): void
    {
        foreach (['Clergy.php', 'Leadership.php'] as $file) {
            /** @var array<string, string> $en */
            $en = require APPPATH . 'Language/en/' . $file;
            /** @var array<string, string> $es */
            $es = require APPPATH . 'Language/es/' . $file;
            /** @var array<string, string> $fr */
            $fr = require APPPATH . 'Language/fr/' . $file;

            self::assertSame([], array_keys(array_diff_key($en, $es)), $file . ' missing keys in es');
            self::assertSame([], array_keys(array_diff_key($es, $en)), $file . ' extra keys in es');
            self::assertSame([], array_keys(array_diff_key($en, $fr)), $file . ' missing keys in fr');
            self::assertSame([], array_keys(array_diff_key($fr, $en)), $file . ' extra keys in fr');

            if ($file === 'Clergy.php') {
                foreach ($en as $key => $val) {
                    if (str_starts_with($key, 'transfer')) {
                        self::assertNotSame('', trim((string) $val), 'Empty en key: ' . $key);
                        self::assertNotSame('', trim((string) $es[$key]), 'Empty es key: ' . $key);
                        self::assertNotSame('', trim((string) $fr[$key]), 'Empty fr key: ' . $key);
                    }
                }
            }

            if ($file === 'Leadership.php') {
                self::assertNotSame('', trim((string) ($en['roleDiocesanSecretary'] ?? '')));
                self::assertNotSame('', trim((string) ($es['roleDiocesanSecretary'] ?? '')));
                self::assertNotSame('', trim((string) ($fr['roleDiocesanSecretary'] ?? '')));
            }
        }
    }
}
