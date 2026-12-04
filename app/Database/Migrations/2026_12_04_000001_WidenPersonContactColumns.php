<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class WidenPersonContactColumns extends Migration
{
    public function up()
    {
        // enc:v1: ciphertexts (~120-460 chars depending on plaintext length)
        // exceed the legacy plaintext-sized VARCHAR columns and are silently
        // truncated on write, producing undecryptable values. Widen to
        // VARCHAR(512): covers the worst-case ciphertext (RFC-max email)
        // while staying index-compatible under utf8mb4 (2048 bytes < 3072).
        $changes = [];

        if ($this->db->fieldExists('phone', 'person')) {
            $changes['phone'] = [
                'type'       => 'VARCHAR',
                'constraint' => 512,
                'null'       => true,
            ];
        }

        if ($this->db->fieldExists('email', 'person')) {
            $changes['email'] = [
                'type'       => 'VARCHAR',
                'constraint' => 512,
                'null'       => true,
            ];
        }

        if ($changes !== []) {
            $this->forge->modifyColumn('person', $changes);
        }
    }

    public function down()
    {
        $changes = [];

        if ($this->db->fieldExists('phone', 'person')) {
            $changes['phone'] = [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
            ];
        }

        if ($this->db->fieldExists('email', 'person')) {
            $changes['email'] = [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ];
        }

        if ($changes !== []) {
            $this->forge->modifyColumn('person', $changes);
        }
    }
}
