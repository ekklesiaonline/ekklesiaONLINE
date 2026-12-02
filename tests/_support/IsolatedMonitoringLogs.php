<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\MonitoringService;
use LogicException;
use RuntimeException;

trait IsolatedMonitoringLogs
{
    private string $monitoringLogDirectory = '';

    private function isolatedMonitoringService(): MonitoringService
    {
        $this->ensureIsolatedMonitoringLogDirectory();

        return new MonitoringService($this->monitoringLogDirectory);
    }

    private function ensureIsolatedMonitoringLogDirectory(): void
    {
        if ($this->monitoringLogDirectory !== '') {
            return;
        }

        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ekklesia-monitoring-' . bin2hex(random_bytes(8));

        if (! mkdir($directory, 0777, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create isolated monitoring log directory: ' . $directory);
        }

        $this->monitoringLogDirectory = $directory;
    }

    private function monitoringLogPath(): string
    {
        if ($this->monitoringLogDirectory === '') {
            throw new LogicException('The isolated monitoring log directory has not been initialized.');
        }

        return $this->monitoringLogDirectory . DIRECTORY_SEPARATOR . 'monitoring-' . date('Y-m-d') . '.log';
    }

    private function cleanupMonitoringLog(): void
    {
        if ($this->monitoringLogDirectory === '') {
            return;
        }

        $files = glob($this->monitoringLogDirectory . DIRECTORY_SEPARATOR . 'monitoring-*.log') ?: [];
        foreach ($files as $file) {
            if (is_file($file) && ! unlink($file)) {
                throw new RuntimeException('Unable to remove isolated monitoring log: ' . $file);
            }
        }

        $entries = scandir($this->monitoringLogDirectory);
        if (is_array($entries) && array_diff($entries, ['.', '..']) === [] && ! rmdir($this->monitoringLogDirectory)) {
            throw new RuntimeException('Unable to remove isolated monitoring log directory: ' . $this->monitoringLogDirectory);
        }

        $this->monitoringLogDirectory = '';
    }

    private function readMonitoringLog(): string
    {
        $path = $this->monitoringLogPath();
        $this->assertFileExists($path);

        $contents = file_get_contents($path);
        $this->assertNotFalse($contents);

        return (string) $contents;
    }
}
