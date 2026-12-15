<?php

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Verifies build/rotate_cron_logs.sh and build/offhost_backup_pull.sh safety
 * guards, dry-run behavior, and log trimming invariants.
 */
final class BackupAndLogRotationScriptsTest extends CIUnitTestCase
{
    public function testRotateCronLogsDryRunAndTrim(): void
    {
        $logDir = WRITEPATH . 'cache/rotate-test-' . bin2hex(random_bytes(4));
        mkdir($logDir, 0775, true);

        $bigLog   = $logDir . '/sms_process_cron.log';
        $smallLog = $logDir . '/volunteers_remind_cron.log';

        try {
            $lines = [];
            for ($i = 1; $i <= 2500; $i++) {
                $lines[] = 'line-' . $i;
            }
            file_put_contents($bigLog, implode("\n", $lines) . "\n");
            file_put_contents($smallLog, "small-1\nsmall-2\n");

            $dryOut = [];
            $dryRc  = 0;
            exec(sprintf('LOG_DIR=%s KEEP_LINES=2000 bash %s --dry-run 2>&1', escapeshellarg($logDir), escapeshellarg(ROOTPATH . 'build/rotate_cron_logs.sh')), $dryOut, $dryRc);
            $this->assertSame(0, $dryRc, implode("\n", $dryOut));
            $this->assertStringContainsString('DRY-RUN: would trim', implode("\n", $dryOut));
            $this->assertCount(2500, file($bigLog, FILE_IGNORE_NEW_LINES));

            $runOut = [];
            $runRc  = 0;
            exec(sprintf('LOG_DIR=%s KEEP_LINES=2000 bash %s 2>&1', escapeshellarg($logDir), escapeshellarg(ROOTPATH . 'build/rotate_cron_logs.sh')), $runOut, $runRc);
            $this->assertSame(0, $runRc, implode("\n", $runOut));

            $trimmed = file($bigLog, FILE_IGNORE_NEW_LINES);
            $this->assertCount(2000, $trimmed);
            $this->assertSame('line-501', $trimmed[0]);
            $this->assertSame('line-2500', $trimmed[1999]);
            $this->assertCount(2, file($smallLog, FILE_IGNORE_NEW_LINES));
        } finally {
            @unlink($bigLog);
            @unlink($smallLog);
            @rmdir($logDir);
        }
    }

    public function testOffhostBackupPullRejectsRepoOrTmpDestination(): void
    {
        $script = ROOTPATH . 'build/offhost_backup_pull.sh';

        foreach ([ROOTPATH . 'writable/backups', '/tmp/ekk-test-bad'] as $badDest) {
            $out = [];
            $rc  = 0;
            exec(sprintf('HOSTGATOR_SSH=user@example OFFHOST_BACKUP_DIR=%s bash %s --dry-run 2>&1', escapeshellarg($badDest), escapeshellarg($script)), $out, $rc);
            $this->assertNotSame(0, $rc, 'Expected non-zero exit for ' . $badDest);
        }
    }

    public function testOffhostBackupPullDryRunWithStubbedTools(): void
    {
        $base     = $this->externalTempBase() . '/ekk-offhost-test-' . bin2hex(random_bytes(4));
        $binDir   = WRITEPATH . 'cache/offhost-bin-' . bin2hex(random_bytes(4));
        mkdir($binDir, 0775, true);

        file_put_contents($binDir . '/ssh', "#!/usr/bin/env bash\nexit 0\n");
        file_put_contents($binDir . '/rsync', "#!/usr/bin/env bash\nprintf 'rsync %s\\n' \"\$*\"\n");
        chmod($binDir . '/ssh', 0755);
        chmod($binDir . '/rsync', 0755);

        try {
            $out = [];
            $rc  = 0;
            $cmd = sprintf(
                'PATH=%s HOSTGATOR_SSH=user@example OFFHOST_BACKUP_DIR=%s bash %s --dry-run 2>&1',
                escapeshellarg($binDir . PATH_SEPARATOR . getenv('PATH')),
                escapeshellarg($base),
                escapeshellarg(ROOTPATH . 'build/offhost_backup_pull.sh')
            );
            exec($cmd, $out, $rc);
            $this->assertSame(0, $rc, implode("\n", $out));
            $this->assertStringContainsString('Dry run complete; no off-host files were modified.', implode("\n", $out));
        } finally {
            @unlink($binDir . '/ssh');
            @unlink($binDir . '/rsync');
            @rmdir($binDir);
            @rmdir($base . '/db');
            @rmdir($base . '/env');
            @rmdir($base . '/uploads');
            @rmdir($base);
        }
    }

