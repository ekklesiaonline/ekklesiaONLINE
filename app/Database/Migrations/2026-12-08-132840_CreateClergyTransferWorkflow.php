<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Inter-diocese clergy transfer (Letters Dimissory, Canons III.9.4 / III.7.6.b).
 *
 * Additive only: two workflow tables plus two columns on leadership_position
 * so Standing Committee seats reuse the existing office table rather than a
 * parallel roster. Nothing is seeded, backfilled, or granted.
 */
class CreateClergyTransferWorkflow extends Migration
{
    private const OPEN_STATUSES = "'requested','issued','on_hold'";

    public function up()
    {
        foreach (['person', 'users', 'diocese', 'parish', 'leadership_position'] as $required) {
            if (! $this->db->tableExists($required)) {
                throw new RuntimeException("Missing canonical table: {$required}");
            }
        }
        foreach (['clergy_transfer', 'clergy_transfer_attestation'] as $target) {
            if ($this->db->tableExists($target)) {
                throw new RuntimeException("{$target} already exists; review for a partial install.");
            }
        }
        foreach (['member_class', 'election_evidence_reference'] as $column) {
            if ($this->db->fieldExists($column, 'leadership_position')) {
                throw new RuntimeException("leadership_position.{$column} already exists; review for a partial install.");
            }
        }

        $engine = $this->db->DBDriver === 'MySQLi' ? ['ENGINE' => 'InnoDB'] : [];
        $uint   = ['type' => 'INT', 'constraint' => 11, 'unsigned' => true];

        // Standing Committee seats live in leadership_position (scope=diocese,
        // role_code standing_committee_member|president|secretary).
        $this->forge->addColumn('leadership_position', [
            'member_class' => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true],
            'election_evidence_reference' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
        ]);

        $this->forge->addField([
            'id' => $uint + ['auto_increment' => true],
            'person_id' => $uint,
            'user_id' => $uint,
            'order_code' => ['type' => 'VARCHAR', 'constraint' => 16],
            'from_diocese_id' => $uint,
            'to_diocese_id' => $uint,
            'to_parish_id' => $uint + ['null' => true],
            'called_to_cure' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'status_code' => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'requested'],
            'request_evidence_reference' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'intent_acknowledged_by_user_id' => $uint + ['null' => true],
            'intent_acknowledged_at' => ['type' => 'DATETIME', 'null' => true],
            'letters_evidence_reference' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'pension_statement_reference' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'good_standing_certified_at' => ['type' => 'DATETIME', 'null' => true],
            'issued_on' => ['type' => 'DATE', 'null' => true],
            'valid_until' => ['type' => 'DATE', 'null' => true],
            'issued_authority_type' => ['type' => 'VARCHAR', 'constraint' => 24, 'null' => true],
            'issued_by_user_id' => $uint + ['null' => true],
            'issued_attestation_count' => ['type' => 'INT', 'constraint' => 11, 'null' => true],
            'received_on' => ['type' => 'DATE', 'null' => true],
            'accept_by' => ['type' => 'DATE', 'null' => true],
            'acceptance_evidence_reference' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'accepted_on' => ['type' => 'DATE', 'null' => true],
            'accepted_authority_type' => ['type' => 'VARCHAR', 'constraint' => 24, 'null' => true],
            'accepted_by_user_id' => $uint + ['null' => true],
            'accepted_attestation_count' => ['type' => 'INT', 'constraint' => 11, 'null' => true],
            'certificate_issued_on' => ['type' => 'DATE', 'null' => true],
            'prior_refusal_cleared' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'committee_size_snapshot' => ['type' => 'INT', 'constraint' => 11, 'null' => true],
            'decided_by_user_id' => $uint + ['null' => true],
            'decided_at' => ['type' => 'DATETIME', 'null' => true],
            'decision_reason_code' => ['type' => 'VARCHAR', 'constraint' => 32, 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['person_id', 'status_code']);
        $this->forge->addKey(['from_diocese_id', 'status_code']);
        $this->forge->addKey(['to_diocese_id', 'status_code']);
        $this->forge->addForeignKey('person_id', 'person', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('from_diocese_id', 'diocese', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('to_diocese_id', 'diocese', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('to_parish_id', 'parish', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('clergy_transfer', false, $engine);

        // At most one open transfer per person: MySQL 8 generated column +
        // UNIQUE (NULL for terminal rows, so history is unrestricted).
        if ($this->db->DBDriver === 'MySQLi') {
            $this->db->query('ALTER TABLE clergy_transfer ADD COLUMN open_person_id INT UNSIGNED '
                . 'GENERATED ALWAYS AS (IF(status_code IN (' . self::OPEN_STATUSES . '), person_id, NULL)) STORED');
            $this->db->query('ALTER TABLE clergy_transfer ADD UNIQUE KEY uq_clergy_transfer_open_person (open_person_id)');
        }

        $this->forge->addField([
            'id' => $uint + ['auto_increment' => true],
            'transfer_id' => $uint,
            'action' => ['type' => 'VARCHAR', 'constraint' => 8],
            'member_id' => $uint,
            'meeting_date' => ['type' => 'DATE'],
            'minutes_reference' => ['type' => 'VARCHAR', 'constraint' => 255],
            'evidence_reference' => ['type' => 'VARCHAR', 'constraint' => 255],
            'attested_at' => ['type' => 'DATETIME'],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['transfer_id', 'action', 'member_id'], 'uq_transfer_attestation');
        $this->forge->addForeignKey('transfer_id', 'clergy_transfer', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('member_id', 'leadership_position', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('clergy_transfer_attestation', false, $engine);
    }

    public function down()
    {
        foreach (['clergy_transfer_attestation', 'clergy_transfer'] as $table) {
            if ($this->db->tableExists($table) && $this->db->table($table)->countAllResults() > 0) {
                throw new RuntimeException("Cannot discard {$table} rows; restore from backup or forward-fix.");
            }
        }
        if ($this->db->fieldExists('election_evidence_reference', 'leadership_position')
            && $this->db->table('leadership_position')->where('election_evidence_reference IS NOT NULL', null, false)->countAllResults() > 0) {
            throw new RuntimeException('Cannot discard committee election evidence; restore from backup or forward-fix.');
        }

        $this->forge->dropTable('clergy_transfer_attestation', true);
        $this->forge->dropTable('clergy_transfer', true);
        foreach (['member_class', 'election_evidence_reference'] as $column) {
            if ($this->db->fieldExists($column, 'leadership_position')) {
                $this->forge->dropColumn('leadership_position', $column);
            }
        }
    }
}
