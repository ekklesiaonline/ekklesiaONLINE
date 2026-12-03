<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Two-person diocesan record review required before a diocese's first
 * ordinary is installed (ORDINARY_AUTHORIZATION.md controlled rollout).
 * A row only records workflow state — installOrdinary() is gated on an
 * approved review and links the resulting position_id.
 */
class CreateDiocesanOrdinaryReview extends Migration
{
    public function up()
    {
        foreach (['diocese', 'users', 'leadership_position'] as $required) {
            if (! $this->db->tableExists($required)) {
                throw new RuntimeException("Missing canonical table: {$required}");
            }
        }
        if ($this->db->tableExists('diocesan_ordinary_review')) {
            throw new RuntimeException('diocesan_ordinary_review already exists; review for a partial install.');
        }

        $this->forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'diocese_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'candidate_user_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'office_started_on' => ['type' => 'DATE'],
            'ordained_on' => ['type' => 'DATE', 'null' => true],
            'documents_reference' => ['type' => 'VARCHAR', 'constraint' => 255],
            'reviewer_one_name' => ['type' => 'VARCHAR', 'constraint' => 191],
            'reviewer_two_name' => ['type' => 'VARCHAR', 'constraint' => 191],
            'reviewer_one_items' => ['type' => 'TEXT', 'null' => true],
            'reviewer_two_items' => ['type' => 'TEXT', 'null' => true],
            'reviewer_one_confirmed_at' => ['type' => 'DATETIME', 'null' => true],
            'reviewer_two_confirmed_at' => ['type' => 'DATETIME', 'null' => true],
            'review_notes' => ['type' => 'TEXT', 'null' => true],
            'status' => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'pending'],
            'created_by_user_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'position_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'approved_at' => ['type' => 'DATETIME', 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['diocese_id', 'status']);
        $this->forge->addKey(['candidate_user_id']);
        $this->forge->addForeignKey('diocese_id', 'diocese', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('candidate_user_id', 'users', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('created_by_user_id', 'users', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('position_id', 'leadership_position', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('diocesan_ordinary_review', false,
            $this->db->DBDriver === 'MySQLi' ? ['ENGINE' => 'InnoDB'] : []);
    }

    public function down()
    {
        if ($this->db->tableExists('diocesan_ordinary_review')
            && $this->db->table('diocesan_ordinary_review')->countAllResults() > 0) {
            throw new RuntimeException('Cannot discard ordinary install reviews; restore from backup or forward-fix.');
        }
        $this->forge->dropTable('diocesan_ordinary_review', true);
    }
}