    public function testOffhostBackupPullRetainsFreshSnapshotOfOldEnvAndPrunesExpiredSnapshots(): void
    {
        $tmpRoot   = $this->externalTempBase();
        $remoteDir = $tmpRoot . '/ekk-remote-fixture-' . bin2hex(random_bytes(4));
        $destDir   = $tmpRoot . '/ekk-offhost-dest-' . bin2hex(random_bytes(4));
        $binDir    = WRITEPATH . 'cache/offhost-ret-bin-' . bin2hex(random_bytes(4));

        mkdir($remoteDir . '/writable/backups', 0775, true);
        mkdir($remoteDir . '/writable/uploads', 0775, true);
        mkdir($destDir . '/env', 0700, true);
        mkdir($binDir, 0775, true);

        $oldRemoteEnv = $remoteDir . '/.env';
        file_put_contents($oldRemoteEnv, "CI_ENVIRONMENT = production\n");
        touch($oldRemoteEnv, time() - 90 * 86400);

        $dbDump = $remoteDir . '/writable/backups/test_20261214.sql.gz';
        file_put_contents($dbDump, gzencode("-- dump\n"));

        $todaySnap     = $destDir . '/env/.env.' . gmdate('Ymd');
        $yesterdaySnap = $destDir . '/env/.env.' . gmdate('Ymd', strtotime('-1 day'));
        $expiredSnap   = $destDir . '/env/.env.20200101';
        file_put_contents($yesterdaySnap, "yesterday\n");
        file_put_contents($expiredSnap, "expired\n");

        // Stub rsync to preserve source mtime (cp -p) like `rsync -a` does on unchanged .env
        $rsyncStub = <<<BASH
#!/usr/bin/env bash
set -e
src=""
for arg in "\$@"; do
  case "\$arg" in
    *:*) src="\$arg" ;;
  esac
done
dst="\${@: -1}"
case "\$src" in
  *:*/writable/backups/)
    cp -p "{$remoteDir}/writable/backups/"*.sql.gz "\$dst"
    ;;
  *:*/.env)
    cp -p "{$oldRemoteEnv}" "\$dst"
    ;;
  *:*/writable/uploads/)
    mkdir -p "\$dst"
    ;;
