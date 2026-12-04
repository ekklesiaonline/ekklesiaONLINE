<?php

namespace App\Commands;

use App\Libraries\DataEncryption;
use App\Services\PersonContactService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Recompute every blind-index hash column (phone_hash / email_hash) from
 * the decrypted contact value under the CURRENT encryption.blindIndexKey.
 *
 * Required by Procedure B in docs/ENCRYPTION_KEY_ROTATION_SOP.md — blind
 * indexes have no previousKeys fallback, so rotating blindIndexKey without
 * this pass breaks all contact search.
 *
 * Rows whose contact ciphertext fails to decrypt are skipped and counted
 * (their stale hash is preserved — never nulled on a decrypt failure).
 * Plaintext contacts are handled correctly: decrypt() passes them through
 * and the index is computed from the plaintext, matching write-path output.
 */
class EncryptionRehashIndexes extends BaseCommand
{
    protected $group       = 'Maintenance';
    protected $name        = 'encryption:rehash-indexes';
    protected $description = 'Recompute phone_hash/email_hash blind indexes under the current blindIndexKey.';
    protected $usage       = 'encryption:rehash-indexes [--dry-run] [table ...]';
    protected $options     = [
        '--dry-run' => 'Report what would change without writing',
    ];
    protected $arguments   = [
        'tables' => 'Optional subset of tables to process (default: all known)',
    ];

    /**
     * contact column => [hash column, index callable]. Each table uses the
     * exact function its write path uses — profile hashes go through
     * DataEncryption::phoneIndex while person hashes go through
     * PersonContactService (which carries the legacy SHA-256 fallback).
     */
    private const FIELDS = [
        'profile' => [
            'phone' => ['phone_hash', [DataEncryption::class, 'phoneIndex']],
        ],
        'person' => [
            'phone' => ['phone_hash', [PersonContactService::class, 'phoneIndex']],
            'email' => ['email_hash', [PersonContactService::class, 'emailIndex']],
        ],
    ];

    public function run(array $params)
    {
        $dryRun = CLI::getOption('dry-run') !== null;
        $tables = array_values(array_filter($params));
        $known  = array_keys(self::FIELDS);

        if ($tables !== []) {
            $unknown = array_diff($tables, $known);
            if ($unknown !== []) {
                CLI::error('Unknown table(s): ' . implode(', ', $unknown) . '. Known: ' . implode(', ', $known));
                return EXIT_ERROR;
            }
        } else {
            $tables = $known;
        }

        $db = db_connect();
        $totals = ['rows' => 0, 'updated' => 0, 'unchanged' => 0, 'decrypt_fail' => 0];

        foreach ($tables as $table) {
            $stats = $this->processTable($db, $table, $dryRun);
            foreach ($stats as $k => $v) {
                $totals[$k] += $v;
            }
            CLI::write(sprintf(
                '%s: %d rows, %d %s, %d unchanged, %d decrypt-fail',
                $table,
                $stats['rows'],
                $stats['updated'],
                $dryRun ? 'would-update' : 'updated',
                $stats['unchanged'],
                $stats['decrypt_fail']
            ));
        }

        CLI::write(sprintf(
            'TOTAL: %d rows, %d %s, %d unchanged, %d decrypt-fail',
            $totals['rows'],
            $totals['updated'],
            $dryRun ? 'would-update' : 'updated',
            $totals['unchanged'],
            $totals['decrypt_fail']
        ), $totals['decrypt_fail'] > 0 ? 'yellow' : 'green');

        return $totals['decrypt_fail'] > 0 ? EXIT_ERROR : EXIT_SUCCESS;
    }

    private function processTable($db, string $table, bool $dryRun): array
    {
        $stats = ['rows' => 0, 'updated' => 0, 'unchanged' => 0, 'decrypt_fail' => 0];
        $map   = self::FIELDS[$table];

        $contactCols = array_keys($map);
        $hashCols    = array_map(static fn (array $def) => $def[0], $map);
        $columns     = array_values(array_unique(array_merge(['id'], $contactCols, $hashCols)));

        // Skip gracefully if a hash column does not exist in this schema.
        $existing = array_map('strval', $db->getFieldNames($table) ?: []);
        foreach ($hashCols as $hc) {
            if (! in_array($hc, $existing, true)) {
                CLI::error("  {$table}.{$hc} does not exist — skipped");
                return $stats;
            }
        }

        $rows = $db->table($table)->select(implode(',', $columns))->get()->getResultArray();

        foreach ($rows as $row) {
            $stats['rows']++;
            $id      = (int) ($row['id'] ?? 0);
            $updates = [];
            $rowFailed = false;

            foreach ($map as $contactCol => [$hashCol, $indexFn]) {
                $stored = $row[$contactCol] ?? null;
                $plain  = DataEncryption::decrypt($stored !== null ? (string) $stored : null);

                if ($plain === null && $stored !== null && (string) $stored !== '') {
                    // Ciphertext that cannot be read — preserve the stale
                    // hash rather than breaking search for a recoverable row.
                    $stats['decrypt_fail']++;
                    $rowFailed = true;
                    continue;
                }

                $expected = $plain !== null && $plain !== ''
                    ? $indexFn($plain)
                    : null;

                $current = $row[$hashCol] ?? null;
                if ($expected !== $current) {
                    $updates[$hashCol] = $expected;
                }
            }

            if ($updates === [] || $rowFailed) {
                if ($updates === []) {
                    $stats['unchanged']++;
                }
                continue;
            }

            $stats['updated']++;
            if (! $dryRun) {
                $db->table($table)->where('id', $id)->update($updates);
            }
        }

        return $stats;
    }
}
