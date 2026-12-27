<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddParishAdminAssignmentIndex extends Migration
{
    private const INDEX_NAME = 'idx_profile_administrative_parish_id';

    public function up()
    {
        if (! $this->db->tableExists('profile') || ! $this->db->fieldExists('administrative_parish_id', 'profile')) {
            return;
        }

        if (isset($this->db->getIndexData('profile')[self::INDEX_NAME])) {
            return;
        }

        $this->forge->addKey('administrative_parish_id', false, false, self::INDEX_NAME);
        $this->forge->processIndexes('profile');
    }

    public function down()
    {
        if (! $this->db->tableExists('profile')) {
            return;
        }

        if (isset($this->db->getIndexData('profile')[self::INDEX_NAME])) {
            $this->forge->dropKey('profile', self::INDEX_NAME, false);
        }
    }
}