esac
BASH;
        file_put_contents($binDir . '/ssh', "#!/usr/bin/env bash\nexit 0\n");
        file_put_contents($binDir . '/rsync', $rsyncStub);
        chmod($binDir . '/ssh', 0755);
        chmod($binDir . '/rsync', 0755);

        try {
            $out = [];
            $rc  = 0;
            $cmd = sprintf(
                'TZ=UTC PATH=%s HOSTGATOR_SSH=user@example OFFHOST_BACKUP_DIR=%s OFFHOST_RETENTION_DAYS=60 bash %s 2>&1',
                escapeshellarg($binDir . PATH_SEPARATOR . getenv('PATH')),
                escapeshellarg($destDir),
                escapeshellarg(ROOTPATH . 'build/offhost_backup_pull.sh')
            );
            exec($cmd, $out, $rc);
            $this->assertSame(0, $rc, implode("\n", $out));
            $this->assertFileExists($todaySnap);
            $this->assertFileExists($yesterdaySnap);
            $this->assertFileDoesNotExist($expiredSnap);
        } finally {
            @unlink($binDir . '/ssh');
            @unlink($binDir . '/rsync');
            @rmdir($binDir);
            foreach (glob($destDir . '/db/*') ?: [] as $f) {
                @unlink($f);
            }
            foreach (glob($destDir . '/env/.env.*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($destDir . '/db');
            @rmdir($destDir . '/env');
            @rmdir($destDir . '/uploads');
            @rmdir($destDir);
            @unlink($oldRemoteEnv);
            @unlink($dbDump);
            @rmdir($remoteDir . '/writable/backups');
            @rmdir($remoteDir . '/writable/uploads');
            @rmdir($remoteDir . '/writable');
            @rmdir($remoteDir);
        }
    }

    public function testOffhostBackupPullFailsWhenRemoteBackupDirectoryHasNoSqlGzArchives(): void
    {
        $tmpRoot   = $this->externalTempBase();
        $remoteDir = $tmpRoot . '/ekk-remote-empty-' . bin2hex(random_bytes(4));
        $destDir   = $tmpRoot . '/ekk-offhost-empty-' . bin2hex(random_bytes(4));
        $binDir    = WRITEPATH . 'cache/offhost-empty-bin-' . bin2hex(random_bytes(4));

        mkdir($remoteDir . '/writable/backups', 0775, true);
        mkdir($remoteDir . '/writable/uploads', 0775, true);
        mkdir($binDir, 0775, true);

        $remoteEnv = $remoteDir . '/.env';
        file_put_contents($remoteEnv, "CI_ENVIRONMENT = production\n");

        $rsyncStub = <<<BASH
#!/usr/bin/env bash
set -e
src=""
for arg in "\$@"; do
  case "\$arg" in
    *:*) src="\$arg" ;;
  esac
done
dst="\${@: -1}"
case "\$src" in
  *:*/writable/backups/)
    # Remote backup dir exists but has zero *.sql.gz files
    mkdir -p "\$dst"
    ;;
  *:*/.env)
    cp -p "{$remoteEnv}" "\$dst"
    ;;
  *:*/writable/uploads/)
    mkdir -p "\$dst"
    ;;
esac
BASH;
        file_put_contents($binDir . '/ssh', "#!/usr/bin/env bash\nexit 0\n");
        file_put_contents($binDir . '/rsync', $rsyncStub);
        chmod($binDir . '/ssh', 0755);
        chmod($binDir . '/rsync', 0755);

        try {
            $out = [];
            $rc  = 0;
            $cmd = sprintf(
                'TZ=UTC PATH=%s HOSTGATOR_SSH=user@example OFFHOST_BACKUP_DIR=%s bash %s 2>&1',
                escapeshellarg($binDir . PATH_SEPARATOR . getenv('PATH')),
                escapeshellarg($destDir),
                escapeshellarg(ROOTPATH . 'build/offhost_backup_pull.sh')
            );
            exec($cmd, $out, $rc);
            $this->assertNotSame(0, $rc, implode("\n", $out));
            $this->assertStringContainsString('No database backup archives (*.sql.gz) found', implode("\n", $out));
        } finally {
            @unlink($binDir . '/ssh');
            @unlink($binDir . '/rsync');
            @rmdir($binDir);
            foreach (glob($destDir . '/env/.env.*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($destDir . '/db');
            @rmdir($destDir . '/env');
            @rmdir($destDir . '/uploads');
            @rmdir($destDir);
            @unlink($remoteEnv);
            @rmdir($remoteDir . '/writable/backups');
            @rmdir($remoteDir . '/writable/uploads');
            @rmdir($remoteDir . '/writable');
            @rmdir($remoteDir);
        }
    }

    public function testOffhostBackupPullPreservesExpiredNewestDumpUnderBracketedDirectory(): void
    {
        $tmpRoot     = $this->externalTempBase();
        $remoteDir   = $tmpRoot . '/ekk-remote-br-' . bin2hex(random_bytes(4));
        $bracketRoot = $tmpRoot . '/ekk-brackets-' . bin2hex(random_bytes(4));
        $destDir     = $bracketRoot . '/Backups/[Production]';
        $binDir      = WRITEPATH . 'cache/offhost-br-bin-' . bin2hex(random_bytes(4));

        mkdir($remoteDir . '/writable/backups', 0775, true);
        mkdir($remoteDir . '/writable/uploads', 0775, true);
        mkdir($binDir, 0775, true);

        $remoteEnv = $remoteDir . '/.env';
        file_put_contents($remoteEnv, "CI_ENVIRONMENT = production\n");

        $newestExpired = $remoteDir . '/writable/backups/prod_newest.sql.gz';
        $olderExpired  = $remoteDir . '/writable/backups/prod_older.sql.gz';
        file_put_contents($newestExpired, gzencode("-- newest\n"));
        file_put_contents($olderExpired, gzencode("-- older\n"));
        touch($newestExpired, time() - 65 * 86400);
        touch($olderExpired, time() - 90 * 86400);

        $rsyncStub = <<<BASH
#!/usr/bin/env bash
set -e
src=""
for arg in "\$@"; do
  case "\$arg" in
    *:*) src="\$arg" ;;
  esac
done
dst="\${@: -1}"
case "\$src" in
  *:*/writable/backups/)
    cp -p "{$remoteDir}/writable/backups/"*.sql.gz "\$dst"
    ;;
  *:*/.env)
    cp -p "{$remoteEnv}" "\$dst"
    ;;
  *:*/writable/uploads/)
    mkdir -p "\$dst"
    ;;
