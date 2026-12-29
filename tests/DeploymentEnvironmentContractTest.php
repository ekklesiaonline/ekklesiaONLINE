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
            $this->assertStringContainsString('<--filter=H .work/>', $rsyncLines[0]);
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
            $this->assertStringContainsString('.ftpquota', $rsyncLines[1]);
            $this->assertStringContainsString('.maintenance.flag', $rsyncLines[1]);
            $this->assertStringContainsString('--exclude=/staging.ekklessia.online/', $rsyncLines[1]);

            $commandLog = (string) file_get_contents($log);
            $verifyPos = strpos($commandLog, 'test -f "$HOME/.htpasswd-ekklesia-staging"');
            $publicRsyncPos = strpos($commandLog, '<test@example:staging.ekklessia.online/>');
            $this->assertNotFalse($verifyPos);
            $this->assertNotFalse($publicRsyncPos);
            $this->assertLessThan($publicRsyncPos, $verifyPos);

            $uploadedHtaccess = (string) file_get_contents($htaccessCapture);
            $edgeRedirectPosition = strpos(
                $uploadedHtaccess,
                'RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=308,L]',
            );
            $basePos = strpos($uploadedHtaccess, "\n# Disable directory browsing");
            $this->assertNotFalse($edgeRedirectPosition);
            $this->assertNotFalse($basePos);
            $this->assertLessThan($basePos, $edgeRedirectPosition);
            $this->assertStringContainsString(
                'SetEnv EKKLESIA_APP_ROOT /home/cptest/ekklesia-staging',
                $uploadedHtaccess,
            );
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
            $this->assertStringContainsString('Header always set Strict-Transport-Security "max-age=31536000"', $uploadedHtaccess);
            $this->assertStringContainsString('AuthMerging And', $uploadedHtaccess);
            $this->assertStringContainsString('Require expr "%{REQUEST_URI} =~ m#^/(index[.]php/)?health/?$#"', $uploadedHtaccess);
            $this->assertStringContainsString('Require expr "%{REQUEST_URI} =~ m#^/[.]well-known/(acme-challenge|pki-validation)/#"', $uploadedHtaccess);
            $this->assertStringContainsString('Require valid-user', $uploadedHtaccess);
            $this->assertStringNotContainsString('Require expr "%{HTTPS} == \'on\'"', $uploadedHtaccess);
            $this->assertLessThan(
                strpos($uploadedHtaccess, 'RewriteRule ^([\\s\\S]*)$ index.php/$1 [L,NC,QSA]') ?: PHP_INT_MAX,
                strpos($uploadedHtaccess, 'RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=308,L]'),
                'the edge HTTPS redirect must run before the CodeIgniter front-controller rewrite',
            );

            if (is_executable('/usr/sbin/httpd')) {
                $realMerged = str_replace(
                    ["\nbase\n", '/home/cptest/.htpasswd-ekklesia-staging'],
                    ["\n" . (string) file_get_contents(ROOTPATH . 'public/.htaccess') . "\n", $base . '/.htpasswd'],
                    $uploadedHtaccess,
                );
                touch($base . '/.htpasswd');
                mkdir($base . '/httpd_docroot', 0777, true);
                $httpdConf = $base . '/httpd.conf';
                file_put_contents(
                    $httpdConf,
                    "ServerRoot \"/usr\"\n"
                    . "ServerName localhost\n"
                    . "Listen 127.0.0.1:65530\n"
                    . "LoadModule mpm_prefork_module libexec/apache2/mod_mpm_prefork.so\n"
                    . "LoadModule authn_core_module libexec/apache2/mod_authn_core.so\n"
                    . "LoadModule authn_file_module libexec/apache2/mod_authn_file.so\n"
                    . "LoadModule authz_core_module libexec/apache2/mod_authz_core.so\n"
                    . "LoadModule authz_user_module libexec/apache2/mod_authz_user.so\n"
                    . "LoadModule auth_basic_module libexec/apache2/mod_auth_basic.so\n"
                    . "LoadModule rewrite_module libexec/apache2/mod_rewrite.so\n"
                    . "LoadModule headers_module libexec/apache2/mod_headers.so\n"
                    . "LoadModule env_module libexec/apache2/mod_env.so\n"
                    . "LoadModule mime_module libexec/apache2/mod_mime.so\n"
                    . "LoadModule unixd_module libexec/apache2/mod_unixd.so\n"
                    . 'DocumentRoot "' . $base . "/httpd_docroot\"\n"
                    . 'ErrorLog "' . $base . "/httpd_error.log\"\n"
                    . '<Directory "' . $base . "/httpd_docroot\">\n"
                    . $realMerged . "\n"
                    . "</Directory>\n",
                );
                exec('/usr/sbin/httpd -t -f ' . escapeshellarg($httpdConf) . ' 2>&1', $httpdOut, $httpdRc);
                $this->assertSame(0, $httpdRc, implode("\n", $httpdOut));
            }

            // Confirm production sync (no HOSTGATOR_BASIC_AUTH_FILE) omits staging redirect and Basic Auth.
            file_put_contents($htaccessCapture, '');
            $prodCommand = sprintf(
                'env FAKE_LOG=%s FAKE_HTACCESS_CAPTURE=%s HOSTGATOR_SSH=%s HOSTGATOR_APP_ROOT=%s HOSTGATOR_PUBLIC_HTML=%s PATH=%s bash %s --dry-run 2>&1',
                escapeshellarg($log),
                escapeshellarg($htaccessCapture),
                escapeshellarg('test@example'),
                escapeshellarg('ekklesia'),
                escapeshellarg('public_html'),
                escapeshellarg($base . '/bin' . PATH_SEPARATOR . getenv('PATH')),
                escapeshellarg($base . '/build/hostgator_sync.sh'),
            );
            exec($prodCommand, $prodOut, $prodRc);
            $this->assertSame(0, $prodRc, implode("\n", $prodOut));
            $prodHtaccess = (string) file_get_contents($htaccessCapture);
            $this->assertStringNotContainsString('protected staging HTTPS redirect', $prodHtaccess);
            $this->assertStringNotContainsString('AuthType Basic', $prodHtaccess);
        } finally {
            $this->removeDirectory($base);
        }
    }

    public function testHostGatorSyncRejectsInTreeOrMissingRemoteBasicAuthFile(): void
    {
        $base = sys_get_temp_dir() . '/ekk-sync-auth-' . bin2hex(random_bytes(4));
        mkdir($base . '/build', 0777, true);
        mkdir($base . '/public', 0777, true);
        mkdir($base . '/vendor', 0777, true);
        mkdir($base . '/bin', 0777, true);
        copy(ROOTPATH . 'build/hostgator_sync.sh', $base . '/build/hostgator_sync.sh');
        file_put_contents($base . '/public/index.php', "<?php\n");
        file_put_contents($base . '/public/.htaccess', "base\n");
        file_put_contents($base . '/vendor/autoload.php', "<?php\n");

        $log = $base . '/commands.log';
        $stateFile = $base . '/ssh-mode.txt';
        file_put_contents(
            $base . '/bin/ssh',
            "#!/usr/bin/env bash\n"
            . "printf 'ssh' >> \"\$FAKE_LOG\"\n"
            . "printf ' <%s>' \"\$@\" >> \"\$FAKE_LOG\"\n"
            . "printf '\\n' >> \"\$FAKE_LOG\"\n"
            . "if [[ \"\$*\" == *'test -f'* ]]; then\n"
            . "  mode=\$(cat \"\$FAKE_SSH_MODE\" 2>/dev/null || echo ok)\n"
            . "  if [ \"\$mode\" = 'fail_all' ]; then exit 1; fi\n"
            . "  if [ \"\$mode\" = 'fail_second' ]; then\n"
            . "    echo 'fail_all' > \"\$FAKE_SSH_MODE\"\n"
            . "    exit 0\n"
            . "  fi\n"
            . "  exit 0\n"
            . "fi\n"
            . "printf '/home/cptest'\n",
        );
        file_put_contents(
            $base . '/bin/rsync',
            "#!/usr/bin/env bash\n"
            . "printf 'rsync' >> \"\$FAKE_LOG\"\n"
            . "printf ' <%s>' \"\$@\" >> \"\$FAKE_LOG\"\n"
            . "printf '\\n' >> \"\$FAKE_LOG\"\n",
        );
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

        $runSync = function (string $basicAuthFile, string $sshMode = 'ok') use ($base, $log, $stateFile): array {
            file_put_contents($log, '');
            file_put_contents($stateFile, $sshMode);

            $command = sprintf(
                'env FAKE_LOG=%s FAKE_SSH_MODE=%s HOSTGATOR_SSH=%s HOSTGATOR_APP_ROOT=%s HOSTGATOR_PUBLIC_HTML=%s HOSTGATOR_BASIC_AUTH_FILE=%s PATH=%s bash %s --dry-run 2>&1',
                escapeshellarg($log),
                escapeshellarg($stateFile),
                escapeshellarg('test@example'),
                escapeshellarg('ekklesia-staging'),
                escapeshellarg('staging.ekklessia.online'),
                escapeshellarg($basicAuthFile),
                escapeshellarg($base . '/bin' . PATH_SEPARATOR . getenv('PATH')),
                escapeshellarg($base . '/build/hostgator_sync.sh'),
            );
            exec($command, $output, $exitCode);

            return [
                'exitCode' => $exitCode,
                'output' => implode("\n", $output),
                'commands' => (string) file_get_contents($log),
            ];
        };

        try {
            // a) Inside configured HOSTGATOR_APP_ROOT: rejected before any ssh/rsync.
            $inStagingRoot = $runSync('ekklesia-staging/.htpasswd');
            $this->assertNotSame(0, $inStagingRoot['exitCode']);
            $this->assertStringContainsString('outside every synced application root', $inStagingRoot['output']);
            $this->assertSame('', $inStagingRoot['commands']);

            // b) Inside default ekklesia app root: rejected before any ssh/rsync.
            $inDefaultRoot = $runSync('ekklesia/.htpasswd');
            $this->assertNotSame(0, $inDefaultRoot['exitCode']);
            $this->assertStringContainsString('outside every synced application root', $inDefaultRoot['output']);
            $this->assertSame('', $inDefaultRoot['commands']);

            // c) Non-normalized relative paths: rejected before any ssh/rsync.
            $dotSlash = $runSync('./ekklesia-staging/.htpasswd');
            $this->assertNotSame(0, $dotSlash['exitCode']);
            $this->assertStringContainsString('normalized relative path', $dotSlash['output']);
            $this->assertSame('', $dotSlash['commands']);

            $doubleSlash = $runSync('public_html//htpasswd');
            $this->assertNotSame(0, $doubleSlash['exitCode']);
            $this->assertStringContainsString('normalized relative path', $doubleSlash['output']);
            $this->assertSame('', $doubleSlash['commands']);

            foreach (['./public_html/staging.passwd', 'public_html/./staging.passwd', '.htpasswd-ekklesia-staging/'] as $nonCanonical) {
                $nonCanonicalRes = $runSync($nonCanonical);
                $this->assertNotSame(0, $nonCanonicalRes['exitCode'], $nonCanonical);
                $this->assertStringContainsString('normalized relative path', $nonCanonicalRes['output']);
                $this->assertSame('', $nonCanonicalRes['commands']);
            }

            // d) Inside web docroot (including www alias and case variants): rejected before any ssh/rsync.
            foreach ([
                'staging.ekklessia.online/.htpasswd',
                'www/staging.passwd',
                'WWW/staging.passwd',
                'Public_Html/staging.passwd',
                'STAGING.EKKLESSIA.ONLINE/staging.passwd',
            ] as $docrootAlias) {
                $inDocroot = $runSync($docrootAlias);
                $this->assertNotSame(0, $inDocroot['exitCode'], $docrootAlias);
                $this->assertStringContainsString('outside every web docroot', $inDocroot['output']);
                $this->assertSame('', $inDocroot['commands']);
            }

            $inUpperAppRoot = $runSync('EKKLESIA/staging.passwd');
            $this->assertNotSame(0, $inUpperAppRoot['exitCode']);
            $this->assertStringContainsString('outside every synced application root', $inUpperAppRoot['output']);
            $this->assertSame('', $inUpperAppRoot['commands']);

            // e1) Missing/unreadable/empty remote file before private sync: fails without any rsync.
            $missingBeforePrivate = $runSync('.htpasswd-ekklesia-staging', 'fail_all');
            $this->assertNotSame(0, $missingBeforePrivate['exitCode']);
            $this->assertStringContainsString('Remote HOSTGATOR_BASIC_AUTH_FILE is missing, unreadable, or empty', $missingBeforePrivate['output']);
            $this->assertStringNotContainsString('rsync', $missingBeforePrivate['commands']);

            // e2) Missing/unreadable/empty remote file right before docroot sync: fails without public docroot rsync.
            $missingBeforePublic = $runSync('.htpasswd-ekklesia-staging', 'fail_second');
            $this->assertNotSame(0, $missingBeforePublic['exitCode']);
            $this->assertStringContainsString('Remote HOSTGATOR_BASIC_AUTH_FILE is missing, unreadable, or empty', $missingBeforePublic['output']);
            $this->assertStringContainsString('<test@example:ekklesia-staging/>', $missingBeforePublic['commands']);
            $this->assertStringNotContainsString('<test@example:staging.ekklessia.online/>', $missingBeforePublic['commands']);
        } finally {
            $this->removeDirectory($base);
        }
    }

    public function testHostGatorSyncRejectsRemoteSymlinkedBasicAuthFileIntoDocrootOrOutsideHome(): void
    {
        $base = sys_get_temp_dir() . '/ekk-sync-symlink-' . bin2hex(random_bytes(4));
        $remoteHome = $base . '/remote_home';
        mkdir($base . '/build', 0777, true);
        mkdir($base . '/public', 0777, true);
        mkdir($base . '/vendor', 0777, true);
        mkdir($base . '/bin', 0777, true);
        mkdir($remoteHome . '/ekklesia', 0777, true);
        mkdir($remoteHome . '/public_html', 0777, true);
        mkdir($remoteHome . '/staging.ekklessia.online', 0777, true);

        copy(ROOTPATH . 'build/hostgator_sync.sh', $base . '/build/hostgator_sync.sh');
        file_put_contents($base . '/public/index.php', "<?php\n");
        file_put_contents($base . '/public/.htaccess', "base\n");
        file_put_contents($base . '/vendor/autoload.php', "<?php\n");

        file_put_contents($remoteHome . '/.htpasswd-ekklesia-staging', "operator:hash\n");
        file_put_contents($remoteHome . '/public_html/staging.passwd', "operator:hash\n");
        file_put_contents($remoteHome . '/staging.ekklessia.online/staging.passwd', "operator:hash\n");
        file_put_contents($remoteHome . '/ekklesia/.htpasswd', "operator:hash\n");
        file_put_contents($base . '/outside.htpasswd', "operator:hash\n");

        symlink($remoteHome . '/public_html', $remoteHome . '/secret-alias');
        symlink('staging.ekklessia.online/staging.passwd', $remoteHome . '/.htpasswd-docroot');
        symlink('ekklesia/.htpasswd', $remoteHome . '/.htpasswd-approot');
        symlink($base . '/outside.htpasswd', $remoteHome . '/.htpasswd-outside');

        file_put_contents(
            $base . '/bin/ssh',
            "#!/usr/bin/env bash\n"
            . "set -euo pipefail\n"
            . "while [[ \$# -gt 0 ]]; do\n"
            . "  case \"\$1\" in\n"
            . "    -p|-l|-o|-i|-F|-J|-b|-c|-m|-S|-W) shift 2 ;;\n"
            . "    -*) shift ;;\n"
            . "    *) shift; break ;;\n"
            . "  esac\n"
            . "done\n"
            . "export HOME=" . escapeshellarg($remoteHome) . "\n"
            . "cd \"\$HOME\"\n"
            . "exec bash -c \"\$*\"\n",
        );
        chmod($base . '/bin/ssh', 0755);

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

        $runSync = function (string $basicAuthFile) use ($base): array {
            $command = sprintf(
                'env HOSTGATOR_SSH=%s HOSTGATOR_APP_ROOT=%s HOSTGATOR_PUBLIC_HTML=%s HOSTGATOR_BASIC_AUTH_FILE=%s PATH=%s bash %s --dry-run 2>&1',
                escapeshellarg('test@example'),
                escapeshellarg('ekklesia-staging'),
                escapeshellarg('staging.ekklessia.online'),
                escapeshellarg($basicAuthFile),
                escapeshellarg($base . '/bin' . PATH_SEPARATOR . getenv('PATH')),
                escapeshellarg($base . '/build/hostgator_sync.sh'),
            );
            exec($command, $output, $exitCode);

            return [
                'exitCode' => $exitCode,
                'output' => implode("\n", $output),
            ];
        };

        try {
            $valid = $runSync('.htpasswd-ekklesia-staging');
            $this->assertSame(0, $valid['exitCode'], $valid['output']);

            $dirSymlink = $runSync('secret-alias/staging.passwd');
            $this->assertNotSame(0, $dirSymlink['exitCode']);
            $this->assertStringContainsString('outside every web docroot', $dirSymlink['output']);

            $docrootSymlink = $runSync('.htpasswd-docroot');
            $this->assertNotSame(0, $docrootSymlink['exitCode']);
            $this->assertStringContainsString('outside every web docroot', $docrootSymlink['output']);

            $appRootSymlink = $runSync('.htpasswd-approot');
            $this->assertNotSame(0, $appRootSymlink['exitCode']);
            $this->assertStringContainsString('outside every synced application root', $appRootSymlink['output']);

            $outsideSymlink = $runSync('.htpasswd-outside');
            $this->assertNotSame(0, $outsideSymlink['exitCode']);
            $this->assertStringContainsString('must resolve inside', $outsideSymlink['output']);
        } finally {
            $this->removeDirectory($base);
        }
    }

    public function testHostGatorSyncPreservesNormalizedDirectoriesInRealRsyncDryRun(): void
    {
        $base = sys_get_temp_dir() . '/ekk-rsync-preserve-' . bin2hex(random_bytes(4));
        $remoteHome = $base . '/remote_home';
        mkdir($base . '/build', 0777, true);
        mkdir($base . '/public', 0777, true);
        mkdir($base . '/vendor', 0777, true);
        mkdir($base . '/bin', 0777, true);
        mkdir($remoteHome . '/ekklesia/.work', 0777, true);
        mkdir($remoteHome . '/public_html/staging.ekklessia.online/nested', 0777, true);
        mkdir($remoteHome . '/public_html/sub/second-staging', 0777, true);
        mkdir($remoteHome . '/public_html/obsolete-dir', 0777, true);
        mkdir($base . '/.work', 0777, true);

        copy(ROOTPATH . 'build/hostgator_sync.sh', $base . '/build/hostgator_sync.sh');
        file_put_contents($base . '/public/index.php', "<?php\n");
        file_put_contents($base . '/public/.htaccess', "base\n");
        file_put_contents($base . '/vendor/autoload.php', "<?php\n");
        file_put_contents($base . '/.work/local-diagnostic.log', "local diagnostic\n");
        file_put_contents($remoteHome . '/ekklesia/stale-private.txt', "stale\n");
        file_put_contents($remoteHome . '/ekklesia/.work/remote-diagnostic.log', "remote diagnostic\n");
        file_put_contents($remoteHome . '/public_html/staging.ekklessia.online/index.php', "staging\n");
        file_put_contents($remoteHome . '/public_html/staging.ekklessia.online/nested/app.js', "console.log(1);\n");
        file_put_contents($remoteHome . '/public_html/sub/second-staging/index.php', "second\n");
        file_put_contents($remoteHome . '/public_html/obsolete-dir/remove-me.txt', "obsolete\n");
        file_put_contents($remoteHome . '/public_html/.ftpquota', "26 42354\n");

        file_put_contents(
            $base . '/bin/ssh',
            "#!/usr/bin/env bash\n"
            . "set -euo pipefail\n"
            . "while [[ \$# -gt 0 ]]; do\n"
            . "  case \"\$1\" in\n"
            . "    -p|-l|-o|-i|-F|-J|-b|-c|-m|-S|-W) shift 2 ;;\n"
            . "    -*) shift ;;\n"
            . "    *) shift; break ;;\n"
            . "  esac\n"
            . "done\n"
            . "export HOME=" . escapeshellarg($remoteHome) . "\n"
            . "cd \"\$HOME\"\n"
            . "exec bash -c \"\$*\"\n",
        );
        chmod($base . '/bin/ssh', 0755);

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

        $runSync = function (string $preserveDirs) use ($base): array {
            $command = sprintf(
                'env HOSTGATOR_SSH=%s HOSTGATOR_APP_ROOT=%s HOSTGATOR_PUBLIC_HTML=%s HOSTGATOR_PUBLIC_PRESERVE_DIRS=%s PATH=%s bash %s --dry-run --delete-public 2>&1',
                escapeshellarg('test@example'),
                escapeshellarg('ekklesia'),
                escapeshellarg('public_html'),
                escapeshellarg($preserveDirs),
                escapeshellarg($base . '/bin' . PATH_SEPARATOR . getenv('PATH')),
                escapeshellarg($base . '/build/hostgator_sync.sh'),
            );
            exec($command, $output, $exitCode);

            return [
                'exitCode' => $exitCode,
                'output' => implode("\n", $output),
            ];
        };

        try {
            $res = $runSync('./staging.ekklessia.online,./sub//./second-staging/./');
            $this->assertSame(0, $res['exitCode'], $res['output']);
            $this->assertMatchesRegularExpression('/^\*deleting\s+\.work\/remote-diagnostic\.log$/m', $res['output']);
            $this->assertDoesNotMatchRegularExpression('/\.work\/local-diagnostic\.log/', $res['output']);
            $this->assertMatchesRegularExpression('/^\*deleting\s+obsolete-dir\/remove-me\.txt$/m', $res['output']);
            $this->assertDoesNotMatchRegularExpression('/\*deleting\s+staging\.ekklessia\.online/', $res['output']);
            $this->assertDoesNotMatchRegularExpression('/\*deleting\s+sub\/second-staging/', $res['output']);
            $this->assertDoesNotMatchRegularExpression('/\*deleting\s+\.ftpquota/', $res['output']);
            $this->assertFileExists($remoteHome . '/public_html/obsolete-dir/remove-me.txt');
            $this->assertFileExists($remoteHome . '/public_html/staging.ekklessia.online/index.php');

            foreach (['./', '.', '../outside', '/staging.ekklessia.online', ',,,'] as $invalidPreserve) {
                $bad = $runSync($invalidPreserve);
                $this->assertNotSame(0, $bad['exitCode'], 'Expected rejection for HOSTGATOR_PUBLIC_PRESERVE_DIRS=' . $invalidPreserve);
            }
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
        $this->assertStringContainsString('HOSTGATOR_BASIC_AUTH_FILE must be outside every synced application root', $syncScript);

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
        $this->assertStringContainsString('DEVICE_VERIFY_CODE_CMD', $adminSmoke);
        $this->assertStringContainsString('session/device-verify', $adminSmoke);
        $this->assertStringContainsString('PROVINCE_ADMIN_COOKIE_JAR', $adminSmoke);
        $this->assertStringContainsString('DIOCESAN_ADMIN_COOKIE_JAR', $adminSmoke);
        $this->assertStringNotContainsString('q=saint&limit=1', $adminSmoke);
        $this->assertStringNotContainsString('--user "$EDGE_AUTH_USER', $adminSmoke);
    }

    public function testAdminLevelsSmokeCompletesEmail2faAndDeviceVerificationWithoutSessionHistory(): void
    {
        $base = sys_get_temp_dir() . '/ekk-smoke-e2e-' . bin2hex(random_bytes(4));
        mkdir($base . '/bin', 0777, true);

        $stateFile = $base . '/state.json';
        $provinceJar = $base . '/jars/province.jar';
        $dioceseJar = $base . '/jars/diocese.jar';
        $shimScript = $base . '/bin/curl';
        $codeHelper = $base . '/bin/fetch_code.php';

        file_put_contents($stateFile, json_encode([
            'sessions' => [],
            'trusted_devices' => [],
            'email_2fa_codes' => [],
            'device_codes' => [],
            'argv_log' => [],
            'bad_device_code' => false,
        ], JSON_THROW_ON_ERROR));

        file_put_contents($shimScript, $this->buildSmokeCurlShim());
        chmod($shimScript, 0755);

        file_put_contents($codeHelper, $this->buildSmokeCodeHelper());
        chmod($codeHelper, 0755);

        $twoFactorCmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($codeHelper) . ' ' . escapeshellarg($stateFile) . ' email_2fa';
        $deviceVerifyCmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($codeHelper) . ' ' . escapeshellarg($stateFile) . ' device';

        $commonEnv = [
            'BASE_URL' => 'https://staging.example',
            'PROVINCE_ADMIN_EMAIL' => 'staging.province@example.invalid',
            'PROVINCE_ADMIN_PASSWORD' => 'ProvStaging-456789abcde',
            'DIOCESAN_ADMIN_EMAIL' => 'staging.diocese@example.invalid',
            'DIOCESAN_ADMIN_PASSWORD' => 'DioStaging-456789abcde',
            'PARISH_SEARCH_QUERY' => 'staging',
            'TWO_FACTOR_CODE_CMD' => $twoFactorCmd,
            'PROVINCE_ADMIN_COOKIE_JAR' => $provinceJar,
            'DIOCESAN_ADMIN_COOKIE_JAR' => $dioceseJar,
            'EKK_SMOKE_STATE' => $stateFile,
            'PATH' => $base . '/bin' . PATH_SEPARATOR . getenv('PATH'),
        ];

        try {
            // 1. Fresh accounts with zero session history and zero trusted devices:
            //    must complete both ScopedEmail2FA and /session/device-verify.
            $firstEnv = $commonEnv + ['DEVICE_VERIFY_CODE_CMD' => $deviceVerifyCmd];
            $first = $this->runSmokeScript($firstEnv);
            $this->assertSame(0, $first['exitCode'], implode("\n", $first['output']));
            $this->assertStringContainsString('ASSERTION_OK: admin-level route expectations passed.', implode("\n", $first['output']));

            $this->assertFileExists($provinceJar);
            $this->assertFileExists($dioceseJar);
            $this->assertSame(0600, fileperms($provinceJar) & 0777);
            $this->assertSame(0600, fileperms($dioceseJar) & 0777);

            $provinceJarContent = (string) file_get_contents($provinceJar);
            $dioceseJarContent = (string) file_get_contents($dioceseJar);
            $this->assertStringContainsString('ekklesia_device', $provinceJarContent);
            $this->assertStringContainsString('ekklesia_device', $dioceseJarContent);
            $this->assertStringNotContainsString('ci_session', $provinceJarContent);
            $this->assertStringNotContainsString('ci_session', $dioceseJarContent);

            $stateAfterFirst = json_decode((string) file_get_contents($stateFile), true, 512, JSON_THROW_ON_ERROR);
            $this->assertCount(2, $stateAfterFirst['trusted_devices']);
            foreach ($stateAfterFirst['argv_log'] as $argvLine) {
                foreach ($stateAfterFirst['email_2fa_codes'] as $code) {
                    $this->assertStringNotContainsString($code, $argvLine);
                }
                foreach ($stateAfterFirst['device_codes'] as $code) {
                    $this->assertStringNotContainsString($code, $argvLine);
                }
            }

            // 2. Clear server-side session history while keeping trusted devices,
            //    then re-run WITHOUT DEVICE_VERIFY_CODE_CMD: each role must still
            //    complete /login + 2FA and pass via its role-specific trusted cookie.
            $stateAfterFirst['sessions'] = [];
            file_put_contents($stateFile, json_encode($stateAfterFirst, JSON_THROW_ON_ERROR));

            $second = $this->runSmokeScript($commonEnv);
            $this->assertSame(0, $second['exitCode'], implode("\n", $second['output']));
            $this->assertStringContainsString('ASSERTION_OK: admin-level route expectations passed.', implode("\n", $second['output']));
        } finally {
            $this->removeDirectory($base);
        }
    }

    public function testAdminLevelsSmokeFailsClosedOnRejectedDeviceCodeOrSharedCookieJar(): void
    {
        $base = sys_get_temp_dir() . '/ekk-smoke-neg-' . bin2hex(random_bytes(4));
        mkdir($base . '/bin', 0777, true);

        $stateFile = $base . '/state.json';
        $shimScript = $base . '/bin/curl';
        $codeHelper = $base . '/bin/fetch_code.php';

        file_put_contents($stateFile, json_encode([
            'sessions' => [],
            'trusted_devices' => [],
            'email_2fa_codes' => [],
            'device_codes' => [],
            'argv_log' => [],
            'bad_device_code' => false,
        ], JSON_THROW_ON_ERROR));

        file_put_contents($shimScript, $this->buildSmokeCurlShim());
        chmod($shimScript, 0755);
        file_put_contents($codeHelper, $this->buildSmokeCodeHelper());
        chmod($codeHelper, 0755);

        $twoFactorCmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($codeHelper) . ' ' . escapeshellarg($stateFile) . ' email_2fa';
        $deviceVerifyCmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($codeHelper) . ' ' . escapeshellarg($stateFile) . ' device';

        $baseEnv = [
            'BASE_URL' => 'https://staging.example',
            'PROVINCE_ADMIN_EMAIL' => 'staging.province@example.invalid',
            'PROVINCE_ADMIN_PASSWORD' => 'ProvStaging-456789abcde',
            'DIOCESAN_ADMIN_EMAIL' => 'staging.diocese@example.invalid',
            'DIOCESAN_ADMIN_PASSWORD' => 'DioStaging-456789abcde',
            'PARISH_SEARCH_QUERY' => 'staging',
            'TWO_FACTOR_CODE_CMD' => $twoFactorCmd,
            'EKK_SMOKE_STATE' => $stateFile,
            'PATH' => $base . '/bin' . PATH_SEPARATOR . getenv('PATH'),
        ];

        try {
            // 1. Shared cookie jar between roles must fail immediately.
            $sharedJar = $base . '/shared.jar';
            $sharedResult = $this->runSmokeScript($baseEnv + [
                'PROVINCE_ADMIN_COOKIE_JAR' => $sharedJar,
                'DIOCESAN_ADMIN_COOKIE_JAR' => $sharedJar,
            ]);
            $this->assertNotSame(0, $sharedResult['exitCode']);
            $this->assertStringContainsString('must be distinct paths', implode("\n", $sharedResult['output']));

            // 2. Fresh untrusted account without DEVICE_VERIFY_CODE_CMD must fail.
            $missingCmdResult = $this->runSmokeScript($baseEnv);
            $this->assertNotSame(0, $missingCmdResult['exitCode'], implode("\n", $missingCmdResult['output']));
            $this->assertStringContainsString('DEVICE_VERIFY_CODE_CMD', implode("\n", $missingCmdResult['output']));

            // 3. Rejected device-verification code (302 back to /session/device-verify) must fail.
            $state = json_decode((string) file_get_contents($stateFile), true, 512, JSON_THROW_ON_ERROR);
            $state['bad_device_code'] = true;
            file_put_contents($stateFile, json_encode($state, JSON_THROW_ON_ERROR));

            $badCodeResult = $this->runSmokeScript($baseEnv + ['DEVICE_VERIFY_CODE_CMD' => $deviceVerifyCmd]);
            $this->assertNotSame(0, $badCodeResult['exitCode']);
            $this->assertStringContainsString('device-verify submit was rejected', implode("\n", $badCodeResult['output']));
        } finally {
            $this->removeDirectory($base);
        }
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

    /**
     * @param array<string, string> $env
     * @return array{exitCode: int, output: list<string>}
     */
    private function runSmokeScript(array $env): array
    {
        $process = proc_open(
            ['sh', ROOTPATH . 'build/e2e_admin_levels_smoke.sh'],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            ROOTPATH,
            $env,
        );
        $this->assertIsResource($process);

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $combined = trim($stdout . "\n" . $stderr);

        return [
            'exitCode' => $exitCode,
            'output' => $combined === '' ? [] : explode("\n", $combined),
        ];
    }

    private function buildSmokeCodeHelper(): string
    {
        return <<<'PHP'
#!/usr/bin/env php
<?php
$stateFile = $argv[1];
$kind = $argv[2];
$email = getenv('LOGIN_EMAIL') ?: '';
$state = json_decode((string) file_get_contents($stateFile), true, 512, JSON_THROW_ON_ERROR);
if ($kind === 'email_2fa') {
    echo ($state['email_2fa_codes'][$email] ?? '') . PHP_EOL;
} else {
    echo ($state['device_codes'][$email] ?? '') . PHP_EOL;
}
PHP;
    }

    private function buildSmokeCurlShim(): string
    {
        return '#!' . PHP_BINARY . "\n" . <<<'PHP'
<?php
declare(strict_types=1);

$stateFile = getenv('EKK_SMOKE_STATE');
$state = json_decode((string) file_get_contents($stateFile), true, 512, JSON_THROW_ON_ERROR);
$state['argv_log'][] = implode(' ', array_slice($argv, 1));

$cookieIn = null;
$cookieOut = null;
$headerOut = null;
$bodyOut = null;
$includeHeaders = false;
$writeFormat = null;
$method = 'GET';
$postData = [];
$url = '';

for ($i = 1; $i < count($argv); $i++) {
    $arg = $argv[$i];
    switch ($arg) {
        case '--fail':
        case '--silent':
        case '--show-error':
        case '-s':
        case '-S':
            break;
        case '-i':
            $includeHeaders = true;
            break;
        case '--connect-timeout':
        case '--max-time':
        case '--config':
            $i++;
            break;
        case '-c':
            $cookieOut = $argv[++$i];
            break;
        case '-b':
            $cookieIn = $argv[++$i];
            break;
        case '-D':
            $headerOut = $argv[++$i];
            break;
        case '-o':
            $bodyOut = $argv[++$i];
            break;
        case '-w':
            $writeFormat = $argv[++$i];
            break;
        case '-X':
            $method = strtoupper($argv[++$i]);
            break;
        case '--data-urlencode':
            $raw = $argv[++$i];
            if (str_contains($raw, '=')) {
                [$k, $v] = explode('=', $raw, 2);
                $postData[$k] = $v;
            } elseif (str_contains($raw, '@')) {
                [$k, $file] = explode('@', $raw, 2);
                $postData[$k] = (string) file_get_contents($file);
            }
            break;
        default:
            if (! str_starts_with($arg, '-')) {
                $url = $arg;
            }
            break;
    }
}

$cookies = [];
if ($cookieIn !== null && is_file($cookieIn)) {
    foreach (file($cookieIn, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if (str_starts_with($line, '#') && ! str_starts_with($line, '#HttpOnly_')) {
            continue;
        }
        $parts = explode("\t", $line);
        if (count($parts) === 7) {
            $cookies[$parts[5]] = $parts[6];
        }
    }
}

$parts = parse_url($url);
$path = $parts['path'] ?? '/';
$sid = $cookies['ci_session'] ?? null;
$sess = null;
if ($sid !== null && isset($state['sessions'][$sid])) {
    $sess = &$state['sessions'][$sid];
}

$status = 200;
$headers = [];
$body = '';

$ensureSession = static function () use (&$state, &$sid, &$cookies): string {
    if ($sid === null || ! isset($state['sessions'][$sid])) {
        $sid = 'sess_' . bin2hex(random_bytes(8));
        $state['sessions'][$sid] = [
            'csrf' => 'csrf' . bin2hex(random_bytes(6)),
            'email' => null,
            'role' => null,
            'pending_2fa' => false,
            'authenticated' => false,
            'device_tracked' => false,
            'device_required' => false,
        ];
        $cookies['ci_session'] = $sid;
    }

    return $sid;
};

$trackSession = static function () use (&$state, &$sess, &$cookies): void {
    if ($sess === null || ! $sess['authenticated'] || $sess['device_tracked']) {
        return;
    }
    $email = $sess['email'];
    $devToken = $cookies['ekklesia_device'] ?? null;
    $trusted = $devToken !== null
        && isset($state['trusted_devices'][$devToken])
        && $state['trusted_devices'][$devToken] === $email;

    $hasHistory = false;
    foreach ($state['sessions'] as $otherId => $other) {
        if (($other['email'] ?? null) === $email && ! empty($other['device_tracked'])) {
            $hasHistory = true;
            break;
        }
    }

    $sess['device_tracked'] = true;
    if (! $trusted && ! $hasHistory) {
        $sess['device_required'] = true;
        $state['device_codes'][$email] = (string) random_int(100000, 999999);
    }
};

if ($path === '/register' && $method === 'GET') {
    $body = '<html>Register</html>';
} elseif ($path === '/register/parishes' && $method === 'GET') {
    $body = '{"parishes":[{"parish_ueid":"9999-9901"}]}';
} elseif ($path === '/login' && $method === 'GET') {
    $sid = $ensureSession();
    $sess = &$state['sessions'][$sid];
    $body = '<form><input type="hidden" name="csrf_token" value="' . $sess['csrf'] . '"></form>';
} elseif ($path === '/login' && $method === 'POST') {
    if ($sess === null || ($postData['csrf_token'] ?? '') !== $sess['csrf']) {
        $status = 403;
    } else {
        $email = $postData['email'] ?? '';
        $role = str_contains($email, 'province') ? 'province' : 'diocese';
        $sess['email'] = $email;
        $sess['role'] = $role;
        $sess['pending_2fa'] = true;
        $sess['authenticated'] = false;
        $sess['csrf'] = 'csrf' . bin2hex(random_bytes(6));
        $status = 302;
        $headers[] = 'Location: https://staging.example/auth/a/show';
    }
} elseif ($path === '/auth/a/show' && $method === 'GET') {
    $body = '<form><input type="hidden" name="csrf_token" value="' . ($sess['csrf'] ?? '') . '"></form>';
} elseif ($path === '/auth/a/handle' && $method === 'POST') {
    $email = $sess['email'] ?? '';
    $state['email_2fa_codes'][$email] = (string) random_int(100000, 999999);
    $sess['csrf'] = 'csrf' . bin2hex(random_bytes(6));
    $body = '<form><input type="hidden" name="csrf_token" value="' . $sess['csrf'] . '"></form>';
} elseif ($path === '/auth/a/verify' && $method === 'POST') {
    $email = $sess['email'] ?? '';
    if (($postData['token'] ?? '') === ($state['email_2fa_codes'][$email] ?? null) && ($postData['csrf_token'] ?? '') === ($sess['csrf'] ?? '')) {
        $sess['pending_2fa'] = false;
        $sess['authenticated'] = true;
        $sess['csrf'] = 'csrf' . bin2hex(random_bytes(6));
        $status = 303;
        $headers[] = 'Location: https://staging.example/' . ($sess['role'] === 'province' ? 'province/dashboard' : 'chart-accounts');
    } else {
        $status = 200;
        $body = 'Invalid code';
    }
} elseif ($path === '/session/device-verify' && $method === 'GET') {
    $trackSession();
    if ($sess === null || ! $sess['authenticated']) {
        $status = 302;
        $headers[] = 'Location: https://staging.example/login';
    } elseif ($sess['device_required']) {
        $body = '<form method="post" action="https://staging.example/session/device-verify">'
            . '<input type="hidden" name="csrf_token" value="' . $sess['csrf'] . '">'
            . '</form>';
    } else {
        $status = 302;
        $headers[] = 'Location: https://staging.example/' . (($sess['role'] ?? '') === 'province' ? 'province/dashboard' : 'chart-accounts');
    }
} elseif ($path === '/session/device-verify' && $method === 'POST') {
    $email = $sess['email'] ?? '';
    $expected = $state['device_codes'][$email] ?? null;
    $validCsrf = ($postData['csrf_token'] ?? '') === ($sess['csrf'] ?? '');
    if (! empty($state['bad_device_code']) || ! $validCsrf || ($postData['code'] ?? '') !== $expected) {
        $status = 302;
        $headers[] = 'Location: https://staging.example/session/device-verify';
    } else {
        $sess['device_required'] = false;
        $sess['csrf'] = 'csrf' . bin2hex(random_bytes(6));
        $devToken = 'dev_' . bin2hex(random_bytes(8));
        $state['trusted_devices'][$devToken] = $email;
        $cookies['ekklesia_device'] = $devToken;
        $status = 302;
        $headers[] = 'Location: https://staging.example/' . ($sess['role'] === 'province' ? 'province/dashboard' : 'chart-accounts');
    }
} elseif (in_array($path, ['/province/dashboard', '/chart-accounts', '/liturgical-source'], true)) {
    $trackSession();
    if ($sess === null || ! $sess['authenticated']) {
        $status = 302;
        $headers[] = 'Location: https://staging.example/login';
    } elseif ($sess['device_required']) {
        $status = 302;
        $headers[] = 'Location: https://staging.example/session/device-verify';
    } else {
        $role = $sess['role'];
        if ($path === '/province/dashboard') {
            $status = $role === 'province' ? 200 : 302;
        } elseif ($path === '/chart-accounts') {
            $status = $role === 'diocese' ? 200 : 302;
        } else {
            $status = 200;
        }
    }
} else {
    $status = 404;
}

file_put_contents($stateFile, json_encode($state, JSON_THROW_ON_ERROR));

if ($cookieOut !== null) {
    $lines = [];
    $exp = (string) (time() + 86400);
    foreach ($cookies as $name => $val) {
        $lines[] = "#HttpOnly_staging.example\tFALSE\t/\tTRUE\t{$exp}\t{$name}\t{$val}";
    }
    file_put_contents($cookieOut, implode("\n", $lines) . ($lines === [] ? '' : "\n"));
}

$rawHeaders = "HTTP/1.1 {$status} OK\r\n" . ($headers !== [] ? implode("\r\n", $headers) . "\r\n" : '') . "\r\n";
if ($headerOut !== null) {
    file_put_contents($headerOut, $rawHeaders);
}

$out = $includeHeaders ? $rawHeaders . $body : $body;
if ($bodyOut !== null) {
    file_put_contents($bodyOut, $out);
} elseif ($writeFormat === null) {
    echo $out;
}

if ($writeFormat !== null) {
    echo str_replace('%{http_code}', (string) $status, $writeFormat);
}
PHP;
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
            ! $item->isLink() && $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($path);
    }
}
