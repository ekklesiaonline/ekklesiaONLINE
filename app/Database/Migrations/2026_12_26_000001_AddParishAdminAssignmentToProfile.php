<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddParishAdminAssignmentToProfile extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('profile')) {
            return;
        }

        if (! $this->db->fieldExists('administrative_parish_id', 'profile')) {
            $this->forge->addColumn('profile', [
                'administrative_parish_id' => [
                    'type'       => 'INT',
                    'constraint' => 11,
                    'unsigned'   => true,
                    'null'       => true,
                    'after'      => 'parish_id',
                ],
            ]);
        }

        if (! $this->db->tableExists('auth_groups_users')) {
            return;
        }

        $rows = $this->db->table('profile p')
            ->select('p.user_id, p.parish_id')
            ->join('auth_groups_users agu', 'agu.user_id = p.user_id', 'inner')
            ->where('agu.group', 'parishadmin')
            ->where('p.parish_id >', 0)
            ->where('p.administrative_parish_id IS NULL', null, false)
            ->distinct()
            ->get()
            ->getResultArray();

        foreach ($rows as $row) {
            $this->db->table('profile')
                ->where('user_id', (int) $row['user_id'])
                ->update(['administrative_parish_id' => (int) $row['parish_id']]);
        }
    }

    public function down()
    {
        if ($this->db->tableExists('profile') && $this->db->fieldExists('administrative_parish_id', 'profile')) {
            $this->forge->dropColumn('profile', 'administrative_parish_id');
        }
    }
}
