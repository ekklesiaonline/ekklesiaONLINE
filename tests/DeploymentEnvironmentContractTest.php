<?php

namespace Tests;

use CodeIgniter\Test\CIUnitTestCase;

final class DeploymentEnvironmentContractTest extends CIUnitTestCase
{
    public function testExampleContainsRequiredDeploymentKeys(): void
    {
        $content = file_get_contents(ROOTPATH . '.env.example');
        $this->assertNotFalse($content);

        $requiredKeys = [
            'CI_ENVIRONMENT',
            'app.baseURL',
            'app.forceGlobalSecureRequests',
            'database.default.hostname',
            'database.default.database',
            'database.default.username',
            'database.default.password',
            'database.default.DBDriver',
            'encryption.key',
            'encryption.blindIndexKey',
            'logger.threshold',
            'security.apiRateLimitPerWindow',
            'security.apiRateLimitWindowSeconds',
            'security.apiRateLimitAnonPerWindow',
            'security.loginRateLimitPerWindow',
            'security.loginRateLimitWindowSeconds',
            'monitoring.slowRequestMs',
            'monitoring.slowQueryMs',
            'monitoring.enabled',
            'monitoring.fileLogEnabled',
            'monitoring.auditLogEnabled',
            'monitoring.auditDbEnabled',
            'families.enforceSingleFamilyMembership',
            'backup.retentionDays',
            'backup.outputDir',
            'email.SMTPHost',
            'email.SMTPUser',
            'email.SMTPPass',
        ];

        foreach ($requiredKeys as $key) {
            $this->assertMatchesRegularExpression('/^' . preg_quote($key, '/') . '\s*=/m', $content, 'Missing environment key: ' . $key);
        }
    }

    public function testExampleContainsNoReusableDefaultPassword(): void
    {
        $content = (string) file_get_contents(ROOTPATH . '.env.example');

        $this->assertStringNotContainsString('password@123', strtolower($content));
        $this->assertStringNotContainsString('Admin@123456', $content);
        $this->assertStringNotContainsString('database.default.password = root', $content);
    }

    public function testFamilyPolicyUsesCanonicalPluralKeyEverywhere(): void
    {
        $paths = [
            ROOTPATH . '.env.example',
            ROOTPATH . 'app/Services/FamilyService.php',
            ROOTPATH . 'MemberPortal/Controllers/Families.php',
            ROOTPATH . 'docs/DEPLOYMENT_RUNBOOK.md',
        ];

        foreach ($paths as $path) {
            $content = (string) file_get_contents($path);
            $this->assertStringContainsString('families.enforceSingleFamilyMembership', $content, $path);
            $this->assertStringNotContainsString("env('family.enforceSingleFamilyMembership')", $content, $path);
        }
    }

    public function testFrontControllerSupportsHostGatorSplitLayout(): void
    {
        $content = (string) file_get_contents(ROOTPATH . 'public/index.php');

        $this->assertStringContainsString("require FCPATH . 'paths_bootstrap.php';", $content);
        $this->assertStringContainsString('ekklesiaResolvePathsFile(FCPATH)', $content);
        $this->assertStringContainsString("\$minPhpVersion = '8.5';", $content);
        $this->assertStringContainsString('Application paths are not configured.', $content);

        $spark = (string) file_get_contents(ROOTPATH . 'spark');
        $this->assertStringContainsString("\$minPhpVersion = '8.5';", $spark);
        $this->assertStringContainsString('fwrite(STDERR, $message . PHP_EOL);', $spark);
        $this->assertStringContainsString('exit(1);', $spark);
    }

