<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Split shared committee_size_snapshot into per-act snapshot columns so
 * dual-vacant-see transfers preserve the sending diocese's issuance snapshot
 * independently from the receiving diocese's acceptance snapshot.
 */
class AddPerActCommitteeSnapshotsToClergyTransfer extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('clergy_transfer')) {
            throw new RuntimeException('Missing canonical table: clergy_transfer');
        }

        $columnsToAdd = [];
        foreach (['issued_committee_size_snapshot', 'accepted_committee_size_snapshot'] as $col) {
            if (! $this->db->fieldExists($col, 'clergy_transfer')) {
                $columnsToAdd[$col] = ['type' => 'INT', 'constraint' => 11, 'null' => true];
            }
        }

        if ($columnsToAdd !== []) {
            $this->forge->addColumn('clergy_transfer', $columnsToAdd);
        }

        $transferTable = $this->db->prefixTable('clergy_transfer');
        $attestationTable = $this->db->prefixTable('clergy_transfer_attestation');

        // Backfill existing rows safely without disturbing legacy committee_size_snapshot.
        $this->db->query(
            "UPDATE {$transferTable}
             SET issued_committee_size_snapshot = committee_size_snapshot
             WHERE issued_committee_size_snapshot IS NULL
               AND committee_size_snapshot IS NOT NULL
               AND (issued_authority_type = 'standing_committee' OR status_code = 'requested')"
        );

        if ($this->db->tableExists('clergy_transfer_attestation')) {
            $this->db->query(
                "UPDATE {$transferTable}
                 SET accepted_committee_size_snapshot = committee_size_snapshot
                 WHERE accepted_committee_size_snapshot IS NULL
                   AND committee_size_snapshot IS NOT NULL
                   AND (
                       accepted_authority_type = 'standing_committee'
                       OR (
                           status_code IN ('issued', 'on_hold')
                           AND EXISTS (
                               SELECT 1 FROM {$attestationTable} cta
                               WHERE cta.transfer_id = {$transferTable}.id AND cta.action = 'accept'
                           )
                       )
                   )"
            );
        } else {
            $this->db->query(
                "UPDATE {$transferTable}
                 SET accepted_committee_size_snapshot = committee_size_snapshot
                 WHERE accepted_committee_size_snapshot IS NULL
                   AND committee_size_snapshot IS NOT NULL
                   AND accepted_authority_type = 'standing_committee'"
            );
        }
    }

    public function down()
    {
        if (! $this->db->tableExists('clergy_transfer')) {
            return;
        }

        foreach (['issued_committee_size_snapshot', 'accepted_committee_size_snapshot'] as $col) {
            if ($this->db->fieldExists($col, 'clergy_transfer')
                && $this->db->table('clergy_transfer')->where($col . ' IS NOT NULL', null, false)->countAllResults() > 0) {
                throw new RuntimeException("Cannot discard clergy_transfer.{$col} data; restore from backup or forward-fix.");
            }
        }

        foreach (['issued_committee_size_snapshot', 'accepted_committee_size_snapshot'] as $col) {
            if ($this->db->fieldExists($col, 'clergy_transfer')) {
                $this->forge->dropColumn('clergy_transfer', $col);
            }
        }
    }
}
