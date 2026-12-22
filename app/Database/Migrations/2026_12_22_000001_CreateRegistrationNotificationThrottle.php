<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Atomic counters backing the registration-notification flood throttles
 * (diocesan oversight alerts and consultation emails). One stable row per
 * throttle key — overwritten in place each window, so no expired cache
 * files accumulate. Atomicity comes from a single-statement upsert in
 * RegistrationNotificationThrottle; a file-cache read-modify-write cannot
 * serialize concurrent signup waves.
 */
class CreateRegistrationNotificationThrottle extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('registration_notification_throttle')) {
            throw new RuntimeException('registration_notification_throttle already exists; review for a partial install.');
        }

        $this->forge->addField([
            'throttle_key' => ['type' => 'VARCHAR', 'constraint' => 64],
            'bucket'       => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'slot_count'   => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'default' => 0],
            'updated_at'   => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('throttle_key', true);
        $this->forge->createTable('registration_notification_throttle', false,
            $this->db->DBDriver === 'MySQLi' ? ['ENGINE' => 'InnoDB'] : []);
    }

    public function down()
    {
        if ($this->db->tableExists('registration_notification_throttle')
            && $this->db->table('registration_notification_throttle')->countAllResults() > 0) {
            throw new RuntimeException('Cannot discard notification throttle state; restore from backup or forward-fix.');
        }
        $this->forge->dropTable('registration_notification_throttle', true);
    }
}
