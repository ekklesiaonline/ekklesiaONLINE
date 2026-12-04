<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Daily decrypt-failure audit (docs/ENCRYPTION_DECRYPT_FAILURE_ALERTING.md
 * signals S1/S2). Scans writable/logs for encryption.decrypt_failure
 * MONITOR events and the legacy "Failed to decrypt protected field" log
 * lines, reports per-day counts, and optionally emails a digest to the
 * ops alias.
 *
 * Two modes:
 *  - Scheduled (no --days): resumes from the last covered timestamp in
 *    writable/logs/encryption_audit.state, so consecutive cron runs tile the
 *    timeline exactly — no gaps from DST fall-back, cron drift, or
 *    downtime, and no duplicate reports. First run (or missing/corrupt/
 *    future state) falls back to a trailing 24h window.
 *  - Manual (--days=N): exact rolling N-day window; state untouched.
 *
 * Exits non-zero when any finding exists in the window so cron output
 * reflects alert state. Email bodies carry identifiers only — never
 * ciphertext, plaintext, keys, or row data.
 */
class EncryptionAudit extends BaseCommand
{
    protected $group       = 'Maintenance';
    protected $name        = 'encryption:audit';
    protected $description = 'Audit logs for decryption failures; optionally email ops digest.';
    protected $usage       = 'encryption:audit [--days=N] [--email] [--to=addr]';
    protected $options     = [
        '--days'  => 'Manual rolling window in days (omit for scheduled since-last-scan mode)',
        '--email' => 'Email the digest to the ops alert address',
        '--to'    => 'Override recipient address',
    ];

    private const S1_EVENT  = 'encryption.decrypt_failure';
    private const S2_TEXT   = 'Failed to decrypt protected field';
    private const STATE_FILE = 'encryption_audit.state';

    public function run(array $params)
    {
        $daysOpt   = $this->resolveOption($params, 'days');
        $scheduled = $daysOpt === null;
        $days      = $scheduled ? 1 : max(1, (int) $daysOpt);
        $send      = $this->resolveOption($params, 'email') !== null;
        $toRaw     = $this->resolveOption($params, 'to');
        $to        = is_string($toRaw) && $toRaw !== '' ? $toRaw : null;

        $windowStart = $scheduled
            ? $this->scheduledWindowStart($days)
            : time() - ($days * 86400);
        $windowLabel = $scheduled
            ? 'since ' . date('Y-m-d H:i:s', $windowStart)
            : "trailing {$days} day(s) (rolling)";

        $results = $this->scanLogs(WRITEPATH . 'logs', $windowStart);

        $this->printReport($results, $windowLabel);

        $total = $results['s1_total'] + $results['s2_total'];

        if ($send) {
            $this->sendDigest($results, $windowLabel, $total, $to);
        }

        // Coverage advances even when findings exist or email fails — the
        // state records what was scanned, not what was alerted. A failed
        // send remains visible in the cron log for operator follow-up.
        if ($scheduled) {
            $this->writeState(time());
        }

        return $total > 0 ? EXIT_ERROR : EXIT_SUCCESS;
    }

    /**
     * Resolve an option from both invocation styles. CI4's parser (shared
     * by spark and the command() test helper) never splits on '=' —
     * '--days=7' lands under the literal key 'days=7' — so the equals form
     * is normalized here. Checking $params first keeps the command
     * testable via command(); CLI::getOption covers direct spark argv.
     */
    private function resolveOption(array $params, string $name): string|bool|null
    {
        if (array_key_exists($name, $params)) {
            // null value means the flag was passed bare (--email) — same
            // "present" semantics CLI::getOption() gives via ?? true.
            return $params[$name] ?? true;
        }
        foreach ($params as $k => $v) {
            if (is_string($k) && str_starts_with($k, $name . '=')) {
                return substr($k, strlen($name) + 1);
            }
        }

        $opt = CLI::getOption($name);
        if ($opt !== null) {
            return $opt;
        }
        foreach (array_keys(CLI::getOptions()) as $k) {
            if (is_string($k) && str_starts_with($k, $name . '=')) {
                return substr($k, strlen($name) + 1);
            }
        }

        return null;
    }

    private function stateFile(): string
    {
        // Lives beside the logs it describes: writable/logs is gitignored
        // and — unlike writable/cache — is not wiped by `spark cache:clear`
        // on deploy. Loss still only falls back to the rolling window.
        return WRITEPATH . 'logs' . DIRECTORY_SEPARATOR . self::STATE_FILE;
    }

