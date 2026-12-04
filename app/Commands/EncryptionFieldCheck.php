<?php

namespace App\Commands;

use App\Libraries\DataEncryption;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class EncryptionFieldCheck extends BaseCommand
{
    protected $group       = 'Maintenance';
    protected $name        = 'encryption:field-check';
    protected $description = 'Verify enc:v1: fields decrypt and *_hash blind indexes match the plaintext.';
    protected $usage       = 'encryption:field-check <table> <id> <col1,col2,...>';
    protected $arguments   = [
        'table'   => 'Table name',
        'id'      => 'Row id',
        'columns' => 'Comma-separated column names',
    ];

    private const INDEXED_CONTACTS = [
        'phone' => 'phoneIndex',
        'email' => 'emailIndex',
    ];

    public function run(array $params)
    {
        $table   = (string) ($params[0] ?? '');
        $id      = (int) ($params[1] ?? 0);
        $columns = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) ($params[2] ?? ''))))));

        if ($table === '' || $id <= 0 || $columns === []) {
            CLI::error('Usage: ' . $this->usage);
            return EXIT_ERROR;
        }

        $db  = db_connect();
        $row = $db->table($table)->where('id', $id)->get()->getRowArray();

        if (! is_array($row)) {
            CLI::error("No row found in {$table} id={$id}");
            return EXIT_ERROR;
        }

        // A requested *_hash index is only meaningful alongside its contact
        // column — pull the contact in so the comparison can actually run.
        foreach ($columns as $col) {
            if (! str_ends_with($col, '_hash')) {
                continue;
            }
            $base = substr($col, 0, -5);
            if (! isset(self::INDEXED_CONTACTS[$base])) {
                continue;
            }
            if (! array_key_exists($base, $row)) {
                CLI::error("Cannot verify {$col}: contact column '{$base}' does not exist on {$table}.");
                return EXIT_ERROR;
            }
            if (! in_array($base, $columns, true)) {
                $columns[] = $base;
            }
        }

        $failures    = 0;
        $plainValues = [];

        foreach ($columns as $col) {
            if (! array_key_exists($col, $row)) {
                CLI::write("  {$col}: <column missing>", 'yellow');
                continue;
            }

            $val = $row[$col];
            if ($val === null || $val === '') {
                CLI::write("  {$col}: <empty>", 'light_gray');
                continue;
            }
            $val = (string) $val;

            if (str_ends_with($col, '_hash')) {
                CLI::write("  {$col}: hash len=" . strlen($val) . ' prefix=' . substr($val, 0, 12) . '…', 'light_gray');
                continue;
            }

            if (! str_starts_with($val, 'enc:v1:')) {
                CLI::write("  {$col}: PLAINTEXT len=" . strlen($val), 'yellow');
                continue;
            }

            $plain = DataEncryption::decrypt($val);
            if ($plain === null) {
                CLI::write("  {$col}: DECRYPT_FAIL stored_len=" . strlen($val), 'red');
                $failures++;
                continue;
            }

            CLI::write("  {$col}: DECRYPT_OK plain_len=" . strlen($plain) . ' stored_len=' . strlen($val), 'green');
            if (isset(self::INDEXED_CONTACTS[$col])) {
                $plainValues[$col] = $plain;
            }
        }

        foreach ($plainValues as $col => $plain) {
            $failures += $this->verifyBlindIndex($row, $col, $plain);
        }

        return $failures > 0 ? EXIT_ERROR : EXIT_SUCCESS;
    }

    /**
     * Compare a decrypted contact value against its stored blind index.
     * Missing/empty/mismatched indexes count as failures; contacts with no
     * index column on the table are reported but not failed (by design).
     */
    private function verifyBlindIndex(array $row, string $col, string $plain): int
    {
        $hashCol  = $col . '_hash';
        $indexFor = self::INDEXED_CONTACTS[$col];

        if (! array_key_exists($hashCol, $row)) {
            CLI::write("  {$hashCol}: no index column on this table — skipped", 'light_gray');
            return 0;
        }

        $stored = $row[$hashCol];
        $stored = $stored === null ? null : (string) $stored;
        $calc   = DataEncryption::{$indexFor}($plain);

        if ($calc === null) {
            if ($stored === null || $stored === '') {
                CLI::write("  {$hashCol}: consistently empty (plaintext yields no index)", 'light_gray');
                return 0;
            }
            CLI::write("  {$hashCol}: MISMATCH — stored index exists but plaintext yields none", 'red');
            return 1;
        }

        if ($stored === null || $stored === '') {
            CLI::write("  {$hashCol}: MISSING — contact decrypts but blind index is empty", 'red');
            return 1;
        }

        $match = hash_equals($stored, $calc);
        CLI::write("  {$hashCol} == {$indexFor}({$col}): " . ($match ? 'MATCH' : 'MISMATCH'), $match ? 'green' : 'red');

        return $match ? 0 : 1;
    }
}