    public function testPathsBootstrapResolvesStandardSplitAndConfiguredLayouts(): void
    {
        require_once ROOTPATH . 'public/paths_bootstrap.php';

        $base = sys_get_temp_dir() . '/ekk-paths-' . bin2hex(random_bytes(4));
        $public = $base . '/public_html/';
        mkdir($public, 0777, true);
        mkdir($base . '/app/Config', 0777, true);
        mkdir($base . '/ekklesia/app/Config', 0777, true);
        touch($base . '/app/Config/Paths.php');
        touch($base . '/ekklesia/app/Config/Paths.php');

        $previousEnv = getenv('EKKLESIA_APP_ROOT');
        $hadServerValue = array_key_exists('EKKLESIA_APP_ROOT', $_SERVER);
        $previousServerValue = $_SERVER['EKKLESIA_APP_ROOT'] ?? null;

        try {
            putenv('EKKLESIA_APP_ROOT');
            unset($_SERVER['EKKLESIA_APP_ROOT']);

            $this->assertSame($public . '../app/Config/Paths.php', ekklesiaResolvePathsFile($public));

            putenv('EKKLESIA_APP_ROOT=' . $base . '/custom-app');
            $this->assertSame($base . '/custom-app/app/Config/Paths.php', ekklesiaResolvePathsFile($public));

            putenv('EKKLESIA_APP_ROOT');
            $_SERVER['EKKLESIA_APP_ROOT'] = $base . '/server-app';
            $this->assertSame($base . '/server-app/app/Config/Paths.php', ekklesiaResolvePathsFile($public));

            unset($_SERVER['EKKLESIA_APP_ROOT']);
            unlink($base . '/app/Config/Paths.php');
            $this->assertSame($public . '../ekklesia/app/Config/Paths.php', ekklesiaResolvePathsFile($public));
        } finally {
            if ($previousEnv === false) {
                putenv('EKKLESIA_APP_ROOT');
            } else {
                putenv('EKKLESIA_APP_ROOT=' . $previousEnv);
            }

            if ($hadServerValue) {
                $_SERVER['EKKLESIA_APP_ROOT'] = $previousServerValue;
            } else {
                unset($_SERVER['EKKLESIA_APP_ROOT']);
            }

            $this->removeDirectory($base);
        }
    }

