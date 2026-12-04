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
}
