<?php

namespace App\Commands;

use App\Libraries\DataEncryption;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Batch re-encryption pass for key rotation (docs/ENCRYPTION_KEY_ROTATION_SOP.md
 * §5). Rewrites every encrypted value under the CURRENT encryption.key —
 * mandatory for Procedure A-IR (compromise response) so no ciphertext remains
 * decryptable under a retired key.
 *
 * Coverage:
 *  - enc:v1: fields (prefix-gated; plaintext/NULL rows are skipped — the
 *    model write path encrypts them on next save).
 *  - *_setting tables: is_encrypted=1 rows. enc:v1 values rotate via
 *    DataEncryption; legacy raw-encrypter values are decrypted and upgraded
 *    to enc:v1 (all setting readers try enc:v1 first, and base64 text is
 *    safe in longtext columns where raw binary is not).
 *  - parish_provider_credential: is_encrypted=1 rows, raw-encrypter only
 *    (its reader does not understand enc:v1) — format-preserving rewrite.
 *
 * Idempotent and safe to re-run; encrypted values always re-encrypt to new
 * bytes (random IV), so "changed" means "successfully rewritten", not a diff.
 * *_hash blind-index columns are untouched — they are keyed by
 * blindIndexKey, not encryption.key (see encryption:rehash-indexes).
 */
class EncryptionRotate extends BaseCommand
{
    protected $group       = 'Maintenance';
    protected $name        = 'encryption:rotate';
    protected $description = 'Re-encrypt all encrypted fields under the current encryption.key.';
    protected $usage       = 'encryption:rotate [--dry-run] [surface ...]';
    protected $options     = [
        '--dry-run' => 'Report what would change without writing',
    ];
    protected $arguments   = [
        'surfaces' => 'Optional subset of surfaces to process (default: all)',
    ];

    /** enc:v1:-gated fields: table => [columns] */
    private const ENC_V1_FIELDS = [
        'profile'         => ['phone', 'address', 'address_line_2'],
        'person'          => ['email', 'phone'],
        'donation'        => ['amount'],
        // parish.phone is decrypted on read (ParochialReportDataService);
        // email/address have no decrypt path and stay plaintext.
        'parish'          => ['phone'],
        'system_settings' => ['setting_value'],
    ];

    /** is_encrypted=1 setting tables whose readers accept enc:v1 upgrades */
    private const SETTING_TABLES = [
        'parish_setting',
        'diocese_setting',
        'province_setting',
        'organisation_setting',
    ];

    private const KNOWN_SURFACES = [
        'enc_v1', 'settings', 'provider_credentials',
    ];

    public function run(array $params)
    {
        $dryRun   = CLI::getOption('dry-run') !== null;
        $surfaces = array_values(array_filter($params));
        if ($surfaces === []) {
            $surfaces = self::KNOWN_SURFACES;
        } else {
            $unknown = array_diff($surfaces, self::KNOWN_SURFACES);
            if ($unknown !== []) {
                CLI::error('Unknown surface(s): ' . implode(', ', $unknown) . '. Known: ' . implode(', ', self::KNOWN_SURFACES));
                return EXIT_ERROR;
            }
        }

        $db     = db_connect();
        $totals = ['rows' => 0, 'encrypted' => 0, 'rewritten' => 0, 'skipped_plain' => 0, 'decrypt_fail' => 0];

        foreach ($surfaces as $surface) {
            $stats = match ($surface) {
                'enc_v1'              => $this->rotateEncV1Fields($db, $dryRun),
                'settings'            => $this->rotateSettingTables($db, $dryRun),
                'provider_credentials' => $this->rotateProviderCredentials($db, $dryRun),
                default               => ['rows' => 0, 'encrypted' => 0, 'rewritten' => 0, 'skipped_plain' => 0, 'decrypt_fail' => 0],
            };
            foreach ($stats as $k => $v) {
                $totals[$k] += $v;
            }
            CLI::write(sprintf(
                '%s: %d rows scanned, %d encrypted, %d %s, %d decrypt-fail',
                $surface,
                $stats['rows'],
                $stats['encrypted'],
                $stats['rewritten'],
                $dryRun ? 'would-rewrite' : 'rewritten',
                $stats['decrypt_fail']
            ), $stats['decrypt_fail'] > 0 ? 'yellow' : 'green');
        }

        CLI::write(sprintf(
            'TOTAL: %d rows, %d encrypted, %d %s, %d decrypt-fail',
            $totals['rows'],
            $totals['encrypted'],
            $totals['rewritten'],
            $dryRun ? 'would-rewrite' : 'rewritten',
            $totals['decrypt_fail']
        ), $totals['decrypt_fail'] > 0 ? 'yellow' : 'green');

        return $totals['decrypt_fail'] > 0 ? EXIT_ERROR : EXIT_SUCCESS;
    }