esac
BASH;
        file_put_contents($binDir . '/ssh', "#!/usr/bin/env bash\nexit 0\n");
        file_put_contents($binDir . '/rsync', $rsyncStub);
        chmod($binDir . '/ssh', 0755);
        chmod($binDir . '/rsync', 0755);

        try {
            $out = [];
            $rc  = 0;
            $cmd = sprintf(
                'TZ=UTC PATH=%s HOSTGATOR_SSH=user@example OFFHOST_BACKUP_DIR=%s OFFHOST_RETENTION_DAYS=60 bash %s 2>&1',
                escapeshellarg($binDir . PATH_SEPARATOR . getenv('PATH')),
                escapeshellarg($destDir),
                escapeshellarg(ROOTPATH . 'build/offhost_backup_pull.sh')
            );
            exec($cmd, $out, $rc);
            $this->assertSame(0, $rc, implode("\n", $out));
            $this->assertFileExists($destDir . '/db/prod_newest.sql.gz');
            $this->assertFileDoesNotExist($destDir . '/db/prod_older.sql.gz');
            $this->assertFileExists($destDir . '/db/SHA256SUMS');
        } finally {
            @unlink($binDir . '/ssh');
            @unlink($binDir . '/rsync');
            @rmdir($binDir);
            foreach (glob($destDir . '/db/*') ?: [] as $f) {
                @unlink($f);
            }
            foreach (glob($destDir . '/env/.env.*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($destDir . '/db');
            @rmdir($destDir . '/env');
            @rmdir($destDir . '/uploads');
            @rmdir($destDir);
            @rmdir($bracketRoot . '/Backups');
            @rmdir($bracketRoot);
            @unlink($remoteEnv);
            @unlink($newestExpired);
            @unlink($olderExpired);
            @rmdir($remoteDir . '/writable/backups');
            @rmdir($remoteDir . '/writable/uploads');
            @rmdir($remoteDir . '/writable');
            @rmdir($remoteDir);
        }
    }

    private function externalTempBase(): string
    {
        $sysTmp = rtrim(sys_get_temp_dir(), '/');
        if ($sysTmp === '/tmp' || str_starts_with($sysTmp, '/tmp/') || $sysTmp === '/private/tmp') {
            return dirname(rtrim(ROOTPATH, '/'));
        }

        return $sysTmp;
    }
}
