<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Completion provenance for legacy verified ordinations whose date was
 * missing. These columns are intentionally separate from the original
 * verification evidence/verifier so completing a date never rewrites the
 * evidentiary basis or authorship of the original verification.
 */
class AddOrdinationDateCompletion extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('clergy_ordination')) {
            throw new RuntimeException('Missing canonical table: clergy_ordination');
        }

        $fields = [];
        if (! $this->db->fieldExists('date_completion_evidence_reference', 'clergy_ordination')) {
            $fields['date_completion_evidence_reference'] = [
                'type' => 'VARCHAR', 'constraint' => 255, 'null' => true,
                'after' => 'evidence_reference',
            ];
        }
        if (! $this->db->fieldExists('date_completed_by_user_id', 'clergy_ordination')) {
            $fields['date_completed_by_user_id'] = [
                'type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true,
                'after' => 'verified_by_user_id',
            ];
        }
        if (! $this->db->fieldExists('date_completed_at', 'clergy_ordination')) {
            $fields['date_completed_at'] = [
                'type' => 'DATETIME', 'null' => true,
                'after' => 'verified_at',
            ];
        }

        if ($fields !== []) {
            $this->forge->addColumn('clergy_ordination', $fields);
        }
    }

    public function down()
    {
        // Forward-only: dropping completion provenance would discard part of
        // the canonical audit record and cannot be reconstructed safely.
    }
}