    /** Rotate enc:v1:-prefixed values in the fixed field map. */
    private function rotateEncV1Fields($db, bool $dryRun): array
    {
        $totals = $this->newStats();

        foreach (self::ENC_V1_FIELDS as $table => $columns) {
            $existing = array_map('strval', $db->getFieldNames($table) ?: []);
            $usable   = array_values(array_intersect($columns, $existing));
            $missing  = array_diff($columns, $existing);
            if ($missing !== []) {
                CLI::error("  {$table}: missing column(s) " . implode(',', $missing) . ' — skipped');
            }
            if ($usable === []) {
                continue;
            }

            $rows = $db->table($table)
                ->select(implode(',', array_merge(['id'], $usable)))
                ->get()->getResultArray();

            foreach ($rows as $row) {
                $totals['rows']++;
                $updates = [];
                foreach ($usable as $col) {
                    $val = $row[$col] ?? null;
                    if ($val === null || ! DataEncryption::isEncrypted((string) $val)) {
                        $totals['skipped_plain']++;
                        continue;
                    }
                    $totals['encrypted']++;
                    $plain = DataEncryption::decrypt((string) $val);
                    if ($plain === null) {
                        $totals['decrypt_fail']++;
                        continue;
                    }
                    $new = DataEncryption::encrypt($plain);
                    if ($new !== null && $new !== $val) {
                        $updates[$col] = $new;
                    }
                }
                $this->applyUpdates($db, $table, (int) $row['id'], $updates, $totals, $dryRun);
            }
        }

        return $totals;
    }

    /** Rotate is_encrypted=1 values in the tiered setting tables. */
    private function rotateSettingTables($db, bool $dryRun): array
    {
        $totals = $this->newStats();

        foreach (self::SETTING_TABLES as $table) {
            $existing = array_map('strval', $db->getFieldNames($table) ?: []);
            if (! in_array('is_encrypted', $existing, true) || ! in_array('value', $existing, true)) {
                CLI::error("  {$table}: missing value/is_encrypted — skipped");
                continue;
            }

            $rows = $db->table($table)->where('is_encrypted', 1)->get()->getResultArray();
            foreach ($rows as $row) {
                $totals['rows']++;
                $val = $row['value'] ?? null;
                if ($val === null || $val === '') {
                    $totals['skipped_plain']++;
                    continue;
                }
                $totals['encrypted']++;

                if (DataEncryption::isEncrypted((string) $val)) {
                    $plain = DataEncryption::decrypt((string) $val);
                    $new   = $plain !== null ? DataEncryption::encrypt($plain) : null;
                } else {
                    // Legacy raw-encrypter value — upgrade to enc:v1 text.
                    try {
                        $plain = service('encrypter')->decrypt($val);
                        $new   = is_string($plain) ? DataEncryption::encrypt($plain) : null;
                    } catch (\Throwable) {
                        $plain = null;
                        $new   = null;
                    }
                }

                if ($plain === null || $new === null) {
                    $totals['decrypt_fail']++;
                    continue;
                }
                if ($new !== $val) {
                    $this->applyUpdates($db, $table, (int) $row['id'], ['value' => $new], $totals, $dryRun);
                }
            }
        }

        return $totals;
    }

    /** Rotate parish_provider_credential — raw encrypter only (reader has no enc:v1 path). */
    private function rotateProviderCredentials($db, bool $dryRun): array
    {
        $totals = $this->newStats();
        $table  = 'parish_provider_credential';

        $existing = array_map('strval', $db->getFieldNames($table) ?: []);
        if (! in_array('credential_value', $existing, true) || ! in_array('is_encrypted', $existing, true)) {
            CLI::error("  {$table}: missing credential_value/is_encrypted — skipped");
            return $totals;
        }

        $rows = $db->table($table)->where('is_encrypted', 1)->get()->getResultArray();
        foreach ($rows as $row) {
            $totals['rows']++;
            $val = $row['credential_value'] ?? null;
            if ($val === null || $val === '') {
                $totals['skipped_plain']++;
                continue;
            }
            if (DataEncryption::isEncrypted((string) $val)) {
                // Reader cannot parse enc:v1 — flag for manual review.
                CLI::error("  {$table}#{$row['id']}: enc:v1 value incompatible with raw-encrypter reader — skipped");
                $totals['decrypt_fail']++;
                continue;
            }
            $totals['encrypted']++;

            try {
                $plain = service('encrypter')->decrypt($val);
            } catch (\Throwable) {
                $totals['decrypt_fail']++;
                continue;
            }
            if (! is_string($plain)) {
                $totals['decrypt_fail']++;
                continue;
            }

            $new = service('encrypter')->encrypt($plain);
            if ($new !== $val) {
                $this->applyUpdates($db, $table, (int) $row['id'], ['credential_value' => $new], $totals, $dryRun);
            }
        }

        return $totals;
    }

    private function applyUpdates($db, string $table, int $id, array $updates, array &$totals, bool $dryRun): void
    {
        if ($updates === []) {
            return;
        }
        $totals['rewritten']++;
        if (! $dryRun) {
            $db->table($table)->where('id', $id)->update($updates);
        }
    }

    private function newStats(): array
    {
        return ['rows' => 0, 'encrypted' => 0, 'rewritten' => 0, 'skipped_plain' => 0, 'decrypt_fail' => 0];
    }
}
