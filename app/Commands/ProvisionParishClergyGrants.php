<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ResolvesCliOptions;
use App\Services\ClergyReviewService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Dry-run or backfill provenance-tracked parish-charge office grants
 * (parish.register.edit, parish.sacrament.edit, finance.report.view,
 * budget.view, fund.view) for eligible approved parish clergy offices.
 *
 * Each permission is backfilled in its own atomic batch transaction through
 * ClergyReviewService::backfillOfficePermission(); original office approval
 * provenance is preserved and explicitly revoked grants are never revived.
 */
class ProvisionParishClergyGrants extends BaseCommand
{
    use ResolvesCliOptions;

    private const PERMISSIONS = [
        'parish.register.edit',
        'parish.sacrament.edit',
        'finance.report.view',
        'budget.view',
        'fund.view',
    ];

    protected $group = 'Governance';
    protected $name = 'clergy:provision-parish-clergy-grants';
    protected $description = 'Dry-run or backfill provenance-tracked parish register, sacrament, and finance-oversight office grants for eligible approved parish clergy offices.';
    protected $usage = 'clergy:provision-parish-clergy-grants [--apply] [--actor <user-id>]';
    protected $arguments = [];
    protected $options = [
        '--apply' => 'Apply backfill of missing office grants. Omit to inspect only.',
        '--actor' => 'Optional operator user ID to record as actor in audit_log.',
    ];

    public function run(array $params)
    {
        if (array_key_exists('apply=', $params) || array_key_exists('apply=', CLI::getOptions())) {
            CLI::error('Invalid --apply value; omit --apply for dry-run or pass --apply (true/false).');
            return EXIT_ERROR;
        }

        $apply = $this->parseApplyOption($this->resolveOption($params, 'apply'));
        if ($apply === null) {
            CLI::error('Invalid --apply value; omit --apply for dry-run or pass --apply (true/false).');
            return EXIT_ERROR;
        }

        $actorOption = $this->resolveOption($params, 'actor');
        $actorUserId = null;
        if ($actorOption !== null) {
            if (! is_string($actorOption) || ! ctype_digit(trim($actorOption)) || (int) trim($actorOption) <= 0) {
                CLI::error('Invalid --actor value; expected a positive user ID.');
                return EXIT_ERROR;
            }
            $actorUserId = (int) trim($actorOption);
        }

        $service = new ClergyReviewService();
        $results = [];

        foreach (self::PERMISSIONS as $permission) {
            try {
                $results[$permission] = $service->backfillOfficePermission($permission, $apply, $actorUserId, 'cli_backfill');
            } catch (\InvalidArgumentException $e) {
                CLI::error($permission . ': ' . $e->getMessage());
                return EXIT_ERROR;
            } catch (\Throwable $e) {
                CLI::error($permission . ': backfill failed; review the database log. No partial grants were committed for this permission.');
                return EXIT_ERROR;
            }

            CLI::write(($apply ? 'APPLIED' : 'DRY-RUN') . ' ' . $permission . ': ' . json_encode($results[$permission], JSON_THROW_ON_ERROR));
        }

        if (! $apply) {
            CLI::write('Run with --apply only after inspecting the dry-run and a database backup.');
        }

        return EXIT_SUCCESS;
    }

    private function parseApplyOption(string|bool|null $value): ?bool
    {
        if ($value === null) {
            return false;
        }
        if (is_bool($value)) {
            return $value;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return true;
        }

        return filter_var($trimmed, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    }
}
