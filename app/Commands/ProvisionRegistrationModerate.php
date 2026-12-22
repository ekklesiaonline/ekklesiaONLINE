<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ResolvesCliOptions;
use App\Services\ClergyReviewService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class ProvisionRegistrationModerate extends BaseCommand
{
    use ResolvesCliOptions;

    protected $group = 'Governance';
    protected $name = 'clergy:provision-registration-moderate';
    protected $description = 'Dry-run or backfill provenance-tracked registration.moderate grants for eligible approved parish clergy offices.';
    protected $usage = 'clergy:provision-registration-moderate [--apply] [--actor <user-id>]';
    protected $arguments = [];
    protected $options = [
        '--apply' => 'Apply backfill of missing registration.moderate office grants. Omit to inspect only.',
        '--actor' => 'Optional operator user ID to record as actor in audit_log.',
    ];

    public function run(array $params)
    {
        $apply = $this->resolveOption($params, 'apply') !== null;
        $actorOption = $this->resolveOption($params, 'actor');
        $actorUserId = null;
        if ($actorOption !== null) {
            if (! is_string($actorOption) || ! ctype_digit(trim($actorOption)) || (int) trim($actorOption) <= 0) {
                CLI::error('Invalid --actor value; expected a positive user ID.');
                return EXIT_ERROR;
            }
            $actorUserId = (int) trim($actorOption);
        }

        try {
            $result = (new ClergyReviewService())->backfillRegistrationModerate($apply, $actorUserId, 'cli_backfill');
        } catch (\InvalidArgumentException $e) {
            CLI::error($e->getMessage());
            return EXIT_ERROR;
        } catch (\Throwable $e) {
            CLI::error('Backfill failed; review the database log. No partial grants were committed.');
            return EXIT_ERROR;
        }

        CLI::write(($apply ? 'APPLIED' : 'DRY-RUN') . ': ' . json_encode($result, JSON_THROW_ON_ERROR));
        if (! $apply) {
            CLI::write('Run with --apply only after inspecting the dry-run and a database backup.');
        }

        return EXIT_SUCCESS;
    }
}