    public function testHostGatorSyncDryRunExecutesSeparatePrivateAndPublicTransfers(): void
    {
        $base = sys_get_temp_dir() . '/ekk-sync-' . bin2hex(random_bytes(4));
        mkdir($base . '/build', 0777, true);
        mkdir($base . '/public', 0777, true);
        mkdir($base . '/vendor', 0777, true);
        mkdir($base . '/bin', 0777, true);
        copy(ROOTPATH . 'build/hostgator_sync.sh', $base . '/build/hostgator_sync.sh');
        file_put_contents($base . '/public/index.php', "<?php\n");
        copy(ROOTPATH . 'public/.htaccess', $base . '/public/.htaccess');
        file_put_contents($base . '/vendor/autoload.php', "<?php\n");

        $log = $base . '/commands.log';
        $htaccessCapture = $base . '/uploaded.htaccess';
        file_put_contents($base . '/bin/ssh', "#!/usr/bin/env bash\nprintf 'ssh' >> \"\$FAKE_LOG\"\nprintf ' <%s>' \"\$@\" >> \"\$FAKE_LOG\"\nprintf '\\n' >> \"\$FAKE_LOG\"\nprintf '/home/cptest'\n");
        file_put_contents($base . '/bin/rsync', "#!/usr/bin/env bash\nprintf 'rsync' >> \"\$FAKE_LOG\"\nprintf ' <%s>' \"\$@\" >> \"\$FAKE_LOG\"\nprintf '\\n' >> \"\$FAKE_LOG\"\nfor arg in \"\$@\"; do\n  case \"\$arg\" in\n    *ekk-hostgator-public.*/) cat \"\${arg}.htaccess\" > \"\$FAKE_HTACCESS_CAPTURE\" 2>/dev/null || true ;;\n  esac\ndone\n");
        chmod($base . '/bin/ssh', 0755);
        chmod($base . '/bin/rsync', 0755);

        $gitCommand = sprintf(
            'git -C %s init -q && git -C %s config user.email %s && git -C %s config user.name %s && git -C %s add . && git -C %s commit -qm %s',
            escapeshellarg($base),
            escapeshellarg($base),
            escapeshellarg('deployment-test@example.invalid'),
            escapeshellarg($base),
            escapeshellarg('Deployment Test'),
            escapeshellarg($base),
            escapeshellarg($base),
            escapeshellarg('initial'),
        );
        exec($gitCommand, $gitOutput, $gitExitCode);
        $this->assertSame(0, $gitExitCode, implode("\n", $gitOutput));

        $command = sprintf(
            'env FAKE_LOG=%s FAKE_HTACCESS_CAPTURE=%s HOSTGATOR_SSH=%s HOSTGATOR_APP_ROOT=%s HOSTGATOR_PUBLIC_HTML=%s HOSTGATOR_BASIC_AUTH_FILE=%s HOSTGATOR_PUBLIC_PRESERVE_DIRS=%s PATH=%s bash %s --dry-run --delete-public 2>&1',
            escapeshellarg($log),
            escapeshellarg($htaccessCapture),
            escapeshellarg('test@example'),
            escapeshellarg('ekklesia-staging'),
            escapeshellarg('staging.ekklessia.online'),
            escapeshellarg('.htpasswd-ekklesia-staging'),
            escapeshellarg('staging.ekklessia.online'),
            escapeshellarg($base . '/bin' . PATH_SEPARATOR . getenv('PATH')),
            escapeshellarg($base . '/build/hostgator_sync.sh'),
        );
        exec($command, $output, $exitCode);

        try {
            $this->assertSame(0, $exitCode, implode("\n", $output));
            $this->assertContains('Dry run complete; no files were changed.', $output);
            $this->assertContains('DRY RUN: would write private release metadata to ekklesia-staging/writable/release-meta.json', $output);

            $rsyncLines = array_values(array_filter(
                explode("\n", (string) file_get_contents($log)),
                static fn (string $line): bool => str_starts_with($line, 'rsync'),
            ));
            $this->assertCount(2, $rsyncLines);
            $this->assertStringContainsString('--dry-run', $rsyncLines[0]);
            $this->assertStringContainsString('--dry-run', $rsyncLines[1]);
            $this->assertStringContainsString('<--exclude=.git>', $rsyncLines[0]);
            $this->assertStringContainsString('<--exclude=error_log>', $rsyncLines[0]);
            $this->assertStringContainsString('<--exclude=writable/release-meta.json>', $rsyncLines[0]);
            $this->assertStringContainsString('<test@example:ekklesia-staging/>', $rsyncLines[0]);
            $this->assertStringContainsString('<test@example:staging.ekklessia.online/>', $rsyncLines[1]);
            $this->assertStringContainsString('--delete', $rsyncLines[1]);
            $this->assertStringContainsString('--include=.well-known/', $rsyncLines[1]);
            $this->assertStringContainsString('--include=.well-known/security.txt', $rsyncLines[1]);
            $this->assertStringContainsString('--exclude=.well-known/*', $rsyncLines[1]);
            $this->assertStringContainsString('cgi-bin/', $rsyncLines[1]);
            $this->assertStringContainsString('php.ini', $rsyncLines[1]);
            $this->assertStringContainsString('.maintenance.flag', $rsyncLines[1]);
            $this->assertStringContainsString('--exclude=/staging.ekklessia.online/', $rsyncLines[1]);

            $uploadedHtaccess = (string) file_get_contents($htaccessCapture);
            $this->assertStringContainsString(
                'SetEnv EKKLESIA_APP_ROOT /home/cptest/ekklesia-staging',
                $uploadedHtaccess,
            );
            $edgeRedirectPosition = (int) strpos($uploadedHtaccess, 'RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=308,L]');
            $this->assertStringNotContainsString(
                'RewriteCond %{HTTPS} !=on',
                substr($uploadedHtaccess, 0, $edgeRedirectPosition),
            );
            $this->assertStringContainsString('RewriteCond %{REQUEST_URI} !^/(index[.]php/)?health/?$', $uploadedHtaccess);
            $this->assertStringContainsString('RewriteCond %{REQUEST_URI} !^/[.]well-known/(acme-challenge|pki-validation)/', $uploadedHtaccess);
            $this->assertStringContainsString('RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=308,L]', $uploadedHtaccess);
            $this->assertStringContainsString('RewriteCond expr "!( %{HTTPS} == \'on\' ||', $uploadedHtaccess);
            $this->assertStringContainsString('<If "!( %{HTTPS} == \'on\' ||', $uploadedHtaccess);
            $this->assertStringContainsString('<If "%{HTTPS} == \'on\' ||', $uploadedHtaccess);
            $this->assertStringContainsString('tolower(%{HTTP:X-Forwarded-Proto}) == \'https\'', $uploadedHtaccess);
            $this->assertStringContainsString('-R \'127.0.0.0/8\'', $uploadedHtaccess);
            $this->assertStringContainsString('-R \'192.168.0.0/16\'', $uploadedHtaccess);
            $this->assertGreaterThan(
                $edgeRedirectPosition,
                strpos($uploadedHtaccess, '<If "!( %{HTTPS}') ?: PHP_INT_MAX,
                'the edge rewrite must stay outside <If> so it shares the front-controller rewrite context',
            );
            $this->assertStringContainsString('AuthType Basic', $uploadedHtaccess);
            $this->assertStringContainsString('AuthUserFile "/home/cptest/.htpasswd-ekklesia-staging"', $uploadedHtaccess);
            $this->assertStringContainsString('Require expr "%{REQUEST_URI} =~ m#^/(index[.]php/)?health/?$#"', $uploadedHtaccess);
            $this->assertStringContainsString('Require expr "%{REQUEST_URI} =~ m#^/[.]well-known/(acme-challenge|pki-validation)/#"', $uploadedHtaccess);
            $this->assertStringContainsString('Require valid-user', $uploadedHtaccess);
            $this->assertStringNotContainsString('Require expr "%{HTTPS} == \'on\'"', $uploadedHtaccess);
            $this->assertLessThan(
                strpos($uploadedHtaccess, 'RewriteRule ^([\\s\\S]*)$ index.php/$1 [L,NC,QSA]') ?: PHP_INT_MAX,
                strpos($uploadedHtaccess, 'RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=308,L]'),
                'the edge HTTPS redirect must run before the CodeIgniter front-controller rewrite',
            );
        } finally {
            $this->removeDirectory($base);
        }
    }