    private function scheduledWindowStart(int $fallbackDays): int
    {
        $now   = time();
        $state = 0;
        $file  = $this->stateFile();
        if (is_file($file)) {
            $state = (int) trim((string) @file_get_contents($file));
        }

        // Missing, corrupt, or future state cannot bound the window — fall
        // back to the rolling default rather than scanning nothing.
        if ($state <= 0 || $state >= $now) {
            return $now - ($fallbackDays * 86400);
        }

        return $state;
    }

    private function writeState(int $timestamp): void
    {
        @file_put_contents($this->stateFile(), (string) $timestamp, LOCK_EX);
    }

    private function scanLogs(string $logDir, int $windowStartTs): array
    {
        $results = [
            's1_total' => 0, 's2_total' => 0,
            'by_day'   => [],   // 'YYYY-MM-DD' => ['s1' => n, 's2' => n, 'first' => ts, 'last' => ts]
            'files'    => [],
        ];

        // Window start is an absolute epoch (rolling cutoff or last-scan
        // state). File dates are midnight-pinned, so a file is a candidate
        // when its day could still contain in-window lines
        // (file_date + 1 day > window start); individual lines are then
        // filtered by their own timestamps inside scanFile.
        $cutoffTs = $windowStartTs;
        $minFile  = $windowStartTs - 86400;

        $pattern = '/^(monitoring|log)-(\d{4}-\d{2}-\d{2})\.log$/';
        $monitorFiles = [];
        $logFiles     = [];
        foreach (glob($logDir . '/*-*.log') ?: [] as $file) {
            if (! preg_match($pattern, basename($file), $m)) {
                continue;
            }
            if (strtotime($m[2]) < $minFile) {
                continue;
            }
            str_starts_with(basename($file), 'monitoring-') ? $monitorFiles[] = $file : $logFiles[] = $file;
        }

        // S1 is authoritative from monitoring-*.log; when file logging is
        // disabled those files never appear, so fall back to the MONITOR
        // JSON lines that MonitoringService also emits into log-*.log.
        $s1FromMonitorFiles = $monitorFiles !== [];
        $results['files']   = array_merge($monitorFiles, $logFiles);

        foreach ($monitorFiles as $file) {
            $this->scanFile($file, substr(basename($file), 11, 10), $results, true, true, $cutoffTs);
        }
        foreach ($logFiles as $file) {
            $this->scanFile($file, substr(basename($file), 4, 10), $results, false, ! $s1FromMonitorFiles, $cutoffTs);
        }

        return $results;
    }

    private function scanFile(string $file, string $date, array &$results, bool $isMonitor, bool $countMonitorLines, int $cutoffTs): void
    {
        $handle = @fopen($file, 'r');
        if ($handle === false) {
            return;
        }

        while (($line = fgets($handle)) !== false) {
            $hasS1 = str_contains($line, self::S1_EVENT);
            $hasS2 = str_contains($line, self::S2_TEXT);
            if (! $hasS1 && ! $hasS2) {
                continue;
            }

            // Count each signal on exactly one layer: S1 from
            // monitoring-*.log (or MONITOR lines in log-*.log when file
            // logging is off), S2 from the legacy log-*.log line — so one
            // physical failure is counted once per signal layer.
            $countS1 = $hasS1 && ($isMonitor || ($countMonitorLines && str_contains($line, 'MONITOR ')));
            $countS2 = $hasS2 && ! $isMonitor;
            if (! $countS1 && ! $countS2) {
                continue;
            }

            // Rolling-window filter: a candidate file can span the cutoff,
            // so each line counts only if its own timestamp is in-window.
            // Lines without a parseable timestamp are kept (cannot disprove
            // they are in-window) — both producers always stamp their lines.
            $tsRaw = $this->extractTimestamp($line);
            if ($tsRaw !== null && strtotime($tsRaw) < $cutoffTs) {
                continue;
            }
            $ts = $tsRaw !== null ? date('Y-m-d H:i:s', strtotime($tsRaw)) : null;

            if (! isset($results['by_day'][$date])) {
                $results['by_day'][$date] = ['s1' => 0, 's2' => 0, 'first' => null, 'last' => null];
            }
            $day = &$results['by_day'][$date];
            if ($countS1) {
                $day['s1']++;
                $results['s1_total']++;
            }
            if ($countS2) {
                $day['s2']++;
                $results['s2_total']++;
            }
            if ($ts !== null) {
                if ($day['first'] === null || $ts < $day['first']) {
                    $day['first'] = $ts;
                }
                if ($day['last'] === null || $ts > $day['last']) {
                    $day['last'] = $ts;
                }
            }
            unset($day);
        }

        fclose($handle);
    }

