<?php

namespace App\Commands;

use App\Commands\Concerns\ResolvesCliOptions;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class SystemMaintenance extends BaseCommand
{
    use ResolvesCliOptions;

    protected $group = 'System';

    protected $name = 'system:maintenance';

    protected $description = 'Show or change application maintenance mode.';

    protected $usage = 'system:maintenance [status|on|off] [--message="..."]';

    protected $arguments = [
        'mode' => 'Optional mode: status (default), on, or off.',
    ];

    protected $options = [
        '--message' => 'Replacement maintenance message; valid only with the "on" mode. Maximum 1000 characters.',
    ];

    public function run(array $params)
    {
        $mode = strtolower(trim((string) ($params[0] ?? 'status')));
        if (! in_array($mode, ['status', 'on', 'off'], true)) {
            CLI::error('Invalid mode. Use: system:maintenance [status|on|off]');
            return EXIT_ERROR;
        }

        $messageOption = $this->resolveOption($params, 'message');
        if ($messageOption !== null && $mode !== 'on') {
            CLI::error('--message may only be used with: system:maintenance on');
            return EXIT_ERROR;
        }

        if ($messageOption !== null && ! is_string($messageOption)) {
            CLI::error('--message requires a value.');
            return EXIT_ERROR;
        }

        $message = is_string($messageOption) ? trim($messageOption) : null;
        $messageProvided = $message !== null;
        if ($messageProvided && mb_strlen($message) > 1000) {
            CLI::error('Maintenance message must not exceed 1000 characters.');
            return EXIT_ERROR;
        }

        $settings = service('systemSettings');

        if ($mode === 'status') {
            $this->writeStatus();
            return EXIT_SUCCESS;
        }

        $enabled = $mode === 'on';
        $wasEnabled = $settings->isMaintenanceMode();
        $db = db_connect();

        try {
            if (! $db->transBegin()) {
                throw new \RuntimeException('Unable to start maintenance settings transaction');
            }

            if ($messageProvided && ! $settings->set(
                'maintenance.message',
                $message,
                'text',
                'system',
                'Message shown during maintenance mode.'
            )) {
                throw new \RuntimeException('Unable to update maintenance.message');
            }

            if (! $settings->set(
                'maintenance.enabled',
                $enabled,
                'boolean',
                'system',
                'Enable maintenance mode (blocks non-system-admins).'
            )) {
                throw new \RuntimeException('Unable to update maintenance.enabled');
            }

            if (! $db->transCommit()) {
                throw new \RuntimeException('Maintenance settings transaction failed');
            }
        } catch (\Throwable $e) {
            try {
                $db->transRollback();
            } catch (\Throwable) {
                // The original failure is the actionable one.
            }

            service('monitoring')->exception('system.maintenance.update_failed', $e, [
                'mode' => $mode,
            ]);
            CLI::error('Maintenance mode update failed. Check application logs for details.');

            return EXIT_ERROR;
        }

        service('audit')->log('system.maintenance.updated', [
            'entity_type' => 'system_settings',
            'old_values' => [
                'maintenance.enabled' => $wasEnabled,
            ],
            'new_values' => [
                'maintenance.enabled' => $enabled,
            ],
            'meta' => [
                'source' => 'spark',
                'message_updated' => $messageProvided,
                'message_length' => $messageProvided ? mb_strlen($message) : null,
            ],
        ]);

        CLI::write($enabled ? 'Application maintenance mode enabled.' : 'Application maintenance mode disabled.', 'green');
        $this->writeStatus();

        return EXIT_SUCCESS;
    }

    private function writeStatus(): void
    {
        $settings = service('systemSettings');
        CLI::write('Maintenance mode: ' . ($settings->isMaintenanceMode() ? 'enabled' : 'disabled'));
        CLI::write('Message: ' . $settings->getMaintenanceMessage());
    }
}