    public function testRestoreDatabaseScriptHonorsPhpBinAndHierarchyTransferFlags(): void
    {
        $restoreScript = (string) file_get_contents(ROOTPATH . 'build/restore_database.sh');
        $this->assertStringContainsString('PHP_BIN', $restoreScript);
        $this->assertStringContainsString('/opt/cpanel/ea-php85/root/usr/bin/php', $restoreScript);
        $this->assertStringContainsString('"$PHP_BIN" spark directory:verify-readiness', $restoreScript);

        $transferScript = (string) file_get_contents(ROOTPATH . 'build/parish_hierarchy_transfer.sh');
        $this->assertStringContainsString('--skip-masking-policies', $transferScript);
        $this->assertStringContainsString('--no-tablespaces', $transferScript);
        $this->assertStringContainsString('.ekk-hierarchy-export.XXXXXX', $transferScript);
        $this->assertStringContainsString('deanery', $transferScript);

        $twoFactorHelper = (string) file_get_contents(ROOTPATH . 'build/e2e_fetch_login_2fa.sh');
        $syncScript = (string) file_get_contents(ROOTPATH . 'build/hostgator_sync.sh');
        $this->assertStringContainsString('HOSTGATOR_BASIC_AUTH_FILE must be outside every web docroot', $syncScript);

        $this->assertStringContainsString('HOSTGATOR_APP_ROOT', $twoFactorHelper);
        $this->assertStringContainsString('cd "$HOME/$APP_ROOT"', $twoFactorHelper);
        $this->assertStringNotContainsString('cd ~/ekklesia', $twoFactorHelper);

        $adminSmoke = (string) file_get_contents(ROOTPATH . 'build/e2e_admin_levels_smoke.sh');
        $this->assertStringContainsString('EDGE_AUTH_USER', $adminSmoke);
        $this->assertStringContainsString('EDGE_AUTH_PASSWORD', $adminSmoke);
        $this->assertStringContainsString('curl-edge-auth.conf', $adminSmoke);
        $this->assertStringContainsString('chmod 600 "$CURL_EDGE_CONFIG"', $adminSmoke);
        $this->assertStringContainsString('must not contain control characters', $adminSmoke);
        $this->assertStringContainsString('api_curl() {', $adminSmoke);
        $this->assertStringContainsString(': > "$COOKIE_FILE"', $adminSmoke);
        $this->assertStringContainsString('PARISH_SEARCH_QUERY', $adminSmoke);
        $this->assertStringNotContainsString('q=saint&limit=1', $adminSmoke);
        $this->assertStringNotContainsString('--user "$EDGE_AUTH_USER', $adminSmoke);
    }

    public function testPublicWebConfigsHardenWwwRedirectIniExposureAndPhp85Directives(): void
    {
        $htaccess = (string) file_get_contents(ROOTPATH . 'public/.htaccess');
        $this->assertStringContainsString('RewriteCond %{DOCUMENT_ROOT}/.maintenance.flag -f', $htaccess);
        $this->assertStringContainsString('RewriteCond %{REQUEST_URI} !^/(?:index\\.php/)?health/?$ [NC]', $htaccess);
        $this->assertStringContainsString('RewriteRule ^ - [R=503,L]', $htaccess);
        $this->assertStringContainsString('RewriteRule ^ https://%1%{REQUEST_URI} [R=301,L]', $htaccess);
        $this->assertStringContainsString('<FilesMatch "(^\.user\.ini$|^php\.ini$|\.(env|bak|sql|gz|log)$)">', $htaccess);
        $this->assertStringContainsString('Require all denied', $htaccess);

        $userIni = (string) file_get_contents(ROOTPATH . 'public/.user.ini');
        $this->assertStringNotContainsString('E_STRICT', $userIni);
        $this->assertStringNotContainsString('Verify via phpinfo()', $userIni);
        $this->assertStringContainsString('ini_get()', $userIni);
    }

