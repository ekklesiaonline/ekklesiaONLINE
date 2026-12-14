<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Adds diocesan-office intake, signification tracking, delivery tracking,
 * nullable user_id for non-portal clerics, and backfills `clergy.transfer.process`
 * for installed Diocesan Bishops.
 */
class AddDiocesanIntakeAndDeliveryToClergyTransfer extends Migration
{
    private const ADDED_COLUMNS = [
        'initiated_by_user_id',
        'initiation_channel',
        'signified_on',
        'signification_method',
        'prepared_by_user_id',
        'delivered_to_cleric_at',
        'delivered_by_user_id',
        'delivery_method',
        'delivery_reference',
    ];

    public function up()
    {
        foreach (['clergy_transfer', 'leadership_position'] as $required) {
            if (! $this->db->tableExists($required)) {
                throw new RuntimeException("Missing canonical table: {$required}");
            }
        }

        if ($this->db->DBDriver === 'MySQLi') {
            $this->db->query('ALTER TABLE clergy_transfer MODIFY COLUMN user_id INT(11) UNSIGNED NULL');
        }

        $columns = [
            'initiated_by_user_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => true,
            ],
            'initiation_channel' => [
                'type'       => 'VARCHAR',
                'constraint' => 24,
                'default'    => 'cleric_portal',
                'null'       => false,
            ],
            'signified_on' => [
                'type' => 'DATE',
                'null' => true,
            ],
            'signification_method' => [
                'type'       => 'VARCHAR',
                'constraint' => 24,
                'null'       => true,
            ],
            'prepared_by_user_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => true,
            ],
            'delivered_to_cleric_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'delivered_by_user_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => true,
            ],
            'delivery_method' => [
                'type'       => 'VARCHAR',
                'constraint' => 24,
                'null'       => true,
            ],
            'delivery_reference' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
        ];

        $toAdd = [];
        foreach ($columns as $name => $spec) {
            if (! $this->db->fieldExists($name, 'clergy_transfer')) {
                $toAdd[$name] = $spec;
            }
        }

        if ($toAdd !== []) {
            $this->forge->addColumn('clergy_transfer', $toAdd);
            $this->db->resetDataCache();
        }

        // Backfill clergy.transfer.process for active, approved, unrevoked Diocesan Bishops.
        $ordinaries = $this->db->table('leadership_position')
            ->select('id, user_id, diocese_id, approved_by_user_id')
            ->where('scope_type', 'diocese')
            ->where('role_code', 'diocesan_bishop')
            ->where('active', 1)
            ->where('approved_at IS NOT NULL', null, false)
            ->where('approved_by_user_id >', 0)
            ->where('revoked_at IS NULL', null, false)
            ->where('diocese_id >', 0)
            ->where('user_id >', 0)
            ->get()
            ->getResultArray();

        $now        = date('Y-m-d H:i:s');
        $hasGrants  = $this->db->tableExists('clergy_access_grant');
        $hasPerms   = $this->db->tableExists('auth_permissions_users');
        $hasManaged = $this->db->tableExists('permission_role_sync_managed');

        foreach ($ordinaries as $ord) {
            $posId     = (int) $ord['id'];
            $userId    = (int) $ord['user_id'];
            $dioceseId = (int) $ord['diocese_id'];
            $grantedBy = (int) ($ord['approved_by_user_id'] ?? 0);

            if ($hasGrants) {
                $existingGrant = $this->db->table('clergy_access_grant')
                    ->where('user_id', $userId)
                    ->where('permission', 'clergy.transfer.process')
                    ->where('scope_type', 'diocese')
                    ->where('scope_id', $dioceseId)
                    ->where('source_position_id', $posId)
                    ->where('grant_type', 'office')
                    ->where('revoked_at IS NULL', null, false)
                    ->countAllResults();

                if ($existingGrant === 0) {
                    $this->db->table('clergy_access_grant')->insert([
                        'user_id'            => $userId,
                        'permission'         => 'clergy.transfer.process',
                        'scope_type'         => 'diocese',
                        'scope_id'           => $dioceseId,
                        'source_position_id' => $posId,
                        'grant_type'         => 'office',
                        'granted_by_user_id' => $grantedBy > 0 ? $grantedBy : null,
                        'starts_at'          => $now,
                        'created_at'         => $now,
                    ]);
                }
            }

            if ($hasPerms) {
                $existingPerm = $this->db->table('auth_permissions_users')
                    ->select('id')
                    ->where('user_id', $userId)
                    ->where('permission', 'clergy.transfer.process')
                    ->get()
                    ->getRowArray();

                if ($existingPerm === null) {
                    $this->db->table('auth_permissions_users')->insert([
                        'user_id'    => $userId,
                        'permission' => 'clergy.transfer.process',
                        'created_at' => $now,
                    ]);
                    $permUserId = (int) $this->db->insertID();
                } else {
                    $permUserId = (int) $existingPerm['id'];
                }

                if ($hasManaged && $permUserId > 0) {
                    $existingManaged = $this->db->table('permission_role_sync_managed')
                        ->where('source_type', 'office')
                        ->where('source_key', (string) $posId)
                        ->where('permission_user_id', $permUserId)
                        ->where('user_id', $userId)
                        ->where('permission', 'clergy.transfer.process')
                        ->countAllResults();

                    if ($existingManaged === 0 && ($existingPerm === null || $this->db->table('permission_role_sync_managed')
                        ->where('user_id', $userId)
                        ->where('permission', 'clergy.transfer.process')
                        ->where('permission_user_id', $permUserId)
                        ->countAllResults() > 0)) {
                        $this->db->table('permission_role_sync_managed')->insert([
                            'user_id'            => $userId,
                            'permission'         => 'clergy.transfer.process',
                            'permission_user_id' => $permUserId,
                            'source_type'        => 'office',
                            'source_key'         => (string) $posId,
                            'created_at'         => $now,
                        ]);
                    }
                }
            }
        }
    }

    public function down()
    {
        if ($this->db->tableExists('clergy_transfer')) {
            $present = array_values(array_filter(
                self::ADDED_COLUMNS,
                fn (string $column): bool => $this->db->fieldExists($column, 'clergy_transfer')
            ));
            $hasPopulatedHistory = false;
            if ($present !== []) {
                $history = $this->db->table('clergy_transfer')->groupStart();
                foreach ($present as $column) {
                    if ($column === 'initiation_channel') {
                        $history->orWhere('initiation_channel !=', 'cleric_portal');
                    } else {
                        $history->orWhere($column . ' IS NOT NULL', null, false);
                    }
                }
                $hasPopulatedHistory = $history->groupEnd()->countAllResults() > 0;
            }

            if ($hasPopulatedHistory) {
                throw new RuntimeException('Cannot discard populated diocesan intake/delivery clergy_transfer history; restore from backup or forward-fix.');
            }

            if ($this->db->DBDriver === 'MySQLi') {
                if ($this->db->table('clergy_transfer')->where('user_id', null)->countAllResults() > 0) {
                    throw new RuntimeException('Cannot restore clergy_transfer.user_id NOT NULL while transfers without portal users exist; restore from backup or forward-fix.');
                }

                $this->db->query('ALTER TABLE clergy_transfer MODIFY COLUMN user_id INT(11) UNSIGNED NOT NULL');
            }

            foreach ($present as $column) {
                $this->forge->dropColumn('clergy_transfer', $column);
            }
            $this->db->resetDataCache();
        }
    }
}
