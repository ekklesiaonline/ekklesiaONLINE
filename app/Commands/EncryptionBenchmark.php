<?php

namespace App\Commands;

use App\Libraries\DataEncryption;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class EncryptionBenchmark extends BaseCommand
{
    protected $group       = 'Maintenance';
    protected $name        = 'encryption:benchmark';
    protected $description = 'Microbenchmark enc:v1 encrypt/decrypt and blind-index ops.';
    protected $usage       = 'encryption:benchmark [iterations]';
    protected $arguments   = ['iterations' => 'Iterations per operation (default 20000)'];

    private const ITERS_DEFAULT = 20000;

    public function run(array $params)
    {
        $iters = max(100, (int) ($params[0] ?? self::ITERS_DEFAULT));

        $cases = [
            'encrypt phone (~12 chars)'  => ['enc', '(809) 555-1234'],
            'decrypt phone ciphertext'   => ['dec', null], // filled after first enc
            'encrypt email (~30 chars)'  => ['enc', 'benchmark.user@example.org'],
            'decrypt email ciphertext'   => ['dec', null],
            'encrypt address (~100)'     => ['enc', '123 Prayer Street, Suite 400, Santo Domingo, Dominican Republic'],
            'decrypt address ciphertext' => ['dec', null],
            'phoneIndex (blind HMAC)'    => ['idx-phone', '(809) 555-1234'],
            'emailIndex (blind HMAC)'    => ['idx-email', 'benchmark.user@example.org'],
        ];

        // Pre-generate ciphertexts for decrypt cases.
        $cases['decrypt phone ciphertext'][1]  = DataEncryption::encrypt('(809) 555-1234');
        $cases['decrypt email ciphertext'][1]  = DataEncryption::encrypt('benchmark.user@example.org');
        $cases['decrypt address ciphertext'][1] = DataEncryption::encrypt('123 Prayer Street, Suite 400, Santo Domingo, Dominican Republic');

        CLI::write("Encryption benchmark — {$iters} iterations/op", 'cyan');
        CLI::write(str_pad('operation', 30) . str_pad('total_ms', 12) . str_pad('ops/sec', 12) . 'avg_us/op');

        foreach ($cases as $label => [$kind, $input]) {
            // Warmup
            $this->runOnce($kind, $input);

            $start = hrtime(true);
            for ($i = 0; $i < $iters; $i++) {
                $this->runOnce($kind, $input);
            }
            $elapsedNs = hrtime(true) - $start;
            $totalMs   = $elapsedNs / 1e6;
            $opsSec    = $iters / ($elapsedNs / 1e9);
            $avgUs     = ($elapsedNs / $iters) / 1000;

            CLI::write(str_pad($label, 30) . str_pad(number_format($totalMs, 1), 12) . str_pad(number_format($opsSec), 12) . number_format($avgUs, 2));
        }

        return EXIT_SUCCESS;
    }

    private function runOnce(string $kind, ?string $input): void
    {
        match ($kind) {
            'enc'        => DataEncryption::encrypt($input),
            'dec'        => DataEncryption::decrypt($input),
            'idx-phone'  => DataEncryption::phoneIndex($input),
            'idx-email'  => DataEncryption::emailIndex($input),
            default      => null,
        };
    }
}