    public function testFixPermissionsProtectsWritableBackupsWithOwnerOnlyPermissions(): void
    {
        $script = (string) file_get_contents(ROOTPATH . 'fix-permissions.sh');
        $this->assertStringContainsString('mkdir -p writable/backups', $script);
        $this->assertStringContainsString('mkdir -p writable/reports', $script);

        $runInTempDir = function (callable $prepare, array $env = []): string {
            $dir = sys_get_temp_dir() . '/ekk-perms-' . bin2hex(random_bytes(4));
            mkdir($dir, 0777, true);
            copy(ROOTPATH . 'fix-permissions.sh', $dir . '/fix-permissions.sh');
            $prepare($dir);

            $prefix = '';
            foreach ($env as $key => $val) {
                $prefix .= $key . '=' . escapeshellarg($val) . ' ';
            }

            $cmd = sprintf('cd %s && %sbash fix-permissions.sh 2>&1', escapeshellarg($dir), $prefix);
            exec($cmd, $output, $exitCode);
            $this->assertSame(0, $exitCode, implode("\n", $output));

            return $dir;
        };

        // 1. Default run creates directories and sets writable/backups to 0700 and files to 0600.
        $defaultDir = $runInTempDir(static function (string $dir): void {
            mkdir($dir . '/writable/backups', 0755, true);
            file_put_contents($dir . '/writable/backups/sample.sql.gz', 'dump');
            chmod($dir . '/writable/backups/sample.sql.gz', 0644);
        });
        try {
            $this->assertDirectoryExists($defaultDir . '/writable/reports');
            $this->assertSame(0700, fileperms($defaultDir . '/writable/backups') & 0777);
            $this->assertSame(0600, fileperms($defaultDir . '/writable/backups/index.html') & 0777);
            $this->assertSame(0600, fileperms($defaultDir . '/writable/backups/sample.sql.gz') & 0777);
        } finally {
            $this->removeDirectory($defaultDir);
        }

        // 2. World-readable 0775 is tightened back to 0700.
        $worldDir = $runInTempDir(static function (string $dir): void {
            mkdir($dir . '/writable/backups', 0755, true);
            chmod($dir . '/writable/backups', 0775);
        });
        try {
            $this->assertSame(0700, fileperms($worldDir . '/writable/backups') & 0777);
        } finally {
            $this->removeDirectory($worldDir);
        }

        // 3. Dedicated trusted-group 0770 mode is preserved while files stay 0600.
        $groupDir = $runInTempDir(static function (string $dir): void {
            mkdir($dir . '/writable/backups', 0755, true);
            chmod($dir . '/writable/backups', 0770);
            file_put_contents($dir . '/writable/backups/nightly.sql.gz', 'dump');
            chmod($dir . '/writable/backups/nightly.sql.gz', 0644);
        });
        try {
            $this->assertSame(0770, fileperms($groupDir . '/writable/backups') & 0777);
            $this->assertSame(0600, fileperms($groupDir . '/writable/backups/nightly.sql.gz') & 0777);
            $this->assertSame(0600, fileperms($groupDir . '/writable/backups/index.html') & 0777);
        } finally {
            $this->removeDirectory($groupDir);
        }

        // 4. EKKLESIA_BACKUP_GROUP explicitly configures 0770 directory and 0600 files.
        $primaryGroup = trim((string) shell_exec('id -gn'));
        $this->assertNotSame('', $primaryGroup);
        $envGroupDir = $runInTempDir(static function (string $dir): void {
            mkdir($dir . '/writable/backups', 0755, true);
            file_put_contents($dir . '/writable/backups/env.sql.gz', 'dump');
            chmod($dir . '/writable/backups/env.sql.gz', 0644);
        }, ['EKKLESIA_BACKUP_GROUP' => $primaryGroup]);
        try {
            $this->assertSame(0770, fileperms($envGroupDir . '/writable/backups') & 0777);
            $this->assertSame(0600, fileperms($envGroupDir . '/writable/backups/env.sql.gz') & 0777);
            $this->assertSame(0600, fileperms($envGroupDir . '/writable/backups/index.html') & 0777);
        } finally {
            $this->removeDirectory($envGroupDir);
        }
    }

