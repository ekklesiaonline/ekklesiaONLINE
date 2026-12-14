<?php

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class EncryptionAuditCommandTest extends CIUnitTestCase
{
    private string $stateFile;
    private ?string $stateBackup = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stateFile = WRITEPATH . 'logs' . DIRECTORY_SEPARATOR . 'encryption_audit.state';
        // Preserve any real checkpoint — WRITEPATH is shared with spark.
        $this->stateBackup = is_file($this->stateFile)
            ? (string) file_get_contents($this->stateFile)
            : null;
        @unlink($this->stateFile);
    }

    protected function tearDown(): void
    {
        @unlink($this->stateFile);
        if ($this->stateBackup !== null) {
            file_put_contents($this->stateFile, $this->stateBackup, LOCK_EX);
        }
        parent::tearDown();
    }

    public function testScheduledRunEstablishesCheckpointAndManualRunsDoNotAdvanceIt(): void
    {
        // Scheduled invocation (no --days) scans since-last-scan and writes
        // the checkpoint.
        command('encryption:audit');
        $this->assertFileExists($this->stateFile);
        $checkpoint = (int) file_get_contents($this->stateFile);
        $this->assertGreaterThan(0, $checkpoint);

        // Both manual forms must leave the checkpoint untouched — a manual
        // query advancing it would make the next scheduled digest omit
        // findings logged between the checkpoint and the manual run.
        sleep(1);
        command('encryption:audit --days 7');
        $this->assertSame($checkpoint, (int) file_get_contents($this->stateFile));

        sleep(1);
        command('encryption:audit --days=7');
        $this->assertSame($checkpoint, (int) file_get_contents($this->stateFile));
    }

    public function testScheduledRunResumesFromCheckpoint(): void
    {
        $past = time() - 3600;
        file_put_contents($this->stateFile, (string) $past);

        command('encryption:audit');

        // The checkpoint advances to ~now, proving the run resumed from
        // state rather than falling back to the 24h rolling window.
        $this->assertGreaterThan($past, (int) file_get_contents($this->stateFile));
    }

    public function testResolveRecipientPrecedencePrefersCliThenDbOverrideThenEnv(): void
    {
        $key = 'security.alertEmail';
        $hadServer = array_key_exists($key, $_SERVER);
        $origServer = $_SERVER[$key] ?? null;
        $hadEnv = array_key_exists($key, $_ENV);
        $origEnv = $_ENV[$key] ?? null;
        $origGetenv = getenv($key);

        $db = db_connect();
        $createdTable = false;
        $origRow = null;

        try {
            if (! $db->tableExists('system_settings')) {
                $db->query('CREATE TABLE system_settings (setting_key VARCHAR(128) PRIMARY KEY, setting_value TEXT NULL)');
                $createdTable = true;
            } else {
                $origRow = $db->table('system_settings')->where('setting_key', 'security.alert_email')->get()->getRowArray();
                $db->table('system_settings')->where('setting_key', 'security.alert_email')->delete();
            }

            $_SERVER[$key] = 'env-alerts@example.org';
            $_ENV[$key]    = 'env-alerts@example.org';
            putenv($key . '=env-alerts@example.org');

            $cmd    = new \App\Commands\EncryptionAudit(service('logger'), service('commands'));
            $method = new \ReflectionMethod(\App\Commands\EncryptionAudit::class, 'resolveRecipient');

            // 1. No DB override -> falls back to env
            $this->assertSame('env-alerts@example.org', $method->invoke($cmd, null));

            // 2. DB override present -> overrides env
            $db->table('system_settings')->insert([
                'setting_key'   => 'security.alert_email',
                'setting_value' => 'db-alerts@example.org',
            ]);
            $this->assertSame('db-alerts@example.org', $method->invoke($cmd, null));

            // 3. Explicit --to -> wins over DB and env
            $this->assertSame('cli-alerts@example.org', $method->invoke($cmd, 'cli-alerts@example.org'));
        } finally {
            if ($createdTable) {
                $db->query('DROP TABLE IF EXISTS system_settings');
            } elseif ($db->tableExists('system_settings')) {
                $db->table('system_settings')->where('setting_key', 'security.alert_email')->delete();
                if (is_array($origRow)) {
                    $db->table('system_settings')->insert($origRow);
                }
            }

            if ($hadServer) {
                $_SERVER[$key] = $origServer;
            } else {
                unset($_SERVER[$key]);
            }
            if ($hadEnv) {
                $_ENV[$key] = $origEnv;
            } else {
                unset($_ENV[$key]);
            }
            if ($origGetenv !== false) {
                putenv($key . '=' . $origGetenv);
            } else {
                putenv($key);
            }
        }
    }
}
