<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Adds explicit Canon III.9.4.e certificate issuer provenance, per-attestation
 * committee snapshot tracking for negative/resume acts, and backfills
 * `clergy.transfer.sign` for installed Diocesan Bishops.
 */
class AddClergyTransferGovernanceCapabilities extends Migration
{
    public function up()
    {
        foreach (['clergy_transfer', 'clergy_transfer_attestation', 'leadership_position'] as $required) {
            if (! $this->db->tableExists($required)) {
                throw new RuntimeException("Missing canonical table: {$required}");
            }
        }

        if (! $this->db->fieldExists('certificate_issued_by_user_id', 'clergy_transfer')) {
            $this->forge->addColumn('clergy_transfer', [
                'certificate_issued_by_user_id' => [
                    'type'       => 'INT',
                    'constraint' => 11,
                    'unsigned'   => true,
                    'null'       => true,
                ],
            ]);
        }

        if (! $this->db->fieldExists('committee_size_snapshot', 'clergy_transfer_attestation')) {
            $this->forge->addColumn('clergy_transfer_attestation', [
                'committee_size_snapshot' => [
                    'type'       => 'INT',
                    'constraint' => 11,
                    'null'       => true,
                ],
            ]);
        }

        // Backfill clergy.transfer.sign for active, approved, unrevoked Diocesan Bishops.
        $ordinaries = $this->db->table('leadership_position')
            ->select('id, user_id, diocese_id, approved_by_user_id')
            ->where('scope_type', 'diocese')
            ->where('role_code', 'diocesan_bishop')
            ->where('active', 1)
            ->where('approved_at IS NOT NULL', null, false)
            ->where('revoked_at IS NULL', null, false)
            ->where('diocese_id >', 0)
            ->where('user_id >', 0)
            ->get()
            ->getResultArray();

        $now = date('Y-m-d H:i:s');
        $hasGrants = $this->db->tableExists('clergy_access_grant');
        $hasPerms = $this->db->tableExists('auth_permissions_users');
        $hasManaged = $this->db->tableExists('permission_role_sync_managed');

        foreach ($ordinaries as $ord) {
            $posId = (int) $ord['id'];
            $userId = (int) $ord['user_id'];
            $dioceseId = (int) $ord['diocese_id'];
            $grantedBy = (int) ($ord['approved_by_user_id'] ?? 0);

            if ($hasGrants) {
                $existingGrant = $this->db->table('clergy_access_grant')
                    ->where('user_id', $userId)
                    ->where('permission', 'clergy.transfer.sign')
                    ->where('scope_type', 'diocese')
                    ->where('scope_id', $dioceseId)
                    ->where('source_position_id', $posId)
                    ->where('grant_type', 'office')
                    ->where('revoked_at IS NULL', null, false)
                    ->countAllResults();

                if ($existingGrant === 0) {
                    $this->db->table('clergy_access_grant')->insert([
                        'user_id'            => $userId,
                        'permission'         => 'clergy.transfer.sign',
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
                    ->where('permission', 'clergy.transfer.sign')
                    ->get()
                    ->getRowArray();

                if ($existingPerm === null) {
                    $this->db->table('auth_permissions_users')->insert([
                        'user_id'    => $userId,
                        'permission' => 'clergy.transfer.sign',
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
                        ->where('permission', 'clergy.transfer.sign')
                        ->countAllResults();

                    if ($existingManaged === 0 && ($existingPerm === null || $this->db->table('permission_role_sync_managed')
                        ->where('user_id', $userId)
                        ->where('permission', 'clergy.transfer.sign')
                        ->where('permission_user_id', $permUserId)
                        ->countAllResults() > 0)) {
                        $this->db->table('permission_role_sync_managed')->insert([
                            'user_id'            => $userId,
                            'permission'         => 'clergy.transfer.sign',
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
        if ($this->db->tableExists('clergy_transfer')
            && $this->db->fieldExists('certificate_issued_by_user_id', 'clergy_transfer')
            && $this->db->table('clergy_transfer')->where('certificate_issued_by_user_id IS NOT NULL', null, false)->countAllResults() > 0) {
            throw new RuntimeException('Cannot discard clergy_transfer.certificate_issued_by_user_id data; restore from backup or forward-fix.');
        }
        if ($this->db->tableExists('clergy_transfer_attestation')
            && $this->db->fieldExists('committee_size_snapshot', 'clergy_transfer_attestation')
            && $this->db->table('clergy_transfer_attestation')->where('committee_size_snapshot IS NOT NULL', null, false)->countAllResults() > 0) {
            throw new RuntimeException('Cannot discard clergy_transfer_attestation.committee_size_snapshot data; restore from backup or forward-fix.');
        }

        if ($this->db->tableExists('clergy_transfer') && $this->db->fieldExists('certificate_issued_by_user_id', 'clergy_transfer')) {
            $this->forge->dropColumn('clergy_transfer', 'certificate_issued_by_user_id');
        }
        if ($this->db->tableExists('clergy_transfer_attestation') && $this->db->fieldExists('committee_size_snapshot', 'clergy_transfer_attestation')) {
            $this->forge->dropColumn('clergy_transfer_attestation', 'committee_size_snapshot');
        }
    }
}
