<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\ClergyReviewService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class ProvisionRegistrationModerate extends BaseCommand
{
    protected $group = 'Governance';
    protected $name = 'clergy:provision-registration-moderate';
    protected $description = 'Dry-run or backfill provenance-tracked registration.moderate grants for eligible approved parish clergy offices.';
    protected $usage = 'clergy:provision-registration-moderate [--apply]';
    protected $arguments = [];
    protected $options = [
        '--apply' => 'Apply backfill of missing registration.moderate office grants. Omit to inspect only.',
    ];

    public function run(array $params)
    {
        $apply = CLI::getOption('apply') !== null;

        try {
            $result = (new ClergyReviewService())->backfillRegistrationModerate($apply);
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
