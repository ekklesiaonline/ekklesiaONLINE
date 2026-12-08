<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\ClergyTransferService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Daily sweep for unpresented Letters Dimissory past their 6-month canonical
 * validity deadline (Canons III.9.4.c / III.7.6.b.3).
 *
 * Letters that have already been presented (`received_on IS NOT NULL`) are
 * never voided by this sweep.
 */
class ExpireClergyTransfers extends BaseCommand
{
    protected $group       = 'Governance';
    protected $name        = 'clergy:expire-transfers';
    protected $description = 'Dry-run or void unpresented Letters Dimissory past their six-month validity window.';
    protected $usage       = 'clergy:expire-transfers [--apply]';
    protected $arguments   = [];
    protected $options     = [
        '--apply' => 'Mark overdue unpresented Letters Dimissory as void and dispatch canonical notices.',
    ];

    public function run(array $params)
    {
        $apply = CLI::getOption('apply') !== null;
        $today = date('Y-m-d');

        try {
            $db = db_connect();
            if (! $db->tableExists('clergy_transfer')) {
                CLI::write('clergy_transfer table not installed; nothing to do.');
                return;
            }

            if (! $apply) {
                $count = $db->table('clergy_transfer')
                    ->where('status_code', 'issued')
                    ->where('received_on IS NULL', null, false)
                    ->where('valid_until IS NOT NULL', null, false)
                    ->where('valid_until <', $today)
                    ->countAllResults();

                CLI::write('DRY-RUN: ' . json_encode(['as_of' => $today, 'eligible_to_void' => $count], JSON_THROW_ON_ERROR));
                CLI::write('Run with --apply to void overdue unpresented Letters Dimissory.');
                return;
            }

            $voided = (new ClergyTransferService($db))->expireVoidLetters($today);
            CLI::write('APPLIED: ' . json_encode(['as_of' => $today, 'voided' => $voided], JSON_THROW_ON_ERROR));
        } catch (\Throwable $e) {
            CLI::error('Transfer expiry sweep failed: ' . $e->getMessage());
        }
    }
}
