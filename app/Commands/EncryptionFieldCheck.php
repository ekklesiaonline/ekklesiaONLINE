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

    public function run(array $params)
    {
        $table   = (string) ($params[0] ?? '');
        $id      = (int) ($params[1] ?? 0);
        $columns = array_values(array_filter(array_map('trim', explode(',', (string) ($params[2] ?? '')))));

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

        $failures    = 0;
        $plainPhones = [];
        $plainEmails = [];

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
            if (str_contains($col, 'phone')) {
                $plainPhones[$col] = $plain;
            } elseif (str_contains($col, 'email')) {
                $plainEmails[$col] = $plain;
            }
        }

        foreach ($plainPhones as $col => $plain) {
            $hashCol = $col . '_hash';
            if (! isset($row[$hashCol]) || $row[$hashCol] === null || $row[$hashCol] === '') {
                continue;
            }
            $calc  = DataEncryption::phoneIndex($plain);
            $match = is_string($calc) && hash_equals((string) $row[$hashCol], $calc);
            CLI::write("  {$hashCol} == phoneIndex({$col}): " . ($match ? 'MATCH' : 'MISMATCH'), $match ? 'green' : 'red');
            if (! $match) {
                $failures++;
            }
        }

        foreach ($plainEmails as $col => $plain) {
            $hashCol = $col . '_hash';
            if (! isset($row[$hashCol]) || $row[$hashCol] === null || $row[$hashCol] === '') {
                continue;
            }
            $calc  = DataEncryption::emailIndex($plain);
            $match = is_string($calc) && hash_equals((string) $row[$hashCol], $calc);
            CLI::write("  {$hashCol} == emailIndex({$col}): " . ($match ? 'MATCH' : 'MISMATCH'), $match ? 'green' : 'red');
            if (! $match) {
                $failures++;
            }
        }

        return $failures > 0 ? EXIT_ERROR : EXIT_SUCCESS;
    }
}