    public function testSparkVersionGateExitsNonZeroOnUnsupportedPhp(): void
    {
        $sparkSource = (string) file_get_contents(ROOTPATH . 'spark');
        $patched     = str_replace("\$minPhpVersion = '8.5';", "\$minPhpVersion = '99.0';", $sparkSource, $count);
        $this->assertSame(1, $count);

        $tempSpark = sys_get_temp_dir() . '/ekk-spark-gate-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($tempSpark, $patched);

        try {
            $process = proc_open(
                [PHP_BINARY, $tempSpark],
                [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ],
                $pipes,
                ROOTPATH,
            );
            $this->assertIsResource($process);

            fclose($pipes[0]);
            $stdout   = (string) stream_get_contents($pipes[1]);
            $stderr   = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            $this->assertSame(1, $exitCode);
            $this->assertSame('', $stdout);
            $this->assertStringContainsString('Your PHP version must be 99.0 or higher to run CodeIgniter.', $stderr);
        } finally {
            if (is_file($tempSpark)) {
                unlink($tempSpark);
            }
        }
    }

    public function testMySqlOnlySkipsAreClassifiedAndExecutedInCi(): void
    {
        $runbook = (string) file_get_contents(ROOTPATH . 'docs/DEPLOYMENT_RUNBOOK.md');
        $this->assertStringContainsString('The current SQLite suite has twenty-four classified skips:', $runbook);
        $this->assertStringContainsString('One `ClergyMigrationRehearsalTest` case requires `DBDriver=MySQLi`', $runbook);
        $this->assertStringContainsString('clergy-transfer rollback protects populated intake/delivery data', $runbook);
        $this->assertStringContainsString('Two `RegistrationModerationBackfillConcurrencyMySqlTest` cases require `DBDriver=MySQLi`', $runbook);
        $this->assertStringContainsString('Two `RegistrationNotificationThrottleConcurrencyMySqlTest` cases require `DBDriver=MySQLi`', $runbook);

        $workflow = (string) file_get_contents(ROOTPATH . '.github/workflows/ci.yml');
        $this->assertStringContainsString("database.tests.database = 'ekklesia_hierarchy_upgrade_test'", $workflow);
        $testPosition = strpos($workflow, 'tests/ClergyMigrationRehearsalTest.php');
        $this->assertNotFalse($testPosition);
        $commandStart = strrpos(substr($workflow, 0, $testPosition), 'vendor/bin/phpunit');
        $this->assertNotFalse($commandStart);
        $command = substr($workflow, $commandStart, $testPosition - $commandStart);
        $this->assertStringContainsString('--fail-on-skipped', $command);
        $this->assertStringContainsString('--filter testTransferIntakeMySqlRollbackRestoresRequiredPortalUser', $command);
        $this->assertStringContainsString('clergy-migration-rehearsal-junit.xml', $command);
        $this->assertStringContainsString('clergy-migration-rehearsal-testdox.txt', $command);
        $this->assertStringContainsString('clergy-migration-rehearsal-testdox.html', $command);
        $this->assertGreaterThan(
            strpos($workflow, "database.tests.database = 'ekklesia_hierarchy_upgrade_test'"),
            $testPosition
        );

        foreach ([
            'tests/database/RegistrationModerationBackfillConcurrencyMySqlTest.php',
            'tests/database/RegistrationNotificationThrottleConcurrencyMySqlTest.php',
        ] as $mysqlFixtureTest) {
            $this->assertStringContainsString(
                'vendor/bin/phpunit --no-coverage --fail-on-skipped ' . $mysqlFixtureTest,
                $workflow,
                'CI must execute ' . $mysqlFixtureTest . ' against MySQL with skips disabled.'
            );
        }

        $releaseGate = (string) file_get_contents(ROOTPATH . '.devin/skills/deployment-release-gate/SKILL.md');
        $agentsReleaseGate = (string) file_get_contents(ROOTPATH . '.agents/skills/deployment-release-gate/SKILL.md');
        $this->assertSame($releaseGate, $agentsReleaseGate);
        $this->assertStringContainsString('Documented SQLite skips are allowed only when they still match the current `docs/DEPLOYMENT_RUNBOOK.md` classifications', $releaseGate);
        $this->assertStringNotContainsString('The eighteen documented SQLite skips', $releaseGate);
        $this->assertStringNotContainsString('The twenty documented SQLite skips', $releaseGate);
        $this->assertStringNotContainsString('thirteen documented SQLite skips', $releaseGate);
    }

    private function removeDirectory(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($path);
    }
}
