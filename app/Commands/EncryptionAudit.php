<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Daily decrypt-failure audit (docs/ENCRYPTION_DECRYPT_FAILURE_ALERTING.md
 * signals S1/S2). Scans trailing-N days of writable/logs for
 * encryption.decrypt_failure MONITOR events and the legacy
 * "Failed to decrypt protected field" log lines, reports per-day counts,
 * and optionally emails a digest to the ops alias.
 *
 * Exits non-zero when any finding exists in the window so cron output
 * reflects alert state. Email bodies carry identifiers only — never
 * ciphertext, plaintext, keys, or row data.
 */
class EncryptionAudit extends BaseCommand
{
    protected $group       = 'Maintenance';
    protected $name        = 'encryption:audit';
    protected $description = 'Audit trailing logs for decryption failures; optionally email ops digest.';
    protected $usage       = 'encryption:audit [--days=N] [--email] [--to=addr]';
    protected $options     = [
        '--days'  => 'Rolling window in days (default 1 = trailing 24h)',
        '--email' => 'Email the digest to the ops alert address',
        '--to'    => 'Override recipient address',
    ];

    private const S1_EVENT = 'encryption.decrypt_failure';
    private const S2_TEXT  = 'Failed to decrypt protected field';

    public function run(array $params)
    {
        $days = max(1, (int) (CLI::getOption('days') ?? 1));
        $send = CLI::getOption('email') !== null;
        $to   = CLI::getOption('to');

        $logDir  = WRITEPATH . 'logs';
        $results = $this->scanLogs($logDir, $days);

        $this->printReport($results, $days);

        $total = $results['s1_total'] + $results['s2_total'];

        if ($send) {
            $this->sendDigest($results, $days, $total, $to);
        }

        return $total > 0 ? EXIT_ERROR : EXIT_SUCCESS;
    }

    private function scanLogs(string $logDir, int $days): array
    {
        $results = [
            's1_total' => 0, 's2_total' => 0,
            'by_day'   => [],   // 'YYYY-MM-DD' => ['s1' => n, 's2' => n, 'first' => ts, 'last' => ts]
            'files'    => [],
        ];

        // Rolling window: now minus N days. File dates are midnight-pinned,
        // so a file is a candidate when its day could still contain in-window
        // lines (file_date + 1 day > cutoff); individual lines are then
        // filtered by their own timestamps inside scanFile.
        $cutoffTs = time() - ($days * 86400);
        $minFile  = $cutoffTs - 86400;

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

    private function printReport(array $results, int $days): void
    {
        CLI::write("Encryption audit — trailing {$days} day(s) (rolling)", 'cyan');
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

    private function sendDigest(array $results, int $days, int $total, ?string $toOverride): void
    {
        $to = $this->resolveRecipient($toOverride);
        if ($to === null) {
            CLI::error('No recipient: pass --to=addr, set security.alertEmail in .env, or a security.alert_email system_settings row.');
            return;
        }

        $subject = '[ekklesiaONLINE] ENCRYPTION ALERT: decrypt failures (' . $total . ')';
        $body    = $this->buildBody($results, $days, $total);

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

    private function buildBody(array $results, int $days, int $total): string
    {
        $lines = [
            'Signal: decryption failures in application logs',
            'Window: trailing ' . $days . ' day(s)',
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