    private function extractTimestamp(string $line): ?string
    {
        // MONITOR JSON lines carry ISO "ts"; CI4 log lines carry
        // "LEVEL - YYYY-MM-DD HH:MM:SS -->".
        if (preg_match('/"ts"\s*:\s*"([^"]+)"/', $line, $m)) {
            return $m[1];
        }
        if (preg_match('/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', $line, $m)) {
            return $m[0];
        }

        return null;
    }

    private function printReport(array $results, string $windowLabel): void
    {
        CLI::write("Encryption audit — window: {$windowLabel}", 'cyan');
        if ($results['files'] === []) {
            CLI::write('No log files in window.');
            return;
        }

        CLI::write(str_pad('date', 12) . str_pad('S1 monitor', 14) . str_pad('S2 legacy', 12) . 'first → last');
        ksort($results['by_day']);
        foreach ($results['by_day'] as $date => $d) {
            if ($d['s1'] === 0 && $d['s2'] === 0) {
                continue;
            }
            CLI::write(
                str_pad($date, 12)
                . str_pad($d['s1'], 14)
                . str_pad($d['s2'], 12)
                . ($d['first'] ?? '?') . ' → ' . ($d['last'] ?? '?')
            );
        }

        $total = $results['s1_total'] + $results['s2_total'];
        CLI::write("TOTAL findings: {$total} (S1={$results['s1_total']}, S2={$results['s2_total']})", $total > 0 ? 'yellow' : 'green');
    }

    private function sendDigest(array $results, string $windowLabel, int $total, ?string $toOverride): void
    {
        $to = $this->resolveRecipient($toOverride);
        if ($to === null) {
            CLI::error('No recipient: pass --to=addr, set security.alertEmail in .env, or a security.alert_email system_settings row.');
            return;
        }

        $subject = '[ekklesiaONLINE] ENCRYPTION ALERT: decrypt failures (' . $total . ')';
        $body    = $this->buildBody($results, $windowLabel, $total);

        try {
            $mailer = (new \App\Services\EmailScopeService())->systemMailer();
            $mailer->setTo($to);
            $mailer->setSubject($subject);
            $mailer->setMessage($body);
            if ($mailer->send() === false) {
                CLI::error('Alert email failed to send: ' . $mailer->printDebugger(['headers']));
                return;
            }
            CLI::write("Alert digest sent to {$to}", 'green');
        } catch (\Throwable $e) {
            CLI::error('Alert email failed: ' . $e->getMessage());
        }
    }

    private function resolveRecipient(?string $toOverride): ?string
    {
        if ($toOverride !== null && $toOverride !== '') {
            return $toOverride;
        }
        $env = trim((string) (env('security.alertEmail') ?? ''));
        if ($env !== '') {
            return $env;
        }
        try {
            $db  = db_connect();
            $row = $db->table('system_settings')->where('setting_key', 'security.alert_email')->get()->getRowArray();
            $val = trim((string) ($row['setting_value'] ?? ''));
            if ($val !== '') {
                return $val;
            }
        } catch (\Throwable) {
            // system_settings may not exist in minimal schemas.
        }

        return null;
    }

    private function buildBody(array $results, string $windowLabel, int $total): string
    {
        $lines = [
            'Signal: decryption failures in application logs',
            'Window: ' . $windowLabel,
            'Total findings: ' . $total . ' (S1 monitor events=' . $results['s1_total'] . ', S2 legacy log lines=' . $results['s2_total'] . ')',
            '',
            'Per-day breakdown:',
        ];
        ksort($results['by_day']);
        foreach ($results['by_day'] as $date => $d) {
            if ($d['s1'] === 0 && $d['s2'] === 0) {
                continue;
            }
            $lines[] = sprintf('  %s  S1=%d S2=%d  %s → %s', $date, $d['s1'], $d['s2'], $d['first'] ?? '?', $d['last'] ?? '?');
        }
        $lines[] = '';
        $lines[] = 'Log files scanned:';
        foreach ($results['files'] as $f) {
            $lines[] = '  ' . $f;
        }
        $lines[] = '';
        $lines[] = 'Playbook: docs/ENCRYPTION_DECRYPT_FAILURE_ALERTING.md §3';
        $lines[] = 'Scope with: php spark encryption:field-check <table> <id> <cols>';

        return implode("\n", $lines);
    }
}
