<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Adds dedicated `withdrawal_evidence_reference` column to `clergy_transfer`
 * so office-recorded withdrawals preserve documentary proof without overwriting
 * request or issued-letter evidence references.
 */
class AddWithdrawalEvidenceToClergyTransfer extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('clergy_transfer')) {
            throw new RuntimeException('Missing canonical table: clergy_transfer');
        }

        if (! $this->db->fieldExists('withdrawal_evidence_reference', 'clergy_transfer')) {
            $this->forge->addColumn('clergy_transfer', [
                'withdrawal_evidence_reference' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 255,
                    'null'       => true,
                ],
            ]);
        }
    }

    public function down()
    {
        if ($this->db->tableExists('clergy_transfer') && $this->db->fieldExists('withdrawal_evidence_reference', 'clergy_transfer')) {
            $hasData = $this->db->table('clergy_transfer')
                ->where('withdrawal_evidence_reference IS NOT NULL', null, false)
                ->countAllResults() > 0;
            if ($hasData) {
                throw new RuntimeException('Cannot discard populated clergy_transfer.withdrawal_evidence_reference data; restore from backup or forward-fix.');
            }

            $this->forge->dropColumn('clergy_transfer', 'withdrawal_evidence_reference');
        }
    }
}
